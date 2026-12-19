<?php

namespace App\Modules\Cloud\Services;

use App\Modules\Cloud\Models\CloudFile;
use App\Modules\Cloud\Models\CloudPlan;
use App\Modules\Cloud\Models\CloudSubscription;
use App\Modules\Cloud\Models\CloudUsage;
use App\Modules\Cloud\Support\CloudBytes;
use App\Modules\Cloud\Support\CloudStorage;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use App\Modules\Wallet\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Who may hold how much, what they hold now, and what happens when the two disagree.
 *
 * The allowance is a floor plus rented space: `free_gb` every member stands on, and
 * every current subscription row's gigabytes stacked on top. Stacking is the point —
 * buying more disk does not cancel the disk already in use, and a member who buys 1 GB
 * today and 4 GB tomorrow pays for five, not for a replacement plan.
 *
 * Money moves through the wallet ledger like every other paid platform product, and
 * the Payment row is the mirror, never a second balance.
 *
 * Being over allowance is a state with a shape, not a boolean. Writes stop the moment
 * it happens; what happens to the bytes that are already there is the deployment's
 * `over_quota` policy, and the anchor for any grace period is `cloud_usage.over_since`
 * — the date the member was first told — rather than a subscription expiry that a
 * lowered free tier would leave undefined.
 */
class CloudQuotaService
{
    public const GB = 1073741824;

    public const POLICY_LOCK = 'lock';

    public const POLICY_GRACE = 'grace';

    public const POLICY_TRIM = 'trim';

    public function __construct(
        private readonly WalletService $wallets,
        private readonly PaymentService $payments,
        private readonly NotificationService $notifications,
        private readonly CloudMeterService $meter,
        private readonly CloudStorage $storage,
    ) {}

    public function enabled(): bool
    {
        return (bool) config('atutu.cloud.enabled', true);
    }

    public function currency(): string
    {
        return (string) config('atutu.cloud.currency', config('atutu.wallet.currency', 'ATT'));
    }

    public function freeGb(): int
    {
        return max(0, (int) config('atutu.cloud.free_gb', 1));
    }

    public function ratePerGb(): int
    {
        return max(0, (int) config('atutu.cloud.price_per_gb_monthly', 6000));
    }

    /**
     * A tier plan is priced by its row; a linear buy is priced by the rate. The
     * yearly figure is twelve monthly rates less `yearly_discount_pct`, which is zero
     * until an operator decides a discount is worth giving.
     *
     * @return array{gb: int, base_price: int, price: int, discount: int, cycle: string, months: int}
     */
    public function quote(int $gb, string $cycle = CloudPlan::CYCLE_MONTHLY, ?CloudPlan $plan = null): array
    {
        $cycle = CloudPlan::isValidCycle($cycle) ? $cycle : CloudPlan::CYCLE_MONTHLY;
        $months = $cycle === CloudPlan::CYCLE_YEARLY ? 12 : 1;
        $gb = $this->clampGb($gb);

        if ($plan !== null) {
            $base = max(0, (int) $plan->price_monthly) * $months;
            $price = $plan->priceForCycle($cycle);
            $gb = max(1, (int) $plan->gigabytes);
        } else {
            $base = $this->ratePerGb() * $gb * $months;
            $discountPct = $cycle === CloudPlan::CYCLE_YEARLY
                ? max(0, min(90, (int) config('atutu.cloud.yearly_discount_pct', 0)))
                : 0;
            $price = (int) floor($base * (100 - $discountPct) / 100);
        }

        return [
            'gb' => $gb,
            'cycle' => $cycle,
            'months' => $months,
            'base_price' => $base,
            'price' => max(0, $price),
            'discount' => max(0, $base - max(0, $price)),
        ];
    }

    public function clampGb(int $gb): int
    {
        $min = max(1, (int) config('atutu.cloud.min_gb', 1));
        $max = max($min, (int) config('atutu.cloud.max_gb', 100));

        return max($min, min($max, $gb));
    }

    /**
     * The gigabytes a member is paying for right now, across every live window.
     */
    public function purchasedGb(User $user): int
    {
        $sum = 0;

        foreach ($this->activeSubscriptions($user) as $subscription) {
            $sum += max(0, (int) $subscription->gigabytes);
        }

        return $sum;
    }

    /**
     * @return list<CloudSubscription>
     */
    public function activeSubscriptions(User $user): array
    {
        if (! $this->hasSubscriptions()) {
            return [];
        }

        return CloudSubscription::query()
            ->with('plan')
            ->where('user_id', $user->id)
            ->current()
            ->orderBy('id')
            ->get()
            ->all();
    }

    public function allowanceBytes(User $user): int
    {
        return ($this->freeGb() + $this->purchasedGb($user)) * self::GB;
    }

    /**
     * What the locker itself may still occupy once the other metered sources have
     * taken their share. A member whose messages fill the allowance has an empty
     * locker budget, and that is the honest reading of a deployment that meters chat.
     */
    public function lockerBudget(User $user, ?CloudUsage $usage = null): int
    {
        $usage ??= $this->meter->reading($user);
        $outside = max(0, (int) $usage->metered_bytes - (int) $usage->locker_bytes);

        return max(0, $this->allowanceBytes($user) - $outside);
    }

    /**
     * The storage screen's whole payload: what is held, what is paid for, what is left,
     * and whether writes are currently allowed.
     *
     * @return array<string, mixed>
     */
    public function overview(User $user, bool $force = false): array
    {
        $allowance = $this->allowanceBytes($user);
        $usage = $this->meter->reading($user, $force, $allowance);
        $used = (int) $usage->metered_bytes;
        $policy = $this->policy();
        $over = $used > $allowance;
        $graceLeft = $this->graceDaysLeft($usage, $policy);

        return [
            'enabled' => $this->enabled(),
            'currency' => $this->currency(),
            'free_gb' => $this->freeGb(),
            'rate_per_gb' => $this->ratePerGb(),
            'allowance_bytes' => $allowance,
            'used_bytes' => $used,
            'free_bytes' => max(0, $allowance - $used),
            'over_bytes' => max(0, $used - $allowance),
            'locker_bytes' => (int) $usage->locker_bytes,
            'locker_budget_bytes' => $this->lockerBudget($user, $usage),
            'sources' => $usage->breakdown(),
            'meter_complete' => (bool) $usage->is_complete,
            'purchased_gb' => $this->purchasedGb($user),
            'file_count' => CloudFile::query()->where('user_id', $user->id)
                ->whereIn('status', CloudFile::COUNTED_STATUSES)->count(),
            'max_files' => max(1, (int) config('atutu.cloud.max_files', 20000)),
            'max_file_bytes' => max(1, (int) config('atutu.cloud.max_file_bytes', 256 * 1024 * 1024)),
            'over' => $over,
            'blocked' => $over,
            'policy' => $policy,
            'grace_days_left' => $graceLeft,
            'over_since' => $usage->over_since?->toIso8601String(),
            'subscriptions' => array_map(
                fn (CloudSubscription $s): array => $this->subscriptionPayload($s),
                CloudSubscription::query()->where('user_id', $user->id)
                    ->with('plan')->latest('id')->limit(8)->get()->all(),
            ),
            'plans' => $this->plans(),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function plans(): array
    {
        if (! $this->hasSubscriptions()) {
            return [];
        }

        return CloudPlan::query()->onSale()->orderBy('position')->orderBy('id')->get()
            ->map(function (CloudPlan $plan): array {
                $monthly = $this->quote((int) $plan->gigabytes, CloudPlan::CYCLE_MONTHLY, $plan);
                $linear = $this->quote((int) $plan->gigabytes, CloudPlan::CYCLE_MONTHLY);

                return [
                    'id' => (int) $plan->id,
                    'slug' => $plan->slug,
                    'name' => $plan->name,
                    'description' => $plan->description,
                    'gigabytes' => (int) $plan->gigabytes,
                    'badge' => $plan->badge,
                    'currency' => $plan->currency,
                    'price_monthly' => $monthly['price'],
                    'price_yearly' => $plan->offersCycle(CloudPlan::CYCLE_YEARLY)
                        ? $this->quote((int) $plan->gigabytes, CloudPlan::CYCLE_YEARLY, $plan)['price']
                        : null,
                    // Lets a member see whether a pack is cheaper than the same space
                    // bought by the gigabyte, which is the only claim a pack has to make.
                    'linear_monthly' => $linear['price'],
                ];
            })
            ->all();
    }

    /**
     * Refuse a write that would take the member past what they pay for. Every message
     * here names the number and the way out, because "quota exceeded" with no figure is
     * how a support ticket starts.
     */
    public function assertRoom(User $user, int $bytes, ?CloudFile $replacing = null): void
    {
        if (! $this->enabled()) {
            throw ValidationException::withMessages([
                'cloud' => ['Cloud storage is switched off on this platform.'],
            ]);
        }

        $ceiling = max(1, (int) config('atutu.cloud.max_file_bytes', 256 * 1024 * 1024));

        if ($bytes > $ceiling) {
            throw ValidationException::withMessages([
                'file' => ['One file may be up to '.CloudBytes::format($ceiling).'. This one is '
                    .CloudBytes::format($bytes).'.'],
            ]);
        }

        $limit = max(1, (int) config('atutu.cloud.max_files', 20000));
        $held = CloudFile::query()->where('user_id', $user->id)
            ->whereIn('status', CloudFile::COUNTED_STATUSES)->count();

        if ($replacing === null && $held >= $limit) {
            throw ValidationException::withMessages([
                'cloud' => ['Your locker holds '.$limit.' file'.($limit === 1 ? '' : 's')
                    .'. Empty the trash or remove some to add another.'],
            ]);
        }

        $free = $this->roomLeft($user, $replacing);

        if ($bytes > $free) {
            $short = $bytes - $free;
            $gb = $this->clampGb((int) ceil($short / self::GB));
            $price = $this->quote($gb)['price'];

            throw ValidationException::withMessages([
                'cloud' => ['You have '.number_format(max(0, $free) / (1024 * 1024), 1).
                    ' MB of your '.round($this->allowanceBytes($user) / self::GB, 1).
                    ' GB left. Buying '.$gb.' GB costs '.Money::format($price, $this->currency()).' a month.'],
            ]);
        }
    }

    /**
     * How many more locker bytes the allowance still has room for, after whatever is
     * held outside the locker. A client that wants to grey out a button asks this; the
     * gate that refuses a write asks `assertRoom`, because only the refusal has to say
     * what the space costs.
     */
    public function roomLeft(User $user, ?CloudFile $replacing = null): int
    {
        $budget = $this->lockerBudget($user);
        $already = $replacing?->occupies() ?? 0;

        return max(0, $budget - max(0, $this->meter->lockerBytes($user) - $already));
    }

    public function fits(User $user, int $bytes, ?CloudFile $replacing = null): bool
    {
        return $bytes <= $this->roomLeft($user, $replacing);
    }

    /**
     * Buy gigabytes for a window, paid from the wallet.
     */
    public function buy(
        User $user,
        int $gb,
        string $cycle = CloudPlan::CYCLE_MONTHLY,
        ?CloudPlan $plan = null,
        ?bool $autoRenew = null,
    ): CloudSubscription {
        if ($plan !== null && (! $plan->is_active || ! $plan->offersCycle($cycle))) {
            throw ValidationException::withMessages([
                'cloud_plan_id' => ['That storage pack is not available for this billing period.'],
            ]);
        }

        $autoRenew ??= (bool) config('atutu.cloud.billing.auto_renew_default', true);
        $quote = $this->quote($gb, $cycle, $plan);
        $days = $plan?->durationForCycle($cycle)
            ?? ($cycle === CloudPlan::CYCLE_YEARLY
                ? max(1, (int) config('atutu.cloud.billing.yearly_period_days', 365))
                : max(1, (int) config('atutu.cloud.billing.period_days', 30)));

        $subscription = DB::transaction(function () use ($user, $quote, $cycle, $plan, $days, $autoRenew): CloudSubscription {
            // Anchor lock on the user row: two taps on the buy button must not both
            // debit for the same gigabytes.
            User::query()->whereKey($user->id)->lockForUpdate()->first();

            $starts = now();
            $subscription = CloudSubscription::query()->create([
                'user_id' => $user->id,
                'cloud_plan_id' => $plan?->id,
                'gigabytes' => $quote['gb'],
                'billing_cycle' => $cycle,
                'period_days' => $days,
                'price_paid' => $quote['price'],
                'base_price' => $quote['base_price'],
                'discount_amount' => $quote['discount'],
                'currency' => $plan?->currency ?? $this->currency(),
                'status' => CloudSubscription::STATUS_ACTIVE,
                'starts_at' => $starts,
                'ends_at' => $starts->copy()->addDays($days),
                'auto_renew' => $autoRenew,
            ]);

            if ($quote['price'] > 0) {
                $this->charge($user, $subscription, $quote, 'Cloud storage: '.$quote['gb'].' GB');
            }

            $this->notifications->notify(
                $user,
                'cloud.activated',
                $quote['gb'].' GB added to your locker',
                'Your locker now holds '.($this->freeGb() + $this->purchasedGb($user)).' GB, paid through '
                    .$subscription->ends_at->toFormattedDateString().'.'
                    .($quote['price'] > 0 ? ' '.Money::format($quote['price'], $subscription->currency).' was taken from your wallet.' : '')
                    .($autoRenew ? ' It renews automatically.' : ' It will not renew on its own.'),
                ['cloud_subscription_id' => (int) $subscription->id, 'gb' => $quote['gb']],
            );

            return $subscription;
        });

        // The allowance moved under this member, so the policy runs now rather than at the
        // next hourly pass: a purchase that clears the debt unlocks what a pass marked,
        // and one that does not restates the debt against the new figure.
        $this->applyPolicy($user);

        return $subscription;
    }

    /**
     * Pay for one more window on a row the member already holds.
     *
     * Extending from the current end rather than from today means a member who renews
     * a week early is not quietly billed for a week of disk twice.
     */
    public function renew(User $user, CloudSubscription $subscription): CloudSubscription
    {
        $cycle = $subscription->billing_cycle ?: CloudPlan::CYCLE_MONTHLY;
        $quote = $this->quote((int) $subscription->gigabytes, $cycle, $subscription->plan);

        $subscription = DB::transaction(function () use ($user, $subscription, $quote, $cycle): CloudSubscription {
            /** @var CloudSubscription $locked */
            $locked = CloudSubscription::query()->lockForUpdate()->findOrFail($subscription->getKey());
            $subscription = $locked;

            $base = $subscription->ends_at !== null && $subscription->ends_at->isFuture()
                ? $subscription->ends_at->copy()
                : now();
            $ends = $base->copy()->addDays(max(1, (int) $subscription->period_days));

            if ($quote['price'] > 0) {
                $this->charge($user, $subscription, $quote, 'Cloud storage renewal: '.$quote['gb'].' GB', true);
            }

            $subscription->forceFill([
                'status' => CloudSubscription::STATUS_ACTIVE,
                'billing_cycle' => $cycle,
                'price_paid' => $quote['price'],
                'base_price' => $quote['base_price'],
                'discount_amount' => $quote['discount'],
                'starts_at' => $subscription->starts_at ?? now(),
                'ends_at' => $ends,
                'grace_ends_at' => null,
                'renewal_count' => (int) $subscription->renewal_count + 1,
                'renewal_failures' => 0,
                'expiry_reminder_stage' => 0,
                'auto_renew' => true,
                'cancelled_at' => null,
                'renewed_at' => now(),
            ])->save();

            $this->notifications->notify(
                $user,
                'cloud.renewed',
                $quote['gb'].' GB renewed',
                'Your extra storage runs until '.$ends->toFormattedDateString().'.'
                    .($quote['price'] > 0 ? ' '.Money::format($quote['price'], $subscription->currency).' was paid.' : ''),
                ['cloud_subscription_id' => (int) $subscription->id],
            );

            return $subscription;
        });

        // Renewing a lapsed window puts its gigabytes back into the allowance, so the
        // policy runs here too: the marks a lapse left behind come off with it.
        $this->applyPolicy($user);

        return $subscription;
    }

    /**
     * Stop paying for a window without taking the disk away mid-period.
     */
    public function cancel(User $user, CloudSubscription $subscription): CloudSubscription
    {
        if ($subscription->user_id !== $user->id) {
            abort(404, 'No such storage purchase.');
        }

        $subscription->forceFill(['auto_renew' => false, 'cancelled_at' => now()])->save();

        $this->notifications->notify(
            $user,
            'cloud.cancelled',
            $subscription->gigabytes.' GB will end',
            'Your extra storage stays until '.($subscription->ends_at?->toFormattedDateString() ?? 'the end of the period')
                .'. Files above the free allowance become read-only after that.',
            ['cloud_subscription_id' => (int) $subscription->id],
        );

        return $subscription->refresh();
    }

    public function setAutoRenew(User $user, CloudSubscription $subscription, bool $autoRenew): CloudSubscription
    {
        if ($subscription->user_id !== $user->id) {
            abort(404, 'No such storage purchase.');
        }

        $subscription->forceFill([
            'auto_renew' => $autoRenew,
            'cancelled_at' => $autoRenew ? null : ($subscription->cancelled_at ?? now()),
            'renewal_failures' => $autoRenew ? 0 : $subscription->renewal_failures,
        ])->save();

        return $subscription->refresh();
    }

    /**
     * Give space without touching a wallet, for a pilot or a waived fee. The row still
     * exists so the member's allowance is explainable from data rather than memory.
     */
    public function grant(User $user, int $gb, int $days, User $admin): CloudSubscription
    {
        $gb = $this->clampGb($gb);
        $ends = now()->addDays(max(1, min(3650, $days)));

        $subscription = CloudSubscription::query()->create([
            'user_id' => $user->id,
            'gigabytes' => $gb,
            'billing_cycle' => CloudPlan::CYCLE_MONTHLY,
            'period_days' => max(1, min(3650, $days)),
            'price_paid' => 0,
            'base_price' => 0,
            'discount_amount' => 0,
            'currency' => $this->currency(),
            'status' => CloudSubscription::STATUS_ACTIVE,
            'starts_at' => now(),
            'ends_at' => $ends,
            'auto_renew' => false,
            'is_comped' => true,
            'granted_by_id' => $admin->id,
        ]);

        $this->notifications->notify(
            $user,
            'cloud.granted',
            $gb.' GB added to your locker',
            'The platform gave you '.$gb.' GB of extra cloud storage until '.$ends->toFormattedDateString().'.',
            ['cloud_subscription_id' => (int) $subscription->id, 'granted_by' => (int) $admin->id],
        );

        // A grant raises the allowance the same way a purchase does.
        $this->applyPolicy($user);

        return $subscription;
    }

    /**
     * Take a window back now and pay the unused part of it home.
     *
     * The credit is a straight pro-rata of whole days left, which is the figure a
     * member can check with a calendar. Rounding goes toward the platform so the
     * refund cannot exceed what was charged.
     */
    public function refund(CloudSubscription $subscription, User $admin, ?string $reason = null): CloudSubscription
    {
        $credit = 0;
        $user = $subscription->user;

        $refunded = DB::transaction(function () use ($subscription, $admin, &$credit): CloudSubscription {
            /** @var CloudSubscription $locked */
            $locked = CloudSubscription::query()->lockForUpdate()->findOrFail($subscription->getKey());

            if ($locked->isRefunded()) {
                throw ValidationException::withMessages([
                    'cloud_subscription' => ['This storage purchase has already been refunded.'],
                ]);
            }

            $credit = $this->unusedValue($locked);
            $owner = $locked->user;

            if ($credit > 0 && $owner !== null) {
                $this->wallets->credit(
                    $owner,
                    $credit,
                    WalletTransaction::REASON_CLOUD_STORAGE_REFUND,
                    $locked,
                    'Refund: '.$locked->gigabytes.' GB of cloud storage',
                    ['cloud_subscription_id' => (int) $locked->id],
                );
            }

            $locked->forceFill([
                'status' => CloudSubscription::STATUS_CANCELLED,
                'auto_renew' => false,
                'ends_at' => now(),
                'grace_ends_at' => null,
                'cancelled_at' => now(),
                'refunded_at' => now(),
                'refunded_by_id' => $admin->id,
            ])->save();

            return $locked;
        });

        $user ??= $refunded->user;

        if ($user !== null) {
            $this->notifications->notify(
                $user,
                'cloud.refunded',
                'Storage purchase refunded',
                ($credit > 0
                    ? Money::format($credit, $refunded->currency).' was returned to your wallet for the unused '
                        .$refunded->gigabytes.' GB.'
                    : 'The unused time on your '.$refunded->gigabytes.' GB was cancelled; nothing was owed.')
                    .($reason !== null && trim($reason) !== '' ? ' Reason: '.trim($reason) : ''),
                ['cloud_subscription_id' => (int) $refunded->id, 'refunded_amount' => $credit],
            );

            // The refunded gigabytes leave the allowance, so the policy sees the smaller
            // figure immediately instead of at the next hourly pass.
            $this->applyPolicy($user);
        }

        return $refunded->refresh()->load('plan');
    }

    /**
     * @return array{renewed: int, failed: int}
     */
    public function renewDue(): array
    {
        $renewed = 0;
        $failed = 0;

        if (! $this->hasSubscriptions()) {
            return ['renewed' => 0, 'failed' => 0];
        }

        $rows = CloudSubscription::query()
            ->with(['plan', 'user'])
            ->where('status', CloudSubscription::STATUS_ACTIVE)
            ->where('auto_renew', true)
            ->whereNull('cancelled_at')
            ->whereNotNull('ends_at')
            ->where('ends_at', '<=', now()->addDays(max(1, (int) config('atutu.cloud.billing.renewal_ahead_days', 3))))
            ->orderBy('ends_at')
            ->limit(200)
            ->get();

        foreach ($rows as $subscription) {
            $user = $subscription->user;

            if ($user === null) {
                continue;
            }

            try {
                $this->renew($user, $subscription);
                $renewed++;
            } catch (\Throwable $exception) {
                $failed++;
                $this->handleRenewalFailure($subscription, $exception->getMessage());
            }
        }

        return ['renewed' => $renewed, 'failed' => $failed];
    }

    public function expireOverdue(): int
    {
        if (! $this->hasSubscriptions()) {
            return 0;
        }

        return CloudSubscription::query()
            ->where('status', CloudSubscription::STATUS_ACTIVE)
            ->whereNotNull('ends_at')
            ->where('ends_at', '<=', now())
            ->where(fn ($query) => $query
                ->whereNull('grace_ends_at')
                ->orWhere('grace_ends_at', '<=', now()))
            ->update([
                'status' => CloudSubscription::STATUS_EXPIRED,
                'auto_renew' => false,
                'updated_at' => now(),
            ]);
    }

    public function sendReminders(): int
    {
        if (! $this->hasSubscriptions()) {
            return 0;
        }

        $thresholds = collect((array) config('atutu.cloud.billing.expiry_reminder_days', [7, 3, 1]))
            ->map(fn ($days) => (int) $days)
            ->filter(fn (int $days) => $days > 0)
            ->unique()
            ->sortDesc()
            ->values();

        $sent = 0;

        $rows = CloudSubscription::query()
            ->with(['plan', 'user'])
            ->where('status', CloudSubscription::STATUS_ACTIVE)
            ->whereNotNull('ends_at')
            ->where('ends_at', '>', now())
            ->orderBy('ends_at')
            ->limit(500)
            ->get();

        foreach ($rows as $subscription) {
            $user = $subscription->user;

            if ($user === null) {
                continue;
            }

            $days = $subscription->daysRemaining();
            $stage = 0;

            foreach ($thresholds as $index => $threshold) {
                if ($days <= (int) $threshold) {
                    $stage = $index + 1;
                }
            }

            if ($stage === 0 || $stage <= (int) $subscription->expiry_reminder_stage) {
                continue;
            }

            $this->notifications->notify(
                $user,
                'cloud.expiring',
                $subscription->gigabytes.' GB of storage ends in '.$days.' day'.($days === 1 ? '' : 's'),
                $subscription->auto_renew
                    ? 'It renews from your wallet before it ends. Keep your locker under '
                        .($this->freeGb() + $this->purchasedGb($user) - (int) $subscription->gigabytes)
                        .' GB if you turn that off.'
                    : 'Auto-renew is off. After '.$subscription->ends_at->toFormattedDateString().' anything above '
                        .$this->freeGb().' GB becomes read-only.',
                ['cloud_subscription_id' => (int) $subscription->id, 'days_remaining' => $days],
            );

            $subscription->forceFill(['expiry_reminder_stage' => $stage])->save();
            $sent++;
        }

        return $sent;
    }

    /*
     * ---------------------------------------------------------------- policy
     */

    public function policy(): string
    {
        $policy = strtolower(trim((string) config('atutu.cloud.over_quota.policy', self::POLICY_GRACE)));

        return in_array($policy, [self::POLICY_LOCK, self::POLICY_GRACE, self::POLICY_TRIM], true)
            ? $policy
            : self::POLICY_GRACE;
    }

    /**
     * Bring a member's locker into line with what they pay for.
     *
     * Under allowance, anything the last pass locked is released. Over it, writes are
     * blocked immediately — nobody adds to a debt — and the bytes already there follow
     * the policy: marked as next to go while they stay readable, kept readable for a
     * grace window and then trimmed, or trimmed now. A trim that brings the locker back
     * inside its budget releases the marks too, favourites a pass spared included.
     *
     * @return array{over: bool, blocked: bool, locked: int, unlocked: int, purged: int, freed: int}
     */
    public function applyPolicy(User $user): array
    {
        $allowance = $this->allowanceBytes($user);
        $usage = $this->meter->refresh($user, $allowance);
        $used = (int) $usage->metered_bytes;
        $over = $used > $allowance;
        $policy = $this->policy();

        if (! $over) {
            $usage->forceFill(['over_since' => null, 'enforced_at' => null])->save();

            return [
                'over' => false,
                'blocked' => false,
                'locked' => 0,
                'unlocked' => $this->releaseLocked($user),
                'purged' => 0,
                'freed' => 0,
            ];
        }

        $usage->forceFill(['over_since' => $usage->over_since ?? now()])->save();

        $trimNow = $policy === self::POLICY_TRIM
            || ($policy === self::POLICY_GRACE && $this->graceElapsed($usage));

        if (! $trimNow) {
            return [
                'over' => true,
                'blocked' => true,
                'locked' => $this->lockOverage($user, $this->lockerBudget($user, $usage)),
                'unlocked' => 0,
                'purged' => 0,
                'freed' => 0,
            ];
        }

        $trimmed = $this->trimTo($user, $this->lockerBudget($user, $usage));

        // A favourite a trim pass spared can still carry the mark from an earlier one,
        // and the locker now fits, so the mark is wrong.
        $trimmed['unlocked'] = $this->releaseLocked($user);

        $usage->forceFill(['enforced_at' => now()])->save();

        if ($trimmed['purged'] > 0) {
            $this->notifications->notify(
                $user,
                'cloud.trimmed',
                $trimmed['purged'].' file'.($trimmed['purged'] === 1 ? '' : 's').' removed to fit your storage',
                'Your storage purchase ended and the locker held more than '.round($allowance / self::GB, 1)
                    .' GB. '.number_format($trimmed['freed'] / (1024 * 1024), 1).' MB was removed, oldest first.'
                    .' Buy more space to store it again.',
                ['freed_bytes' => $trimmed['freed'], 'purged' => $trimmed['purged']],
            );
        }

        return ['over' => true, 'blocked' => true] + $trimmed;
    }

    /**
     * Purge files until the locker fits its budget. Favourites are skipped while the
     * deployment protects them, and a pass never removes more than one batch, so a
     * mistake is bounded rather than total.
     *
     * @return array{locked: int, unlocked: int, purged: int, freed: int}
     */
    public function trimTo(User $user, int $budget): array
    {
        $batch = max(1, (int) config('atutu.cloud.over_quota.batch', 200));
        $protect = (bool) config('atutu.cloud.over_quota.protect_favorites', true);
        $held = $this->meter->lockerBytes($user);

        if ($held <= $budget) {
            return ['locked' => 0, 'unlocked' => 0, 'purged' => 0, 'freed' => 0];
        }

        [$column, $direction] = $this->trimOrder();

        $query = CloudFile::query()
            ->where('user_id', $user->id)
            ->whereIn('status', CloudFile::COUNTED_STATUSES)
            ->orderBy($column, $direction)
            ->orderBy('id', $direction)
            ->limit($batch);

        if ($protect) {
            $query->where('is_favorite', false);
        }

        $freed = 0;
        $purged = 0;

        foreach ($query->get() as $file) {
            if ($held - $freed <= $budget) {
                break;
            }

            $bytes = $file->occupies();
            $gone = $this->storage->size($file->path) === null;

            if (! $gone && ! $this->storage->delete($file->path)) {
                continue;
            }

            $file->forceFill([
                'status' => CloudFile::STATUS_PURGED,
                'purged_at' => now(),
            ])->save();

            $freed += $bytes;
            $purged++;
        }

        return ['locked' => 0, 'unlocked' => 0, 'purged' => $purged, 'freed' => $freed];
    }

    /**
     * The column and direction a trim pass and a lock pass both walk the locker in.
     *
     * A lock must take the same rows in the same order a trim would, or the member is
     * told the wrong files are next.
     *
     * @return array{0: string, 1: string}
     */
    private function trimOrder(): array
    {
        return match (strtolower((string) config('atutu.cloud.over_quota.trim_order', 'oldest'))) {
            'newest' => ['created_at', 'desc'],
            'largest' => ['bytes', 'desc'],
            default => ['created_at', 'asc'],
        };
    }

    /**
     * Mark the files a trim pass would remove, without removing them.
     *
     * This is what the `lock` policy and an un-elapsed `grace` window mean to a member:
     * every byte stays readable, and the rows that are next to go say so on the row
     * itself, so the screen can name them rather than only refusing new writes. A trashed
     * row is counted — it occupies the rent — but never re-marked, because it is already
     * on its way out.
     */
    private function lockOverage(User $user, int $budget): int
    {
        $batch = max(1, (int) config('atutu.cloud.over_quota.batch', 200));
        $protect = (bool) config('atutu.cloud.over_quota.protect_favorites', true);
        $held = $this->meter->lockerBytes($user);

        if ($held <= $budget) {
            return 0;
        }

        [$column, $direction] = $this->trimOrder();

        $query = CloudFile::query()
            ->where('user_id', $user->id)
            ->whereIn('status', CloudFile::COUNTED_STATUSES)
            ->orderBy($column, $direction)
            ->orderBy('id', $direction)
            ->limit($batch);

        if ($protect) {
            $query->where('is_favorite', false);
        }

        $locked = 0;
        $counted = 0;

        foreach ($query->get() as $file) {
            if ($held - $counted <= $budget) {
                break;
            }

            $counted += $file->occupies();

            if ($file->status !== CloudFile::STATUS_ACTIVE) {
                continue;
            }

            $file->forceFill([
                'status' => CloudFile::STATUS_LOCKED,
                'locked_at' => $file->locked_at ?? now(),
            ])->save();

            $locked++;
        }

        return $locked;
    }

    /**
     * A trash row stops occupying rent when its window closes.
     */
    public function purgeExpiredTrash(): int
    {
        if (! $this->hasFiles()) {
            return 0;
        }

        $days = max(0, (int) config('atutu.cloud.trash_days', 30));

        if ($days === 0) {
            return 0;
        }

        $cutoff = now()->subDays($days);
        $count = 0;

        CloudFile::query()
            ->where('status', CloudFile::STATUS_TRASHED)
            ->whereNotNull('trashed_at')
            ->where('trashed_at', '<=', $cutoff)
            ->chunkById(100, function ($files) use (&$count): void {
                foreach ($files as $file) {
                    $this->storage->delete($file->path);
                    $file->forceFill([
                        'status' => CloudFile::STATUS_PURGED,
                        'purged_at' => now(),
                    ])->save();
                    $count++;
                }
            });

        return $count;
    }

    /**
     * Members the cached reading puts past what they pay for, for the enforcement sweep.
     *
     * Driven from `cloud_usage` because that is the only place the two figures sit side
     * by side; `cloud:reconcile` is what keeps that table honest, and an enforcement pass
     * that re-derived every allowance would run one subscription query per member.
     *
     * @return list<int>
     */
    public function overQuotaUserIds(int $limit = 200, int $afterUserId = 0): array
    {
        if (! $this->hasUsage()) {
            return [];
        }

        return CloudUsage::query()
            ->where('user_id', '>', $afterUserId)
            ->where('metered_bytes', '>', 0)
            ->whereColumn('metered_bytes', '>', 'quota_bytes')
            ->orderBy('user_id')
            ->limit(max(1, min(1000, $limit)))
            ->pluck('user_id')
            ->map(fn ($id): int => (int) $id)
            ->all();
    }

    /**
     * Close lapsed windows and let the policy see what that did to the allowance, which
     * is the moment a member goes from paying for 6 GB to holding 6 GB of a 1 GB free
     * tier. Reporting the two separately is deliberate: expiring a row is bookkeeping,
     * taking bytes back is enforcement, and an operator needs to see both counts.
     *
     * @return array{expired: int, enforced: int, trimmed: int}
     */
    public function expireAndEnforce(): array
    {
        $affected = $this->hasSubscriptions()
            ? CloudSubscription::query()
                ->where('status', CloudSubscription::STATUS_ACTIVE)
                ->whereNotNull('ends_at')
                ->where('ends_at', '<=', now())
                ->pluck('user_id')
                ->unique()
                ->values()
                ->all()
            : [];

        $expired = $this->expireOverdue();
        $enforced = 0;
        $trimmed = 0;

        foreach ($affected as $userId) {
            $user = User::query()->find($userId);

            if ($user === null) {
                continue;
            }

            $result = $this->applyPolicy($user);
            $enforced++;
            $trimmed += (int) ($result['purged'] ?? 0);
        }

        return ['expired' => $expired, 'enforced' => $enforced, 'trimmed' => $trimmed];
    }

    /**
     * Everything the storage screen and the launcher badge need, in one call.
     *
     * @return array<string, mixed>
     */
    public function status(User $user): array
    {
        $overview = $this->overview($user);

        return [
            'used_bytes' => $overview['used_bytes'],
            'allowance_bytes' => $overview['allowance_bytes'],
            'free_bytes' => $overview['free_bytes'],
            'blocked' => $overview['blocked'],
            'over' => $overview['over'],
            'grace_days_left' => $overview['grace_days_left'],
        ];
    }

    private function charge(User $user, CloudSubscription $subscription, array $quote, string $description, bool $renewal = false): void
    {
        $reason = $renewal
            ? WalletTransaction::REASON_CLOUD_STORAGE_RENEWAL
            : WalletTransaction::REASON_CLOUD_STORAGE;
        $purpose = $renewal ? 'cloud_storage_renewal' : 'cloud_storage';

        $this->wallets->debit(
            $user,
            (int) $quote['price'],
            $reason,
            $subscription,
            $description,
            ['gb' => (int) $quote['gb'], 'billing_cycle' => $quote['cycle'], 'cloud_plan_id' => $subscription->cloud_plan_id],
        );

        $payment = $this->payments->recordWalletCharge(
            $user,
            (int) $quote['price'],
            $description,
            $subscription,
            [
                'purpose' => $purpose,
                'gb' => (int) $quote['gb'],
                'billing_cycle' => $quote['cycle'],
                'cloud_subscription_id' => (int) $subscription->id,
            ],
        );

        $subscription->forceFill(['payment_id' => $payment->id])->save();
    }

    /**
     * Whole days left in the window, valued at what the window cost.
     */
    private function unusedValue(CloudSubscription $subscription): int
    {
        $paid = max(0, (int) $subscription->price_paid);

        if ($paid === 0 || $subscription->ends_at === null || ! $subscription->ends_at->isFuture()) {
            return 0;
        }

        $start = $subscription->starts_at ?? $subscription->created_at ?? Carbon::now();
        $total = max(1, (int) $start->diffInSeconds($subscription->ends_at));
        $remaining = max(0, (int) now()->diffInSeconds($subscription->ends_at, false));

        return min($paid, (int) floor($paid * $remaining / $total));
    }

    private function handleRenewalFailure(CloudSubscription $subscription, string $reason): void
    {
        $failures = (int) $subscription->renewal_failures + 1;
        $max = max(1, (int) config('atutu.cloud.billing.max_renewal_failures', 3));
        $graceDays = max(0, (int) config('atutu.cloud.billing.grace_days', 3));
        $disabled = $failures >= $max;

        $graceEndsAt = $subscription->grace_ends_at;

        if ($graceEndsAt === null && $graceDays > 0 && $subscription->ends_at !== null) {
            $graceEndsAt = $subscription->ends_at->copy()->addDays($graceDays);
        }

        $subscription->forceFill([
            'renewal_failures' => $failures,
            'auto_renew' => $disabled ? false : $subscription->auto_renew,
            'grace_ends_at' => $graceEndsAt,
        ])->save();

        if ($subscription->user === null) {
            return;
        }

        $this->notifications->notify(
            $subscription->user,
            'cloud.renewal_failed',
            'Storage renewal failed',
            $reason.($disabled ? ' Auto-renew is now off.' : ' We will try again tomorrow.')
                .($graceEndsAt !== null ? ' Your files stay available until '.$graceEndsAt->toFormattedDateString().'.' : ''),
            ['cloud_subscription_id' => (int) $subscription->id, 'attempt' => $failures],
        );
    }

    /**
     * Release files a previous pass locked, for a member who bought their way back
     * under allowance or whose metered sources shrank.
     */
    private function releaseLocked(User $user): int
    {
        if (! $this->hasFiles()) {
            return 0;
        }

        return (int) CloudFile::query()
            ->where('user_id', $user->id)
            ->where('status', CloudFile::STATUS_LOCKED)
            ->update(['status' => CloudFile::STATUS_ACTIVE, 'locked_at' => null, 'updated_at' => now()]);
    }

    /**
     * @return array<string, mixed>
     */
    private function subscriptionPayload(CloudSubscription $subscription): array
    {
        return [
            'id' => (int) $subscription->id,
            'gigabytes' => (int) $subscription->gigabytes,
            'billing_cycle' => $subscription->billing_cycle,
            'period_days' => (int) $subscription->period_days,
            'price_paid' => (int) $subscription->price_paid,
            'base_price' => (int) $subscription->base_price,
            'discount_amount' => (int) $subscription->discount_amount,
            'currency' => $subscription->currency,
            'status' => $subscription->status,
            'starts_at' => $subscription->starts_at?->toIso8601String(),
            'ends_at' => $subscription->ends_at?->toIso8601String(),
            'grace_ends_at' => $subscription->grace_ends_at?->toIso8601String(),
            'days_remaining' => $subscription->daysRemaining(),
            'auto_renew' => (bool) $subscription->auto_renew,
            'cancelled_at' => $subscription->cancelled_at?->toIso8601String(),
            'renewed_at' => $subscription->renewed_at?->toIso8601String(),
            'is_comped' => (bool) $subscription->is_comped,
            'is_current' => $subscription->isCurrent(),
            'in_grace' => $subscription->isInGrace(),
            'renewal_count' => (int) $subscription->renewal_count,
            'plan' => $subscription->plan === null ? null : [
                'id' => (int) $subscription->plan->id,
                'slug' => $subscription->plan->slug,
                'name' => $subscription->plan->name,
                'badge' => $subscription->plan->badge,
            ],
        ];
    }

    private function graceElapsed(CloudUsage $usage): bool
    {
        $left = $this->graceDaysLeft($usage, $this->policy());

        return $left !== null && $left <= 0;
    }

    /**
     * @return array{locked: int, unlocked: int, purged: int, freed: int}
     */
    private function graceDaysLeft(CloudUsage $usage, string $policy): ?int
    {
        if ($policy !== self::POLICY_GRACE) {
            return null;
        }

        $days = max(0, (int) config('atutu.cloud.over_quota.grace_days', 30));

        if ($usage->over_since === null) {
            return $days;
        }

        // Signed from the overage toward now: a reversed pair reads as a negative
        // elapsed count, which would stretch the grace window one day for every day it
        // ran instead of closing it.
        $elapsed = (int) floor($usage->over_since->diffInSeconds(now(), false) / 86400);

        return max(0, $days - $elapsed);
    }

    private function hasSubscriptions(): bool
    {
        return DB::getSchemaBuilder()->hasTable('cloud_subscriptions');
    }

    private function hasFiles(): bool
    {
        return DB::getSchemaBuilder()->hasTable('cloud_files');
    }

    private function hasUsage(): bool
    {
        return DB::getSchemaBuilder()->hasTable('cloud_usage');
    }
}
