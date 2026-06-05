<?php

namespace App\Services\Tag;

use Closure;
use Illuminate\Support\Facades\Cache;

/**
 * Caching layer for the "list tags with usage count" endpoint (GET /api/tags).
 *
 * That endpoint is read-heavy and runs an aggregate (usage count per tag), so
 * its rendered response is cached in Redis for 10 minutes.
 *
 * Cache key format:
 *     tags:index:account:{account_id}:limit:{limit}:sort:{sort}:dir:{direction}:page:{page}
 *
 * Every key for an account is grouped under the cache tag:
 *     tags_account_{account_id}
 * so the whole account's tag listing (every page / sort / limit combination)
 * can be invalidated in one call.
 *
 * Invalidation points (each calls forget()):
 *   - tag created           App\Services\Contact\Tag\CreateTag
 *   - tag updated           App\Services\Contact\Tag\UpdateTag
 *   - tag deleted           App\Services\Contact\Tag\DestroyTag
 *   - tag attached          App\Services\Contact\Tag\AssociateTag
 *                           App\Http\Controllers\Api\ApiContactTagController@attach
 *   - tag detached          App\Services\Contact\Tag\DetachTag
 *                           App\Http\Controllers\Api\ApiContactTagController@detach
 */
class TagListCache
{
    /**
     * Time to live, in seconds (10 minutes).
     *
     * @var int
     */
    const TTL = 600;

    /**
     * The cache tag grouping every cached page for a given account.
     *
     * @param  int  $accountId
     * @return string
     */
    public static function cacheTag(int $accountId): string
    {
        return 'tags_account_'.$accountId;
    }

    /**
     * Build the cache key for a specific listing (account + pagination + sort).
     *
     * @param  int  $accountId
     * @param  array  $params
     * @return string
     */
    public static function key(int $accountId, array $params): string
    {
        return sprintf(
            'tags:index:account:%d:limit:%s:sort:%s:dir:%s:page:%s',
            $accountId,
            $params['limit'] ?? 0,
            $params['sort'] ?? 'created_at',
            $params['direction'] ?? 'asc',
            $params['page'] ?? 1
        );
    }

    /**
     * Return the cached listing or compute and cache it for 10 minutes.
     *
     * @param  int  $accountId
     * @param  array  $params
     * @param  Closure  $callback
     * @return mixed
     */
    public function remember(int $accountId, array $params, Closure $callback)
    {
        return Cache::tags(self::cacheTag($accountId))->remember(
            self::key($accountId, $params),
            self::TTL,
            $callback
        );
    }

    /**
     * Flush every cached tag listing for the given account.
     *
     * @param  int  $accountId
     * @return void
     */
    public function forget(int $accountId): void
    {
        Cache::tags(self::cacheTag($accountId))->flush();
    }
}
