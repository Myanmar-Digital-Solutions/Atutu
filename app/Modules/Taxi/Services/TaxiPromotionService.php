<?php

namespace App\Modules\Taxi\Services;

use App\Modules\Taxi\Models\TaxiPromotion;
use App\Modules\Taxi\Models\TaxiPromotionRedemption;
use App\Modules\Taxi\Models\TaxiQuote;
use App\Modules\Taxi\Models\TaxiRide;
use App\Modules\Users\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TaxiPromotionService
{
    /**
     * Active promotions visible to a rider, with per-user eligibility applied.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function available(User $user): Collection
    {
        return TaxiPromotion::query()
            ->active()
            ->orderBy('id')
            ->get()
            ->filter(fn (TaxiPromotion $promotion) => $this->eligibleByHistory($user, $promotion))
            ->map(fn (TaxiPromotion $promotion) => $this->payload($promotion))
            ->values();
    }

    /**
     * Validate a code and compute the discount for a quoted fare.
     *
     * @return array{promotion: TaxiPromotion, discount: int}
     */
    public function preview(
        User $user,
        string $code,
        ?int $vehicleTypeId,
        int $subtotalFare,
    ): array {
        $promotion = $this->activeCode($code);
        $this->assertEligible($user, $promotion, $vehicleTypeId, $subtotalFare);

        return [
            'promotion' => $promotion,
            'discount' => $this->discountFor($promotion, $subtotalFare),
        ];
    }

    /**
     * Redeem a promotion when a quote is booked. Called inside the booking
     * transaction so usage limits cannot be oversold by parallel requests.
     */
    public function redeem(User $user, TaxiQuote $quote, TaxiRide $ride, int $subtotalFare): ?TaxiPromotionRedemption
    {
        $code = $quote->promotion_code;

        if ($code === null || trim((string) $code) === '') {
            return null;
        }

        /** @var TaxiPromotion|null $promotion */
        $promotion = TaxiPromotion::query()
            ->where('code', $this->normalize($code))
            ->lockForUpdate()
            ->first();

        if ($promotion === null) {
            throw ValidationException::withMessages([
                'promotion_code' => ['This promotion code is no longer available.'],
            ]);
        }

        $this->assertEligible($user, $promotion, (int) $ride->vehicle_type_id, $subtotalFare);

        $discount = $this->discountFor($promotion, $subtotalFare);
        $promotion->increment('used_count');

        return TaxiPromotionRedemption::query()->create([
            'promotion_id' => $promotion->id,
            'user_id' => $user->id,
            'ride_id' => $ride->id,
            'quote_id' => $quote->id,
            'code' => $promotion->code,
            'discount_amount' => $discount,
            'status' => TaxiPromotionRedemption::STATUS_APPLIED,
        ]);
    }

    /**
     * Return a redemption to the promotion pool when a ride never happens.
     */
    public function releaseForRide(TaxiRide $ride): void
    {
        if ($ride->promotion_id === null) {
            return;
        }

        DB::transaction(function () use ($ride): void {
            /** @var TaxiPromotionRedemption|null $redemption */
            $redemption = TaxiPromotionRedemption::query()
                ->where('ride_id', $ride->id)
                ->where('status', TaxiPromotionRedemption::STATUS_APPLIED)
                ->lockForUpdate()
                ->first();

            if ($redemption === null) {
                return;
            }

            $redemption->forceFill(['status' => TaxiPromotionRedemption::STATUS_CANCELLED])->save();

            TaxiPromotion::query()
                ->whereKey($redemption->promotion_id)
                ->where('used_count', '>', 0)
                ->decrement('used_count');
        });
    }

    public function discountFor(TaxiPromotion $promotion, int $subtotalFare): int
    {
        if ($subtotalFare <= 0) {
            return 0;
        }

        $discount = $promotion->type === TaxiPromotion::TYPE_PERCENT
            ? (int) round($subtotalFare * max(0, (int) $promotion->value) / 10000)
            : (int) $promotion->value;

        if ($promotion->max_discount !== null) {
            $discount = min($discount, (int) $promotion->max_discount);
        }

        return max(0, min($subtotalFare, $discount));
    }

    /**
     * @return array<string, mixed>
     */
    public function payload(TaxiPromotion $promotion): array
    {
        return [
            'id' => $promotion->id,
            'code' => $promotion->code,
            'name' => $promotion->name,
            'description' => $promotion->description,
            'type' => $promotion->type,
            'value' => (int) $promotion->value,
            'max_discount' => $promotion->max_discount,
            'min_fare' => (int) $promotion->min_fare,
            'vehicle_type_id' => $promotion->vehicle_type_id,
            'first_ride_only' => (bool) $promotion->first_ride_only,
            'ends_at' => optional($promotion->ends_at)->toIso8601String(),
            'remaining_uses' => $promotion->usage_limit === null
                ? null
                : max(0, (int) $promotion->usage_limit - (int) $promotion->used_count),
        ];
    }

    private function activeCode(string $code): TaxiPromotion
    {
        $promotion = TaxiPromotion::query()
            ->where('code', $this->normalize($code))
            ->first();

        if ($promotion === null || ! $promotion->isActive()) {
            throw ValidationException::withMessages([
                'promotion_code' => ['This promotion code is invalid or has expired.'],
            ]);
        }

        if (! $promotion->hasCapacity()) {
            throw ValidationException::withMessages([
                'promotion_code' => ['This promotion has been fully redeemed.'],
            ]);
        }

        return $promotion;
    }

    private function assertEligible(
        User $user,
        TaxiPromotion $promotion,
        ?int $vehicleTypeId,
        int $subtotalFare,
    ): void {
        if (! $promotion->isActive() || ! $promotion->hasCapacity()) {
            throw ValidationException::withMessages([
                'promotion_code' => ['This promotion code is invalid or has expired.'],
            ]);
        }

        if ($promotion->vehicle_type_id !== null
            && $vehicleTypeId !== null
            && (int) $promotion->vehicle_type_id !== $vehicleTypeId) {
            throw ValidationException::withMessages([
                'promotion_code' => ['This promotion does not apply to the selected ride type.'],
            ]);
        }

        if ($subtotalFare < (int) $promotion->min_fare) {
            throw ValidationException::withMessages([
                'promotion_code' => [
                    'This promotion needs a fare of at least '
                        .number_format((int) $promotion->min_fare).'.',
                ],
            ]);
        }

        $used = TaxiPromotionRedemption::query()
            ->where('promotion_id', $promotion->id)
            ->where('user_id', $user->id)
            ->where('status', TaxiPromotionRedemption::STATUS_APPLIED)
            ->count();

        if ($used >= max(1, (int) $promotion->per_user_limit)) {
            throw ValidationException::withMessages([
                'promotion_code' => ['You have already used this promotion.'],
            ]);
        }

        if ($promotion->first_ride_only && TaxiRide::query()
            ->where('rider_id', $user->id)
            ->where('status', TaxiRide::STATUS_COMPLETED)
            ->exists()) {
            throw ValidationException::withMessages([
                'promotion_code' => ['This promotion is only valid on your first ride.'],
            ]);
        }
    }

    private function eligibleByHistory(User $user, TaxiPromotion $promotion): bool
    {
        if (! $promotion->isActive() || ! $promotion->hasCapacity()) {
            return false;
        }

        $used = TaxiPromotionRedemption::query()
            ->where('promotion_id', $promotion->id)
            ->where('user_id', $user->id)
            ->where('status', TaxiPromotionRedemption::STATUS_APPLIED)
            ->count();

        if ($used >= max(1, (int) $promotion->per_user_limit)) {
            return false;
        }

        return ! $promotion->first_ride_only || ! TaxiRide::query()
            ->where('rider_id', $user->id)
            ->where('status', TaxiRide::STATUS_COMPLETED)
            ->exists();
    }

    private function normalize(string $code): string
    {
        return strtoupper(trim($code));
    }
}
