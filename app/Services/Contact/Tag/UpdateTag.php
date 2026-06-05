<?php

namespace App\Services\Contact\Tag;

use App\Models\Contact\Tag;
use Illuminate\Support\Str;
use App\Helpers\LocaleHelper;
use App\Services\BaseService;
use App\Services\Tag\TagListCache;

class UpdateTag extends BaseService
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
            'name' => 'required|string',
            'category' => 'nullable|string|max:255',
            'color' => ['nullable', 'string', 'regex:/^#?[0-9a-fA-F]{6}$/'],
        ];
    }

    /**
     * Update a tag.
     *
     * @param  array  $data
     * @return Tag
     */
    public function execute(array $data): Tag
    {
        $this->validate($data);

        /** @var Tag */
        $tag = Tag::where('account_id', $data['account_id'])
                            ->findOrFail($data['tag_id']);

        $tag->name = $data['name'];
        $tag->name_slug = Str::slug($data['name'], '-', LocaleHelper::getLang());

        // Only touch the optional metadata when it is part of the request, so a
        // plain name update doesn't wipe an existing category/color.
        if (array_key_exists('category', $data)) {
            $tag->tag_category = $this->nullOrValue($data, 'category');
        }
        if (array_key_exists('color', $data)) {
            $tag->color = $this->normalizeColor($this->nullOrValue($data, 'color'));
        }

        $tag->save();

        app(TagListCache::class)->forget($data['account_id']);

        return $tag;
    }

    /**
     * Normalize a hex color so it always starts with a '#'.
     *
     * @param  string|null  $color
     * @return string|null
     */
    private function normalizeColor($color)
    {
        if (empty($color)) {
            return null;
        }

        return Str::startsWith($color, '#') ? $color : '#'.$color;
    }
}
