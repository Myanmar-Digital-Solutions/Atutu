<?php

namespace App\Modules\PublicServices\Http\Resources;

use App\Modules\PublicServices\Models\PublicService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin PublicService */
class PublicServiceDetailResource extends JsonResource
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
            'description' => $this->description,
            'fee' => $this->fee,
            'fee_note' => $this->fee_note,
            'processing_time' => $this->processing_time,
            'required_documents' => $this->required_documents ?? [],
            'steps' => $this->steps ?? [],
            'phone' => $this->phone,
            'website' => $this->website,
            'office' => $this->office ? [
                'id' => $this->office->id,
                'slug' => $this->office->slug,
                'name' => $this->office->name,
                'name_myanmar' => $this->office->name_myanmar,
                'address' => $this->office->address,
                'township' => $this->office->township,
                'city' => $this->office->city,
                'phone' => $this->office->phone,
                'opening_hours' => $this->office->opening_hours,
                'latitude' => $this->office->latitude,
                'longitude' => $this->office->longitude,
            ] : null,
            'is_featured' => (bool) $this->is_featured,
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
