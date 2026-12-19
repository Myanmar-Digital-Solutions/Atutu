<?php

declare(strict_types=1);

namespace App\Modules\Rewards\Services;

use App\Modules\Rewards\Models\RewardCityCashLedger;
use App\Modules\Rewards\Models\RewardTelcoOperator;
use App\Modules\Rewards\Models\RewardTelcoTopup;
use App\Modules\Users\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Mobile top-ups bought with City Cash.
 *
 * Points are not accepted here on purpose: the programme's shape is points ->
 * City Cash -> spend, and a lane that could be funded either way would need a way
 * to put points back into the expiry batches they came out of. Wallet-funded
 * airtime already exists in the Bills mini app, so this lane only covers what the
 * reward programme owns.
 *
 * No operator gateway is wired, so a top-up is created as `pending` and an admin
 * marks it delivered or failed; failing one returns the City Cash.
 */
class RewardTelcoService
{
    public function __construct(private readonly RewardCityCashService $cityCash) {}

    public function topUp(User $user, RewardTelcoOperator $operator, string $phone, int $amount): RewardTelcoTopup
    {
        if (! $operator->is_active) {
            throw ValidationException::withMessages(['operator' => ['That operator is not available right now.']]);
        }

        if ($amount <= 0) {
            throw ValidationException::withMessages(['amount' => ['Enter the airtime amount you want to send.']]);
        }

        $ceiling = (int) config('atutu.rewards.telco_max_amount', 100000);

        if ($amount > $ceiling) {
            throw ValidationException::withMessages([
                'amount' => ['A top-up can be up to '.number_format($ceiling).' '.$this->cityCash->currency().'.'],
            ]);
        }

        $phone = $this->normalizePhone($phone);

        return DB::transaction(function () use ($user, $operator, $phone, $amount): RewardTelcoTopup {
            $topup = RewardTelcoTopup::query()->create([
                'user_id' => $user->id,
                'operator_id' => $operator->id,
                'phone' => $phone,
                'amount' => $amount,
                'paid_with' => RewardTelcoTopup::PAID_WITH_CITY_CASH,
                'city_cash_spent' => $amount,
                'status' => RewardTelcoTopup::STATUS_PENDING,
            ]);

            $this->cityCash->debit(
                $user,
                $amount,
                RewardCityCashLedger::REASON_TOPUP,
                RewardTelcoTopup::class,
                (int) $topup->id,
                $operator->name.' top-up '.$phone,
            );

            return $topup->load('operator');
        });
    }

    public function markDelivered(RewardTelcoTopup $topup, ?string $reference = null): RewardTelcoTopup
    {
        $topup->status = RewardTelcoTopup::STATUS_DELIVERED;
        $topup->delivered_at = now();
        $topup->delivery_reference = $reference !== null && trim($reference) !== ''
            ? Str::limit(trim($reference), 80, '')
            : 'manual-'.now()->format('YmdHis');
        $topup->save();

        return $topup;
    }

    /**
     * Fail a pending top-up and give the City Cash back.
     */
    public function markFailed(RewardTelcoTopup $topup, User $member, ?string $reason = null): RewardTelcoTopup
    {
        if ($topup->status === RewardTelcoTopup::STATUS_FAILED) {
            return $topup;
        }

        return DB::transaction(function () use ($topup, $member, $reason): RewardTelcoTopup {
            $amount = (int) ($topup->city_cash_spent ?? $topup->amount);

            if ($amount > 0) {
                $this->cityCash->credit(
                    $member,
                    $amount,
                    RewardCityCashLedger::REASON_REFUND,
                    RewardTelcoTopup::class,
                    (int) $topup->id,
                    $reason !== null ? 'Top-up failed: '.$reason : 'Top-up failed',
                );
            }

            $topup->status = RewardTelcoTopup::STATUS_FAILED;
            $topup->save();

            return $topup;
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function operatorPayload(RewardTelcoOperator $operator): array
    {
        return [
            'id' => (int) $operator->id,
            'slug' => $operator->slug,
            'name' => $operator->name,
            'name_my' => $operator->name_my,
            'denominations' => $operator->denominationList(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function topupPayload(RewardTelcoTopup $topup): array
    {
        return [
            'id' => (int) $topup->id,
            'operator' => $topup->operator !== null ? $this->operatorPayload($topup->operator) : null,
            'phone' => $topup->phone,
            'amount' => (int) $topup->amount,
            'paid_with' => $topup->paid_with,
            'city_cash_spent' => $topup->city_cash_spent,
            'points_spent' => $topup->points_spent,
            'status' => $topup->status,
            'delivery_reference' => $topup->delivery_reference,
            'delivered_at' => $topup->delivered_at?->toIso8601String(),
            'created_at' => $topup->created_at?->toIso8601String(),
        ];
    }

    private function normalizePhone(string $phone): string
    {
        $digits = preg_replace('/[^\d+]/', '', $phone) ?? '';

        if (strlen($digits) < 7 || strlen($digits) > 20) {
            throw ValidationException::withMessages(['phone' => ['Enter a valid mobile number.']]);
        }

        return $digits;
    }
}