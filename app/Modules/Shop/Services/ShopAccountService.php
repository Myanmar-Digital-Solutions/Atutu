<?php

namespace App\Modules\Shop\Services;

use App\Modules\BusinessAccounts\Services\BusinessAccountService;
use App\Modules\Memberships\Models\LoyaltyAccount;
use App\Modules\Memberships\Models\MembershipSubscription;
use App\Modules\Rewards\Support\TierProgram;
use App\Modules\Shop\Http\Resources\CouponResource;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Users\Models\User;
use Illuminate\Http\Request;

class ShopAccountService
{
    public function __construct(
        private readonly PricingService $pricing,
        private readonly BusinessAccountService $business,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function summary(User $user, Request $request): array
    {
        $subscription = $this->pricing->activeSubscription($user);
        $account = LoyaltyAccount::query()->where('user_id', $user->id)->first();
        $lifetimeSpend = (int) ($account?->lifetime_spend ?? 0);
        $tier = TierProgram::summary($lifetimeSpend);

        return [
            'membership' => $this->membershipPayload($subscription),
            'loyalty' => [
                'points_balance' => (int) ($account?->points_balance ?? 0),
                'lifetime_points' => (int) ($account?->lifetime_points ?? 0),
                'lifetime_spend' => $lifetimeSpend,
                'point_value' => max(1, (int) config('atutu.loyalty.point_value', 1)),
                'max_redeem_percent' => max(0, min(100, (int) config('atutu.loyalty.max_redeem_percent', 50))),
                'points_multiplier' => (float) ($subscription?->plan?->points_multiplier ?? 1.0),
                'tier' => $tier['tier'],
                'next_tier' => $tier['next_tier'],
                'tier_progress' => $tier['tier_progress'],
                'spend_to_next' => $tier['spend_to_next'],
            ],
            'coupons' => $this->pricing->availableCoupons($user)
                ->map(fn ($coupon) => (new CouponResource($coupon))->resolve($request))
                ->values()
                ->all(),
            'seller' => $this->sellerPayload($user->vendor),
            'currency' => (string) config('atutu.shop.currency', 'MMK'),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function membershipPayload(?MembershipSubscription $subscription): ?array
    {
        if ($subscription === null || $subscription->plan === null) {
            return null;
        }

        $plan = $subscription->plan;

        return [
            'plan_id' => $plan->id,
            'name' => $plan->name,
            'tier_level' => (int) $plan->tier_level,
            'discount_percent' => (int) $plan->discount_percent,
            'min_spend_for_discount' => (int) $plan->min_spend_for_discount,
            'max_discount_amount' => $plan->max_discount_amount === null ? null : (int) $plan->max_discount_amount,
            'free_shipping' => (bool) $plan->free_shipping,
            'points_multiplier' => (float) $plan->points_multiplier,
            'perks' => $plan->perks ?? [],
            'billing_cycle' => $subscription->billing_cycle,
            'auto_renew' => (bool) $subscription->auto_renew,
            'days_remaining' => $subscription->daysRemaining(),
            'ends_at' => optional($subscription->ends_at)->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function sellerPayload(?Vendor $vendor): ?array
    {
        if ($vendor === null) {
            return null;
        }

        $subscription = $this->business->currentSubscription($vendor);
        $entitlements = $this->business->entitlements($vendor, $subscription);
        $usage = $this->business->usage($vendor, $entitlements);
        $plan = $subscription?->plan;

        return [
            'vendor_id' => $vendor->id,
            'name' => $vendor->name,
            'slug' => $vendor->slug,
            'status' => $vendor->status,
            'is_verified' => (bool) $vendor->is_verified,
            'can_sell' => $vendor->canSell(),
            'has_analytics' => (bool) $entitlements['analytics'],
            'business' => [
                'plan' => $plan === null ? null : [
                    'id' => $plan->id,
                    'name' => $plan->name,
                    'duration_days' => (int) $plan->duration_days,
                ],
                'subscription_status' => $subscription?->status,
                'ends_at' => optional($subscription?->ends_at)->toIso8601String(),
                'auto_renew' => (bool) ($subscription?->auto_renew ?? false),
                'entitlements' => $entitlements,
                'usage' => $usage,
            ],
        ];
    }
}
