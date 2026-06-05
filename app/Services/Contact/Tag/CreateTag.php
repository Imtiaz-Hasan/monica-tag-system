<?php

namespace App\Services\Contact\Tag;

use App\Models\Contact\Tag;
use Illuminate\Support\Str;
use App\Helpers\LocaleHelper;
use App\Services\BaseService;
use App\Services\Tag\TagListCache;

class CreateTag extends BaseService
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
            'name' => 'required|string',
            'category' => 'nullable|string|max:255',
            'color' => ['nullable', 'string', 'regex:/^#?[0-9a-fA-F]{6}$/'],
        ];
    }

    /**
     * Create a tag.
     *
     * @param  array  $data
     * @return Tag
     */
    public function execute(array $data): Tag
    {
        $this->validate($data);

        $array = [
            'account_id' => $data['account_id'],
            'name' => $data['name'],
            'name_slug' => Str::slug($data['name'], '-', LocaleHelper::getLang()),
            'tag_category' => $this->nullOrValue($data, 'category'),
            'color' => $this->normalizeColor($this->nullOrValue($data, 'color')),
        ];

        if (empty($array['name_slug'])) {
            $array['name_slug'] = htmlentities($data['name']);
        }

        $tag = Tag::create($array);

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
