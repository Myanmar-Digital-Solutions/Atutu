<?php

namespace App\Modules\Shop\Http\Resources;

use App\Modules\MiniApps\Models\Business;
use App\Modules\Shop\Models\Vendor;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Vendor
 */
class RestaurantResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $business = $this->businesses?->first(
            fn (Business $business): bool => $business->is_active && $business->category === Business::CATEGORY_RESTAURANT,
        );

        $hoursKnown = $business !== null && $business->opening_hours !== null;

        return (new VendorResource($this->resource))->resolve($request) + [
            'cuisines' => $this->cuisineList(),
            'is_featured' => (bool) $this->is_featured,
            'is_favorite' => (bool) ($this->resource->getAttribute('is_favorite') ?? false),
            'followers_count' => (int) ($this->resource->getAttribute('followers_count') ?? 0),
            'offer_label' => $this->resource->getAttribute('offer_label'),
            'has_offers' => (bool) ($this->resource->getAttribute('has_offers') ?? false),
            'delivery_minutes' => $this->estimatedDeliveryMinutes(),
            'delivery_fee' => $this->effectiveShippingFee(),
            'free_delivery_threshold' => $this->free_shipping_threshold === null
                ? null
                : (int) $this->free_shipping_threshold,
            'rating' => $business === null ? 0.0 : (float) $business->rating,
            'rating_count' => (int) ($business?->getAttribute('reviews_count') ?? 0),
            'business' => $business === null ? null : [
                'id' => $business->id,
                'slug' => $business->slug,
                'address' => $business->address,
                'area' => $business->area === null ? null : [
                    'id' => $business->area->id,
                    'name' => $business->area->name,
                    'slug' => $business->area->slug,
                    'city' => $business->area->city,
                ],
                'latitude' => $business->latitude,
                'longitude' => $business->longitude,
                'rating' => (float) $business->rating,
                'rating_count' => (int) ($business->getAttribute('reviews_count') ?? 0),
                'cover_url' => $business->cover_url,
                'today_hours' => $business->todayHours(),
            ],
            'is_open_now' => $this->canAcceptOrders() && (! $hoursKnown || ($business?->isOpenNow() ?? true)),
            'is_accepting_orders' => $this->canAcceptOrders(),
            'menu_categories_count' => $this->whenCounted('menuCategories'),
        ];
    }
}
