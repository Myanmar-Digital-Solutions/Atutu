<?php

namespace App\Modules\Mingalarpar\Http\Resources;

use App\Modules\Mingalarpar\Models\MarketCategory;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin MarketCategory
 */
class MarketCategoryResource extends JsonResource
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
            'description' => $this->description,
            'icon' => $this->icon,
            'image_url' => $this->image_url,
            'position' => $this->position,
            'is_featured' => $this->is_featured,
            'is_active' => $this->is_active,
            'available_offers_count' => $this->whenCounted('available_offers_count'),
            'offers_count' => $this->whenCounted('offers'),
            'children' => $this->whenLoaded(
                'children',
                fn () => $this->children
                    ->map(fn (MarketCategory $child) => (new self($child))->resolve($request))
                    ->values()
                    ->all(),
            ),
        ];
    }
}
