<?php

namespace App\Modules\Marketplace\Http\Resources;

use App\Modules\Marketplace\Models\MarketplaceOffer;
use App\Modules\Marketplace\Support\MarketplaceImageStorage;
use App\Modules\Shared\Support\AvatarStorage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin MarketplaceOffer
 */
class MarketplaceOfferResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $viewer = $request->user();
        $isBuyer = $viewer !== null && $this->user_id === $viewer->id;
        $listing = $this->relationLoaded('listing') ? $this->listing : null;

        return [
            'id' => $this->id,
            'amount' => (int) $this->amount,
            'currency' => $this->currency,
            'message' => $this->message,
            'status' => $this->status,
            'is_mine' => $isBuyer,
            'is_pending' => $this->isPending(),
            'listing' => $listing === null ? null : [
                'id' => $listing->id,
                'title' => $listing->title,
                'slug' => $listing->slug,
                'price' => $listing->price,
                'currency' => $listing->currency,
                'status' => $listing->status,
                'cover_image_url' => $listing->relationLoaded('images') && $listing->images->isNotEmpty()
                    ? app(MarketplaceImageStorage::class)->url($listing->images->first()->path)
                    : null,
            ],
            'buyer' => $this->whenLoaded('buyer', fn () => $this->buyer === null ? null : [
                'id' => $this->buyer->id,
                'name' => $this->buyer->displayName(),
                'username' => $this->buyer->username,
                'avatar_url' => app(AvatarStorage::class)->visibleFor($this->buyer, $viewer, $isBuyer),
            ]),
            'created_at' => optional($this->created_at)->toIso8601String(),
            'updated_at' => optional($this->updated_at)->toIso8601String(),
        ];
    }
}
