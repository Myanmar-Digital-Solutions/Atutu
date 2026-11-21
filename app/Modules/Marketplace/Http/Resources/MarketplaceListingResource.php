<?php

namespace App\Modules\Marketplace\Http\Resources;

use App\Modules\Marketplace\Models\MarketplaceListing;
use App\Modules\Marketplace\Support\MarketplaceImageStorage;
use App\Modules\PointBid\Http\Resources\PointBidAuctionResource;
use App\Modules\PointBid\Http\Resources\PointBidPrivateOfferResource;
use App\Modules\Shared\Support\AvatarStorage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin MarketplaceListing
 */
class MarketplaceListingResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $viewer = $request->user();
        $isMine = $viewer !== null && $this->isOwnedBy($viewer);
        $storage = app(MarketplaceImageStorage::class);

        $images = $this->whenLoaded('images', fn () => $this->images
            ->map(fn ($image) => [
                'id' => $image->id,
                'url' => $storage->url($image->path),
                'position' => (int) $image->position,
            ])
            ->values()
            ->all());

        $cover = $this->relationLoaded('images') && $this->images->isNotEmpty()
            ? $storage->url($this->images->first()->path)
            : null;

        $myOffer = $this->resource->getAttribute('my_offer');
        $myPrivateOffer = $this->resource->getAttribute('my_private_offer');
        $pointbidAuction = $this->resource->getAttribute('pointbid_auction');
        $similar = $this->resource->getAttribute('similar');
        $isPrivate = $this->isPrivate();
        $hidePrice = $isPrivate
            && $this->status === MarketplaceListing::STATUS_SOLD
            && ! $isMine;

        return [
            'id' => $this->id,
            'title' => $this->title,
            'slug' => $this->slug,
            'description' => $this->description,
            'listing_type' => $this->listing_type,
            'sale_mode' => $this->sale_mode ?? MarketplaceListing::MODE_PUBLIC,
            'is_private' => $isPrivate,
            'category' => $this->category,
            'condition' => $this->condition,
            'price_type' => $this->price_type,
            'price' => $hidePrice ? null : $this->price,
            'currency' => $this->currency,
            'is_free' => $this->price_type === MarketplaceListing::PRICE_FREE,
            'is_negotiable' => $this->price_type === MarketplaceListing::PRICE_NEGOTIABLE,
            'brand' => $this->brand,
            'model' => $this->model,
            'quantity' => $this->quantity === null ? 1 : (int) $this->quantity,
            'location' => $this->location,
            'latitude' => $this->latitude === null ? null : (float) $this->latitude,
            'longitude' => $this->longitude === null ? null : (float) $this->longitude,
            'distance_km' => $this->resource->getAttribute('distance_km'),
            'contact_phone' => $this->contact_phone,
            'contact_email' => $this->contact_email,
            'delivery_options' => $this->delivery_options ?? [],
            'status' => $this->status,
            'is_open' => $this->isOpen(),
            'is_sold' => $this->status === MarketplaceListing::STATUS_SOLD,
            'is_sold_via_private' => $isPrivate && $this->status === MarketplaceListing::STATUS_SOLD,
            'is_reserved' => $this->status === MarketplaceListing::STATUS_RESERVED,
            'is_featured' => (bool) $this->is_featured,
            'is_mine' => $isMine,
            'is_saved' => (bool) ($this->is_saved ?? false),
            'expires_at' => optional($this->expires_at)->toIso8601String(),
            'sold_at' => optional($this->sold_at)->toIso8601String(),
            'views_count' => (int) $this->views_count,
            'favorites_count' => (int) $this->favorites_count,
            'offers_count' => (int) $this->offers_count,
            'cover_image_url' => $cover,
            'images' => $images,
            'seller' => $this->whenLoaded('seller', fn () => $this->seller === null ? null : [
                'id' => $this->seller->id,
                'name' => $this->seller->displayName(),
                'username' => $this->seller->username,
                'avatar_url' => app(AvatarStorage::class)->visibleFor($this->seller, $viewer, $isMine),
                'is_verified' => method_exists($this->seller, 'isVerified') ? $this->seller->isVerified() : false,
            ]),
            'my_offer' => $myOffer === null ? null : (new MarketplaceOfferResource($myOffer))->resolve($request),
            'my_private_offer' => $myPrivateOffer === null
                ? null
                : (new PointBidPrivateOfferResource($myPrivateOffer))->resolve($request),
            'pointbid_auction' => $pointbidAuction === null
                ? null
                : (new PointBidAuctionResource($pointbidAuction))->resolve($request),
            'similar' => $similar === null
                ? null
                : collect($similar)
                    ->map(fn (MarketplaceListing $item) => (new self($item))->resolve($request))
                    ->values()
                    ->all(),
            'created_at' => optional($this->created_at)->toIso8601String(),
            'updated_at' => optional($this->updated_at)->toIso8601String(),
        ];
    }
}
