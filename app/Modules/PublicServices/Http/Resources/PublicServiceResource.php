<?php

namespace App\Modules\PublicServices\Http\Resources;

use App\Modules\PublicServices\Models\PublicService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin PublicService */
class PublicServiceResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'slug' => $this->slug,
            'name' => $this->name,
            'name_myanmar' => $this->name_myanmar,
            'category' => $this->category,
            'category_label' => method_exists($this->resource, 'categoryLabel')
                ? $this->resource->categoryLabel()
                : (PublicService::CATEGORIES[$this->category] ?? ucfirst((string) $this->category)),
            'summary' => $this->summary,
            'fee' => $this->fee,
            'fee_note' => $this->fee_note,
            'processing_time' => $this->processing_time,
            'office' => $this->whenLoaded('office', fn () => $this->office ? [
                'id' => $this->office->id,
                'slug' => $this->office->slug,
                'name' => $this->office->name,
                'city' => $this->office->city,
                'township' => $this->office->township,
            ] : null),
            'is_featured' => (bool) $this->is_featured,
        ];
    }
}
