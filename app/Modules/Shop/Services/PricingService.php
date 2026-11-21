<?php

namespace App\Modules\Shop\Services;

use App\Modules\Memberships\Models\LoyaltyAccount;
use App\Modules\Memberships\Models\LoyaltyTransaction;
use App\Modules\Memberships\Models\MembershipSubscription;
use App\Modules\Rewards\Support\EarnProgram;
use App\Modules\Rewards\Support\TierProgram;
use App\Modules\Shop\Exceptions\CouponException;
use App\Modules\Shop\Models\CartItem;
use App\Modules\Shop\Models\Coupon;
use App\Modules\Shop\Models\Discount;
use App\Modules\Shop\Models\Order;
use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Users\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class PricingService
{
    public function __construct(private readonly CouponService $coupons) {}

    /**
     * Build a cart quote from the signed-in customer's cart.
     *
     * @return array<string, mixed>
     */
    public function quoteForCart(
        User $user,
        ?string $couponCode = null,
        int $pointsToRedeem = 0,
        string $fulfillmentType = Order::FULFILLMENT_DELIVERY,
    ): array {
        return $this->quote(
            $user,
            $this->cartLines($user),
            $couponCode,
            $pointsToRedeem,
            $fulfillmentType,
        );
    }

    /**
     * Validated cart lines used by quotes, coupon checks and best-coupon
     * suggestions.
     *
     * @return array<int, array{product: Product, variant: ?\App\Modules\Shop\Models\ProductVariant, quantity: int, line_total: int, cart_item_id?: int}>
     */
    public function cartLines(User $user): array
    {
        $items = CartItem::query()
            ->where('user_id', $user->id)
            ->with(['product.category', 'product.vendor', 'variant', 'product.optionGroups.options'])
            ->orderByDesc('id')
            ->get();

        if ($items->isEmpty()) {
            throw ValidationException::withMessages([
                'cart' => ['Your cart is empty.'],
            ]);
        }

        $lines = [];

        foreach ($items as $item) {
            $product = $item->product;

            if ($product === null
                || $product->trashed()
                || ! $product->isOrderable()) {
                throw ValidationException::withMessages([
                    'cart' => ['One of the products in your cart is no longer available.'],
                ]);
            }

            $variant = $item->variant;
            $quantity = $product->isDigital() ? 1 : (int) $item->quantity;

            if ($product->isDigital()) {
                if (! $product->hasDigitalFile()) {
                    throw ValidationException::withMessages([
                        'cart' => ['One of the products in your cart is no longer available.'],
                    ]);
                }
            } elseif ($item->product_variant_id !== null) {
                if ($variant === null
                    || $variant->product_id !== $product->id
                    || ! $variant->is_active
                    || ($product->tracksStock() && $quantity > $variant->stock_quantity)) {
                    throw ValidationException::withMessages([
                        'cart' => ['One of the products in your cart is no longer available.'],
                    ]);
                }
            } elseif ($product->requiresVariant()) {
                throw ValidationException::withMessages([
                    'cart' => ['Choose an option for one of the products in your cart.'],
                ]);
            } elseif ($product->tracksStock() && $quantity > $product->stock_quantity) {
                throw ValidationException::withMessages([
                    'cart' => ['One of the products in your cart is no longer available.'],
                ]);
            }

            if (! $item->optionsStillValid()) {
                throw ValidationException::withMessages([
                    'cart' => ['Choose the options for one of the items in your cart again.'],
                ]);
            }

            $unitPrice = $item->unitPrice();

            $lines[] = [
                'cart_item_id' => $item->id,
                'product' => $product,
                'variant' => $variant,
                'options' => $item->selectedOptions(),
                'quantity' => $quantity,
                'unit_price' => $unitPrice,
                'line_total' => $unitPrice * $quantity,
            ];
        }

        return $lines;
    }

    /**
     * @param  array<int, array{product: Product, quantity: int, line_total: int, cart_item_id?: int}>  $lines
     * @return array<string, mixed>
     */
    public function quote(
        User $user,
        array $lines,
        ?string $couponCode = null,
        int $pointsToRedeem = 0,
        string $fulfillmentType = Order::FULFILLMENT_DELIVERY,
    ): array {
        $subtotal = array_sum(array_column($lines, 'line_total'));
        $remaining = array_map(
            static fn (array $line): int => (int) $line['line_total'],
            $lines,
        );
        $lineDiscounts = array_fill(0, count($lines), 0);

        $discountBreakdown = [];
        $automaticDiscount = 0;

        $discounts = Discount::query()->active()->ordered()->get();

        foreach ($discounts as $discount) {
            if ($subtotal < $discount->min_subtotal) {
                continue;
            }

            $indexes = $this->matchingIndexes($discount, $lines, $remaining);

            if ($indexes === []) {
                continue;
            }

            $eligible = array_sum(array_map(static fn (int $index): int => $remaining[$index], $indexes));
            $applied = $this->allocate($remaining, $lineDiscounts, $indexes, $discount->discountFor($eligible));

            if ($applied <= 0) {
                continue;
            }

            $automaticDiscount += $applied;
            $discountBreakdown[] = [
                'type' => 'automatic',
                'label' => $discount->name,
                'amount' => $applied,
            ];
        }

        $subscription = MembershipSubscription::query()
            ->with('plan')
            ->where('user_id', $user->id)
            ->current()
            ->latest('id')
            ->first();

        $membershipDiscount = 0;

        if ($subscription?->plan !== null && $subscription->plan->discount_percent > 0) {
            $base = array_sum($remaining);
            $amount = $subscription->plan->discountAmountFor($base);
            $membershipDiscount = $this->allocate(
                $remaining,
                $lineDiscounts,
                array_keys($lines),
                $amount,
            );

            if ($membershipDiscount > 0) {
                $discountBreakdown[] = [
                    'type' => 'membership',
                    'label' => $subscription->plan->name.' member discount',
                    'amount' => $membershipDiscount,
                ];
            }
        }

        $coupon = null;
        $couponDiscount = 0;

        if ($couponCode !== null && trim($couponCode) !== '') {
            [$coupon, $couponDiscount] = $this->applyCoupon(
                $user,
                $couponCode,
                $subtotal,
                $lines,
                $remaining,
                $lineDiscounts,
            );

            if ($couponDiscount > 0) {
                $discountBreakdown[] = [
                    'type' => 'coupon',
                    'label' => 'Coupon '.$coupon->code,
                    'amount' => $couponDiscount,
                ];
            }
        }

        $loyaltyAccount = LoyaltyAccount::query()
            ->where('user_id', $user->id)
            ->first();

        $pointsBalance = (int) ($loyaltyAccount?->points_balance ?? 0);
        $lifetimeSpend = (int) ($loyaltyAccount?->lifetime_spend ?? 0);

        $requestedPoints = max(0, $pointsToRedeem);
        $payableBeforePoints = array_sum($remaining);
        $pointValue = max(1, (int) config('atutu.loyalty.point_value', 1));
        $maxRedeemPercent = max(0, min(100, (int) config('atutu.loyalty.max_redeem_percent', 50)));
        $maxPointsByCap = intdiv(intdiv($payableBeforePoints * $maxRedeemPercent, 100), $pointValue);
        $maxPointsByPayable = intdiv($payableBeforePoints, $pointValue);
        $maxRedeemable = max(0, min($pointsBalance, $maxPointsByCap, $maxPointsByPayable));

        if ($requestedPoints > $pointsBalance) {
            throw ValidationException::withMessages([
                'points_redeemed' => ['You only have '.number_format($pointsBalance).' points.'],
            ]);
        }

        $pointsUsed = min($requestedPoints, $maxRedeemable);
        $pointsDiscount = $pointsUsed > 0 ? $pointsUsed * $pointValue : 0;

        if ($pointsDiscount > 0) {
            $discountBreakdown[] = [
                'type' => 'points',
                'label' => number_format($pointsUsed).' points redeemed',
                'amount' => $pointsDiscount,
            ];
        }

        $discountedSubtotal = array_sum($remaining);
        $freeShipping = $subscription?->plan?->free_shipping === true;
        $shipping = $this->shippingForLines($lines, $freeShipping, $fulfillmentType);
        $shippingFee = $shipping['shipping_fee'];
        $totalBeforeShipping = max(0, $discountedSubtotal - $pointsDiscount);
        $total = $totalBeforeShipping + $shippingFee;
        $pointsEarned = $this->pointsEarned(
            $totalBeforeShipping,
            $subscription,
            TierProgram::multiplierFor($lifetimeSpend),
        );

        return [
            'lines' => array_map(function (array $line, int $index) use ($remaining, $lineDiscounts): array {
                return [
                    'cart_item_id' => $line['cart_item_id'] ?? null,
                    'product_id' => $line['product']->id,
                    'product_variant_id' => $line['variant']?->id,
                    'variant_name' => $line['variant']?->name,
                    'options' => array_values((array) ($line['options'] ?? [])),
                    'option_label' => ProductOptionService::optionLabel(array_values((array) ($line['options'] ?? []))),
                    'quantity' => $line['quantity'],
                    'unit_price' => (int) ($line['unit_price'] ?? $line['product']->effectivePrice()),
                    'line_total' => (int) $line['line_total'],
                    'discount' => (int) $lineDiscounts[$index],
                    'payable' => (int) $remaining[$index],
                ];
            }, $lines, array_keys($lines)),
            'subtotal' => (int) $subtotal,
            'discount_total' => (int) $automaticDiscount,
            'membership_discount' => (int) $membershipDiscount,
            'coupon_discount' => (int) $couponDiscount,
            'points_redeemed' => (int) $pointsUsed,
            'points_discount' => (int) $pointsDiscount,
            'points_earned' => (int) $pointsEarned,
            'shipping_fee' => (int) $shippingFee,
            'free_shipping' => $freeShipping,
            'shipping' => $shipping['shipping'],
            'fulfillment_type' => $fulfillmentType,
            'total' => (int) $total,
            'currency' => (string) config('atutu.shop.currency', 'MMK'),
            'discounts' => $discountBreakdown,
            'coupon' => $coupon === null ? null : [
                'id' => $coupon->id,
                'code' => $coupon->code,
                'name' => $coupon->name,
                'label' => $coupon->label(),
                'ends_at' => optional($coupon->ends_at)->toIso8601String(),
            ],
            'membership' => $subscription === null ? null : [
                'plan_id' => $subscription->membership_plan_id,
                'name' => $subscription->plan->name,
                'discount_percent' => (int) $subscription->plan->discount_percent,
                'free_shipping' => $freeShipping,
                'ends_at' => optional($subscription->ends_at)->toIso8601String(),
            ],
            'points_balance' => $pointsBalance,
            'points_max_redeemable' => $maxRedeemable,
            'points_value' => $pointValue,
        ];
    }

    /**
     * Shipping is charged once per shop, so a cart that mixes vendors needs
     * one fee per vendor group plus the platform group for vendorless items.
     *
     * @param  array<int, array{product: Product, line_total: int}>  $lines
     * @return array{shipping_fee: int, shipping: list<array<string, mixed>>}
     */
    public function shippingForLines(
        array $lines,
        bool $membershipFreeShipping = false,
        string $fulfillmentType = Order::FULFILLMENT_DELIVERY,
    ): array {
        if ($fulfillmentType === Order::FULFILLMENT_PICKUP) {
            return [
                'shipping_fee' => 0,
                'shipping' => [],
            ];
        }

        $groups = [];

        foreach ($lines as $line) {
            if ($line['product']->isDigital()) {
                continue;
            }

            $vendor = $line['product']->vendor;
            $key = $vendor === null ? 'platform' : 'vendor-'.$vendor->id;

            if (! isset($groups[$key])) {
                $groups[$key] = [
                    'vendor' => $vendor,
                    'subtotal' => 0,
                ];
            }

            $groups[$key]['subtotal'] += (int) ($line['line_total'] ?? 0);
        }

        $shipping = [];
        $total = 0;

        foreach ($groups as $group) {
            $vendor = $group['vendor'];
            $subtotal = (int) $group['subtotal'];
            $fee = $vendor === null
                ? Vendor::boundedShippingFee($this->platformShippingFee())
                : $vendor->effectiveShippingFee();
            $threshold = $vendor?->free_shipping_threshold;
            $thresholdMet = $threshold !== null && $subtotal >= (int) $threshold;
            $free = $membershipFreeShipping || $thresholdMet || $fee === 0;
            $charged = $free ? 0 : $fee;
            $total += $charged;

            $shipping[] = [
                'vendor_id' => $vendor?->id,
                'vendor_name' => $vendor?->name ?? (string) config('atutu.shop.store_name', 'ATUTU'),
                'vendor_slug' => $vendor?->slug,
                'subtotal' => $subtotal,
                'shipping_fee' => $charged,
                'free_shipping' => $free,
                'free_shipping_threshold' => $threshold === null ? null : (int) $threshold,
                'delivery_note' => $vendor?->delivery_note,
            ];
        }

        return [
            'shipping_fee' => $total,
            'shipping' => $shipping,
        ];
    }

    public function memberFreeShipping(User $user): bool
    {
        return $this->activeSubscription($user)?->plan?->free_shipping === true;
    }

    public function isMember(User $user): bool
    {
        return $this->activeSubscription($user) !== null;
    }

    public function activeSubscription(User $user): ?MembershipSubscription
    {
        return MembershipSubscription::query()
            ->with('plan')
            ->where('user_id', $user->id)
            ->current()
            ->latest('id')
            ->first();
    }

    private function platformShippingFee(): int
    {
        return max(0, (int) config('atutu.shop.shipping_fee', 0));
    }

    /**
     * Coupons the customer can still redeem.
     *
     * @return Collection<int, Coupon>
     */
    public function availableCoupons(User $user): Collection
    {
        return $this->coupons->availableFor($user, $this->isMember($user));
    }

    /**
     * Re-check every non-cart rule after the coupon row is locked at checkout.
     */
    public function assertCouponRedeemable(Coupon $coupon, User $user): void
    {
        $this->coupons->assertAvailable($coupon, $user, $this->isMember($user));
    }

    /**
     * Pick the coupon that saves the customer the most for this cart.
     *
     * @return array{coupon: Coupon, discount: int, quote: array<string, mixed>}|null
     */
    public function bestCouponForCart(User $user, string $fulfillmentType = Order::FULFILLMENT_DELIVERY): ?array
    {
        $lines = $this->cartLines($user);
        $best = null;

        foreach ($this->coupons->availableFor($user, $this->isMember($user)) as $coupon) {
            try {
                $quote = $this->quote($user, $lines, $coupon->code, 0, $fulfillmentType);
            } catch (ValidationException) {
                continue;
            }

            $discount = (int) ($quote['coupon_discount'] ?? 0);

            if ($discount <= 0) {
                continue;
            }

            if ($best === null || $discount > $best['discount']) {
                $best = [
                    'coupon' => $coupon,
                    'discount' => $discount,
                    'quote' => $quote,
                ];
            }
        }

        return $best;
    }

    /**
     * @param  array<int, array{product: Product, quantity: int, line_total: int}>  $lines
     * @param  array<int, int>  $remaining
     * @param  array<int, int>  $lineDiscounts
     * @return array{0: Coupon, 1: int}
     */
    private function applyCoupon(
        User $user,
        string $code,
        int $subtotal,
        array $lines,
        array &$remaining,
        array &$lineDiscounts,
    ): array {
        $coupon = $this->coupons->resolveForUser($user, $code, $this->isMember($user));

        $issue = $this->coupons->cartIssue($coupon, $lines, $subtotal);

        if ($issue !== null) {
            throw CouponException::for($issue['reason'], $issue['message'], $coupon);
        }

        $indexes = $this->matchingIndexes($coupon, $lines, $remaining);

        if ($indexes === []) {
            throw CouponException::for(CouponException::NOT_APPLICABLE, null, $coupon);
        }

        $eligible = array_sum(array_map(static fn (int $index): int => $remaining[$index], $indexes));
        $applied = $this->allocate($remaining, $lineDiscounts, $indexes, $coupon->discountFor($eligible));

        return [$coupon, $applied];
    }

    /**
     * @param  array<int, array{product: Product}>  $lines
     * @param  array<int, int>  $remaining
     * @return list<int>
     */
    private function matchingIndexes(Coupon|Discount $offer, array $lines, array $remaining): array
    {
        $indexes = [];

        foreach ($lines as $index => $line) {
            if ($remaining[$index] > 0 && $offer->matchesProduct($line['product'])) {
                $indexes[] = $index;
            }
        }

        return $indexes;
    }

    /**
     * @param  array<int, int>  $remaining
     * @param  array<int, int>  $lineDiscounts
     * @param  list<int>  $indexes
     */
    private function allocate(array &$remaining, array &$lineDiscounts, array $indexes, int $amount): int
    {
        $indexes = array_values(array_filter(
            $indexes,
            static fn (int $index): bool => ($remaining[$index] ?? 0) > 0,
        ));

        $eligible = array_sum(array_map(static fn (int $index): int => $remaining[$index], $indexes));

        if ($amount <= 0 || $eligible <= 0 || $indexes === []) {
            return 0;
        }

        $amount = min($amount, $eligible);
        $allocations = [];
        $allocated = 0;
        $lastPosition = count($indexes) - 1;

        foreach ($indexes as $position => $index) {
            $share = $position === $lastPosition
                ? $amount - $allocated
                : intdiv($amount * $remaining[$index], $eligible);

            $share = max(0, min($share, $remaining[$index]));
            $allocations[$index] = $share;
            $allocated += $share;
        }

        foreach ($allocations as $index => $share) {
            $remaining[$index] -= $share;
            $lineDiscounts[$index] += $share;
        }

        return $allocated;
    }

    private function pointsEarned(int $paidSubtotal, ?MembershipSubscription $subscription, float $tierMultiplier = 1.0): int
    {
        $multiplier = $subscription?->plan?->points_multiplier ?? 1.0;

        return EarnProgram::points(
            $paidSubtotal,
            LoyaltyTransaction::SOURCE_ORDER,
            $tierMultiplier,
            $multiplier,
        );
    }
}
