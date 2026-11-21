<?php

namespace App\Modules\Shop\Services;

use App\Modules\Integrations\Services\IntegrationEventBridge;
use App\Modules\Memberships\Models\LoyaltyTransaction;
use App\Modules\Memberships\Services\LoyaltyService;
use App\Modules\MiniApps\Models\Business;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Shop\Exceptions\CouponException;
use App\Modules\Shop\Models\CartItem;
use App\Modules\Shop\Models\Coupon;
use App\Modules\Shop\Models\CouponRedemption;
use App\Modules\Shop\Models\InventoryTransaction;
use App\Modules\Shop\Models\Order;
use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Models\ProductVariant;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use App\Modules\Wallet\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CheckoutService
{
    public function __construct(
        private readonly WalletService $wallets,
        private readonly PaymentService $payments,
        private readonly NotificationService $notifications,
        private readonly VendorEarningsService $vendorEarnings,
        private readonly PricingService $pricing,
        private readonly LoyaltyService $loyalty,
        private readonly FulfillmentService $fulfillments,
        private readonly IntegrationEventBridge $integrations,
        private readonly InventoryService $inventory,
        private readonly ProductOptionService $options,
        private readonly RoyaltyService $royalties,
        private readonly ResellerService $resellers,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     * @return array{0: Order, 1: ?Payment}
     */
    public function place(User $user, array $data): array
    {
        $useWallet = ($data['use_wallet'] ?? false) === true;
        $paymentMethodId = isset($data['payment_method_id']) ? (int) $data['payment_method_id'] : null;
        $payment = null;

        $order = DB::transaction(function () use ($user, $data, $useWallet): Order {
            $items = CartItem::query()
                ->where('user_id', $user->id)
                ->lockForUpdate()
                ->get();

            if ($items->isEmpty()) {
                throw ValidationException::withMessages([
                    'cart' => ['Your cart is empty.'],
                ]);
            }

            $products = Product::query()
                ->whereIn('id', $items->pluck('product_id'))
                ->with(['vendor', 'variants', 'optionGroups.options'])
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $variants = ProductVariant::query()
                ->whereIn('id', $items->pluck('product_variant_id')->filter()->unique()->values())
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $lines = [];
            $shareLink = $this->resellers->resolve($data['reseller_token'] ?? null, $user);

            foreach ($items as $item) {
                $product = $products->get($item->product_id);

                if ($product === null || ! $product->isOrderable()) {
                    throw ValidationException::withMessages([
                        'cart' => ['One of the products in your cart is no longer available.'],
                    ]);
                }

                $variant = $item->product_variant_id === null
                    ? null
                    : $variants->get($item->product_variant_id);

                if ($item->product_variant_id !== null
                    && ($variant === null
                        || $variant->product_id !== $product->id
                        || ! $variant->is_active)) {
                    throw ValidationException::withMessages([
                        'cart' => ['One of the selected options is no longer available.'],
                    ]);
                }

                if ($product->isDigital()) {
                    if (! $product->hasDigitalFile()) {
                        throw ValidationException::withMessages([
                            'cart' => ["{$product->name} is not available yet."],
                        ]);
                    }
                } elseif ($variant === null && $product->requiresVariant()) {
                    throw ValidationException::withMessages([
                        'cart' => ["Choose an option for {$product->name} before checking out."],
                    ]);
                } elseif ($product->tracksStock()) {
                    $stock = $variant?->stock_quantity ?? $product->stock_quantity;
                    $label = $variant === null ? $product->name : "{$product->name} ({$variant->name})";

                    if ($item->quantity > $stock) {
                        throw ValidationException::withMessages([
                            'cart' => ["Only {$stock} left of {$label}."],
                        ]);
                    }
                }

                $quantity = $product->isDigital() ? 1 : (int) $item->quantity;

                $selection = $this->options->resolve(
                    $product,
                    array_map(fn (array $option): int => (int) $option['id'], $item->selectedOptions()),
                );
                $unitPrice = (int) ($variant?->effectivePrice() ?? $product->effectivePrice()) + $selection['total'];
                $lineTotal = $unitPrice * $quantity;

                $commission = 0;
                $vendorAmount = 0;

                if ($product->vendor !== null) {
                    $rate = $product->vendor->effectiveCommissionRate();
                    $commission = intdiv($lineTotal * $rate, 100);
                    $vendorAmount = $lineTotal - $commission;
                } elseif ($product->isContributorBook()) {
                    // Contributor books are platform owned: the platform keeps
                    // its fee and the rest is the royalty pool.
                    $commission = intdiv($lineTotal * Vendor::platformFeePercent(), 100);
                    $vendorAmount = $lineTotal - $commission;
                }

                // A share link only earns when someone else was already going
                // to be paid for the line, because the commission is cut out
                // of that payout rather than added to what the buyer spends.
                $resellerLink = $vendorAmount > 0 && $shareLink?->program?->product_id === $product->id
                    ? $shareLink
                    : null;
                $resellerAmount = $resellerLink === null
                    ? 0
                    : $this->resellers->commissionFor($resellerLink, $vendorAmount);

                if ($resellerAmount > 0) {
                    $vendorAmount -= $resellerAmount;
                }

                $lines[] = [
                    'cart_item_id' => $item->id,
                    'product' => $product,
                    'variant' => $variant,
                    'options' => $selection['options'],
                    'quantity' => $quantity,
                    'unit_price' => $unitPrice,
                    'line_total' => $lineTotal,
                    'commission_amount' => $commission,
                    'vendor_amount' => $vendorAmount,
                    'reseller_link_id' => $resellerLink?->id,
                    'reseller_bps' => $resellerLink === null ? null : (int) $resellerLink->program?->commission_bps,
                    'reseller_amount' => $resellerAmount,
                ];
            }

            $fulfillmentType = $data['fulfillment_type'] ?? Order::FULFILLMENT_DELIVERY;

            $this->assertRestaurantOrderable($lines, $fulfillmentType);

            $quote = $this->pricing->quote(
                $user,
                $lines,
                $data['coupon_code'] ?? null,
                (int) ($data['points_redeemed'] ?? 0),
                $fulfillmentType,
            );

            $coupon = null;

            if ($quote['coupon'] !== null && $quote['coupon_discount'] > 0) {
                $coupon = Coupon::query()->lockForUpdate()->find($quote['coupon']['id']);

                if ($coupon === null) {
                    throw CouponException::for(
                        CouponException::INACTIVE,
                        'This coupon is no longer available.',
                    );
                }

                // The quote ran before this row was locked. Re-check the
                // per-user limit and window against the locked row so two
                // concurrent checkouts cannot both spend the same use.
                $this->pricing->assertCouponRedeemable($coupon, $user);
            }

            $order = Order::query()->create([
                'user_id' => $user->id,
                'number' => $this->orderNumber(),
                'status' => Order::STATUS_PENDING,
                'payment_status' => Order::PAYMENT_UNPAID,
                'subtotal' => $quote['subtotal'],
                'shipping_fee' => $quote['shipping_fee'],
                'discount_total' => $quote['discount_total'],
                'membership_discount' => $quote['membership_discount'],
                'coupon_discount' => $quote['coupon_discount'],
                'coupon_id' => $coupon?->id,
                'coupon_code' => $coupon?->code,
                'points_redeemed' => $quote['points_redeemed'],
                'points_discount' => $quote['points_discount'],
                'points_earned' => $quote['points_earned'],
                'total' => $quote['total'],
                'currency' => $quote['currency'],
                'payment_method_id' => $data['payment_method_id'] ?? null,
                'shipping_address_id' => $data['shipping_address_id'] ?? null,
                'shipping_address' => $data['shipping_address'] ?? null,
                'shipping_details' => $quote['shipping'],
                'fulfillment_type' => $fulfillmentType,
                'scheduled_for' => $data['scheduled_for'] ?? null,
                'contact_phone' => $data['contact_phone'] ?? null,
                'note' => $data['note'] ?? null,
                'discount_details' => $quote['discounts'],
                'placed_at' => now(),
                'payment_due_at' => $useWallet ? null : now()->addMinutes($this->paymentWindowMinutes()),
                'stock_reserved_at' => now(),
            ]);

            foreach ($lines as $index => $line) {
                $priced = $quote['lines'][$index] ?? null;

                $orderItem = $order->items()->create([
                    'product_id' => $line['product']->id,
                    'product_variant_id' => $line['variant']?->id,
                    'product_type' => $line['product']->product_type,
                    'vendor_id' => $line['product']->vendor_id,
                    'contributor_id' => $line['product']->contributor_id,
                    'name' => $line['product']->name,
                    'variant_name' => $line['variant']?->name,
                    'options' => $line['options'] === [] ? null : $line['options'],
                    'sku' => $line['variant']?->sku ?? $line['product']->sku,
                    'unit_price' => $line['unit_price'],
                    'quantity' => $line['quantity'],
                    'line_total' => $line['line_total'],
                    'commission_amount' => $line['commission_amount'],
                    'vendor_amount' => $line['vendor_amount'],
                    'reseller_link_id' => $line['reseller_link_id'],
                    'reseller_bps' => $line['reseller_bps'],
                    'reseller_amount' => $line['reseller_amount'],
                    'meta' => $priced === null ? null : [
                        'discount' => $priced['discount'],
                        'payable' => $priced['payable'],
                    ],
                ]);

                $this->royalties->snapshotForItem($orderItem, $line['product']);

                if (! $line['product']->isDigital() && $line['product']->tracksStock()) {
                    $target = $line['variant'] ?? $line['product'];
                    $before = (int) $target->stock_quantity;
                    $after = max(0, $before - (int) $line['quantity']);

                    if ($line['variant'] !== null) {
                        $line['variant']->decrement('stock_quantity', $line['quantity']);
                    } else {
                        $line['product']->decrement('stock_quantity', $line['quantity']);
                    }

                    $this->inventory->record(
                        $line['product'],
                        $line['variant'],
                        InventoryTransaction::TYPE_RESERVATION,
                        -1 * (int) $line['quantity'],
                        $before,
                        $after,
                        [
                            'order' => $order,
                            'actor' => $user,
                            'reason' => 'checkout',
                            'note' => 'Stock reserved for order '.$order->number,
                        ],
                    );
                }
            }

            $this->fulfillments->createForOrder($order);

            if ($coupon !== null) {
                CouponRedemption::query()->create([
                    'coupon_id' => $coupon->id,
                    'user_id' => $user->id,
                    'order_id' => $order->id,
                    'discount_amount' => $quote['coupon_discount'],
                    'created_at' => now(),
                ]);

                $coupon->increment('used_count');
            }

            if ($quote['points_redeemed'] > 0) {
                $this->loyalty->debit(
                    $user,
                    (int) $quote['points_redeemed'],
                    LoyaltyTransaction::REASON_REDEEMED,
                    $order,
                    'Redeemed on order '.$order->number,
                );
            }

            $order->events()->create([
                'status' => Order::STATUS_PENDING,
                'note' => 'Order placed',
                'actor_id' => $user->id,
                'created_at' => now(),
            ]);

            CartItem::query()->where('user_id', $user->id)->delete();

            if ($useWallet) {
                $this->settleWithWallet($order, $user, $this->wallets);
            }

            return $order;
        });

        if ($useWallet) {
            $payment = $this->latestPayment($order);
        } elseif ($paymentMethodId !== null) {
            $payment = $this->settleWithMethod($order, $user, $paymentMethodId);
        }

        $this->integrations->event('order.created', [
            'order_id' => $order->id,
            'number' => $order->number,
            'user_id' => $order->user_id,
            'status' => $order->status,
            'payment_status' => $order->payment_status,
            'subtotal' => (int) $order->subtotal,
            'shipping_fee' => (int) $order->shipping_fee,
            'discount_total' => (int) $order->discount_total,
            'total' => (int) $order->total,
            'currency' => $order->currency,
            'vendor_ids' => $order->items()->whereNotNull('vendor_id')->pluck('vendor_id')->unique()->values()->all(),
            'placed_at' => optional($order->placed_at)->toIso8601String(),
        ]);

        return [$order->refresh()->load(['items', 'events', 'paymentMethod', 'coupon', 'shipments.vendor']), $payment];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{0: Order, 1: Payment}
     */
    public function pay(Order $order, User $user, array $data): array
    {
        if ($order->user_id !== $user->id) {
            abort(404);
        }

        $useWallet = ($data['use_wallet'] ?? false) === true;
        $methodId = isset($data['payment_method_id']) ? (int) $data['payment_method_id'] : null;

        if (! $useWallet && $methodId === null) {
            throw ValidationException::withMessages([
                'payment_method_id' => ['Choose a payment method or pay from your wallet.'],
            ]);
        }

        $payment = DB::transaction(function () use ($order, $user, $useWallet, $methodId): ?Payment {
            // Lock and re-check inside the transaction so concurrent pays (or
            // the abandoned-order release job) cannot double-debit the wallet
            // or charge the gateway twice.
            $locked = Order::query()->lockForUpdate()->findOrFail($order->getKey());

            if ($locked->payment_status === Order::PAYMENT_PAID) {
                throw ValidationException::withMessages([
                    'order' => ['This order is already paid.'],
                ]);
            }

            if (! $locked->canBePaid()) {
                throw ValidationException::withMessages([
                    'order' => [$locked->payment_due_at !== null && $locked->payment_due_at->isPast()
                        ? 'The payment window for this order has expired.'
                        : 'This order can no longer be paid.'],
                ]);
            }

            if ($useWallet) {
                $this->settleWithWallet($locked, $user, $this->wallets);

                return $this->latestPayment($locked);
            }

            return $this->settleWithMethod($locked, $user, $methodId);
        });

        return [$order->refresh()->load(['items', 'events', 'paymentMethod', 'coupon', 'shipments.vendor']), $payment];
    }

    public function cancel(Order $order, User $user): Order
    {
        if ($order->user_id !== $user->id) {
            abort(404);
        }

        if (! $order->canBeCancelled()) {
            throw ValidationException::withMessages([
                'order' => ['This order can no longer be cancelled.'],
            ]);
        }

        $this->release($order, $user, 'Order cancelled');

        $this->notifications->notify(
            $user,
            'order.cancelled',
            'Order '.$order->number.' cancelled',
            'Your order was cancelled and stock was released.',
            ['order_id' => $order->id],
        );

        return $order->refresh()->load(['items', 'events', 'paymentMethod', 'coupon', 'shipments.vendor']);
    }

    /**
     * Cancel an order on behalf of the restaurant, refunding a paid order and
     * releasing any reserved stock.
     */
    public function cancelByVendor(Order $order, ?User $actor, string $reason): Order
    {
        if (! $this->release($order, $actor, 'Rejected by restaurant: '.$reason)) {
            throw ValidationException::withMessages([
                'order' => ['This order can no longer be rejected.'],
            ]);
        }

        $order->loadMissing('user');

        if ($order->user !== null) {
            $this->notifications->notify(
                $order->user,
                'order.rejected',
                'Order '.$order->number.' rejected',
                $reason,
                ['order_id' => $order->id],
            );
        }

        return $order->refresh()->load(['items', 'events', 'paymentMethod', 'coupon', 'shipments.vendor']);
    }

    /**
     * Cancel an unpaid order whose payment window has closed and release the
     * stock it reserved. Returns false when the order already moved on.
     */
    public function expire(Order $order): bool
    {
        if ($order->payment_status !== Order::PAYMENT_UNPAID
            || ! in_array($order->status, [Order::STATUS_PENDING, Order::STATUS_PROCESSING], true)
            || $order->hasReleasedStock()) {
            return false;
        }

        $released = $this->release($order, null, 'Payment window expired', true);

        if ($released) {
            $order->loadMissing('user');

            $this->notifications->notify(
                $order->user,
                'order.expired',
                'Order '.$order->number.' expired',
                'The payment window closed before payment arrived, so the order was cancelled and stock released.',
                ['order_id' => $order->id],
            );
        }

        return $released;
    }

    private function assertRestaurantOrderable(array $lines, string $fulfillmentType): void
    {
        $groups = [];
        $hasOtherItems = false;

        foreach ($lines as $line) {
            $vendor = $line['product']->vendor;

            if ($vendor === null || ! $vendor->isRestaurant()) {
                $hasOtherItems = true;

                continue;
            }

            $groups[$vendor->id] ??= ['vendor' => $vendor, 'subtotal' => 0];
            $groups[$vendor->id]['subtotal'] += (int) $line['line_total'];
        }

        if ($groups === []) {
            return;
        }

        if ($hasOtherItems || count($groups) > 1) {
            throw ValidationException::withMessages([
                'cart' => ['Restaurant items must be ordered separately from other products.'],
            ]);
        }

        /** @var Vendor $vendor */
        $vendor = reset($groups)['vendor'];
        $subtotal = (int) reset($groups)['subtotal'];
        $currency = (string) config('atutu.shop.currency', 'MMK');

        if (! $vendor->canAcceptOrders()) {
            throw ValidationException::withMessages([
                'cart' => ["{$vendor->name} is not accepting orders right now."],
            ]);
        }

        if ($fulfillmentType === Order::FULFILLMENT_PICKUP && $vendor->pickup_enabled === false) {
            throw ValidationException::withMessages([
                'fulfillment_type' => ['Pickup is not available for this restaurant.'],
            ]);
        }

        if ($fulfillmentType === Order::FULFILLMENT_DELIVERY && $vendor->delivery_enabled === false) {
            throw ValidationException::withMessages([
                'fulfillment_type' => ['Delivery is not available for this restaurant.'],
            ]);
        }

        $minimum = (int) $vendor->min_order_amount;

        if ($minimum > 0 && $subtotal < $minimum) {
            throw ValidationException::withMessages([
                'cart' => ["Minimum order for {$vendor->name} is ".Money::format($minimum, $currency).'.'],
            ]);
        }

        $business = $vendor->businesses()
            ->where('category', Business::CATEGORY_RESTAURANT)
            ->where('is_active', true)
            ->first();

        if ($business !== null && $business->opening_hours !== null && ! $business->isOpenNow()) {
            throw ValidationException::withMessages([
                'cart' => ["{$vendor->name} is closed right now."],
            ]);
        }
    }

    private function release(Order $order, ?User $actor, string $note, bool $requireUnpaid = false): bool
    {
        return DB::transaction(function () use ($order, $actor, $note, $requireUnpaid): bool {
            $order = Order::query()->lockForUpdate()->find($order->id);

            if ($order === null || $order->hasReleasedStock()) {
                return false;
            }

            // A payment may have landed between the expiry scan and this lock.
            if ($requireUnpaid && $order->payment_status !== Order::PAYMENT_UNPAID) {
                return false;
            }

            foreach ($order->items as $item) {
                if ($item->product_type !== Product::TYPE_PHYSICAL) {
                    continue;
                }

                $product = $item->product;

                if ($product === null || ! $product->tracksStock()) {
                    continue;
                }

                $variant = $item->product_variant_id === null
                    ? null
                    : ProductVariant::query()
                        ->whereKey($item->product_variant_id)
                        ->lockForUpdate()
                        ->first();

                $target = $variant ?? Product::withTrashed()
                    ->whereKey($product->id)
                    ->lockForUpdate()
                    ->first();

                if ($target === null) {
                    continue;
                }

                $quantity = (int) $item->quantity;
                $before = (int) $target->stock_quantity;

                $target->increment('stock_quantity', $quantity);

                $this->inventory->record(
                    $product,
                    $variant,
                    InventoryTransaction::TYPE_CANCELLATION,
                    $quantity,
                    $before,
                    $before + $quantity,
                    [
                        'order' => $order,
                        'actor' => $actor,
                        'reason' => 'release',
                        'note' => $note,
                    ],
                );
            }

            if ($order->payment_status === Order::PAYMENT_PAID) {
                $payment = $this->latestPayment($order);
                $payer = $actor ?? $order->user;

                if ($payment !== null) {
                    if ($payment->gateway === 'wallet' && $payer !== null) {
                        $this->wallets->credit(
                            $payer,
                            $order->total,
                            WalletTransaction::REASON_REFUND,
                            $payment,
                            'Refund for '.$order->number,
                        );
                    }

                    try {
                        $this->payments->refund($payment, null, 'Order cancelled');
                    } catch (\Throwable $exception) {
                        Log::warning('Order refund failed.', [
                            'order_id' => $order->id,
                            'error' => $exception->getMessage(),
                        ]);
                    }
                }
            }

            $this->vendorEarnings->reverseForOrder($order, 'Order cancelled');
            $this->fulfillments->cancelForOrder($order);

            if ($order->coupon_id !== null) {
                CouponRedemption::query()->where('order_id', $order->id)->delete();

                $coupon = Coupon::query()->lockForUpdate()->find($order->coupon_id);

                if ($coupon !== null) {
                    $coupon->forceFill(['used_count' => max(0, $coupon->used_count - 1)])->save();
                }
            }

            $this->loyalty->refundRedemption($order);
            $this->loyalty->reverseEarned($order);

            $order->forceFill([
                'status' => Order::STATUS_CANCELLED,
                'payment_status' => $order->payment_status === Order::PAYMENT_PAID
                    ? Order::PAYMENT_REFUNDED
                    : Order::PAYMENT_UNPAID,
                'cancelled_at' => now(),
                'stock_released_at' => now(),
                'payment_due_at' => null,
            ])->save();

            $order->events()->create([
                'status' => Order::STATUS_CANCELLED,
                'note' => $note,
                'actor_id' => $actor?->id,
                'created_at' => now(),
            ]);

            return true;
        });
    }

    private function settleWithWallet(Order $order, User $user, WalletService $wallets): void
    {
        $wallets->debit(
            $user,
            $order->total,
            WalletTransaction::REASON_PURCHASE,
            $order,
            'Payment for '.$order->number,
        );

        $this->payments->recordWalletCharge(
            $user,
            $order->total,
            'Order '.$order->number,
            $order,
            ['purpose' => 'order', 'order_number' => $order->number],
        );

        $order->forceFill([
            'status' => Order::STATUS_PROCESSING,
            'payment_status' => Order::PAYMENT_PAID,
            'paid_at' => now(),
            'payment_due_at' => null,
        ])->save();

        $order->events()->create([
            'status' => Order::STATUS_PROCESSING,
            'note' => 'Paid from wallet',
            'actor_id' => $user->id,
            'created_at' => now(),
        ]);

        $this->notifications->notify(
            $user,
            'order.paid',
            'Order '.$order->number.' confirmed',
            'We received your payment and are preparing your order.',
            ['order_id' => $order->id],
        );

        $this->vendorEarnings->creditForOrder($order);
        $this->fulfillments->markPaid($order);
        $this->loyalty->awardForOrder($order);
    }

    private function settleWithMethod(Order $order, User $user, int $paymentMethodId): Payment
    {
        $method = PaymentMethod::query()
            ->where('user_id', $user->id)
            ->where('status', PaymentMethod::STATUS_ACTIVE)
            ->findOrFail($paymentMethodId);

        $payment = $this->payments->charge(
            $user,
            $method,
            $order->total,
            'Order '.$order->number,
            $order,
            ['purpose' => 'order', 'order_number' => $order->number],
        );

        if ($payment->isSucceeded()) {
            $this->markPaidFromGateway($order, $payment, 'Paid with '.$method->label(), $user);
        } else {
            $order->events()->create([
                'status' => Order::STATUS_PENDING,
                'note' => 'Payment failed: '.($payment->failure_reason ?? 'Declined'),
                'actor_id' => $user->id,
                'created_at' => now(),
            ]);
        }

        return $payment;
    }

    /**
     * Settle an order from a verified provider callback or an instant charge.
     * Called with the order/payment locked so a replayed callback cannot
     * credit vendor earnings or loyalty twice.
     */
    public function markPaidFromGateway(
        Order $order,
        Payment $payment,
        string $note = 'Paid online',
        ?User $actor = null,
    ): Order {
        return DB::transaction(function () use ($order, $payment, $note, $actor): Order {
            $locked = Order::query()->lockForUpdate()->findOrFail($order->getKey());

            if ($locked->payment_status === Order::PAYMENT_PAID) {
                return $locked;
            }

            if ($locked->hasReleasedStock() || ! $locked->canBePaid()) {
                throw ValidationException::withMessages([
                    'order' => ['This order can no longer be paid.'],
                ]);
            }

            $locked->forceFill([
                'status' => Order::STATUS_PROCESSING,
                'payment_status' => Order::PAYMENT_PAID,
                'payment_method_id' => $payment->payment_method_id ?? $locked->payment_method_id,
                'paid_at' => now(),
                'payment_due_at' => null,
            ])->save();

            $locked->events()->create([
                'status' => Order::STATUS_PROCESSING,
                'note' => $note,
                'actor_id' => $actor?->id,
                'created_at' => now(),
            ]);

            // Fund shop clearing with the provider capture before vendor payouts
            // and platform fees draw from it, keeping the ledger net at zero.
            if ((string) $payment->gateway !== 'wallet') {
                $this->wallets->recordGatewayCapture(
                    (string) $payment->gateway,
                    WalletService::ACCOUNT_SHOP_CLEARING,
                    (int) $locked->total,
                    $locked,
                    'Shop provider capture: '.$locked->number,
                    ['order_id' => $locked->id, 'payment_id' => $payment->id],
                );
            }

            $this->notifications->notify(
                $locked->user,
                'order.paid',
                'Order '.$locked->number.' confirmed',
                'We received your payment and are preparing your order.',
                ['order_id' => $locked->id],
            );

            $this->vendorEarnings->creditForOrder($locked);
            $this->fulfillments->markPaid($locked);
            $this->loyalty->awardForOrder($locked);

            return $locked;
        });
    }

    private function latestPayment(Order $order): ?Payment
    {
        return Payment::query()
            ->where('subject_type', $order->getMorphClass())
            ->where('subject_id', $order->id)
            ->where('status', Payment::STATUS_SUCCEEDED)
            ->latest('id')
            ->first();
    }

    private function paymentWindowMinutes(): int
    {
        return max(5, (int) config('atutu.shop.payment_window_minutes', 60));
    }

    private function orderNumber(): string
    {
        do {
            $number = 'AT-'.now()->format('ymd').'-'.Str::upper(Str::random(6));
        } while (Order::query()->where('number', $number)->exists());

        return $number;
    }
}
