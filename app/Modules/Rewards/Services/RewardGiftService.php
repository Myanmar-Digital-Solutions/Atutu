<?php

declare(strict_types=1);

namespace App\Modules\Rewards\Services;

use App\Modules\Rewards\Models\RewardCityCashLedger;
use App\Modules\Rewards\Models\RewardGift;
use App\Modules\Rewards\Models\RewardVoucher;
use App\Modules\Users\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * City Gift: the catalogue a member spends City Cash or points on. Buying a gift
 * issues the voucher it promises and writes the money movement in the same
 * transaction, so a balance can never be taken without the reward appearing.
 */
class RewardGiftService
{
    public const PAID_WITH_POINTS = 'points';

    public const PAID_WITH_CITY_CASH = 'city_cash';

    public function __construct(
        private readonly RewardVoucherService $vouchers,
        private readonly RewardCityCashService $cityCash,
        private readonly RewardPointsService $points,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function purchase(User $user, RewardGift $gift, string $paidWith): array
    {
        if (! $gift->is_active) {
            throw ValidationException::withMessages(['gift' => ['This gift is no longer available.']]);
        }

        if (! in_array($paidWith, [self::PAID_WITH_POINTS, self::PAID_WITH_CITY_CASH], true)) {
            throw ValidationException::withMessages(['paid_with' => ['Choose points or City Cash.']]);
        }

        return DB::transaction(function () use ($user, $gift, $paidWith): array {
            $voucher = $this->vouchers->issue(
                $user,
                [
                    'title' => $gift->name,
                    'title_my' => $gift->name_my,
                    'body' => $gift->description,
                    'kind' => RewardVoucher::KIND_GIFT,
                    'value_amount' => $gift->price_amount,
                    'value_points' => $gift->price_points,
                    'expires_at' => now()->addYear()->endOfMonth(),
                ],
                issuedBy: RewardVoucher::ISSUER_GIFT,
                sourceReference: 'gift:'.$gift->slug,
            );

            if ($paidWith === self::PAID_WITH_POINTS) {
                $cost = (int) $gift->price_points;

                if ($cost <= 0) {
                    throw ValidationException::withMessages(['price_points' => ['This gift is not priced in points.']]);
                }

                $this->points->spend($user, $cost, 'City Gift: '.$gift->name);
            } else {
                $cost = (int) $gift->price_amount;

                if ($cost <= 0) {
                    throw ValidationException::withMessages(['price_amount' => ['This gift is not priced in City Cash.']]);
                }

                $this->cityCash->debit(
                    $user,
                    $cost,
                    RewardCityCashLedger::REASON_GIFT_PURCHASE,
                    RewardGift::class,
                    (int) $gift->id,
                    $gift->name,
                );
            }

            return [
                'voucher' => $this->vouchers->payload($voucher),
                'paid_with' => $paidWith,
                'spent' => $cost,
                'city_cash_balance' => $this->cityCash->balance($user),
                'points_balance' => $this->points->balance($user),
            ];
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function payload(RewardGift $gift): array
    {
        return [
            'id' => (int) $gift->id,
            'slug' => $gift->slug,
            'name' => $gift->name,
            'name_my' => $gift->name_my,
            'kind' => $gift->kind,
            'description' => $gift->description,
            'description_my' => $gift->description_my,
            'price_amount' => $gift->price_amount,
            'price_points' => $gift->price_points,
            'min_amount' => (int) $gift->min_amount,
            'currency' => $this->cityCash->currency(),
        ];
    }
}