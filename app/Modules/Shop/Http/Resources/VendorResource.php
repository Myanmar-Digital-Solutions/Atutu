<?php

namespace App\Modules\Shop\Http\Resources;

use App\Modules\BusinessAccounts\Services\BusinessAccountService;
use App\Modules\MiniApps\Models\Business;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Shop\Support\SellerDocumentStorage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Vendor
 */
class VendorResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'slug' => $this->slug,
            'description' => $this->description,
            'logo_url' => $this->logo_url,
            'phone' => $this->phone,
            'viber' => $this->viber,
            'telegram' => $this->telegram,
            'facebook' => $this->facebook,
            'instagram' => $this->instagram,
            'tiktok' => $this->tiktok,
            'website' => $this->website,
            'address' => $this->address,
            'city' => $this->city,
            'status' => $this->status,
            'vendor_type' => $this->vendor_type ?? Vendor::TYPE_SHOP,
            'is_artist' => $this->isArtist(),
            'artist_genre' => $this->artist_genre,
            'artist_verified_at' => optional($this->artist_verified_at)->toIso8601String(),
            'followers_count' => $this->followers_count === null ? null : (int) $this->followers_count,
            'is_restaurant' => $this->isRestaurant(),
            'accepts_orders' => $this->accepts_orders !== false,
            'preparation_minutes' => $this->preparation_minutes,
            'min_order_amount' => (int) ($this->min_order_amount ?? 0),
            'pickup_enabled' => $this->pickup_enabled !== false,
            'delivery_enabled' => $this->delivery_enabled !== false,
            'is_verified' => (bool) $this->is_verified,
            // Identity documents and review notes never leave the owner's
            // session; the NRC image is a short-lived signed private URL.
            'nrc' => $this->when(
                $request->user()?->id === $this->user_id,
                fn () => [
                    'number' => $this->nrc_number,
                    'has_image' => $this->hasNrcImage(),
                    'image_url' => app(SellerDocumentStorage::class)->temporaryUrl($this->nrc_image_path),
                ],
            ),
            'application' => $this->when(
                $request->user()?->id === $this->user_id,
                fn () => [
                    'status' => $this->status,
                    'submitted_at' => optional($this->application_submitted_at)->toIso8601String(),
                    'approved_at' => optional($this->approved_at)->toIso8601String(),
                    'rejected_at' => optional($this->rejected_at)->toIso8601String(),
                    'note' => $this->isRejected() ? $this->application_note : null,
                    'seller_policy_accepted_at' => optional($this->seller_policy_accepted_at)->toIso8601String(),
                ],
            ),
            // Payout account details are private to the seller and admins.
            'payout' => $this->when(
                $request->user()?->id === $this->user_id,
                fn () => [
                    'method' => $this->payout_method,
                    'account_name' => $this->payout_account_name,
                    'account_number' => $this->payout_account_number,
                ],
            ),
            'commission_rate' => $this->effectiveCommissionRate(),
            'shipping_fee' => $this->shipping_fee === null ? null : (int) $this->shipping_fee,
            'effective_shipping_fee' => $this->effectiveShippingFee(),
            'free_shipping_threshold' => $this->free_shipping_threshold === null
                ? null
                : (int) $this->free_shipping_threshold,
            'delivery_note' => $this->delivery_note,
            'products_count' => $this->whenCounted('products'),
            'business' => $this->whenLoaded('businesses', function () {
                $primary = $this->businesses->first(
                    fn (Business $business) => $business->is_active && ! $business->trashed()
                ) ?? $this->businesses->first();

                return $primary === null ? null : $this->businessPayload($primary);
            }),
            'businesses' => $this->whenLoaded('businesses', fn () => $this->businesses
                ->map(fn (Business $business) => $this->businessPayload($business))
                ->values()
                ->all()),
            'business_account' => $this->whenLoaded('businessSubscriptions', fn () => $this->businessAccountPayload()),
            'created_at' => optional($this->created_at)->toIso8601String(),
        ];
    }

    /**
     * Public plan perks for the storefront: what the seller's business
     * subscription unlocks and how much of the product quota is used.
     *
     * @return array<string, mixed>
     */
    private function businessAccountPayload(): array
    {
        $vendor = $this->resource;
        $service = app(BusinessAccountService::class);
        $subscription = $this->businessSubscriptions
            ->filter(fn ($subscription): bool => $subscription->isCurrent())
            ->sortByDesc(fn ($subscription) => (int) $subscription->id)
            ->first();
        $entitlements = $service->entitlements($vendor, $subscription);
        $plan = $subscription?->plan;

        return [
            'plan' => $plan === null ? null : [
                'id' => $plan->id,
                'name' => $plan->name,
                'duration_days' => (int) $plan->duration_days,
            ],
            'subscription_status' => $subscription?->status,
            'ends_at' => optional($subscription?->ends_at)->toIso8601String(),
            'entitlements' => $entitlements,
            'usage' => $service->usage($vendor, $entitlements),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function businessPayload(Business $business): array
    {
        return [
            'id' => $business->id,
            'name' => $business->name,
            'slug' => $business->slug,
            'category' => $business->category,
            'description' => $business->description,
            'rating' => (float) $business->rating,
            'logo_url' => $business->logo_url,
            'cover_url' => $business->cover_url,
            'phone' => $business->phone,
            'address' => $business->address,
            'opening_hours' => $business->opening_hours,
            'today_hours' => $business->todayHours(),
            'is_open_now' => $business->isOpenNow(),
            'latitude' => $business->latitude,
            'longitude' => $business->longitude,
        ];
    }
}
