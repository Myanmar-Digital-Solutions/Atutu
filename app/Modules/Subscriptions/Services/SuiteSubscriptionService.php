<?php

namespace App\Modules\Subscriptions\Services;

use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Subscriptions\Models\SuiteBillingInvoice;
use App\Modules\Subscriptions\Models\SuitePlan;
use App\Modules\Subscriptions\Models\SuiteSubscription;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Services\SequenceService;
use App\Modules\Suite\Support\BusinessSchema;
use App\Modules\Suite\Support\SuiteAvailability;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use App\Modules\Wallet\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Buying and keeping a Business Suite plan.
 *
 * The suite is a paid product, so this is the door every workspace comes through:
 * a plan is chosen, the wallet pays for it, and the subscription row that writing
 * produces is what `SuiteAvailability` later trades on. Nothing here widens a seat's
 * permissions — a plan says which apps the workspace may open, not what a person may
 * do inside one.
 *
 * Money settles through the wallet ledger like every other platform fee; the invoice
 * is the commercial document behind that movement, never a second place a balance is
 * counted.
 */
class SuiteSubscriptionService
{
    public function __construct(
        private readonly WalletService $wallets,
        private readonly PaymentService $payments,
        private readonly NotificationService $notifications,
        private readonly EntitlementService $entitlements,
        private readonly SequenceService $sequences,
    ) {}

    /**
     * The plans a workspace may buy, with the apps each one sells.
     *
     * @return list<array<string, mixed>>
     */
    public function plans(): array
    {
        return SuitePlan::query()
            ->with('features')
            ->where('is_active', true)
            ->orderBy('position')
            ->orderBy('id')
            ->get()
            ->map(fn (SuitePlan $plan): array => $this->planPayload($plan))
            ->values()
            ->all();
    }

    /**
     * The plan a workspace is paying for right now, which is what its seat cap and
     * the launcher's plan chip are read from.
     */
    public function licensedPlan(SuiteWorkspace $workspace): ?SuitePlan
    {
        return $this->entitlements->currentSubscription($workspace)?->plan;
    }

    /**
     * What the workspace is on right now, and what it can move to.
     *
     * @return array<string, mixed>
     */
    public function status(SuiteWorkspace $workspace, bool $withInvoices = true): array
    {
        $subscription = $this->entitlements->currentSubscription($workspace);
        $licensed = $subscription !== null && $subscription->isLicensed();

        $ends = $subscription?->current_period_end;

        return [
            'paywall' => SuiteAvailability::requiresPaidPlan(),
            'licensed' => $licensed,
            'open' => $licensed || ! SuiteAvailability::requiresPaidPlan(),
            'plan' => $subscription?->plan === null ? null : $this->planPayload($subscription->plan),
            'status' => $subscription?->status,
            'period_start' => $subscription?->current_period_start?->toIso8601String(),
            'period_end' => $ends?->toIso8601String(),
            'days_left' => $licensed && $ends !== null ? max(0, (int) now()->diffInDays($ends, false)) : null,
            'trial_ends_at' => $subscription?->trial_ends_at?->toIso8601String(),
            'price_paid' => $subscription === null ? null : (int) $subscription->price_paid,
            'currency' => $subscription?->currency ?? (string) config('atutu.suite.currency', 'MMK'),
            'plans' => $this->plans(),
            'invoices' => $withInvoices ? $this->invoices($workspace) : [],
        ];
    }

    /**
     * Buy a plan for a workspace with the payer's wallet.
     *
     * Switching plans closes whatever was running: a paid product does not stack two
     * licences, and the cheaper one kept alive would keep its apps open after the
     * workspace stopped paying for them.
     */
    public function subscribe(User $user, SuiteWorkspace $workspace, SuitePlan $plan): SuiteSubscription
    {
        $this->assertOnSale($plan);

        $current = $this->entitlements->currentSubscription($workspace);

        if ($current !== null && $current->isLicensed() && $current->suite_plan_id === $plan->id) {
            throw ValidationException::withMessages([
                'suite_plan_id' => ['This workspace is already on '.$plan->name.'. Renew it instead.'],
            ]);
        }

        $price = max(0, (int) $plan->price);
        [$start, $end] = $this->period($plan);

        $subscription = BusinessSchema::transaction(function () use ($user, $workspace, $plan, $price, $start, $end): SuiteSubscription {
            $this->closeCurrent($workspace);

            $subscription = SuiteSubscription::query()->create([
                'workspace_id' => $workspace->id,
                'suite_plan_id' => $plan->id,
                'status' => SuiteSubscription::STATUS_ACTIVE,
                'current_period_start' => $start,
                'current_period_end' => $end,
                'price_paid' => $price,
                'currency' => $plan->currency,
            ]);

            $payment = $price > 0 ? $this->charge($user, $subscription, $plan, $price) : null;

            $this->raise($workspace, $subscription, $plan, $start, $end, $payment, null);

            $this->notifications->notify(
                $user,
                'suite.plan_activated',
                $plan->name.' is open',
                'Your Business Suite plan runs until '.$end->toFormattedDateString().'.'
                    .($payment === null ? '' : ' '.Money::format($plan->price, $plan->currency).' was paid from your wallet.'),
                ['suite_subscription_id' => $subscription->id, 'workspace_id' => $workspace->id],
            );

            return $subscription;
        });

        return $subscription->refresh()->load(['plan.features', 'items']);
    }

    /**
     * Pay for one more period on whatever the workspace already holds.
     *
     * Renewing early stacks the days onto the period still running rather than
     * restarting it, so nobody pays twice for the same week.
     */
    public function renew(User $user, SuiteWorkspace $workspace, ?SuitePlan $plan = null): SuiteSubscription
    {
        $subscription = $this->entitlements->currentSubscription($workspace);

        if ($subscription === null) {
            throw ValidationException::withMessages([
                'suite_subscription' => ['This workspace has no plan to renew. Subscribe first.'],
            ]);
        }

        $plan ??= $subscription->plan;

        if ($plan === null) {
            throw ValidationException::withMessages([
                'suite_plan_id' => ['The plan this workspace is on is no longer in the catalogue.'],
            ]);
        }

        $this->assertOnSale($plan);

        $price = max(0, (int) $plan->price);
        $start = $subscription->withinPeriod() && $subscription->current_period_end !== null
            ? $subscription->current_period_end->copy()
            : now();
        $end = $this->periodEnd($plan, $start);

        BusinessSchema::transaction(function () use ($user, $workspace, $subscription, $plan, $price, $start, $end): void {
            $subscription->forceFill([
                'status' => SuiteSubscription::STATUS_ACTIVE,
                'current_period_start' => $start,
                'current_period_end' => $end,
                'price_paid' => (int) $subscription->price_paid + $price,
                'cancelled_at' => null,
            ])->save();

            $payment = $price > 0 ? $this->charge($user, $subscription, $plan, $price) : null;

            $this->raise($workspace, $subscription, $plan, $start, $end, $payment, 'Renewal');

            $this->notifications->notify(
                $user,
                'suite.plan_renewed',
                $plan->name.' renewed',
                'Your Business Suite plan runs until '.$end->toFormattedDateString().'.'
                    .($payment === null ? '' : ' '.Money::format($price, $plan->currency).' was paid from your wallet.'),
                ['suite_subscription_id' => $subscription->id, 'workspace_id' => $workspace->id],
            );
        });

        return $subscription->refresh()->load(['plan.features', 'items']);
    }

    /**
     * Stop paying for the suite.
     *
     * A paid product closes when it stops being paid for, so the period ends with the
     * cancellation instead of running out: the apps lock on the same request.
     */
    public function cancel(User $user, SuiteWorkspace $workspace): SuiteSubscription
    {
        $subscription = $this->entitlements->currentSubscription($workspace);

        if ($subscription === null) {
            throw ValidationException::withMessages([
                'suite_subscription' => ['This workspace has no plan to cancel.'],
            ]);
        }

        $subscription->forceFill([
            'status' => SuiteSubscription::STATUS_CANCELLED,
            'cancelled_at' => now(),
            'current_period_end' => now(),
        ])->save();

        $this->notifications->notify(
            $user,
            'suite.plan_cancelled',
            'Business Suite plan cancelled',
            ($subscription->plan?->name ?? 'The plan').' is closed from now on. Subscribe again whenever the workspace needs it.',
            ['suite_subscription_id' => $subscription->id, 'workspace_id' => $workspace->id],
        );

        return $subscription->refresh()->load(['plan.features', 'items']);
    }

    /**
     * Put a workspace on a plan without touching a wallet.
     *
     * This is the platform's own hand on the licence: a pilot, a waived fee, a sale
     * closed offline. The invoice is still raised so the commercial record exists,
     * and it stays unpaid because no money moved through Atutu.
     */
    public function grant(SuiteWorkspace $workspace, SuitePlan $plan, ?string $note = null): SuiteSubscription
    {
        [$start, $end] = $this->period($plan);

        $subscription = BusinessSchema::transaction(function () use ($workspace, $plan, $start, $end, $note): SuiteSubscription {
            $this->closeCurrent($workspace);

            $subscription = SuiteSubscription::query()->create([
                'workspace_id' => $workspace->id,
                'suite_plan_id' => $plan->id,
                'status' => SuiteSubscription::STATUS_ACTIVE,
                'current_period_start' => $start,
                'current_period_end' => $end,
                'price_paid' => 0,
                'currency' => $plan->currency,
            ]);

            $this->raise($workspace, $subscription, $plan, $start, $end, null, null, $note);

            return $subscription;
        });

        $owner = $workspace->owner;

        if ($owner !== null) {
            $this->notifications->notify(
                $owner,
                'suite.plan_activated',
                $plan->name.' is open',
                'The platform put '.($workspace->name ?: 'your workspace').' on the '.$plan->name.' plan until '
                    .$end->toFormattedDateString().'.',
                ['suite_subscription_id' => $subscription->id, 'workspace_id' => $workspace->id],
            );
        }

        return $subscription->refresh()->load(['plan.features', 'items']);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function invoices(SuiteWorkspace $workspace, int $limit = 6): array
    {
        return SuiteBillingInvoice::query()
            ->where('workspace_id', $workspace->id)
            ->latest('id')
            ->limit(max(1, $limit))
            ->get()
            ->map(fn (SuiteBillingInvoice $invoice): array => [
                'id' => (int) $invoice->id,
                'number' => $invoice->number,
                'status' => $invoice->status,
                'total' => (int) $invoice->total,
                'amount_paid' => (int) $invoice->amount_paid,
                'currency' => $invoice->currency,
                'issue_date' => $invoice->issue_date?->toDateString(),
                'period_end' => $invoice->period_end?->toDateString(),
            ])
            ->all();
    }

    private function charge(User $user, SuiteSubscription $subscription, SuitePlan $plan, int $price): Payment
    {
        $this->wallets->debit(
            $user,
            $price,
            WalletTransaction::REASON_SUITE_PLAN,
            $subscription,
            'Business Suite plan: '.$plan->name,
            ['suite_plan_id' => $plan->id, 'workspace_id' => $subscription->workspace_id],
        );

        $payment = $this->payments->recordWalletCharge(
            $user,
            $price,
            'Business Suite plan '.$plan->name,
            $subscription,
            ['purpose' => 'suite_plan', 'suite_plan_id' => $plan->id, 'workspace_id' => $subscription->workspace_id],
        );

        $subscription->forceFill(['payment_id' => $payment->id])->save();

        return $payment;
    }

    private function raise(
        SuiteWorkspace $workspace,
        SuiteSubscription $subscription,
        SuitePlan $plan,
        Carbon $start,
        Carbon $end,
        ?Payment $payment,
        ?string $prefix,
        ?string $note = null,
    ): SuiteBillingInvoice {
        $total = $payment === null ? max(0, (int) $plan->price) : (int) $payment->amount;

        $invoice = SuiteBillingInvoice::query()->create([
            'workspace_id' => $workspace->id,
            'subscription_id' => $subscription->id,
            'number' => 'BIL-'.$workspace->id.'-'.str_pad((string) $this->sequences->allocate($workspace, 'billing'), 4, '0', STR_PAD_LEFT),
            'status' => $payment === null ? SuiteBillingInvoice::STATUS_ISSUED : SuiteBillingInvoice::STATUS_PAID,
            'period_start' => $start->toDateString(),
            'period_end' => $end->toDateString(),
            'issue_date' => now()->toDateString(),
            'due_date' => $end->toDateString(),
            'currency' => $plan->currency,
            'subtotal' => $total,
            'tax_total' => 0,
            'total' => $total,
            'amount_paid' => $payment === null ? 0 : $total,
            'paid_at' => $payment?->paid_at,
            'payment_id' => $payment?->id,
            'notes' => $note ?? ($prefix === null ? null : $prefix.' of the '.$plan->name.' plan'),
        ]);

        $invoice->items()->create([
            'description' => trim(($prefix === null ? '' : $prefix.' ').$plan->name.' — '.ucfirst($plan->billing_period)),
            'quantity' => 1,
            'unit_price' => $total,
            'amount' => $total,
        ]);

        return $invoice;
    }

    /**
     * @return array{0: Carbon, 1: Carbon}
     */
    private function period(SuitePlan $plan): array
    {
        $start = now();

        return [$start, $this->periodEnd($plan, $start)];
    }

    private function periodEnd(SuitePlan $plan, Carbon $start): Carbon
    {
        return match ($plan->billing_period) {
            SuitePlan::PERIOD_QUARTERLY => $start->copy()->addMonths(3),
            SuitePlan::PERIOD_YEARLY => $start->copy()->addYear(),
            default => $start->copy()->addMonth(),
        };
    }

    private function closeCurrent(SuiteWorkspace $workspace): void
    {
        SuiteSubscription::query()
            ->where('workspace_id', $workspace->id)
            ->whereIn('status', [
                SuiteSubscription::STATUS_ACTIVE,
                SuiteSubscription::STATUS_TRIALING,
                SuiteSubscription::STATUS_PAST_DUE,
            ])
            ->update([
                'status' => SuiteSubscription::STATUS_CANCELLED,
                'cancelled_at' => now(),
                'current_period_end' => now(),
                'updated_at' => now(),
            ]);
    }

    private function assertOnSale(SuitePlan $plan): void
    {
        if (! $plan->is_active || ! $plan->is_public) {
            throw ValidationException::withMessages([
                'suite_plan_id' => ['This plan is not available.'],
            ]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function planPayload(SuitePlan $plan): array
    {
        $plan->loadMissing('features');

        return [
            'id' => (int) $plan->id,
            'slug' => $plan->slug,
            'name' => $plan->name,
            'description' => $plan->description,
            'price' => (int) $plan->price,
            'currency' => $plan->currency,
            'billing_period' => $plan->billing_period,
            'seat_limit' => $plan->seat_limit === null ? null : (int) $plan->seat_limit,
            'is_public' => (bool) $plan->is_public,
            'apps' => $plan->features->pluck('app')->unique()->values()->all(),
        ];
    }
}
