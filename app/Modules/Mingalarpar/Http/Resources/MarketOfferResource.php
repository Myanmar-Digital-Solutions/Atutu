<?php

namespace App\Modules\Mingalarpar\Http\Resources;

use App\Modules\Mingalarpar\Models\MarketLocation;
use App\Modules\Mingalarpar\Models\MarketOffer;
use App\Modules\Mingalarpar\Models\MarketOfferMedia;
use App\Modules\Mingalarpar\Support\MarketOfferImageStorage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin MarketOffer
 */
class MarketOfferResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $storage = app(MarketOfferImageStorage::class);

        return [
            'id' => $this->id,
            'slug' => $this->slug,
            'title' => $this->title,
            'description' => $this->description,
            'terms' => $this->terms,
            'discount_type' => $this->discount_type,
            'discount_value' => $this->discount_value,
            'original_price' => $this->original_price,
            'discounted_price' => $this->discounted_price,
            'max_discount' => $this->max_discount,
            'min_spend' => $this->min_spend,
            'redemption_method' => $this->redemption_method,
            'max_redemptions' => $this->max_redemptions,
            'per_member_limit' => $this->per_member_limit,
            'requires_membership' => $this->requires_membership,
            'min_tier_rank' => $this->min_tier_rank,
            'starts_at' => optional($this->starts_at)->toIso8601String(),
            'ends_at' => optional($this->ends_at)->toIso8601String(),
            'status' => $this->status,
            'is_featured' => $this->is_featured,
            'is_available' => $this->isAvailable(),
            'cover_url' => $storage->url($this->cover_url),
            'view_count' => $this->view_count,
            'redemption_count' => $this->redemption_count,
            'favorites_count' => $this->whenCounted('favorites'),
            'is_favorite' => (bool) ($this->is_favorite ?? false),
            'distance_km' => $this->distance_km ?? null,
            'currency' => (string) config('mingalarpar.currency', 'MMK'),
            'merchant' => $this->whenLoaded(
                'merchant',
                fn () => $this->merchant === null
                    ? null
                    : (new MarketMerchantResource($this->merchant))->resolve($request),
            ),
            'category' => $this->whenLoaded(
                'category',
                fn () => $this->category === null
                    ? null
                    : (new MarketCategoryResource($this->category))->resolve($request),
            ),
            'media' => $this->whenLoaded(
                'media',
                fn () => $this->media
                    ->map(fn (MarketOfferMedia $media) => [
                        'url' => $media->url,
                        'type' => $media->type,
                        'alt' => $media->alt,
                        'position' => $media->position,
                    ])
                    ->values()
                    ->all(),
            ),
            'locations' => $this->whenLoaded(
                'locations',
                fn () => $this->locations
                    ->map(fn (MarketLocation $location) => (new MarketLocationResource($location))->resolve($request))
                    ->values()
                    ->all(),
            ),
        ];
    }
}
