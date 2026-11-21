<?php

namespace App\Modules\Memberships\Services;

use App\Modules\Memberships\Models\LoyaltyAccount;
use App\Modules\Memberships\Models\LoyaltyTransaction;
use App\Modules\Memberships\Models\MembershipSubscription;
use App\Modules\Rewards\Support\EarnProgram;
use App\Modules\Rewards\Support\TierProgram;
use App\Modules\Shop\Models\Order;
use App\Modules\Users\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class LoyaltyService
{
    public function account(User $user): LoyaltyAccount
    {
        return LoyaltyAccount::query()->firstOrCreate(
            ['user_id' => $user->id],
            ['points_balance' => 0, 'lifetime_points' => 0, 'lifetime_spend' => 0],
        );
    }

    public function balance(User $user): int
    {
        return (int) (LoyaltyAccount::query()->where('user_id', $user->id)->value('points_balance') ?? 0);
    }

    /**
     * @return array{
     *     tier: array{key: string, name: string, min_spend: int, multiplier: float},
     *     next_tier: array{key: string, name: string, min_spend: int, multiplier: float}|null,
     *     tier_progress: int,
     *     spend_to_next: int
     * }
     */
    public function tier(User $user): array
    {
        return TierProgram::summary((int) $this->account($user)->lifetime_spend);
    }

    public function membershipMultiplier(User $user): float
    {
        $subscription = MembershipSubscription::query()
            ->with('plan')
            ->where('user_id', $user->id)
            ->current()
            ->latest('id')
            ->first();

        return (float) ($subscription?->plan?->points_multiplier ?? 1.0);
    }

    public function pointsForSpend(
        User $user,
        int $amount,
        bool $applyMembership = true,
        ?int $lifetimeSpend = null,
        ?string $source = null,
    ): int {
        $tierMultiplier = TierProgram::multiplierFor(
            $lifetimeSpend ?? (int) $this->account($user)->lifetime_spend,
        );
        $membershipMultiplier = $applyMembership ? $this->membershipMultiplier($user) : 1.0;

        return EarnProgram::points($amount, $source, $tierMultiplier, $membershipMultiplier);
    }

    /**
     * Earning rules for every service, resolved from config.
     *
     * @return list<array{source: string, label: string, earn_amount: int, points_per_amount: int, enabled: bool}>
     */
    public function program(): array
    {
        $rules = [];

        foreach (EarnProgram::sources() as $source => $rule) {
            $rules[] = [
                'source' => $source,
                'label' => $rule['label'],
                'earn_amount' => $rule['earn_amount'],
                'points_per_amount' => $rule['points_per_amount'],
                'enabled' => $rule['enabled'],
            ];
        }

        return $rules;
    }

    public function sourceLabel(string $source): string
    {
        return EarnProgram::rule($source)['label'];
    }

    /**
     * Award points and record lifetime spend for a completed in-app payment.
     * The (source, source_id) pair makes repeated calls for the same payment safe.
     */
    public function awardSpend(
        User $user,
        int $amount,
        string $source,
        int $sourceId,
        ?string $note = null,
        ?int $points = null,
        bool $applyMembership = true,
    ): ?LoyaltyTransaction {
        if ($amount <= 0 || ! EarnProgram::enabled($source)) {
            return null;
        }

        return DB::transaction(function () use (
            $user,
            $amount,
            $source,
            $sourceId,
            $note,
            $points,
            $applyMembership,
        ): ?LoyaltyTransaction {
            $account = LoyaltyAccount::query()
                ->where('user_id', $user->id)
                ->lockForUpdate()
                ->first();

            if ($account === null) {
                $account = LoyaltyAccount::query()->create([
                    'user_id' => $user->id,
                    'points_balance' => 0,
                    'lifetime_points' => 0,
                    'lifetime_spend' => 0,
                ]);
            }

            $alreadyRecorded = LoyaltyTransaction::query()
                ->where('user_id', $user->id)
                ->where('source', $source)
                ->where('source_id', $sourceId)
                ->exists();

            if ($alreadyRecorded) {
                return null;
            }

            $earned = max(0, $points ?? $this->pointsForSpend(
                $user,
                $amount,
                $applyMembership,
                (int) $account->lifetime_spend,
                $source,
            ));

            $account->points_balance += $earned;
            $account->lifetime_points += $earned;
            $account->lifetime_spend += $amount;
            $account->save();

            return LoyaltyTransaction::query()->create([
                'user_id' => $user->id,
                'points' => $earned,
                'spend_amount' => $amount,
                'reason' => LoyaltyTransaction::REASON_EARNED,
                'source' => $source,
                'source_id' => $sourceId,
                'order_id' => $source === LoyaltyTransaction::SOURCE_ORDER ? $sourceId : null,
                'note' => $note,
                'balance_after' => $account->points_balance,
                'created_at' => now(),
            ]);
        });
    }

    public function credit(
        User $user,
        int $points,
        string $reason,
        ?Order $order = null,
        ?string $note = null,
    ): LoyaltyTransaction {
        if ($points <= 0) {
            return $this->log($user, 0, $reason, $order, $note);
        }

        return DB::transaction(function () use ($user, $points, $reason, $order, $note): LoyaltyTransaction {
            $account = LoyaltyAccount::query()
                ->where('user_id', $user->id)
                ->lockForUpdate()
                ->first();

            if ($account === null) {
                $account = LoyaltyAccount::query()->create([
                    'user_id' => $user->id,
                    'points_balance' => 0,
                    'lifetime_points' => 0,
                    'lifetime_spend' => 0,
                ]);
            }

            $account->points_balance += $points;

            if ($reason === LoyaltyTransaction::REASON_EARNED) {
                $account->lifetime_points += $points;
            }

            $account->save();

            return $this->log($user, $points, $reason, $order, $note, $account->points_balance);
        });
    }

    public function debit(
        User $user,
        int $points,
        string $reason,
        ?Order $order = null,
        ?string $note = null,
        bool $allowNegative = false,
    ): LoyaltyTransaction {
        if ($points <= 0) {
            return $this->log($user, 0, $reason, $order, $note);
        }

        return DB::transaction(function () use ($user, $points, $reason, $order, $note, $allowNegative): LoyaltyTransaction {
            $account = LoyaltyAccount::query()
                ->where('user_id', $user->id)
                ->lockForUpdate()
                ->firstOrCreate(['user_id' => $user->id]);

            $amount = (int) $account->points_balance;

            if (! $allowNegative && $points > $amount) {
                throw ValidationException::withMessages([
                    'points_redeemed' => ['You only have '.number_format($amount).' points.'],
                ]);
            }

            $account->points_balance -= $points;
            $account->save();

            return $this->log($user, -$points, $reason, $order, $note, $account->points_balance);
        });
    }

    public function awardForOrder(Order $order): ?LoyaltyTransaction
    {
        if ($order->points_awarded_at !== null) {
            return null;
        }

        return DB::transaction(function () use ($order): ?LoyaltyTransaction {
            $locked = Order::query()->lockForUpdate()->find($order->id);

            if ($locked === null || $locked->points_awarded_at !== null) {
                return null;
            }

            $spend = max(0, (int) $locked->total - (int) $locked->shipping_fee);

            $transaction = $this->awardSpend(
                $locked->user,
                $spend,
                LoyaltyTransaction::SOURCE_ORDER,
                (int) $locked->id,
                'Earned on order '.$locked->number,
                (int) $locked->points_earned,
                false,
            );

            $locked->forceFill(['points_awarded_at' => now()])->save();
            $order->setRawAttributes($locked->getAttributes(), true);

            return $transaction;
        });
    }

    /**
     * Refund points the customer spent on a cancelled order.
     */
    public function refundRedemption(Order $order): void
    {
        if ($order->points_redeemed <= 0) {
            return;
        }

        $alreadyRefunded = LoyaltyTransaction::query()
            ->where('user_id', $order->user_id)
            ->where('order_id', $order->id)
            ->where('reason', LoyaltyTransaction::REASON_REFUNDED)
            ->exists();

        if ($alreadyRefunded) {
            return;
        }

        $this->credit(
            $order->user,
            (int) $order->points_redeemed,
            LoyaltyTransaction::REASON_REFUNDED,
            $order,
            'Points returned for cancelled order '.$order->number,
        );
    }

    /**
     * Remove points that were awarded for a cancelled order.
     */
    public function reverseEarned(Order $order): void
    {
        if ($order->points_earned <= 0 || $order->points_awarded_at === null) {
            return;
        }

        $alreadyReversed = LoyaltyTransaction::query()
            ->where('user_id', $order->user_id)
            ->where('order_id', $order->id)
            ->where('reason', LoyaltyTransaction::REASON_REVERSED)
            ->exists();

        if ($alreadyReversed) {
            return;
        }

        $earned = LoyaltyTransaction::query()
            ->where('user_id', $order->user_id)
            ->where('order_id', $order->id)
            ->where('reason', LoyaltyTransaction::REASON_EARNED)
            ->first();

        $this->debit(
            $order->user,
            (int) $order->points_earned,
            LoyaltyTransaction::REASON_REVERSED,
            $order,
            'Points reversed for cancelled order '.$order->number,
            true,
        );

        if ($earned !== null && (int) $earned->spend_amount > 0) {
            $account = LoyaltyAccount::query()
                ->where('user_id', $order->user_id)
                ->lockForUpdate()
                ->first();

            if ($account !== null) {
                $account->lifetime_spend = max(0, (int) $account->lifetime_spend - (int) $earned->spend_amount);
                $account->save();
            }
        }

        $order->forceFill(['points_awarded_at' => null])->save();
    }

    /**
     * Remove points earned for any source (donation, membership, transfer…)
     * when that spend is refunded. Repeated calls for the same source are safe.
     */
    public function reverseSpend(
        User $user,
        string $source,
        int $sourceId,
        ?string $note = null,
    ): void {
        DB::transaction(function () use ($user, $source, $sourceId, $note): void {
            // The ledger enforces one row per (user, source, source_id), so the
            // reversal carries a derived source to stay idempotent without
            // colliding with the original earned row.
            $reversalSource = substr($source.'_refund', 0, 30);

            $earned = LoyaltyTransaction::query()
                ->where('user_id', $user->id)
                ->where('source', $source)
                ->where('source_id', $sourceId)
                ->where('reason', LoyaltyTransaction::REASON_EARNED)
                ->lockForUpdate()
                ->first();

            if ($earned === null) {
                return;
            }

            $alreadyReversed = LoyaltyTransaction::query()
                ->where('user_id', $user->id)
                ->where('source', $reversalSource)
                ->where('source_id', $sourceId)
                ->where('reason', LoyaltyTransaction::REASON_REVERSED)
                ->exists();

            if ($alreadyReversed) {
                return;
            }

            $account = LoyaltyAccount::query()
                ->where('user_id', $user->id)
                ->lockForUpdate()
                ->first();

            if ($account === null) {
                return;
            }

            $points = (int) $earned->points;

            $account->points_balance -= $points;
            $account->lifetime_spend = max(
                0,
                (int) $account->lifetime_spend - (int) $earned->spend_amount,
            );
            $account->save();

            LoyaltyTransaction::query()->create([
                'user_id' => $user->id,
                'points' => -$points,
                'reason' => LoyaltyTransaction::REASON_REVERSED,
                'source' => $reversalSource,
                'source_id' => $sourceId,
                'order_id' => $source === LoyaltyTransaction::SOURCE_ORDER ? $sourceId : null,
                'note' => $note,
                'balance_after' => $account->points_balance,
                'created_at' => now(),
            ]);
        });
    }

    /**
     * Debit points for a source-scoped feature (PointBid stakes). The
     * (source, source_id) pair makes retries return the original entry.
     */
    public function debitWithSource(
        User $user,
        int $points,
        string $reason,
        string $source,
        int $sourceId,
        ?string $note = null,
    ): LoyaltyTransaction {
        if ($points <= 0) {
            throw ValidationException::withMessages([
                'points' => ['The points amount must be greater than zero.'],
            ]);
        }

        return DB::transaction(function () use ($user, $points, $reason, $source, $sourceId, $note): LoyaltyTransaction {
            $existing = LoyaltyTransaction::query()
                ->where('user_id', $user->id)
                ->where('source', $source)
                ->where('source_id', $sourceId)
                ->lockForUpdate()
                ->first();

            if ($existing !== null) {
                return $existing;
            }

            $account = LoyaltyAccount::query()
                ->where('user_id', $user->id)
                ->lockForUpdate()
                ->first();

            if ($account === null) {
                $account = LoyaltyAccount::query()->create([
                    'user_id' => $user->id,
                    'points_balance' => 0,
                    'lifetime_points' => 0,
                    'lifetime_spend' => 0,
                ]);
            }

            if ((int) $account->points_balance < $points) {
                throw ValidationException::withMessages([
                    'points' => ['You only have '.number_format((int) $account->points_balance).' points.'],
                ]);
            }

            $account->points_balance = (int) $account->points_balance - $points;
            $account->save();

            return LoyaltyTransaction::query()->create([
                'user_id' => $user->id,
                'points' => -$points,
                'reason' => $reason,
                'source' => $source,
                'source_id' => $sourceId,
                'note' => $note,
                'balance_after' => $account->points_balance,
                'created_at' => now(),
            ]);
        });
    }

    /**
     * Credit a source-scoped feature payout or refund. Repeated calls for the
     * same (source, source_id) pair are ignored.
     */
    public function creditWithSource(
        User $user,
        int $points,
        string $reason,
        string $source,
        int $sourceId,
        ?string $note = null,
    ): LoyaltyTransaction {
        if ($points <= 0) {
            throw ValidationException::withMessages([
                'points' => ['The points amount must be greater than zero.'],
            ]);
        }

        return DB::transaction(function () use ($user, $points, $reason, $source, $sourceId, $note): LoyaltyTransaction {
            $existing = LoyaltyTransaction::query()
                ->where('user_id', $user->id)
                ->where('source', $source)
                ->where('source_id', $sourceId)
                ->lockForUpdate()
                ->first();

            if ($existing !== null) {
                return $existing;
            }

            $account = LoyaltyAccount::query()
                ->where('user_id', $user->id)
                ->lockForUpdate()
                ->first();

            if ($account === null) {
                $account = LoyaltyAccount::query()->create([
                    'user_id' => $user->id,
                    'points_balance' => 0,
                    'lifetime_points' => 0,
                    'lifetime_spend' => 0,
                ]);
            }

            $account->points_balance = (int) $account->points_balance + $points;

            if ($reason === LoyaltyTransaction::REASON_EARNED) {
                $account->lifetime_points = (int) $account->lifetime_points + $points;
            }

            $account->save();

            return LoyaltyTransaction::query()->create([
                'user_id' => $user->id,
                'points' => $points,
                'reason' => $reason,
                'source' => $source,
                'source_id' => $sourceId,
                'note' => $note,
                'balance_after' => $account->points_balance,
                'created_at' => now(),
            ]);
        });
    }

    public function adjust(User $user, int $points, ?string $note = null): LoyaltyTransaction
    {
        return $points >= 0
            ? $this->credit($user, $points, LoyaltyTransaction::REASON_ADJUSTMENT, null, $note)
            : $this->debit($user, abs($points), LoyaltyTransaction::REASON_ADJUSTMENT, null, $note, true);
    }

    private function log(
        User $user,
        int $points,
        string $reason,
        ?Order $order,
        ?string $note,
        ?int $balanceAfter = null,
    ): LoyaltyTransaction {
        return LoyaltyTransaction::query()->create([
            'user_id' => $user->id,
            'points' => $points,
            'reason' => $reason,
            'order_id' => $order?->id,
            'note' => $note,
            'balance_after' => $balanceAfter ?? $this->balance($user),
            'created_at' => now(),
        ]);
    }
}
