<?php

namespace App\Modules\Memberships\Services;

use App\Modules\Memberships\Models\LoyaltyTransaction;
use App\Modules\Memberships\Models\MembershipPlan;
use App\Modules\Memberships\Models\MembershipSubscription;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use App\Modules\Wallet\Support\Money;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class MembershipService
{
    public function __construct(
        private readonly WalletService $wallets,
        private readonly PaymentService $payments,
        private readonly NotificationService $notifications,
        private readonly LoyaltyService $loyalty,
    ) {}

    public function current(User $user): ?MembershipSubscription
    {
        return MembershipSubscription::query()
            ->with('plan')
            ->where('user_id', $user->id)
            ->current()
            ->latest('id')
            ->first();
    }

    public function subscribe(
        User $user,
        MembershipPlan $plan,
        string $billingCycle = MembershipPlan::CYCLE_MONTHLY,
        bool $useWallet = true,
        ?bool $autoRenew = null,
    ): MembershipSubscription {
        if (! $plan->is_active) {
            throw ValidationException::withMessages([
                'membership_plan_id' => ['This membership plan is not available.'],
            ]);
        }

        if (! MembershipPlan::isValidCycle($billingCycle)) {
            throw ValidationException::withMessages([
                'billing_cycle' => ['Choose monthly or yearly billing.'],
            ]);
        }

        if (! $useWallet) {
            throw ValidationException::withMessages([
                'use_wallet' => ['Membership plans are paid from your wallet.'],
            ]);
        }

        $autoRenew ??= (bool) config('atutu.memberships.auto_renew_default', true);
        $price = $plan->priceForCycle($billingCycle);
        $basePrice = $billingCycle === MembershipPlan::CYCLE_YEARLY
            ? $plan->yearlyBasePrice()
            : $plan->monthlyPrice();
        $discountAmount = max(0, $basePrice - $price);
        $periodDays = $plan->durationForCycle($billingCycle);

        return DB::transaction(function () use (
            $user,
            $plan,
            $billingCycle,
            $price,
            $basePrice,
            $discountAmount,
            $periodDays,
            $autoRenew,
        ): MembershipSubscription {
            // Anchor lock on the user row: a first-time purchase has no
            // subscription row to lock, so concurrent subscribes must serialize here.
            User::query()->whereKey($user->id)->lockForUpdate()->first();

            $this->closeLapsedSubscriptions($user);

            $current = MembershipSubscription::query()
                ->with('plan')
                ->where('user_id', $user->id)
                ->current()
                ->latest('id')
                ->lockForUpdate()
                ->first();

            if ($current !== null
                && $current->membership_plan_id === $plan->id
                && ($current->ends_at === null || $current->ends_at->isFuture())) {
                throw ValidationException::withMessages([
                    'membership_plan_id' => [
                        $current->ends_at === null
                            ? 'You already have '.$plan->name.' on your account.'
                            : 'You already have '.$plan->name.' until '.$current->ends_at->toFormattedDateString()
                                .'. You can buy it again after it expires.',
                    ],
                ]);
            }

            $trialDays = $this->trialDaysFor($user, $plan);
            $prorationCredit = $this->prorationCredit($current);

            if ($current !== null) {
                $current->forceFill([
                    'status' => MembershipSubscription::STATUS_CANCELLED,
                    'cancelled_at' => now(),
                    'ends_at' => now(),
                    'auto_renew' => false,
                ])->save();
            }

            if ($prorationCredit > 0 && $current !== null) {
                $this->wallets->credit(
                    $user,
                    $prorationCredit,
                    WalletTransaction::REASON_MEMBERSHIP_PRORATION,
                    $current,
                    'Unused time from '.($current->plan?->name ?? 'previous plan'),
                );
            }

            $startsAt = now();
            $trialEndsAt = $trialDays > 0 ? $startsAt->copy()->addDays($trialDays) : null;
            $endsAt = ($trialEndsAt?->copy() ?? $startsAt->copy())->addDays($periodDays);

            $subscription = MembershipSubscription::query()->create([
                'user_id' => $user->id,
                'membership_plan_id' => $plan->id,
                'status' => MembershipSubscription::STATUS_ACTIVE,
                'billing_cycle' => $billingCycle,
                'period_days' => $periodDays,
                'price_paid' => $price,
                'base_price' => $basePrice,
                'discount_amount' => $discountAmount,
                'currency' => $plan->currency,
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'auto_renew' => $autoRenew,
                'is_trial' => $trialDays > 0,
                'trial_ends_at' => $trialEndsAt,
                'proration_credit' => $prorationCredit,
                'switched_from_plan_id' => $current?->membership_plan_id,
            ]);

            if ($price > 0) {
                $this->wallets->debit(
                    $user,
                    $price,
                    WalletTransaction::REASON_MEMBERSHIP,
                    $subscription,
                    'Membership: '.$plan->name.' ('.$billingCycle.')',
                );

                $payment = $this->payments->recordWalletCharge(
                    $user,
                    $price,
                    'Membership '.$plan->name,
                    $subscription,
                    [
                        'purpose' => 'membership',
                        'membership_plan_id' => $plan->id,
                        'billing_cycle' => $billingCycle,
                        'auto_renew' => $autoRenew,
                        'trial_days' => $trialDays,
                        'proration_credit' => $prorationCredit,
                    ],
                );

                $subscription->forceFill(['payment_id' => $payment->id])->save();

                $this->loyalty->awardSpend(
                    $user,
                    $price,
                    LoyaltyTransaction::SOURCE_MEMBERSHIP,
                    (int) $subscription->id,
                    'Membership: '.$plan->name,
                    null,
                    false,
                );
            }

            $this->notifications->notify(
                $user,
                'membership.activated',
                $plan->name.' membership active',
                'Your '.$billingCycle.' membership is active until '.$endsAt->toFormattedDateString().'.'
                    .($trialDays > 0 ? ' '.$trialDays.' trial day'.($trialDays === 1 ? '' : 's').' included.' : '')
                    .($prorationCredit > 0 ? ' '.Money::format($prorationCredit, $plan->currency).' of unused time was credited to your wallet.' : ''),
                [
                    'membership_subscription_id' => $subscription->id,
                    'billing_cycle' => $billingCycle,
                    'trial_days' => $trialDays,
                    'auto_renew' => $autoRenew,
                ],
            );

            return $subscription->refresh()->load('plan');
        });
    }

    public function cancel(User $user): MembershipSubscription
    {
        $subscription = $this->current($user);

        if ($subscription === null) {
            throw ValidationException::withMessages([
                'membership' => ['You do not have an active membership.'],
            ]);
        }

        if (! $subscription->isCancelled()) {
            $subscription->forceFill([
                'cancelled_at' => now(),
                'auto_renew' => false,
            ])->save();

            $this->notifications->notify(
                $user,
                'membership.cancelled',
                'Membership cancellation scheduled',
                'Your '.$subscription->plan->name.' plan stays active until '.$subscription->ends_at?->toFormattedDateString().'.',
                ['membership_subscription_id' => $subscription->id],
            );
        }

        return $subscription->refresh()->load('plan');
    }

    public function updateAutoRenew(User $user, bool $autoRenew): MembershipSubscription
    {
        $subscription = $this->current($user);

        if ($subscription === null) {
            throw ValidationException::withMessages([
                'membership' => ['You do not have an active membership.'],
            ]);
        }

        return $this->setAutoRenew($subscription, $autoRenew);
    }

    public function setAutoRenew(MembershipSubscription $subscription, bool $autoRenew): MembershipSubscription
    {
        $subscription->forceFill([
            'auto_renew' => $autoRenew,
            'renewal_failures' => $autoRenew ? 0 : $subscription->renewal_failures,
            'cancelled_at' => $autoRenew ? null : ($subscription->cancelled_at ?? now()),
        ])->save();

        $this->notifications->notify(
            $subscription->user_id,
            'membership.auto_renew',
            $autoRenew ? 'Auto-renew is on' : 'Auto-renew is off',
            $autoRenew
                ? 'Your '.($subscription->plan?->name ?? 'membership').' plan renews automatically before it ends.'
                : 'Your '.($subscription->plan?->name ?? 'membership').' plan ends on '.$subscription->ends_at?->toFormattedDateString().'.',
            ['membership_subscription_id' => $subscription->id, 'auto_renew' => $autoRenew],
        );

        return $subscription->refresh()->load('plan');
    }

    public function renew(
        User $user,
        MembershipSubscription $subscription,
        ?MembershipPlan $plan = null,
    ): MembershipSubscription {
        $plan ??= $subscription->plan;

        if ($plan === null || ! $plan->is_active) {
            throw ValidationException::withMessages([
                'membership_plan_id' => ['This membership plan is not available.'],
            ]);
        }

        $cycle = $subscription->billing_cycle ?: MembershipPlan::CYCLE_MONTHLY;
        $price = $plan->priceForCycle($cycle);
        $basePrice = $cycle === MembershipPlan::CYCLE_YEARLY
            ? $plan->yearlyBasePrice()
            : $plan->monthlyPrice();
        $periodDays = $plan->durationForCycle($cycle);

        return DB::transaction(function () use ($user, $subscription, $plan, $cycle, $price, $basePrice, $periodDays): MembershipSubscription {
            // Lock and re-check so the user endpoint and the hourly renewal
            // job cannot both debit for the same period.
            $locked = MembershipSubscription::query()->lockForUpdate()->findOrFail($subscription->getKey());

            if ((int) $locked->renewal_count !== (int) $subscription->renewal_count) {
                throw ValidationException::withMessages([
                    'membership' => ['This membership was already renewed.'],
                ]);
            }

            $subscription = $locked;

            $base = $subscription->ends_at !== null && $subscription->ends_at->isFuture()
                ? $subscription->ends_at->copy()
                : now();
            $endsAt = $base->copy()->addDays($periodDays);

            $payment = null;

            if ($price > 0) {
                $this->wallets->debit(
                    $user,
                    $price,
                    WalletTransaction::REASON_MEMBERSHIP,
                    $subscription,
                    'Membership renewal: '.$plan->name,
                );

                $payment = $this->payments->recordWalletCharge(
                    $user,
                    $price,
                    'Membership renewal '.$plan->name,
                    $subscription,
                    [
                        'purpose' => 'membership_renewal',
                        'membership_plan_id' => $plan->id,
                        'billing_cycle' => $cycle,
                    ],
                );

                $this->loyalty->awardSpend(
                    $user,
                    $price,
                    LoyaltyTransaction::SOURCE_MEMBERSHIP_RENEWAL,
                    (int) $subscription->id,
                    'Membership renewal: '.$plan->name,
                    null,
                    false,
                );
            }

            $subscription->forceFill([
                'membership_plan_id' => $plan->id,
                'status' => MembershipSubscription::STATUS_ACTIVE,
                'billing_cycle' => $cycle,
                'period_days' => $periodDays,
                'price_paid' => $price,
                'base_price' => $basePrice,
                'discount_amount' => max(0, $basePrice - $price),
                'currency' => $plan->currency,
                'payment_id' => $payment?->id,
                'auto_renew' => true,
                'renewal_count' => (int) $subscription->renewal_count + 1,
                'renewal_failures' => 0,
                'expiry_reminder_stage' => 0,
                'proration_credit' => 0,
                'starts_at' => $subscription->starts_at ?? now(),
                'ends_at' => $endsAt,
                'trial_ends_at' => null,
                'is_trial' => false,
                'grace_ends_at' => null,
                'cancelled_at' => null,
                'renewed_at' => now(),
            ])->save();

            $this->notifications->notify(
                $user,
                'membership.renewed',
                $plan->name.' renewed',
                'Your membership is active until '.$endsAt->toFormattedDateString().'.',
                [
                    'membership_subscription_id' => $subscription->id,
                    'billing_cycle' => $cycle,
                    'renewal_count' => $subscription->renewal_count,
                ],
            );

            return $subscription;
        });
    }

    /**
     * @return array{renewed: int, failed: int}
     */
    public function renewDueSubscriptions(): array
    {
        $renewed = 0;
        $failed = 0;

        $subscriptions = MembershipSubscription::query()
            ->with(['plan', 'user'])
            ->dueForRenewal()
            ->whereNull('cancelled_at')
            ->orderBy('ends_at')
            ->get();

        foreach ($subscriptions as $subscription) {
            $plan = $subscription->plan;
            $user = $subscription->user;

            if ($plan === null || $user === null) {
                continue;
            }

            try {
                $this->renew($user, $subscription, $plan);
                $renewed++;
            } catch (\Throwable $exception) {
                $failed++;
                $this->handleRenewalFailure($subscription, $exception->getMessage());
            }
        }

        return ['renewed' => $renewed, 'failed' => $failed];
    }

    public function sendExpiryReminders(): int
    {
        $thresholds = collect((array) config('atutu.memberships.expiry_reminder_days', [7, 3, 1]))
            ->map(fn ($days) => (int) $days)
            ->filter(fn (int $days) => $days > 0)
            ->unique()
            ->sortDesc()
            ->values();

        if ($thresholds->isEmpty()) {
            return 0;
        }

        $sent = 0;

        $subscriptions = MembershipSubscription::query()
            ->with('plan')
            ->where('status', MembershipSubscription::STATUS_ACTIVE)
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
                'membership.expiring',
                ($subscription->plan?->name ?? 'Membership').' ends in '.$days.' day'.($days === 1 ? '' : 's'),
                $subscription->auto_renew
                    ? 'We will renew it automatically from your wallet before it ends.'
                    : 'Auto-renew is off. Renew from the membership screen to keep your benefits.',
                [
                    'membership_subscription_id' => $subscription->id,
                    'days_remaining' => $days,
                    'auto_renew' => (bool) $subscription->auto_renew,
                ],
            );

            $subscription->forceFill(['expiry_reminder_stage' => $stage])->save();
            $sent++;
        }

        return $sent;
    }

    public function grant(
        User $user,
        MembershipPlan $plan,
        string $billingCycle,
        ?int $days,
        User $admin,
    ): MembershipSubscription {
        if (! MembershipPlan::isValidCycle($billingCycle)) {
            throw ValidationException::withMessages([
                'billing_cycle' => ['Choose monthly or yearly billing.'],
            ]);
        }

        $periodDays = $days !== null && $days > 0
            ? $days
            : $plan->durationForCycle($billingCycle);

        return DB::transaction(function () use ($user, $plan, $billingCycle, $periodDays, $admin): MembershipSubscription {
            $current = $this->current($user);

            if ($current !== null) {
                $current->forceFill([
                    'status' => MembershipSubscription::STATUS_CANCELLED,
                    'cancelled_at' => now(),
                    'ends_at' => now(),
                    'auto_renew' => false,
                ])->save();
            }

            $startsAt = now();
            $endsAt = $startsAt->copy()->addDays($periodDays);

            $subscription = MembershipSubscription::query()->create([
                'user_id' => $user->id,
                'membership_plan_id' => $plan->id,
                'status' => MembershipSubscription::STATUS_ACTIVE,
                'billing_cycle' => $billingCycle,
                'period_days' => $periodDays,
                'price_paid' => 0,
                'base_price' => 0,
                'discount_amount' => 0,
                'currency' => $plan->currency,
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'auto_renew' => false,
                'is_comped' => true,
                'granted_by_id' => $admin->id,
                'switched_from_plan_id' => $current?->membership_plan_id,
            ]);

            $this->notifications->notify(
                $user,
                'membership.granted',
                $plan->name.' membership granted',
                'An administrator gave you '.$plan->name.' until '.$endsAt->toFormattedDateString().'.',
                [
                    'membership_subscription_id' => $subscription->id,
                    'granted_by' => $admin->id,
                ],
            );

            return $subscription->refresh()->load('plan');
        });
    }

    public function extend(MembershipSubscription $subscription, int $days): MembershipSubscription
    {
        if ($days < 1 || $days > 3650) {
            throw ValidationException::withMessages([
                'days' => ['Enter between 1 and 3650 days.'],
            ]);
        }

        $base = $subscription->ends_at !== null && $subscription->ends_at->isFuture()
            ? $subscription->ends_at->copy()
            : now();
        $endsAt = $base->addDays($days);

        $subscription->forceFill([
            'status' => MembershipSubscription::STATUS_ACTIVE,
            'ends_at' => $endsAt,
            'cancelled_at' => null,
            'grace_ends_at' => null,
            'expiry_reminder_stage' => 0,
        ])->save();

        $this->notifications->notify(
            $subscription->user_id,
            'membership.extended',
            'Membership extended',
            'Your membership is now active until '.$endsAt->toFormattedDateString().'.',
            ['membership_subscription_id' => $subscription->id, 'days' => $days],
        );

        return $subscription->refresh()->load('plan');
    }

    public function forceExpire(MembershipSubscription $subscription): MembershipSubscription
    {
        $subscription->forceFill([
            'status' => MembershipSubscription::STATUS_EXPIRED,
            'ends_at' => now(),
            'auto_renew' => false,
            'grace_ends_at' => null,
        ])->save();

        $this->notifications->notify(
            $subscription->user_id,
            'membership.expired',
            'Membership expired',
            'Your '.($subscription->plan?->name ?? 'membership').' plan has ended.',
            ['membership_subscription_id' => $subscription->id],
        );

        return $subscription->refresh()->load('plan');
    }

    public function refund(
        MembershipSubscription $subscription,
        User $admin,
        ?string $reason = null,
    ): MembershipSubscription {
        $refunded = DB::transaction(function () use ($subscription, $admin): MembershipSubscription {
            /** @var MembershipSubscription $locked */
            $locked = MembershipSubscription::query()
                ->whereKey($subscription->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->isRefunded()) {
                throw ValidationException::withMessages([
                    'subscription' => ['This subscription has already been refunded.'],
                ]);
            }

            $locked->loadMissing(['user', 'plan']);

            // The proration credit was already paid back to the wallet when
            // the member switched plans, so it must not be refunded twice.
            $refundAmount = max(0, (int) $locked->price_paid - (int) $locked->proration_credit);

            if ($locked->user !== null && $refundAmount > 0) {
                $this->wallets->credit(
                    $locked->user,
                    $refundAmount,
                    WalletTransaction::REASON_MEMBERSHIP_REFUND,
                    $locked,
                    'Refund: '.($locked->plan?->name ?? 'membership'),
                    ['membership_plan_id' => $locked->membership_plan_id],
                );

                $this->loyalty->reverseSpend(
                    $locked->user,
                    LoyaltyTransaction::SOURCE_MEMBERSHIP,
                    (int) $locked->id,
                    'Membership refunded: '.($locked->plan?->name ?? 'plan'),
                );

                $this->loyalty->reverseSpend(
                    $locked->user,
                    LoyaltyTransaction::SOURCE_MEMBERSHIP_RENEWAL,
                    (int) $locked->id,
                    'Membership renewal refunded: '.($locked->plan?->name ?? 'plan'),
                );
            }

            $locked->forceFill([
                'status' => MembershipSubscription::STATUS_CANCELLED,
                'cancelled_at' => now(),
                'ends_at' => now(),
                'auto_renew' => false,
                'grace_ends_at' => null,
                'refunded_at' => now(),
                'refunded_by_id' => $admin->id,
            ])->save();

            return $locked;
        });

        $refunded->load(['user', 'plan']);

        $refundAmount = max(0, (int) $refunded->price_paid - (int) $refunded->proration_credit);

        $this->notifications->notify(
            $refunded->user_id,
            'membership.refunded',
            'Membership refunded',
            Money::format($refundAmount, $refunded->currency)
                .' was returned to your wallet for '.($refunded->plan?->name ?? 'your membership').'.'
                .($reason !== null && trim($reason) !== '' ? ' Reason: '.trim($reason) : ''),
            ['membership_subscription_id' => $refunded->id],
        );

        return $refunded;
    }

    public function expireOverdue(): int
    {
        return MembershipSubscription::query()
            ->where('status', MembershipSubscription::STATUS_ACTIVE)
            ->whereNotNull('ends_at')
            ->where('ends_at', '<=', now())
            ->where(fn ($query) => $query
                ->whereNull('grace_ends_at')
                ->orWhere('grace_ends_at', '<=', now()))
            ->update([
                'status' => MembershipSubscription::STATUS_EXPIRED,
                'auto_renew' => false,
            ]);
    }

    private function closeLapsedSubscriptions(User $user): void
    {
        MembershipSubscription::query()
            ->where('user_id', $user->id)
            ->where('status', MembershipSubscription::STATUS_ACTIVE)
            ->whereNotNull('ends_at')
            ->where('ends_at', '<=', now())
            ->where(fn ($query) => $query
                ->whereNull('grace_ends_at')
                ->orWhere('grace_ends_at', '<=', now()))
            ->update([
                'status' => MembershipSubscription::STATUS_EXPIRED,
                'auto_renew' => false,
            ]);
    }

    private function trialDaysFor(User $user, MembershipPlan $plan): int
    {
        if (! $plan->hasTrial()) {
            return 0;
        }

        $alreadySubscribed = MembershipSubscription::query()
            ->where('user_id', $user->id)
            ->exists();

        return $alreadySubscribed ? 0 : min(365, $plan->trialDays());
    }

    private function prorationCredit(?MembershipSubscription $current): int
    {
        if ($current === null
            || ! (bool) config('atutu.memberships.proration_enabled', true)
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

    private function handleRenewalFailure(MembershipSubscription $subscription, string $reason): void
    {
        $failures = (int) $subscription->renewal_failures + 1;
        $max = max(1, (int) config('atutu.memberships.max_renewal_failures', 3));
        $disabled = $failures >= $max;
        $graceDays = max(0, (int) config('atutu.memberships.grace_days', 3));

        $graceEndsAt = $subscription->grace_ends_at;
        if ($graceEndsAt === null && $graceDays > 0 && $subscription->ends_at !== null) {
            $graceEndsAt = $subscription->ends_at->copy()->addDays($graceDays);
        }

        $subscription->forceFill([
            'renewal_failures' => $failures,
            'auto_renew' => $disabled ? false : $subscription->auto_renew,
            'grace_ends_at' => $graceEndsAt,
        ])->save();

        $this->notifications->notify(
            $subscription->user_id,
            'membership.renewal_failed',
            'Auto-renewal failed',
            $reason.($disabled ? ' Auto-renew has been switched off.' : ' We will retry tomorrow.')
                .($graceDays > 0 ? ' Your benefits continue for '.$graceDays.' day'.($graceDays === 1 ? '' : 's').'.' : ''),
            [
                'membership_subscription_id' => $subscription->id,
                'attempt' => $failures,
            ],
        );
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
}
