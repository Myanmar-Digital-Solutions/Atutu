<?php

namespace App\Modules\BusinessAccounts\Services;

use App\Modules\BusinessAccounts\Models\BusinessAddon;
use App\Modules\BusinessAccounts\Models\BusinessAddonPurchase;
use App\Modules\BusinessAccounts\Models\BusinessBroadcast;
use App\Modules\BusinessAccounts\Models\BusinessPlan;
use App\Modules\BusinessAccounts\Models\BusinessSubscription;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Payments\Http\Resources\PaymentResource;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Shop\Models\Order;
use App\Modules\Shop\Models\OrderItem;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use App\Modules\Wallet\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class BusinessAccountService
{
    public function __construct(
        private readonly WalletService $wallets,
        private readonly PaymentService $payments,
        private readonly NotificationService $notifications,
    ) {}

    public function currentSubscription(Vendor $vendor): ?BusinessSubscription
    {
        return BusinessSubscription::query()
            ->with('plan')
            ->where('vendor_id', $vendor->id)
            ->current()
            ->latest('id')
            ->first();
    }

    /**
     * @return Collection<int, BusinessAddonPurchase>
     */
    public function currentAddonPurchases(Vendor $vendor): Collection
    {
        return BusinessAddonPurchase::query()
            ->with('addon')
            ->where('vendor_id', $vendor->id)
            ->current()
            ->latest('id')
            ->get();
    }

    /**
     * @return Collection<int, BusinessSubscription>
     */
    public function subscriptionHistory(Vendor $vendor, int $limit = 10): Collection
    {
        return BusinessSubscription::query()
            ->with('plan')
            ->where('vendor_id', $vendor->id)
            ->latest('id')
            ->limit(max(1, $limit))
            ->get();
    }

    public function plan(Vendor $vendor): ?BusinessPlan
    {
        return $this->currentSubscription($vendor)?->plan;
    }

    /**
     * @param  Collection<int, BusinessAddonPurchase>|null  $purchases
     * @return array{max_products: int|null, broadcast_monthly_limit: int, verified_badge: bool, analytics: bool, channel_slots: int}
     */
    public function entitlements(
        Vendor $vendor,
        ?BusinessSubscription $subscription = null,
        ?Collection $purchases = null,
    ): array {
        $subscription ??= $this->currentSubscription($vendor);
        $purchases ??= $this->currentAddonPurchases($vendor);
        $plan = $subscription?->plan;

        if ($plan === null) {
            $freeMax = max(0, (int) config('atutu.business_accounts.free_max_products', 25));

            if ($vendor->isArtist()) {
                $freeMax = max($freeMax, max(0, (int) config('atutu.music.artist_track_limit', 100)));
            }

            $entitlements = [
                'max_products' => $freeMax,
                'broadcast_monthly_limit' => max(0, (int) config('atutu.business_accounts.free_broadcast_monthly_limit', 0)),
                'verified_badge' => false,
                'analytics' => false,
                'channel_slots' => max(0, (int) config('atutu.business_accounts.free_channel_slots', 0)),
            ];
        } else {
            $entitlements = [
                'max_products' => $plan->max_products,
                'broadcast_monthly_limit' => max(0, (int) $plan->broadcast_monthly_limit),
                'verified_badge' => (bool) $plan->verified_badge,
                'analytics' => (bool) $plan->analytics,
                'channel_slots' => max(0, (int) $plan->channel_slots),
            ];
        }

        foreach ($purchases as $purchase) {
            $addon = $purchase->addon;

            if ($addon === null || $addon->effect_value <= 0) {
                continue;
            }

            $value = (int) $addon->effect_value;

            switch ($addon->effect_key) {
                case BusinessAddon::EFFECT_MAX_PRODUCTS:
                    if ($entitlements['max_products'] !== null) {
                        $entitlements['max_products'] += $value;
                    }
                    break;
                case BusinessAddon::EFFECT_BROADCAST_MONTHLY_LIMIT:
                    $entitlements['broadcast_monthly_limit'] += $value;
                    break;
                case BusinessAddon::EFFECT_VERIFIED_BADGE:
                    $entitlements['verified_badge'] = true;
                    break;
                case BusinessAddon::EFFECT_ANALYTICS:
                    $entitlements['analytics'] = true;
                    break;
                case BusinessAddon::EFFECT_CHANNEL_SLOTS:
                    $entitlements['channel_slots'] += $value;
                    break;
            }
        }

        return $entitlements;
    }

    /**
     * @param  array{max_products: int|null, broadcast_monthly_limit: int, verified_badge: bool, analytics: bool, channel_slots: int}  $entitlements
     * @return array{products: int, max_products: int|null, broadcasts_this_month: int, broadcasts_scheduled: int, broadcast_monthly_limit: int, broadcasts_remaining: int}
     */
    public function usage(Vendor $vendor, array $entitlements): array
    {
        $products = $vendor->products()->count();
        $sent = $this->broadcastsThisMonth($vendor);
        $scheduled = $this->scheduledBroadcasts($vendor);
        $limit = $entitlements['broadcast_monthly_limit'];

        return [
            'products' => $products,
            'max_products' => $entitlements['max_products'],
            'broadcasts_this_month' => $sent,
            'broadcasts_scheduled' => $scheduled,
            'broadcast_monthly_limit' => $limit,
            'broadcasts_remaining' => $limit <= 0 ? 0 : max(0, $limit - $sent - $scheduled),
        ];
    }

    public function subscribe(
        User $user,
        Vendor $vendor,
        BusinessPlan $plan,
        bool $useWallet = true,
        ?bool $autoRenew = null,
    ): BusinessSubscription {
        if (! $plan->is_active) {
            throw ValidationException::withMessages([
                'business_plan_id' => ['This business plan is not available.'],
            ]);
        }

        if (! $useWallet) {
            throw ValidationException::withMessages([
                'use_wallet' => ['Business plans are paid from your wallet.'],
            ]);
        }

        $current = $this->currentSubscription($vendor);

        if ($current !== null && $current->business_plan_id === $plan->id && ! $current->isCancelled()) {
            throw ValidationException::withMessages([
                'business_plan_id' => ['You are already subscribed to this plan.'],
            ]);
        }

        $autoRenew ??= (bool) config('atutu.business_accounts.auto_renew_default', true);
        $credit = $this->prorationCredit($current);

        $subscription = DB::transaction(function () use ($user, $vendor, $plan, $current, $credit, $autoRenew): BusinessSubscription {
            if ($current !== null) {
                $current->forceFill([
                    'status' => BusinessSubscription::STATUS_CANCELLED,
                    'cancelled_at' => now(),
                    'ends_at' => now(),
                    'auto_renew' => false,
                ])->save();
            }

            if ($credit > 0) {
                $this->wallets->credit(
                    $user,
                    $credit,
                    WalletTransaction::REASON_BUSINESS_PRORATION,
                    $current,
                    'Unused time from '.($current?->plan?->name ?? 'previous plan'),
                );
            }

            $startsAt = now();
            $endsAt = $startsAt->copy()->addDays(max(1, (int) $plan->duration_days));

            $subscription = BusinessSubscription::query()->create([
                'user_id' => $user->id,
                'vendor_id' => $vendor->id,
                'business_plan_id' => $plan->id,
                'status' => BusinessSubscription::STATUS_ACTIVE,
                'price_paid' => (int) $plan->price,
                'currency' => $plan->currency,
                'auto_renew' => $autoRenew,
                'proration_credit' => $credit,
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
            ]);

            if ($plan->price > 0) {
                $this->wallets->debit(
                    $user,
                    (int) $plan->price,
                    WalletTransaction::REASON_BUSINESS_ACCOUNT,
                    $subscription,
                    'Business plan: '.$plan->name,
                );

                $payment = $this->payments->recordWalletCharge(
                    $user,
                    (int) $plan->price,
                    'Business plan '.$plan->name,
                    $subscription,
                    ['purpose' => 'business_account', 'business_plan_id' => $plan->id],
                );

                $subscription->forceFill(['payment_id' => $payment->id])->save();
            }

            $this->notifications->notify(
                $user,
                'business.plan_activated',
                $plan->name.' is active',
                'Your business account plan is active until '.$endsAt->toFormattedDateString().'.'
                    .($credit > 0 ? ' '.Money::format($credit, $plan->currency).' of unused time was credited to your wallet.' : ''),
                ['business_subscription_id' => $subscription->id, 'vendor_id' => $vendor->id],
            );

            return $subscription;
        });

        $this->syncVerified($vendor);

        return $subscription->refresh()->load('plan');
    }

    public function cancel(User $user, Vendor $vendor): BusinessSubscription
    {
        $subscription = $this->currentSubscription($vendor);

        if ($subscription === null) {
            throw ValidationException::withMessages([
                'business_account' => ['You do not have an active business plan.'],
            ]);
        }

        if (! $subscription->isCancelled()) {
            $subscription->forceFill([
                'cancelled_at' => now(),
                'auto_renew' => false,
            ])->save();

            $this->notifications->notify(
                $user,
                'business.plan_cancelled',
                'Business plan cancellation scheduled',
                'Your '.$subscription->plan->name.' plan stays active until '.$subscription->ends_at?->toFormattedDateString().'.',
                ['business_subscription_id' => $subscription->id, 'vendor_id' => $vendor->id],
            );
        }

        return $subscription->refresh()->load('plan');
    }

    public function updateAutoRenew(User $user, Vendor $vendor, bool $autoRenew): BusinessSubscription
    {
        $subscription = $this->currentSubscription($vendor);

        if ($subscription === null) {
            throw ValidationException::withMessages([
                'business_account' => ['You do not have an active business plan.'],
            ]);
        }

        $subscription->forceFill([
            'auto_renew' => $autoRenew,
            'renewal_failures' => $autoRenew ? 0 : $subscription->renewal_failures,
            'cancelled_at' => $autoRenew ? null : ($subscription->cancelled_at ?? now()),
        ])->save();

        $this->notifications->notify(
            $user,
            'business.plan_auto_renew',
            $autoRenew ? 'Auto-renew is on' : 'Auto-renew is off',
            $autoRenew
                ? 'Your '.$subscription->plan->name.' plan renews automatically before it ends.'
                : 'Your '.$subscription->plan->name.' plan ends on '.$subscription->ends_at?->toFormattedDateString().'.',
            ['business_subscription_id' => $subscription->id, 'vendor_id' => $vendor->id],
        );

        return $subscription->refresh()->load('plan');
    }

    public function renew(User $user, Vendor $vendor, ?BusinessPlan $plan = null): BusinessSubscription
    {
        $subscription = $this->currentSubscription($vendor);

        if ($subscription === null) {
            throw ValidationException::withMessages([
                'business_account' => ['You do not have an active business plan to renew.'],
            ]);
        }

        $plan ??= $subscription->plan;

        if ($plan === null || ! $plan->is_active) {
            throw ValidationException::withMessages([
                'business_plan_id' => ['This business plan is not available.'],
            ]);
        }

        $expectedRenewals = (int) $subscription->renewal_count;

        $subscription = DB::transaction(function () use ($user, $subscription, $plan, $expectedRenewals): BusinessSubscription {
            // Lock and re-check so the user endpoint and the hourly renewal
            // job cannot both debit for the same period.
            $locked = BusinessSubscription::query()->lockForUpdate()->findOrFail($subscription->getKey());

            if ((int) $locked->renewal_count !== $expectedRenewals) {
                throw ValidationException::withMessages([
                    'business_account' => ['This business plan was already renewed.'],
                ]);
            }

            $subscription = $locked;

            $base = $subscription->ends_at !== null && $subscription->ends_at->isFuture()
                ? $subscription->ends_at->copy()
                : now();

            $endsAt = $base->copy()->addDays(max(1, (int) $plan->duration_days));

            if ($plan->price > 0) {
                $this->wallets->debit(
                    $user,
                    (int) $plan->price,
                    WalletTransaction::REASON_BUSINESS_ACCOUNT,
                    $subscription,
                    'Business plan renewal: '.$plan->name,
                );
            }

            $payment = $plan->price > 0
                ? $this->payments->recordWalletCharge(
                    $user,
                    (int) $plan->price,
                    'Business plan renewal '.$plan->name,
                    $subscription,
                    ['purpose' => 'business_account_renewal', 'business_plan_id' => $plan->id],
                )
                : null;

            $subscription->forceFill([
                'business_plan_id' => $plan->id,
                'status' => BusinessSubscription::STATUS_ACTIVE,
                'price_paid' => (int) $plan->price,
                'currency' => $plan->currency,
                'payment_id' => $payment?->id,
                'auto_renew' => true,
                'renewal_count' => (int) $subscription->renewal_count + 1,
                'renewal_failures' => 0,
                'expiry_reminder_stage' => 0,
                'proration_credit' => 0,
                'starts_at' => $subscription->starts_at ?? now(),
                'ends_at' => $endsAt,
                'cancelled_at' => null,
                'renewed_at' => now(),
            ])->save();

            $this->notifications->notify(
                $user,
                'business.plan_renewed',
                $plan->name.' renewed',
                'Your plan is active until '.$endsAt->toFormattedDateString().'.',
                ['business_subscription_id' => $subscription->id, 'vendor_id' => $subscription->vendor_id],
            );

            return $subscription;
        });

        $this->syncVerified($vendor);

        return $subscription->refresh()->load('plan');
    }

    /**
     * @return array{renewed: int, failed: int}
     */
    public function renewDueSubscriptions(): array
    {
        $renewed = 0;
        $failed = 0;

        $subscriptions = BusinessSubscription::query()
            ->with(['plan', 'user', 'vendor'])
            ->dueForRenewal()
            ->orderBy('ends_at')
            ->get();

        foreach ($subscriptions as $subscription) {
            $plan = $subscription->plan;
            $user = $subscription->user;
            $vendor = $subscription->vendor;

            if ($plan === null || $user === null || $vendor === null) {
                continue;
            }

            try {
                $this->renew($user, $vendor, $plan);
                $renewed++;
            } catch (\Throwable $exception) {
                $failed++;
                $this->handleRenewalFailure($subscription, $exception->getMessage());
            }
        }

        $addons = BusinessAddonPurchase::query()
            ->with(['addon', 'user'])
            ->dueForRenewal()
            ->orderBy('ends_at')
            ->get();

        foreach ($addons as $purchase) {
            $addon = $purchase->addon;
            $user = $purchase->user;

            if ($addon === null || $user === null) {
                continue;
            }

            try {
                $this->renewAddon($user, $purchase, $addon);
                $renewed++;
            } catch (\Throwable) {
                $failed++;
                $this->handleAddonRenewalFailure($purchase);
            }
        }

        return ['renewed' => $renewed, 'failed' => $failed];
    }

    public function sendExpiryReminders(): int
    {
        $thresholds = collect((array) config('atutu.business_accounts.expiry_reminder_days', [7, 3, 1]))
            ->map(fn ($days) => (int) $days)
            ->filter(fn (int $days) => $days > 0)
            ->unique()
            ->sortDesc()
            ->values();

        if ($thresholds->isEmpty()) {
            return 0;
        }

        $sent = 0;

        $subscriptions = BusinessSubscription::query()
            ->with('plan')
            ->where('status', BusinessSubscription::STATUS_ACTIVE)
            ->whereNotNull('ends_at')
            ->where('ends_at', '>', now())
            ->get();

        foreach ($subscriptions as $subscription) {
            $days = $subscription->daysRemaining();
            $stage = $this->reminderStage($days, $thresholds);

            if ($stage <= (int) $subscription->expiry_reminder_stage) {
                continue;
            }

            $this->notifications->notify(
                $subscription->user_id,
                'business.plan_expiring',
                $subscription->plan?->name.' ends in '.$days.' day'.($days === 1 ? '' : 's'),
                $subscription->auto_renew
                    ? 'We will renew it automatically from your wallet before it ends.'
                    : 'Auto-renew is off. Renew from the business account screen to keep your benefits.',
                [
                    'business_subscription_id' => $subscription->id,
                    'vendor_id' => $subscription->vendor_id,
                    'days_remaining' => $days,
                ],
            );

            $subscription->forceFill(['expiry_reminder_stage' => $stage])->save();
            $sent++;
        }

        $purchases = BusinessAddonPurchase::query()
            ->with('addon')
            ->where('status', BusinessAddonPurchase::STATUS_ACTIVE)
            ->whereNotNull('ends_at')
            ->where('ends_at', '>', now())
            ->get();

        foreach ($purchases as $purchase) {
            $days = $purchase->daysRemaining();
            $stage = $this->reminderStage($days, $thresholds);

            if ($stage <= (int) $purchase->expiry_reminder_stage) {
                continue;
            }

            $this->notifications->notify(
                $purchase->user_id,
                'business.addon_expiring',
                $purchase->addon?->name.' ends in '.$days.' day'.($days === 1 ? '' : 's'),
                'Renew the add-on to keep this benefit on your shop.',
                [
                    'business_addon_purchase_id' => $purchase->id,
                    'vendor_id' => $purchase->vendor_id,
                    'days_remaining' => $days,
                ],
            );

            $purchase->forceFill(['expiry_reminder_stage' => $stage])->save();
            $sent++;
        }

        return $sent;
    }

    public function purchaseAddon(User $user, Vendor $vendor, BusinessAddon $addon): BusinessAddonPurchase
    {
        if (! $addon->is_active) {
            throw ValidationException::withMessages([
                'business_addon_id' => ['This add-on is not available.'],
            ]);
        }

        $alreadyActive = BusinessAddonPurchase::query()
            ->where('vendor_id', $vendor->id)
            ->where('business_addon_id', $addon->id)
            ->current()
            ->exists();

        if ($alreadyActive) {
            throw ValidationException::withMessages([
                'business_addon_id' => ['This add-on is already active.'],
            ]);
        }

        $purchase = DB::transaction(function () use ($user, $vendor, $addon): BusinessAddonPurchase {
            $startsAt = now();
            $endsAt = $startsAt->copy()->addDays(max(1, (int) $addon->duration_days));

            $purchase = BusinessAddonPurchase::query()->create([
                'user_id' => $user->id,
                'vendor_id' => $vendor->id,
                'business_addon_id' => $addon->id,
                'status' => BusinessAddonPurchase::STATUS_ACTIVE,
                'price_paid' => (int) $addon->price,
                'currency' => $addon->currency,
                'auto_renew' => (bool) config('atutu.business_accounts.auto_renew_default', true),
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
            ]);

            if ($addon->price > 0) {
                $this->wallets->debit(
                    $user,
                    (int) $addon->price,
                    WalletTransaction::REASON_BUSINESS_ADDON,
                    $purchase,
                    'Business add-on: '.$addon->name,
                );

                $payment = $this->payments->recordWalletCharge(
                    $user,
                    (int) $addon->price,
                    'Business add-on '.$addon->name,
                    $purchase,
                    ['purpose' => 'business_addon', 'business_addon_id' => $addon->id],
                );

                $purchase->forceFill(['payment_id' => $payment->id])->save();
            }

            $this->notifications->notify(
                $user,
                'business.addon_activated',
                $addon->name.' activated',
                'Your add-on is active until '.$endsAt->toFormattedDateString().'.',
                ['business_addon_purchase_id' => $purchase->id, 'vendor_id' => $vendor->id],
            );

            return $purchase;
        });

        $this->syncVerified($vendor);

        return $purchase->refresh()->load('addon');
    }

    public function broadcastsThisMonth(Vendor $vendor): int
    {
        return BusinessBroadcast::query()
            ->where('vendor_id', $vendor->id)
            ->where('status', BusinessBroadcast::STATUS_SENT)
            ->where('sent_at', '>=', now()->startOfMonth())
            ->count();
    }

    public function scheduledBroadcasts(Vendor $vendor): int
    {
        return BusinessBroadcast::query()
            ->where('vendor_id', $vendor->id)
            ->where('status', BusinessBroadcast::STATUS_SCHEDULED)
            ->count();
    }

    /**
     * @return array<string, mixed>
     */
    public function analytics(
        Vendor $vendor,
        int $days = 30,
        ?Carbon $from = null,
        ?Carbon $to = null,
    ): array {
        [$from, $to, $days] = $this->resolveAnalyticsPeriod($days, $from, $to);

        $base = OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('order_items.vendor_id', $vendor->id)
            ->whereNotIn('orders.status', [Order::STATUS_CANCELLED, Order::STATUS_REFUNDED])
            ->whereBetween('orders.created_at', [$from, $to]);

        $orders = (int) (clone $base)->distinct()->count('order_items.order_id');
        $gross = (int) (clone $base)->sum('order_items.line_total');
        $itemsSold = (int) (clone $base)->sum('order_items.quantity');

        $customerRows = (clone $base)
            ->selectRaw('orders.user_id, COUNT(DISTINCT order_items.order_id) as orders_count, SUM(order_items.line_total) as revenue')
            ->groupBy('orders.user_id')
            ->orderByDesc('revenue')
            ->get();

        $customers = $customerRows->whereNotNull('user_id')->pluck('user_id')->unique()->count();
        $repeatCustomers = $customerRows
            ->whereNotNull('user_id')
            ->where('orders_count', '>', 1)
            ->count();

        $topRows = $customerRows->whereNotNull('user_id')->take(5)->values();
        $names = User::query()
            ->whereIn('id', $topRows->pluck('user_id')->all())
            ->get()
            ->keyBy('id');

        $topCustomers = $topRows
            ->map(fn ($row) => [
                'user_id' => (int) $row->user_id,
                'name' => $names->get((int) $row->user_id)?->displayName() ?? 'Customer #'.(int) $row->user_id,
                'orders' => (int) $row->orders_count,
                'revenue' => (int) $row->revenue,
            ])
            ->all();

        $topProducts = (clone $base)
            ->selectRaw('order_items.name, SUM(order_items.quantity) as quantity, SUM(order_items.line_total) as revenue')
            ->groupBy('order_items.name')
            ->orderByDesc('revenue')
            ->limit(5)
            ->get()
            ->map(fn ($row) => [
                'name' => (string) $row->name,
                'quantity' => (int) $row->quantity,
                'revenue' => (int) $row->revenue,
            ])
            ->values()
            ->all();

        $dailyRows = (clone $base)
            ->selectRaw('DATE(orders.created_at) as day, COUNT(DISTINCT order_items.order_id) as orders_count, SUM(order_items.line_total) as revenue')
            ->groupBy('day')
            ->get()
            ->keyBy('day');

        $series = [];

        for ($day = $from->copy(); $day->lte($to); $day->addDay()) {
            $key = $day->toDateString();
            $row = $dailyRows->get($key);

            $series[] = [
                'date' => $key,
                'label' => $day->format('M j'),
                'orders' => (int) ($row->orders_count ?? 0),
                'revenue' => (int) ($row->revenue ?? 0),
            ];
        }

        $entitlements = $this->entitlements($vendor);

        return [
            'period_days' => $days,
            'from' => $from->toIso8601String(),
            'to' => $to->toIso8601String(),
            'orders_count' => $orders,
            'items_sold' => $itemsSold,
            'gross_sales' => $gross,
            'average_order_value' => $orders > 0 ? intdiv($gross, $orders) : 0,
            'customers_count' => $customers,
            'repeat_customers' => $repeatCustomers,
            'product_count' => $vendor->products()->count(),
            'broadcasts_sent' => $this->broadcastsThisMonth($vendor),
            'broadcasts_scheduled' => $this->scheduledBroadcasts($vendor),
            'broadcast_monthly_limit' => $entitlements['broadcast_monthly_limit'],
            'daily' => $series,
            'top_products' => $topProducts,
            'top_customers' => $topCustomers,
            'currency' => (string) config('atutu.shop.currency', 'MMK'),
        ];
    }

    /**
     * @return array{data: list<array<string, mixed>>, next_before_id: int|null}
     */
    public function paymentHistory(User $user, int $limit = 20, ?int $beforeId = null): array
    {
        $limit = max(1, min(100, $limit));

        $payments = Payment::query()
            ->where('user_id', $user->id)
            ->whereIn('subject_type', [
                BusinessSubscription::class,
                BusinessAddonPurchase::class,
            ])
            ->when($beforeId !== null, fn ($query) => $query->where('id', '<', $beforeId))
            ->orderByDesc('id')
            ->limit($limit)
            ->get();

        return [
            'data' => $payments
                ->map(fn (Payment $payment) => (new PaymentResource($payment))->resolve(request()))
                ->values()
                ->all(),
            'next_before_id' => $payments->count() === $limit ? $payments->last()->id : null,
        ];
    }

    public function assertCanAddProduct(Vendor $vendor): void
    {
        $entitlements = $this->entitlements($vendor);
        $max = $entitlements['max_products'];

        if ($max === null) {
            return;
        }

        if ($vendor->products()->count() >= $max) {
            throw ValidationException::withMessages([
                'product' => ['Your plan allows '.$max.' products. Upgrade your business account to add more.'],
            ]);
        }
    }

    public function isVerified(Vendor $vendor): bool
    {
        return $this->entitlements($vendor)['verified_badge'];
    }

    public function syncVerified(Vendor $vendor): bool
    {
        $verified = $this->isVerified($vendor);

        if ((bool) $vendor->is_verified !== $verified) {
            $vendor->forceFill(['is_verified' => $verified])->save();
        }

        return $verified;
    }

    public function expireOverdue(): int
    {
        $subscriptions = BusinessSubscription::query()
            ->with('plan')
            ->where('status', BusinessSubscription::STATUS_ACTIVE)
            ->whereNotNull('ends_at')
            ->where('ends_at', '<=', now())
            ->get();

        $addons = BusinessAddonPurchase::query()
            ->with('addon')
            ->where('status', BusinessAddonPurchase::STATUS_ACTIVE)
            ->whereNotNull('ends_at')
            ->where('ends_at', '<=', now())
            ->get();

        $ids = $subscriptions->pluck('vendor_id')
            ->merge($addons->pluck('vendor_id'))
            ->unique()
            ->values();

        foreach ($subscriptions as $subscription) {
            $subscription->forceFill(['status' => BusinessSubscription::STATUS_EXPIRED])->save();

            $this->notifications->notify(
                $subscription->user_id,
                'business.plan_expired',
                ($subscription->plan?->name ?? 'Business plan').' expired',
                'Renew your business account to restore verified status, analytics and broadcast limits.',
                ['business_subscription_id' => $subscription->id, 'vendor_id' => $subscription->vendor_id],
            );
        }

        foreach ($addons as $purchase) {
            $purchase->forceFill(['status' => BusinessAddonPurchase::STATUS_EXPIRED])->save();

            $this->notifications->notify(
                $purchase->user_id,
                'business.addon_expired',
                ($purchase->addon?->name ?? 'Business add-on').' expired',
                'This add-on is no longer active on your shop.',
                ['business_addon_purchase_id' => $purchase->id, 'vendor_id' => $purchase->vendor_id],
            );
        }

        Vendor::query()
            ->whereIn('id', $ids)
            ->get()
            ->each(fn (Vendor $vendor) => $this->syncVerified($vendor));

        return $ids->count();
    }

    private function renewAddon(User $user, BusinessAddonPurchase $purchase, BusinessAddon $addon): BusinessAddonPurchase
    {
        return DB::transaction(function () use ($user, $purchase, $addon): BusinessAddonPurchase {
            $expectedRenewals = (int) $purchase->renewal_count;
            $locked = BusinessAddonPurchase::query()->lockForUpdate()->findOrFail($purchase->getKey());

            if ((int) $locked->renewal_count !== $expectedRenewals) {
                throw ValidationException::withMessages([
                    'business_addon' => ['This add-on was already renewed.'],
                ]);
            }

            $purchase = $locked;

            $base = $purchase->ends_at !== null && $purchase->ends_at->isFuture()
                ? $purchase->ends_at->copy()
                : now();

            $endsAt = $base->copy()->addDays(max(1, (int) $addon->duration_days));

            if ($addon->price > 0) {
                $this->wallets->debit(
                    $user,
                    (int) $addon->price,
                    WalletTransaction::REASON_BUSINESS_ADDON,
                    $purchase,
                    'Business add-on renewal: '.$addon->name,
                );
            }

            $payment = $addon->price > 0
                ? $this->payments->recordWalletCharge(
                    $user,
                    (int) $addon->price,
                    'Business add-on renewal '.$addon->name,
                    $purchase,
                    ['purpose' => 'business_addon_renewal', 'business_addon_id' => $addon->id],
                )
                : null;

            $purchase->forceFill([
                'status' => BusinessAddonPurchase::STATUS_ACTIVE,
                'price_paid' => (int) $addon->price,
                'currency' => $addon->currency,
                'payment_id' => $payment?->id,
                'renewal_count' => (int) $purchase->renewal_count + 1,
                'renewal_failures' => 0,
                'expiry_reminder_stage' => 0,
                'ends_at' => $endsAt,
                'cancelled_at' => null,
                'renewed_at' => now(),
            ])->save();

            $this->notifications->notify(
                $user,
                'business.addon_renewed',
                $addon->name.' renewed',
                'Your add-on is active until '.$endsAt->toFormattedDateString().'.',
                ['business_addon_purchase_id' => $purchase->id, 'vendor_id' => $purchase->vendor_id],
            );

            return $purchase;
        });
    }

    private function handleRenewalFailure(BusinessSubscription $subscription, string $reason): void
    {
        $failures = (int) $subscription->renewal_failures + 1;
        $max = max(1, (int) config('atutu.business_accounts.max_renewal_failures', 3));
        $disabled = $failures >= $max;

        $subscription->forceFill([
            'renewal_failures' => $failures,
            'auto_renew' => $disabled ? false : $subscription->auto_renew,
        ])->save();

        $this->notifications->notify(
            $subscription->user_id,
            'business.plan_renewal_failed',
            'Auto-renewal failed',
            $reason.($disabled ? ' Auto-renew has been switched off.' : ' We will retry tomorrow.'),
            [
                'business_subscription_id' => $subscription->id,
                'vendor_id' => $subscription->vendor_id,
                'attempt' => $failures,
            ],
        );
    }

    private function handleAddonRenewalFailure(BusinessAddonPurchase $purchase): void
    {
        $failures = (int) $purchase->renewal_failures + 1;
        $max = max(1, (int) config('atutu.business_accounts.max_renewal_failures', 3));
        $disabled = $failures >= $max;

        $purchase->forceFill([
            'renewal_failures' => $failures,
            'auto_renew' => $disabled ? false : $purchase->auto_renew,
        ])->save();

        $this->notifications->notify(
            $purchase->user_id,
            'business.addon_renewal_failed',
            'Add-on auto-renewal failed',
            'Top up your wallet to renew '.($purchase->addon?->name ?? 'this add-on').'.'
                .($disabled ? ' Auto-renew has been switched off.' : ' We will retry tomorrow.'),
            [
                'business_addon_purchase_id' => $purchase->id,
                'vendor_id' => $purchase->vendor_id,
                'attempt' => $failures,
            ],
        );
    }

    private function prorationCredit(?BusinessSubscription $current): int
    {
        if ($current === null
            || ! (bool) config('atutu.business_accounts.proration_enabled', true)
            || $current->price_paid <= 0
            || $current->starts_at === null
            || $current->ends_at === null
            || ! $current->ends_at->isFuture()) {
            return 0;
        }

        $total = $current->starts_at->diffInSeconds($current->ends_at);

        if ($total <= 0) {
            return 0;
        }

        $remaining = now()->diffInSeconds($current->ends_at, false);

        return max(0, (int) floor($current->price_paid * $remaining / $total));
    }

    /**
     * @param  Collection<int, int>  $thresholds
     */
    private function reminderStage(int $days, Collection $thresholds): int
    {
        $stage = 0;

        foreach ($thresholds as $index => $threshold) {
            if ($days <= $threshold) {
                $stage = $index + 1;
            }
        }

        return $stage;
    }

    /**
     * @return array{0: Carbon, 1: Carbon, 2: int}
     */
    private function resolveAnalyticsPeriod(int $days, ?Carbon $from, ?Carbon $to): array
    {
        $allowed = collect((array) config('atutu.business_accounts.analytics_allowed_days', [7, 30, 90]))
            ->map(fn ($value) => (int) $value)
            ->filter(fn (int $value) => $value > 0)
            ->values();

        $max = max(1, (int) config('atutu.business_accounts.analytics_max_days', 365));

        if ($from !== null && $to !== null) {
            $from = $from->copy()->startOfDay();
            $to = $to->copy()->endOfDay();

            if ($from->gt($to)) {
                [$from, $to] = [$to->copy()->startOfDay(), $from->copy()->endOfDay()];
            }

            if ($from->diffInDays($to) >= $max) {
                $from = $to->copy()->subDays($max - 1)->startOfDay();
            }

            return [$from, $to, max(1, (int) $from->diffInDays($to) + 1)];
        }

        if ($days <= 0) {
            $days = (int) config('atutu.business_accounts.analytics_default_days', 30);
        }

        if ($allowed->isNotEmpty() && ! $allowed->contains($days)) {
            $days = $allowed->sort()->first(fn (int $value) => $value >= $days) ?? $allowed->max();
        }

        $days = max(1, min($max, (int) $days));
        $to = now()->endOfDay();
        $from = $to->copy()->subDays($days - 1)->startOfDay();

        return [$from, $to, $days];
    }
}
