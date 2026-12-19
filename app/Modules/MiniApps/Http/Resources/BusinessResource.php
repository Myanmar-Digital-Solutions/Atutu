<?php

namespace App\Modules\MiniApps\Http\Resources;

use App\Modules\MiniApps\Models\Business;
use App\Modules\Shop\Models\Vendor;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Collection;

/**
 * @mixin Business
 */
class BusinessResource extends JsonResource
{
    /**
     * Star counts are keyed 5→1; without this Laravel reindexes numeric keys.
     *
     * @var bool
     */
    public $preserveKeys = true;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $vendors = $this->linkedVendors();
        $active = $vendors->filter(fn (Vendor $vendor) => $vendor->status === Vendor::STATUS_ACTIVE)->values();
        $primary = $active->first() ?? $vendors->first();
        $restaurant = $this->restaurantVendor();
        $openingStatus = $this->hoursStatus();

        return [
            'id' => $this->id,
            'name' => $this->name,
            'name_local' => $this->name_local,
            'slug' => $this->slug,
            'category' => $this->category,
            'category_label' => $this->categoryLabel(),
            'subcategory' => $this->subcategory,
            'subcategory_label' => $this->subcategoryLabel(),
            'business_type' => $this->business_type,
            'business_type_label' => $this->businessTypeLabel(),
            'description' => $this->description,
            'phone' => $this->phone,
            'email' => $this->email,
            'secondary_phone' => $this->secondary_phone,
            'whatsapp' => $this->whatsapp,
            'whatsapp_url' => $this->whatsappUrl(),
            'line_id' => $this->line_id,
            'contact_note' => $this->contact_note,
            'social_links' => array_map(
                fn (array $link): array => [
                    'key' => $link['key'],
                    'label' => $link['label'],
                    'url' => $this->linkUrl($link['url']),
                ],
                $this->socialLinks(),
            ),
            'facebook_url' => $this->linkUrl($this->facebook_url),
            'instagram_url' => $this->linkUrl($this->instagram_url),
            'tiktok_url' => $this->linkUrl($this->tiktok_url),
            'telegram_url' => $this->linkUrl($this->telegram_url),
            'website_url' => $this->website_url,
            'booking_url' => $this->linkUrl($this->booking_url),
            'menu_url' => $this->linkUrl($this->menu_url),
            'order_url' => $this->linkUrl($this->order_url),
            'video_url' => $this->linkUrl($this->video_url),
            'virtual_tour_url' => $this->linkUrl($this->virtual_tour_url),
            'address' => $this->address,
            'landmark' => $this->landmark,
            'plus_code' => $this->plus_code,
            'directions_note' => $this->directions_note,
            'parking_note' => $this->parking_note,
            'area' => $this->whenLoaded('area', fn () => $this->area === null
                ? null
                : (new AreaResource($this->area))->resolve($request)),
            'latitude' => $this->latitude,
            'longitude' => $this->longitude,
            'logo_url' => $this->mediaUrl($this->logo_url),
            'cover_url' => $this->mediaUrl($this->cover_url),
            'photos' => $this->photoUrls(),
            'menu_images' => $this->menuImageUrls(),
            'page_layout' => $this->page_layout,
            'amenities' => $this->amenityLabels(),
            'services' => $this->serviceLabels(),
            'tags' => $this->tagLabels(),
            'payment_methods' => $this->paymentMethodLabels(),
            'rating' => $this->rating,
            'review_count' => $this->reviewCount(),
            'review_average' => $this->reviewAverage(),
            'rating_breakdown' => $this->ratingBreakdown(),
            'price_level' => $this->price_level,
            'price_range_min' => $this->price_range_min,
            'price_range_max' => $this->price_range_max,
            'price_range_label' => $this->priceRangeLabel(),
            'currency' => $this->currency ?: 'MMK',
            'average_cost' => $this->average_cost,
            'average_cost_label' => $this->averageCostLabel(),
            'price_note' => $this->price_note,
            'payment_note' => $this->payment_note,
            'cancellation_policy' => $this->cancellation_policy,
            'established_year' => $this->established_year,
            'seating_capacity' => $this->seating_capacity,
            'rooms_count' => $this->rooms_count,
            'check_in_time' => $this->check_in_time,
            'check_out_time' => $this->check_out_time,
            'check_in_out_label' => $this->checkInOutLabel(),
            'dress_code' => $this->dress_code,
            'dress_code_label' => $this->dressCodeLabel(),
            'noise_level' => $this->noise_level,
            'noise_level_label' => $this->noiseLevelLabel(),
            'smoking_policy' => $this->smoking_policy,
            'smoking_policy_label' => $this->smokingPolicyLabel(),
            'pet_policy' => $this->pet_policy,
            'pet_policy_label' => $this->petPolicyLabel(),
            'languages' => $this->languageLabels(),
            'highlights' => $this->highlightList(),
            'awards' => $this->awardList(),
            'certifications' => $this->certificationList(),
            'owner_name' => $this->owner_name,
            'source_url' => $this->linkUrl($this->source_url),
            'last_verified_at' => $this->last_verified_at?->toIso8601String(),
            'opening_hours' => $this->opening_hours,
            'special_hours' => $this->special_hours,
            'hours_note' => $this->hours_note,
            'timezone' => $this->timezone,
            'opening_status' => $openingStatus,
            'weekly_hours' => $this->weeklyHours(),
            'today_hours' => $openingStatus['today'],
            'is_open_now' => $openingStatus['is_open'],
            'is_open_24h' => $openingStatus['label'] === 'Open 24 hours',
            'is_featured' => (bool) $this->is_featured,
            'is_claimed' => $this->owner_user_id !== null,
            'claimed_at' => $this->claimed_at?->toIso8601String(),
            'is_verified' => $active->contains(fn (Vendor $vendor) => (bool) $vendor->is_verified),
            'distance_km' => $this->distance_km ?? null,
            'promotions' => $this->whenLoaded('promotions', fn () => $this->promotions
                ->map(fn ($promotion) => (new PromotionResource($promotion))->resolve($request))
                ->values()
                ->all()),
            'promotion_count' => $this->promotionCount(),
            'reviews' => $this->whenLoaded('reviews', fn () => BusinessReviewResource::collection($this->reviews)
                ->resolve($request)),
            'has_shop' => $active->isNotEmpty(),
            'shops_count' => $active->count(),
            'vendor' => $primary === null ? null : $this->vendorPayload($primary),
            'vendors' => $this->whenLoaded('vendors', fn () => $vendors
                ->map(fn (Vendor $vendor) => $this->vendorPayload($vendor))
                ->values()
                ->all()),
            'native' => [
                'book' => $this->bookingPayload(),
                'menu' => $this->menuPayload($restaurant),
                'order' => $this->orderPayload($restaurant),
            ],
        ];
    }

    /**
     * Table reservations run inside Atutu through the Dining module.
     *
     * @return array<string, mixed>
     */
    private function bookingPayload(): array
    {
        $venue = $this->relationLoaded('diningVenue') ? $this->diningVenue : null;

        if ($venue === null || ! $venue->isPublished()) {
            return ['available' => false];
        }

        return [
            'available' => true,
            'venue_id' => $venue->id,
            'venue_slug' => $venue->slug,
            'venue_name' => $venue->name,
            'cuisine' => $venue->cuisine,
            'deposit_amount' => (int) $venue->deposit_amount,
            'currency' => $venue->currency ?: config('atutu.dining.currency', 'MMK'),
            'max_party' => (int) config('atutu.dining.max_party', 12),
            'advance_days' => (int) config('atutu.dining.advance_days', 60),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function menuPayload(?Vendor $restaurant): array
    {
        if ($restaurant === null) {
            return ['available' => false];
        }

        return [
            'available' => true,
            'restaurant_id' => $restaurant->id,
            'restaurant_slug' => $restaurant->slug,
            'restaurant_name' => $restaurant->name,
            'cuisines' => $restaurant->cuisineList(),
            'is_open_now' => $restaurant->canAcceptOrders() && $this->isOpenNow(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function orderPayload(?Vendor $restaurant): array
    {
        if ($restaurant === null || ! $restaurant->canAcceptOrders()) {
            return ['available' => false];
        }

        return [
            'available' => true,
            'restaurant_id' => $restaurant->id,
            'restaurant_slug' => $restaurant->slug,
            'fulfillment' => [
                'pickup' => (bool) $restaurant->pickup_enabled,
                'delivery' => (bool) $restaurant->delivery_enabled,
            ],
            'min_order_amount' => (int) $restaurant->min_order_amount,
            'delivery_fee' => $restaurant->effectiveShippingFee(),
            'delivery_minutes' => $restaurant->estimatedDeliveryMinutes(),
        ];
    }

    /**
     * @return Collection<int, Vendor>
     */
    private function linkedVendors(): Collection
    {
        return $this->relationLoaded('vendors') ? $this->vendors : collect();
    }

    /**
     * @return list<string>
     */
    private function photoUrls(): array
    {
        $photos = is_array($this->photos) ? $this->photos : [];

        return array_values(array_filter(array_map(
            fn ($url) => is_string($url) ? $this->mediaUrl($url) : null,
            $photos,
        )));
    }

    private function mediaUrl(?string $url): ?string
    {
        $url = is_string($url) ? trim($url) : '';

        if ($url === '') {
            return null;
        }

        if (preg_match('#^https?://#i', $url) === 1) {
            return $url;
        }

        return url($url);
    }

    /**
     * @return list<string>
     */
    private function menuImageUrls(): array
    {
        $images = is_array($this->menu_images) ? $this->menu_images : [];

        return array_values(array_filter(array_map(
            fn ($url) => is_string($url) ? $this->mediaUrl($url) : null,
            $images,
        )));
    }

    private function linkUrl(?string $url): ?string
    {
        $url = is_string($url) ? trim($url) : '';

        if ($url === '') {
            return null;
        }

        if (preg_match('#^(https?://|tel:|mailto:)#i', $url) === 1) {
            return $url;
        }

        return 'https://'.ltrim($url, '/');
    }

    private function reviewCount(): int
    {
        if ($this->reviews_count !== null) {
            return (int) $this->reviews_count;
        }

        return $this->relationLoaded('reviews') ? $this->reviews->count() : 0;
    }

    private function reviewAverage(): ?float
    {
        if ($this->reviews_avg_rating !== null) {
            return round((float) $this->reviews_avg_rating, 1);
        }

        if ($this->relationLoaded('reviews') && $this->reviews->isNotEmpty()) {
            return round((float) $this->reviews->avg('rating'), 1);
        }

        return null;
    }

    /**
     * @return array<int, int>|null
     */
    private function ratingBreakdown(): ?array
    {
        $raw = $this->getAttribute('rating_breakdown');
        if (! is_array($raw)) {
            return null;
        }

        return [
            5 => (int) ($raw[5] ?? $raw['5'] ?? 0),
            4 => (int) ($raw[4] ?? $raw['4'] ?? 0),
            3 => (int) ($raw[3] ?? $raw['3'] ?? 0),
            2 => (int) ($raw[2] ?? $raw['2'] ?? 0),
            1 => (int) ($raw[1] ?? $raw['1'] ?? 0),
        ];
    }

    private function promotionCount(): int
    {
        if ($this->promotions_count !== null) {
            return (int) $this->promotions_count;
        }

        return $this->relationLoaded('promotions') ? $this->promotions->count() : 0;
    }

    /**
     * @return array<string, mixed>
     */
    private function vendorPayload(Vendor $vendor): array
    {
        return [
            'id' => $vendor->id,
            'name' => $vendor->name,
            'slug' => $vendor->slug,
            'logo_url' => $vendor->logo_url,
            'status' => $vendor->status,
            'is_verified' => (bool) $vendor->is_verified,
            'products_count' => $vendor->products_count ?? null,
        ];
    }
}
