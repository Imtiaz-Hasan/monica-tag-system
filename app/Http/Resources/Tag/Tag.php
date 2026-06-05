<?php

namespace App\Http\Resources\Tag;

use App\Helpers\DateHelper;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @extends JsonResource<\App\Models\Contact\Tag>
 */
class Tag extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return array
     */
    public function toArray($request)
    {
        return [
            'id' => $this->id,
            'object' => 'tag',
            'name' => $this->name,
            'name_slug' => $this->name_slug,
            'tag_category' => $this->tag_category,
            'color' => $this->color,
            // Number of contacts carrying this tag. When the list endpoint eager
            // loads the count (withCount) we reuse it; otherwise we fall back to
            // a single count query so the field is always accurate.
            'usage_count' => (int) ($this->contacts_count ?? $this->contacts()->count()),
            'account' => [
                'id' => $this->account_id,
            ],
            'created_at' => DateHelper::getTimestamp($this->created_at),
            'updated_at' => DateHelper::getTimestamp($this->updated_at),
        ];
    }
}
