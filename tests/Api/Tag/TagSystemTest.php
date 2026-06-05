<?php

namespace Tests\Api\Tag;

use Tests\ApiTestCase;
use App\Models\Contact\Tag;
use App\Models\Contact\Contact;
use App\Services\Tag\TagListCache;
use Illuminate\Support\Facades\Cache;
use Illuminate\Foundation\Testing\DatabaseTransactions;

/**
 * Feature tests for the extended tag system: usage counts, multi-tag AND
 * filtering, detach/reassign on delete, and Redis cache invalidation.
 */
class TagSystemTest extends ApiTestCase
{
    use DatabaseTransactions;

    /**
     * Cache key the list endpoint uses for the default (unparameterized) call.
     */
    private function defaultListCacheKey(int $accountId): string
    {
        return TagListCache::key($accountId, [
            'limit' => 0,
            'sort' => 'created_at',
            'direction' => 'asc',
            'page' => 1,
        ]);
    }

    /** @test */
    public function it_creates_a_tag_and_it_appears_in_the_tag_list_with_a_usage_count()
    {
        $user = $this->signin();

        $response = $this->json('POST', '/api/tags', [
            'name' => 'Colleague',
            'category' => 'Work',
            'color' => '#1abc9c',
        ]);

        $response->assertStatus(201);
        $tagId = $response->json('data.id');

        $response->assertJsonFragment([
            'object' => 'tag',
            'id' => $tagId,
            'name' => 'Colleague',
            'tag_category' => 'Work',
            'color' => '#1abc9c',
            'usage_count' => 0,
        ]);

        $this->assertDatabaseHas('tags', [
            'account_id' => $user->account_id,
            'id' => $tagId,
            'name' => 'Colleague',
            'tag_category' => 'Work',
            'color' => '#1abc9c',
        ]);

        // It now shows up in the list endpoint, with a usage count.
        $list = $this->json('GET', '/api/tags');
        $list->assertStatus(200);
        $list->assertJsonFragment([
            'id' => $tagId,
            'name' => 'Colleague',
            'usage_count' => 0,
        ]);
    }

    /** @test */
    public function it_filters_contacts_having_all_of_the_given_tags()
    {
        $user = $this->signin();

        $tagA = factory(Tag::class)->create(['account_id' => $user->account_id]);
        $tagB = factory(Tag::class)->create(['account_id' => $user->account_id]);

        // Contact with BOTH tags -> should match.
        $both = factory(Contact::class)->create(['account_id' => $user->account_id]);
        $both->tags()->syncWithoutDetaching([
            $tagA->id => ['account_id' => $user->account_id],
            $tagB->id => ['account_id' => $user->account_id],
        ]);

        // Contact with only ONE tag -> should NOT match (AND logic).
        $one = factory(Contact::class)->create(['account_id' => $user->account_id]);
        $one->tags()->syncWithoutDetaching([
            $tagA->id => ['account_id' => $user->account_id],
        ]);

        // Contact with NO tags -> should NOT match.
        factory(Contact::class)->create(['account_id' => $user->account_id]);

        $response = $this->json('GET', '/api/contacts?tags[]='.$tagA->id.'&tags[]='.$tagB->id);

        $response->assertStatus(200);

        $ids = collect($response->json('data'))->pluck('id')->all();

        $this->assertCount(1, $ids);
        $this->assertContains($both->id, $ids);
        $this->assertNotContains($one->id, $ids);
    }

    /** @test */
    public function it_still_paginates_when_filtering_by_tags()
    {
        $user = $this->signin();

        $tag = factory(Tag::class)->create(['account_id' => $user->account_id]);

        for ($i = 0; $i < 3; $i++) {
            $contact = factory(Contact::class)->create(['account_id' => $user->account_id]);
            $contact->tags()->syncWithoutDetaching([
                $tag->id => ['account_id' => $user->account_id],
            ]);
        }

        $response = $this->json('GET', '/api/contacts?tags[]='.$tag->id.'&limit=2');

        $response->assertStatus(200);
        $response->assertJsonFragment([
            'total' => 3,
            'current_page' => 1,
            'per_page' => '2',
            'last_page' => 2,
        ]);
        $this->assertCount(2, $response->json('data'));
    }

    /** @test */
    public function it_still_supports_existing_filters_like_sort_when_filtering_by_tags()
    {
        $user = $this->signin();

        $tag = factory(Tag::class)->create(['account_id' => $user->account_id]);

        $zoe = factory(Contact::class)->create([
            'account_id' => $user->account_id,
            'first_name' => 'Zoe',
            'last_name' => 'Zebra',
        ]);
        $amy = factory(Contact::class)->create([
            'account_id' => $user->account_id,
            'first_name' => 'Amy',
            'last_name' => 'Apple',
        ]);

        foreach ([$zoe, $amy] as $contact) {
            $contact->tags()->syncWithoutDetaching([
                $tag->id => ['account_id' => $user->account_id],
            ]);
        }

        // ?tags[]=..&sort=name must work (not return a 400) and order by name.
        $response = $this->json('GET', '/api/contacts?tags[]='.$tag->id.'&sort=name');

        $response->assertStatus(200);

        $ids = collect($response->json('data'))->pluck('id')->all();

        // last_name asc => Apple (Amy) before Zebra (Zoe)
        $this->assertEquals([$amy->id, $zoe->id], $ids);
    }

    /** @test */
    public function deleting_a_tag_detaches_it_from_all_contacts()
    {
        $user = $this->signin();

        $tag = factory(Tag::class)->create(['account_id' => $user->account_id]);
        $contact1 = factory(Contact::class)->create(['account_id' => $user->account_id]);
        $contact2 = factory(Contact::class)->create(['account_id' => $user->account_id]);

        foreach ([$contact1, $contact2] as $contact) {
            $contact->tags()->syncWithoutDetaching([
                $tag->id => ['account_id' => $user->account_id],
            ]);
        }

        $this->assertDatabaseHas('taggables', [
            'taggable_id' => $contact1->id,
            'taggable_type' => Contact::class,
            'tag_id' => $tag->id,
        ]);

        $response = $this->json('DELETE', '/api/tags/'.$tag->id);
        $response->assertStatus(200);

        // The tag and every association are gone.
        $this->assertDatabaseMissing('tags', [
            'id' => $tag->id,
        ]);
        $this->assertDatabaseMissing('taggables', [
            'taggable_id' => $contact1->id,
            'taggable_type' => Contact::class,
            'tag_id' => $tag->id,
        ]);
        $this->assertDatabaseMissing('taggables', [
            'taggable_id' => $contact2->id,
            'taggable_type' => Contact::class,
            'tag_id' => $tag->id,
        ]);
    }

    /** @test */
    public function deleting_a_tag_can_reassign_its_contacts_to_another_tag()
    {
        $user = $this->signin();

        $old = factory(Tag::class)->create(['account_id' => $user->account_id]);
        $new = factory(Tag::class)->create(['account_id' => $user->account_id]);
        $contact = factory(Contact::class)->create(['account_id' => $user->account_id]);

        $contact->tags()->syncWithoutDetaching([
            $old->id => ['account_id' => $user->account_id],
        ]);

        $response = $this->json('DELETE', '/api/tags/'.$old->id.'?reassign_to='.$new->id);
        $response->assertStatus(200);

        // Old tag gone, contact now carries the target tag.
        $this->assertDatabaseMissing('tags', ['id' => $old->id]);
        $this->assertDatabaseMissing('taggables', [
            'taggable_id' => $contact->id,
            'taggable_type' => Contact::class,
            'tag_id' => $old->id,
        ]);
        $this->assertDatabaseHas('taggables', [
            'taggable_id' => $contact->id,
            'taggable_type' => Contact::class,
            'tag_id' => $new->id,
        ]);
    }

    /** @test */
    public function creating_a_tag_invalidates_the_cached_tag_list()
    {
        $user = $this->signin();

        factory(Tag::class)->create(['account_id' => $user->account_id]);

        $cacheTag = TagListCache::cacheTag($user->account_id);
        $key = $this->defaultListCacheKey($user->account_id);

        // Warm the cache.
        $this->json('GET', '/api/tags')->assertStatus(200);
        $this->assertTrue(
            Cache::tags($cacheTag)->has($key),
            'The tag list should be cached after the first request.'
        );

        // Creating a tag must invalidate the cached list.
        $this->json('POST', '/api/tags', ['name' => 'Freshly created'])->assertStatus(201);
        $this->assertFalse(
            Cache::tags($cacheTag)->has($key),
            'The cached tag list should be invalidated when a tag is created.'
        );

        // And the next read reflects the new tag.
        $list = $this->json('GET', '/api/tags');
        $list->assertStatus(200);
        $list->assertJsonFragment(['name' => 'Freshly created']);
    }
}
