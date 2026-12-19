<?php

declare(strict_types=1);

namespace App\Modules\Rewards\Services;

use App\Modules\Memberships\Services\LoyaltyService;
use App\Modules\Rewards\Models\RewardCityCashAccount;
use App\Modules\Rewards\Models\RewardCityCashLedger;
use App\Modules\Users\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * City Cash: kyat the programme holds for a member, credited when points are
 * redeemed as a cash equivalent and spent on gifts, airtime and vouchers.
 *
 * Every movement writes a ledger row with the balance after it, so the balance is
 * never a number that has to be trusted on its own.
 */
class RewardCityCashService
{
    public function __construct(
        private readonly RewardPointsService $points,
        private readonly LoyaltyService $loyalty,
    ) {}

    public function account(User $user): RewardCityCashAccount
    {
        return RewardCityCashAccount::query()->firstOrCreate(
            ['user_id' => $user->id],
            [
                'balance' => 0,
                'currency' => $this->currency(),
                'lifetime_credit' => 0,
                'lifetime_debit' => 0,
            ],
        );
    }

    public function balance(User $user): int
    {
        return (int) $this->account($user)->balance;
    }

    public function currency(): string
    {
        return (string) config('atutu.rewards.currency', 'MMK');
    }

    public function credit(
        User $user,
        int $amount,
        string $reason,
        ?string $referenceType = null,
        ?int $referenceId = null,
        ?string $note = null,
    ): RewardCityCashLedger {
        if ($amount <= 0) {
            throw ValidationException::withMessages(['amount' => ['The City Cash amount must be greater than zero.']]);
        }

        return DB::transaction(function () use ($user, $amount, $reason, $referenceType, $referenceId, $note): RewardCityCashLedger {
            $account = $this->lockAccount($user);

            $account->balance = (int) $account->balance + $amount;
            $account->lifetime_credit = (int) $account->lifetime_credit + $amount;
            $account->save();

            return $this->write($account, RewardCityCashLedger::DIRECTION_CREDIT, $amount, $reason, $referenceType, $referenceId, $note);
        });
    }

    public function debit(
        User $user,
        int $amount,
        string $reason,
        ?string $referenceType = null,
        ?int $referenceId = null,
        ?string $note = null,
    ): RewardCityCashLedger {
        if ($amount <= 0) {
            throw ValidationException::withMessages(['amount' => ['The City Cash amount must be greater than zero.']]);
        }

        return DB::transaction(function () use ($user, $amount, $reason, $referenceType, $referenceId, $note): RewardCityCashLedger {
            $account = $this->lockAccount($user);

            if ((int) $account->balance < $amount) {
                throw ValidationException::withMessages([
                    'city_cash' => ['Your City Cash balance is '.number_format((int) $account->balance).' '.$this->currency().'.'],
                ]);
            }

            $account->balance = (int) $account->balance - $amount;
            $account->lifetime_debit = (int) $account->lifetime_debit + $amount;
            $account->save();

            return $this->write($account, RewardCityCashLedger::DIRECTION_DEBIT, $amount, $reason, $referenceType, $referenceId, $note);
        });
    }

    /**
     * Redeem points as a cash equivalent: the points leave the loyalty ledger and
     * City Cash arrives, at the programme's own rate.
     *
     * @return array<string, mixed>
     */
    public function convert(User $user, int $points): array
    {
        $minimum = (int) config('atutu.rewards.min_convert_points', 100);

        if ($points < $minimum) {
            throw ValidationException::withMessages([
                'points' => ['Convert at least '.number_format($minimum).' points at a time.'],
            ]);
        }

        $available = $this->loyalty->balance($user);

        if ($points > $available) {
            throw ValidationException::withMessages([
                'points' => ['You only have '.number_format($available).' points.'],
            ]);
        }

        $amount = $points * $this->cityCashPerPoint();

        DB::transaction(function () use ($user, $points, $amount): void {
            $this->points->spend($user, $points, 'Converted to City Cash');

            $this->credit(
                $user,
                $amount,
                RewardCityCashLedger::REASON_POINTS_CONVERTED,
                null,
                null,
                number_format($points).' points converted',
            );
        });

        return [
            'points_spent' => $points,
            'city_cash_credited' => $amount,
            'currency' => $this->currency(),
            'city_cash_per_point' => $this->cityCashPerPoint(),
            'city_cash_balance' => $this->balance($user),
            'points_balance' => $this->loyalty->balance($user),
        ];
    }

    /**
     * How much of a purchase a member can cover at the till: what their City Cash
     * already pays, and what converting points would add, both inside the
     * programme's maximum offset percentage.
     *
     * @return array<string, mixed>
     */
    public function quoteOffset(User $user, int $amount): array
    {
        $maxPercent = (int) config('atutu.loyalty.max_redeem_percent', 50);
        $perPoint = $this->cityCashPerPoint();
        $pointsBalance = $this->loyalty->balance($user);
        $cashBalance = $this->balance($user);

        $cap = (int) floor($amount * $maxPercent / 100);
        $fromCash = min($cap, $cashBalance);
        $fromPoints = min(max(0, $cap - $fromCash), $pointsBalance * $perPoint);

        return [
            'amount' => $amount,
            'currency' => $this->currency(),
            'max_redeem_percent' => $maxPercent,
            'city_cash_per_point' => $perPoint,
            'city_cash_balance' => $cashBalance,
            'points_balance' => $pointsBalance,
            'payable_now' => $fromCash,
            'payable_from_points' => $fromPoints,
            'points_required' => $fromPoints > 0 ? (int) ceil($fromPoints / $perPoint) : 0,
            'payable_total' => $fromCash + $fromPoints,
            'cash_to_pay' => max(0, $amount - $fromCash - $fromPoints),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function ledger(User $user, int $limit = 20, ?int $beforeId = null): array
    {
        $entries = RewardCityCashLedger::query()
            ->where('account_id', $this->account($user)->id)
            ->when($beforeId !== null, fn ($query) => $query->where('id', '<', $beforeId))
            ->latest('id')
            ->limit($limit + 1)
            ->get();

        return $entries
            ->take($limit)
            ->map(fn (RewardCityCashLedger $entry) => $this->ledgerPayload($entry))
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function ledgerPayload(RewardCityCashLedger $entry): array
    {
        return [
            'id' => (int) $entry->id,
            'direction' => $entry->direction,
            'amount' => (int) $entry->amount,
            'reason' => $entry->reason,
            'reference_type' => $entry->reference_type,
            'reference_id' => $entry->reference_id,
            'note' => $entry->note,
            'balance_after' => (int) $entry->balance_after,
            'created_at' => $entry->created_at?->toIso8601String(),
        ];
    }

    private function cityCashPerPoint(): int
    {
        return max(1, (int) config('atutu.rewards.city_cash_per_point', 1));
    }

    private function lockAccount(User $user): RewardCityCashAccount
    {
        $account = RewardCityCashAccount::query()
            ->where('user_id', $user->id)
            ->lockForUpdate()
            ->first();

        if ($account !== null) {
            return $account;
        }

        return RewardCityCashAccount::query()->create([
            'user_id' => $user->id,
            'balance' => 0,
            'currency' => $this->currency(),
            'lifetime_credit' => 0,
            'lifetime_debit' => 0,
        ]);
    }

    private function write(
        RewardCityCashAccount $account,
        string $direction,
        int $amount,
        string $reason,
        ?string $referenceType,
        ?int $referenceId,
        ?string $note,
    ): RewardCityCashLedger {
        return RewardCityCashLedger::query()->create([
            'account_id' => $account->id,
            'direction' => $direction,
            'amount' => $amount,
            'reason' => $reason,
            'reference_type' => $referenceType,
            'reference_id' => $referenceId,
            'note' => $note,
            'balance_after' => (int) $account->balance,
        ]);
    }
}