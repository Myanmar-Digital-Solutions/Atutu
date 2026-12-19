<?php

declare(strict_types=1);

namespace App\Modules\Rewards\Services;

use App\Modules\Memberships\Models\LoyaltyAccount;
use App\Modules\Memberships\Models\LoyaltyTransaction;
use App\Modules\Memberships\Services\LoyaltyService;
use App\Modules\Rewards\Models\RewardEarning;
use App\Modules\Rewards\Models\RewardMerchant;
use App\Modules\Rewards\Models\RewardOutlet;
use App\Modules\Rewards\Models\RewardPointBatch;
use App\Modules\Rewards\Support\PointExpiry;
use App\Modules\Rewards\Support\TierProgram;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\DB;

/**
 * Points earned at a merchant and spent back as a cash equivalent.
 *
 * Earning is source-scoped on the (source, source_id) pair so a retried receipt
 * cannot mint points twice, and every earn opens a `reward_point_batches` row
 * carrying its own expiry. Spending consumes the batches that expire soonest
 * first, which is both first-in-first-out and the fairest thing to the member.
 */
class RewardPointsService
{
    public function __construct(private readonly LoyaltyService $loyalty) {}

    public function balance(User $user): int
    {
        return $this->loyalty->balance($user);
    }

    public function loyalty(): LoyaltyService
    {
        return $this->loyalty;
    }

    /**
     * Points an in-store purchase of `amount` earns, with the merchant's own rate
     * when it has one and the member's tier and membership multipliers applied.
     */
    public function pointsFor(int $amount, User $user, ?RewardMerchant $merchant = null): int
    {
        if ($amount <= 0) {
            return 0;
        }

        $earnAmount = $merchant?->earnAmount()
            ?? max(1, (int) config('atutu.loyalty.earn_amount', 1000));
        $pointsPerAmount = $merchant?->pointsPerAmount()
            ?? max(0, (int) config('atutu.loyalty.points_per_amount', 1));

        if ($pointsPerAmount <= 0) {
            return 0;
        }

        $tier = TierProgram::multiplierFor((int) $this->loyalty->account($user)->lifetime_spend);
        $membership = $this->loyalty->membershipMultiplier($user);

        return (int) floor(
            ($amount / $earnAmount)
            * $pointsPerAmount
            * max(0.0, $tier)
            * max(0.0, $membership),
        );
    }

    /**
     * Record an in-store purchase against a member's card and open its batch.
     * Repeating the same receipt returns the original earning untouched.
     */
    public function recordEarning(
        User $user,
        int $amount,
        string $reference,
        ?RewardMerchant $merchant = null,
        ?RewardOutlet $outlet = null,
        ?User $staff = null,
        ?string $note = null,
    ): RewardEarning {
        $earning = DB::transaction(function () use ($user, $amount, $reference, $merchant, $outlet, $staff, $note): RewardEarning {
            $earning = RewardEarning::query()->firstOrCreate(
                ['user_id' => $user->id, 'source_reference' => $reference],
                [
                    'merchant_id' => $merchant?->id,
                    'outlet_id' => $outlet?->id,
                    'created_by' => $staff?->id,
                    'amount' => $amount,
                    'points' => 0,
                    'note' => $note,
                    'earned_at' => now(),
                ],
            );

            $points = $this->pointsFor($amount, $user, $merchant);

            if ($points <= 0) {
                return $earning;
            }

            $earning->points = $points;
            $earning->save();

            $transaction = $this->loyalty->creditWithSource(
                $user,
                $points,
                LoyaltyTransaction::REASON_EARNED,
                LoyaltyTransaction::SOURCE_REWARD_EARN,
                (int) $earning->id,
                $note,
            );

            $earnedAt = $earning->earned_at ?? $transaction->created_at ?? now();

            RewardPointBatch::query()->firstOrCreate(
                ['loyalty_transaction_id' => $transaction->id],
                [
                    'user_id' => $user->id,
                    'merchant_id' => $earning->merchant_id,
                    'source' => LoyaltyTransaction::SOURCE_REWARD_EARN,
                    'original_points' => $points,
                    'points' => $points,
                    'earned_at' => $earnedAt,
                    'expires_at' => PointExpiry::for($earnedAt),
                    'status' => RewardPointBatch::STATUS_OPEN,
                ],
            );

            return $earning;
        });

        return $earning;
    }

    /**
     * Take points off the balance and consume the batches that gave them.
     *
     * @return list<array{batch_id: int, points: int}>
     */
    public function spend(User $user, int $points, ?string $note = null): array
    {
        if ($points <= 0) {
            return [];
        }

        return DB::transaction(function () use ($user, $points, $note): array {
            $this->loyalty->debit($user, $points, LoyaltyTransaction::REASON_REDEEMED, null, $note);

            return $this->consumeBatches($user, $points);
        });
    }

    /**
     * @return list<array{batch_id: int, points: int}>
     */
    public function consumeBatches(User $user, int $points): array
    {
        $consumed = [];
        $remaining = $points;

        $batches = RewardPointBatch::query()
            ->where('user_id', $user->id)
            ->open()
            ->where('points', '>', 0)
            ->orderBy('expires_at')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        foreach ($batches as $batch) {
            if ($remaining <= 0) {
                break;
            }

            $take = min((int) $batch->points, $remaining);
            $remaining -= $take;

            $batch->points = (int) $batch->points - $take;
            $batch->consumed_at = now();

            if ((int) $batch->points === 0) {
                $batch->status = RewardPointBatch::STATUS_EXHAUSTED;
            }

            $batch->save();

            $consumed[] = ['batch_id' => (int) $batch->id, 'points' => $take];
        }

        return $consumed;
    }

    /**
     * Close every batch whose expiry month has passed and take those points off
     * the balance. The balance is the ceiling: points that were already spent
     * against other lanes cannot be taken twice, so a clamped member still has
     * their batches closed and only the shortfall is skipped.
     *
     * @return array{members: int, batches: int, points: int}
     */
    public function expireOverdue(): array
    {
        $closed = 0;
        $points = 0;
        $members = 0;

        RewardPointBatch::query()
            ->where('status', RewardPointBatch::STATUS_OPEN)
            ->where('points', '>', 0)
            ->where('expires_at', '<', now())
            ->orderBy('user_id')
            ->orderBy('expires_at')
            ->chunkById(200, function (EloquentCollection $chunk) use (&$closed, &$points, &$members): void {
                foreach ($chunk->groupBy('user_id') as $userId => $batches) {
                    $result = $this->expireForUser((int) $userId, $batches);

                    $closed += $result['batches'];
                    $points += $result['points'];

                    if ($result['batches'] > 0) {
                        $members++;
                    }
                }
            });

        return ['members' => $members, 'batches' => $closed, 'points' => $points];
    }

    /**
     * @param  EloquentCollection<int, RewardPointBatch>  $batches
     * @return array{batches: int, points: int}
     */
    private function expireForUser(int $userId, EloquentCollection $batches): array
    {
        $user = User::query()->find($userId);

        if ($user === null) {
            return ['batches' => 0, 'points' => 0];
        }

        return DB::transaction(function () use ($user, $batches): array {
            $overdue = $batches->filter(
                fn (RewardPointBatch $batch) => PointExpiry::isOverdue($batch->expires_at),
            );

            if ($overdue->isEmpty()) {
                return ['batches' => 0, 'points' => 0];
            }

            $balance = (int) (LoyaltyAccount::query()
                ->where('user_id', $user->id)
                ->value('points_balance') ?? 0);
            $due = min((int) $overdue->sum('points'), max(0, $balance));

            if ($due > 0) {
                $this->loyalty->debit(
                    $user,
                    $due,
                    LoyaltyTransaction::REASON_EXPIRED,
                    null,
                    'Points passed the end of their expiry month',
                );
            }

            foreach ($overdue as $batch) {
                $batch->status = RewardPointBatch::STATUS_EXPIRED;
                $batch->expired_at = now();
                $batch->points = 0;
                $batch->save();
            }

            return ['batches' => $overdue->count(), 'points' => $due];
        });
    }

    /**
     * What is outstanding for a member and when it goes away.
     *
     * @return array<string, mixed>
     */
    public function forecast(User $user, ?int $warnDays = null): array
    {
        $warnDays = $warnDays ?? (int) config('atutu.rewards.expiry_warn_days', 30);

        $open = RewardPointBatch::query()
            ->with('merchant:id,name,name_my')
            ->where('user_id', $user->id)
            ->open()
            ->where('points', '>', 0)
            ->orderBy('expires_at')
            ->get();

        $warnUntil = PointExpiry::until($warnDays);

        return [
            'open_points' => (int) $open->sum('points'),
            'open_batches' => $open->count(),
            'warn_days' => $warnDays,
            'expiring_soon_points' => (int) $open
                ->filter(fn (RewardPointBatch $batch) => $batch->expires_at !== null && $batch->expires_at->lte($warnUntil))
                ->sum('points'),
            'next_expiry_at' => $open->first()?->expires_at?->toIso8601String(),
            'expiry_rule' => 'Points expire after a year, at the end of the equivalent month in which they were earned.',
            'batches' => $open
                ->map(fn (RewardPointBatch $batch) => $this->batchPayload($batch))
                ->values()
                ->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function batchPayload(RewardPointBatch $batch): array
    {
        return [
            'id' => (int) $batch->id,
            'points' => (int) $batch->points,
            'original_points' => (int) $batch->original_points,
            'source' => $batch->source,
            'merchant' => $batch->merchant !== null ? [
                'id' => (int) $batch->merchant->id,
                'slug' => $batch->merchant->slug,
                'name' => $batch->merchant->name,
                'name_my' => $batch->merchant->name_my,
            ] : null,
            'earned_at' => $batch->earned_at?->toIso8601String(),
            'expires_at' => $batch->expires_at?->toIso8601String(),
            'days_remaining' => $batch->expires_at === null ? null : PointExpiry::daysRemaining($batch->expires_at),
            'status' => $batch->status,
        ];
    }
}