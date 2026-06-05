<?php

namespace App\Services\Contact\Tag;

use App\Models\Contact\Tag;
use App\Services\BaseService;
use Illuminate\Support\Facades\DB;
use App\Services\Tag\TagListCache;

class DestroyTag extends BaseService
{
    /**
     * Get the validation rules that apply to the service.
     *
     * @return array
     */
    public function rules()
    {
        return [
            'account_id' => 'required|integer|exists:accounts,id',
            'tag_id' => 'required|integer',
            'reassign_to' => 'nullable|integer|different:tag_id',
        ];
    }

    /**
     * Destroy a tag.
     *
     * Optionally reassign every entity tagged with this tag to another tag
     * (`reassign_to`) before deleting it.
     *
     * @param  array  $data
     * @return bool
     */
    public function execute(array $data)
    {
        $this->validate($data);

        $tag = Tag::where('account_id', $data['account_id'])
            ->findOrFail($data['tag_id']);

        if (! empty($data['reassign_to'])) {
            $target = Tag::where('account_id', $data['account_id'])
                ->findOrFail($data['reassign_to']);

            // Move every association of the deleted tag onto the target tag in a
            // single INSERT ... SELECT. INSERT IGNORE skips entities that already
            // carry the target tag (the unique index guards against duplicates).
            DB::statement('
                INSERT IGNORE INTO taggables (tag_id, taggable_id, taggable_type, account_id, created_at, updated_at)
                SELECT ?, taggable_id, taggable_type, account_id, created_at, updated_at
                FROM taggables
                WHERE tag_id = ?
            ', [$target->id, $tag->id]);
        }

        // Detach the tag from all its entities, then delete it. The taggables
        // foreign key also cascades, cleaning up any leftover rows.
        $tag->contacts()->detach();

        $tag->delete();

        app(TagListCache::class)->forget($data['account_id']);

        return true;
    }
}
