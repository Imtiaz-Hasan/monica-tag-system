# Monica - Tag System with Filtering & Analytics

Envobyte backend assignment. This branch (`envobyte-assignment`) extends Monica's
tag feature end‑to‑end: a polymorphic pivot, richer tag metadata, a full
management API, multi‑tag **AND** filtering of contacts, Redis caching of the
tag list, and feature tests.

All changes are layered **on top of the original Monica** at tag **`v3.7.0`**.
See the exact diff with:

```bash
git diff v3.7.0..envobyte-assignment        # or see CHANGES.patch in the repo root
```

> The original Monica README is preserved in git history at tag `v3.7.0`.

---

## Why v3.7.0?

`monicahq/monica`'s `main` / `4.x` branches are a ground‑up rewrite (domain‑driven
design, the feature is called **Labels**, and there is no full public REST API).
The assignment's vocabulary - a `tags` table, a `contact_tag`/`taggables` pivot,
`/api/tags` REST endpoints, and a *"consistent JSON envelope"* - matches the
**classic Monica**, whose last release is **v3.7.0** (Laravel 8, PHP 8.0/8.1,
Passport, Predis). That is the version this work builds on.

## What Monica already had (and what I changed)

Classic Monica already ships a tag API (`ApiTagController`, `ApiContactTagController`,
`CreateTag/UpdateTag/DestroyTag/AssociateTag/DetachTag` services, `TagResource`),
a `tags` table and a **non‑polymorphic** `contact_tag` pivot, plus a
`Contact::scopeTags()` filter. So this is an **extension**, not a greenfield build.
The gaps the assignment asks for - polymorphic pivot, usage counts, category/color,
RESTful attach/detach by id, delete‑with‑reassign, single‑SQL AND filtering, and
Redis caching with invalidation - are what I added.

---

## 1. Database & model changes

Three new migrations (`database/migrations/2026_06_05_0000{01,02,03}_*`):

| Migration | What it does |
|---|---|
| `create_taggables_table` | New **polymorphic** pivot `taggables` (`id`, `tag_id`, `taggable_id`, `taggable_type`, `account_id`, timestamps). |
| `backfill_taggables_from_contact_tag` | Copies every existing `contact_tag` row into `taggables` in **one** idempotent `INSERT … SELECT`. |
| `add_category_and_color_to_tags` | Adds nullable `tag_category` and `color` to `tags`, plus a `(account_id, tag_category)` index. |

**Indexes** on `taggables` are chosen for the three stated query patterns:

- `UNIQUE (tag_id, taggable_id, taggable_type)` - a tag attaches to an entity at most once.
- `INDEX (taggable_id, taggable_type)` - *"all tags for a contact"* + morph resolution.
- `INDEX (tag_id)` - *"all contacts for a tag"* + *"count tag usage"*.
- `INDEX (account_id)` - tenant scoping.
- FKs `tag_id → tags`, `account_id → accounts` (both `ON DELETE CASCADE`).

**Models** ([`app/Models/Contact/Contact.php`](app/Models/Contact/Contact.php),
[`app/Models/Contact/Tag.php`](app/Models/Contact/Tag.php)):

- `Contact::tags()` → `morphToMany(Tag, 'taggable')`; `Tag::contacts()` → `morphedByMany(Contact, 'taggable')`.
- `Tag::contactsCount()` rewritten to aggregate over `taggables`.
- New filter scope `Contact::scopeTaggedWithAll(array $tagIds)` (see §3).

The polymorphic table means **activities (or any model) can be tagged later**
just by adding a relationship - no new pivot table.

## 2. API endpoints

All responses reuse Monica's existing JSON envelope (items → `{ "data": {…} }`,
paginated lists → `{ "data": […], "links": …, "meta": … }`, errors →
`{ "error": { "message", "error_code" } }`) and the `auth:api` (Passport) guard.

| Method | Path | Notes |
|---|---|---|
| GET | `/api/tags` | Lists tags **with `usage_count`**; response cached in Redis (§4). |
| POST | `/api/tags` | Now accepts optional `category` and `color`. |
| PUT | `/api/tags/{id}` | Now accepts optional `category` and `color`. |
| DELETE | `/api/tags/{id}` | Optional `?reassign_to={tagId}` moves associations before deleting. |
| POST | `/api/contacts/{id}/tags` | **New** - attach an array of **tag ids**. |
| DELETE | `/api/contacts/{id}/tags/{tagId}` | **New** - detach a single tag by id. |
| GET | `/api/contacts?tags[]=1&tags[]=2` | **AND** filter (§3). |

The original name‑based routes (`setTags` / `unsetTags` / `unsetTag`) are kept for
backward compatibility. `TagResource` now emits `tag_category`, `color`, and
`usage_count`.

## 3. Contact tag filtering (AND logic, single SQL statement)

`Contact::scopeTaggedWithAll()` expresses the AND match as **one** SQL statement -
no application‑side looping over tags - and composes with the existing
`account`/`real`/`active` scopes, sorting and pagination:

```sql
select * from `contacts`
where `account_id` = ? and `is_partial` = ? and `is_active` = ?
  and `contacts`.`id` in (
        select `taggable_id` from `taggables`
        where `taggable_type` = ? and `tag_id` in (?, ?)
        group by `taggable_id`
        having COUNT(DISTINCT tag_id) = ?      -- must match ALL requested tags
  )
  and `contacts`.`deleted_at` is null
order by `created_at` asc
```

Using a sub‑query (rather than `GROUP BY` on the outer query) keeps pagination and
ordering correct. It is wired into `ApiContactController@index` for both the plain
list and the `?query=` search path, so `?tags[]=…` combines with the existing
`limit`, `page`, `sort` and `query` parameters.

The documented example `?tags[]=1&tags[]=2&sort=name` is supported: Monica's API
otherwise only whitelists timestamp sorts, so `name`/`-name` is added as an
accepted sort criteria **scoped to `ApiContactController`** (mapped to
`last_name`, then `first_name`), leaving every other resource's sort whitelist
untouched.

## 4. Caching (Redis, 10‑minute TTL)

[`app/Services/Tag/TagListCache.php`](app/Services/Tag/TagListCache.php) wraps the
`GET /api/tags` response.

- **Store:** Redis via the **predis** client (so the `phpredis` C‑extension isn't required). Tests run on the `array` store; both support cache tags, so the logic is identical.
- **Key format:** `tags:index:account:{account_id}:limit:{limit}:sort:{sort}:dir:{direction}:page:{page}` (pagination/sort are part of the key).
- **Cache tag:** every key for an account is grouped under `tags_account_{account_id}` so the whole account listing is invalidated in one `flush()`.
- **TTL:** 600 s.
- **Invalidation points** (each calls `TagListCache::forget($accountId)`):
  `CreateTag`, `UpdateTag`, `DestroyTag`, `AssociateTag`, `DetachTag`, and the new
  `ApiContactTagController@attach` / `@detach`. (Pivot writes don't fire model
  events, so invalidation is explicit at every mutation site.)

## 5. Tests

New feature tests in [`tests/Api/Tag/TagSystemTest.php`](tests/Api/Tag/TagSystemTest.php)
cover the four required scenarios (plus pagination and reassign):

1. Create a tag → it appears in the list with a `usage_count`.
2. Attach two tags to a contact → filtering by **both** returns it; a contact with only one tag is excluded.
3. Delete a tag attached to contacts → associations are detached (and a reassign variant moves them to another tag).
4. Creating a tag **invalidates** the cached tag list (asserted via the cache tag/key).

Existing tag tests were migrated from `contact_tag` to `taggables`
(`ApiTagControllerTest`, `ApiContactTagControllerTest`, the `Contact/Tag` service
unit tests, and `ImportVCardTest`); the account SQL export
(`SqlExportAccount`) now exports `taggables`.

### Results

```
tests/Api/Tag/TagSystemTest.php ................... 6 passed
tests/Api/ApiTagControllerTest.php ................ 9 passed
tests/Api/Contact/ApiContactTagControllerTest.php . 9 passed
tests/Api/Contact/ApiContactControllerTest.php .... 47 passed
tests/Unit/Services/Contact/Tag/ .................. 16 passed
tests/Unit/Services/VCard/ImportVCardTest.php ..... 54 passed
tests/Unit/Models/{Tag,Contact}Test.php ........... 46 passed
tests/Unit/Services/Account/Settings/*Export* ..... 8 passed
```

> **Unrelated pre‑existing failures in this environment** (not touched by this
> work - all have stack traces entirely in framework/vendor code, none in the tag
> paths):
> - `tests/Feature/ContactTest.php` (Blade page renders) - front‑end assets aren't
>   compiled (`public/mix-manifest.json` absent → `mix()` throws). Tests with no
>   tag involvement (edit work, food preferences, add contact) fail identically.
>   Run `npm ci && npm run production` to build assets.
> - `tests/Api/DAV/*` (CalDAV/CardDAV) and `ApiAuthenticateTest` - `sabre/dav`
>   ETag/precondition and OAuth‑flow behaviour on this PHP/vendor combination.
>
> The tag/contact API, service, model and import/export tests above are all green.

---

## Assumptions & trade‑offs

- **Polymorphic migration over additive.** I repointed the live relationships to
  `taggables` and **kept `contact_tag` in place as a non‑destructive backup**
  (it's no longer written to). Trade‑off: the backup goes stale after the cutover,
  but the migration stays fully reversible and nothing is dropped.
- **Sub‑query AND filter** over a `GROUP BY/HAVING` on the main query - keeps
  pagination/ordering clean at the cost of one nested scan (well‑indexed via `tag_id`).
- **Cache‑tag flush** (invalidate the whole account listing) over per‑key
  surgical invalidation - far simpler and correct; the listing is cheap to rebuild.
- **predis** instead of the `phpredis` extension, to keep setup extension‑free.
- **Color** stored as a 7‑char hex string and validated with `^#?[0-9a-fA-F]{6}$`
  (normalized to a leading `#`). **Category** is a free‑text `tag_category` column.
- `DELETE /api/tags/{id}` reassign uses `INSERT IGNORE … SELECT` (the unique index
  dedupes), then deletes the tag (FK cascade cleans the rest).

## Running locally

Requires PHP 8.0/8.1 (the v3.7.0 lock file predates 8.2), MySQL 8 and Redis.

```bash
# 1. Services
docker run --name monica-mysql -e MYSQL_ROOT_PASSWORD=secret -e MYSQL_DATABASE=monica \
  -p 3306:3306 -d mysql:8
docker run --name monica-redis -p 6379:6379 -d redis:7
docker exec monica-mysql mysql -uroot -psecret -e "CREATE DATABASE monica_test"

# 2. App
composer install
cp .env.example .env      # set DB_*/DB_TEST_*, CACHE_DRIVER=redis, REDIS_CLIENT=predis
php artisan key:generate
php artisan migrate                       # main DB (3 new migrations + backfill)
php artisan migrate --database=testing    # test DB
php artisan passport:install              # for live API use

# 3. Tests
vendor/bin/phpunit tests/Api/Tag/TagSystemTest.php
```

## Changed / added files

```
A  database/migrations/2026_06_05_000001_create_taggables_table.php
A  database/migrations/2026_06_05_000002_backfill_taggables_from_contact_tag.php
A  database/migrations/2026_06_05_000003_add_category_and_color_to_tags.php
A  app/Services/Tag/TagListCache.php
A  tests/Api/Tag/TagSystemTest.php
M  app/Models/Contact/Contact.php          (morphToMany tags + scopeTaggedWithAll)
M  app/Models/Contact/Tag.php              (morphedByMany + taggables count + fillable)
M  app/Http/Controllers/Api/ApiTagController.php           (cache + usage_count + reassign)
M  app/Http/Controllers/Api/ApiContactTagController.php    (attach/detach by id)
M  app/Http/Controllers/Api/ApiContactController.php       (tag AND filtering)
M  app/Http/Resources/Tag/Tag.php          (tag_category, color, usage_count)
M  app/Services/Contact/Tag/{CreateTag,UpdateTag,DestroyTag,AssociateTag,DetachTag}.php
M  app/Services/Account/Settings/SqlExportAccount.php      (export taggables)
M  routes/api.php                          (new RESTful tag routes)
M  tests/...                               (existing tag tests migrated to taggables)
```
