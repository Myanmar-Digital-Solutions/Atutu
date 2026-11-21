<?php

namespace App\Modules\Mingalarpar\Http\Resources;

use App\Modules\Mingalarpar\Models\MarketLocation;
use App\Modules\Mingalarpar\Models\MarketMerchant;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin MarketMerchant
 */
class MarketMerchantResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'public_id' => $this->public_id,
            'slug' => $this->slug,
            'name' => $this->name,
            'description' => $this->description,
            'logo_url' => $this->logo_url,
            'cover_url' => $this->cover_url,
            'phone' => $this->phone,
            'email' => $this->when($request->user()?->isAdmin() || $request->user()?->id === $this->owner_user_id, $this->email),
            'website' => $this->website,
            'status' => $this->status,
            'verification_status' => $this->verification_status,
            'review_note' => $this->when($request->user()?->isAdmin() || $request->user()?->id === $this->owner_user_id, $this->review_note),
            'is_featured' => $this->is_featured,
            'distance_km' => $this->getAttribute('distance_km'),
            'joined_at' => optional($this->created_at)->toIso8601String(),
            'approved_at' => optional($this->approved_at)->toIso8601String(),
            'approved' => $this->isApproved(),
            'locations_count' => $this->whenCounted('locations'),
            'offers_count' => $this->whenCounted('offers'),
            'available_offers_count' => $this->whenCounted('available_offers_count'),
            'locations' => $this->whenLoaded(
                'locations',
                fn () => $this->locations
                    ->map(fn (MarketLocation $location) => (new MarketLocationResource($location))->resolve($request))
                    ->values()
                    ->all(),
            ),
            'offers' => $this->whenLoaded(
                'offers',
                fn () => $this->offers
                    ->map(fn ($offer) => (new MarketOfferResource($offer))->resolve($request))
                    ->values()
                    ->all(),
            ),
        ];
    }
}
