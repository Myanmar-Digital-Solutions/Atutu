<?php

namespace App\Modules\Mingalarpar\Services;

use App\Modules\Mingalarpar\Models\MarketCoupon;
use App\Modules\Mingalarpar\Models\MarketLocation;
use App\Modules\Mingalarpar\Models\MarketOffer;
use App\Modules\Mingalarpar\Models\MarketRedemption;
use App\Modules\Mingalarpar\Models\MarketRedemptionEvent;
use App\Modules\Mingalarpar\Models\MarketSavings;
use App\Modules\Mingalarpar\Models\MarketSavingsTransaction;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\TripAlerts\Models\TripAlert;
use App\Modules\TripAlerts\Services\TripAlertService;
use App\Modules\Users\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class MarketRedemptionService
{
    public function __construct(
        private readonly MarketEligibilityService $eligibility,
        private readonly NotificationService $notifications,
        private readonly AuditLogger $audit,
        private readonly TripAlertService $tripAlerts,
    ) {}

    /**
     * @return array{redemption: MarketRedemption, coupon: MarketCoupon, token: string}
     */
    public function redeem(User $user, MarketOffer $offer, ?MarketLocation $location = null): array
    {
        [$redemption, $token] = DB::transaction(function () use ($user, $offer, $location): array {
            $offer = MarketOffer::query()
                ->whereKey($offer->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $offer->load('merchant');
            $evaluation = $this->eligibility->evaluate($user, $offer);
            $this->eligibility->assertEligible($evaluation);

            if ($location !== null && (! $location->isActive() || $location->merchant_id !== $offer->merchant_id)) {
                throw ValidationException::withMessages([
                    'location_id' => ['This branch does not belong to the selected merchant.'],
                ]);
            }

            $location = $location ?? $offer->locations()->where('status', MarketLocation::STATUS_ACTIVE)->orderByDesc('is_primary')->first();

            $sequence = (int) MarketRedemption::query()
                ->where('user_id', $user->id)
                ->where('offer_id', $offer->id)
                ->max('sequence') + 1;

            $token = Str::random(48);
            $expiresAt = $this->couponExpiry($offer);

            $redemption = MarketRedemption::query()->create([
                'reference' => (string) Str::ulid(),
                'user_id' => $user->id,
                'merchant_id' => $offer->merchant_id,
                'offer_id' => $offer->id,
                'location_id' => $location?->id,
                'tier_key' => (string) ($evaluation['tier']?->key ?? 'none'),
                'tier_name' => (string) ($evaluation['tier']?->name ?? 'No card'),
                'sequence' => $sequence,
                'status' => MarketRedemption::STATUS_ACTIVE,
                'currency' => (string) config('mingalarpar.currency', 'MMK'),
                'token_hash' => hash('sha256', $token),
                'expires_at' => $expiresAt,
            ]);

            MarketCoupon::query()->create([
                'redemption_id' => $redemption->id,
                'offer_id' => $offer->id,
                'user_id' => $user->id,
                'code' => $this->uniqueCode(),
                'status' => MarketCoupon::STATUS_ACTIVE,
                'expires_at' => $expiresAt,
            ]);

            $this->recordEvent($redemption, MarketRedemptionEvent::EVENT_CREATED, $user, [
                'tier_key' => $redemption->tier_key,
                'expires_at' => $expiresAt->toIso8601String(),
            ]);

            return [$redemption, $token];
        });

        $redemption->load(['offer', 'merchant', 'location', 'coupon']);
        $coupon = $redemption->coupon;

        $this->notifications->notify(
            $user,
            'mingalarpar.coupon_issued',
            'Your Mingalarpar coupon is ready',
            $offer->title.' — show code '.$coupon->code.' at the merchant before '.$coupon->expires_at->format('d M Y H:i').'.',
            [
                'redemption_id' => $redemption->id,
                'reference' => $redemption->reference,
                'offer_id' => $offer->id,
                'merchant_id' => $offer->merchant_id,
                'code' => $coupon->code,
                'expires_at' => $coupon->expires_at->toIso8601String(),
            ],
        );

        $this->audit->log('mingalarpar.coupon_issued', $user, $redemption, [
            'offer_id' => $offer->id,
            'merchant_id' => $offer->merchant_id,
            'expires_at' => $coupon->expires_at->toIso8601String(),
        ]);

        $this->tripAlerts->trackMarketRedemption($redemption);

        return ['redemption' => $redemption, 'coupon' => $coupon, 'token' => $token];
    }

    public function validateCoupon(User $actor, string $code, ?string $token = null): MarketRedemption
    {
        $redemption = $this->redemptionForCode($code, $token);

        $outcome = DB::transaction(function () use ($actor, $redemption): array {
            $redemption = MarketRedemption::query()
                ->whereKey($redemption->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $redemption->load(['merchant', 'offer', 'coupon']);

            if ($redemption->merchant === null || ! $redemption->merchant->canManage($actor)) {
                throw new AuthorizationException('This coupon belongs to another merchant.');
            }

            if ($redemption->status !== MarketRedemption::STATUS_ACTIVE) {
                throw ValidationException::withMessages([
                    'code' => [$this->statusMessage($redemption->status)],
                ]);
            }

            // Commit the expiry before reporting it, otherwise the transaction rollback
            // would leave a stale active coupon behind.
            if ($redemption->isExpired()) {
                $this->expireInside($redemption, null);

                return ['expired' => true];
            }

            if ($redemption->offer === null || ! $redemption->offer->isAvailable()) {
                throw ValidationException::withMessages([
                    'code' => ['This offer is not available right now.'],
                ]);
            }

            $redemption->forceFill([
                'validated_at' => now(),
                'validated_by_user_id' => $actor->id,
            ])->save();

            $this->recordEvent($redemption, MarketRedemptionEvent::EVENT_VALIDATED, $actor);

            return ['redemption' => $this->hydrate($redemption)];
        });

        if (($outcome['expired'] ?? false) === true) {
            throw ValidationException::withMessages([
                'code' => ['This coupon has expired.'],
            ]);
        }

        return $outcome['redemption'];
    }

    public function resolveForMerchant(User $actor, string $reference): MarketRedemption
    {
        $redemption = MarketRedemption::query()->where('reference', $reference)->firstOrFail();
        $redemption->load('merchant');

        if ($redemption->merchant === null || ! $redemption->merchant->canManage($actor)) {
            throw new AuthorizationException('This coupon belongs to another merchant.');
        }

        return $redemption;
    }

    /**
     * @return array{redemption: MarketRedemption, savings: int, pending_savings: int}
     */
    public function complete(
        User $actor,
        MarketRedemption $redemption,
        int $billAmount,
        ?int $discountAmount = null,
        ?string $billProofPath = null,
    ): array {
        $result = DB::transaction(function () use ($actor, $redemption, $billAmount, $discountAmount, $billProofPath): array {
            $redemption = MarketRedemption::query()
                ->whereKey($redemption->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $redemption->load(['merchant', 'offer', 'coupon', 'location']);

            if ($redemption->merchant === null || ! $redemption->merchant->canManage($actor)) {
                throw new AuthorizationException('This coupon belongs to another merchant.');
            }

            if ($redemption->status === MarketRedemption::STATUS_COMPLETED) {
                throw ValidationException::withMessages([
                    'redemption' => ['This coupon has already been used.'],
                ]);
            }

            if ($redemption->status !== MarketRedemption::STATUS_ACTIVE) {
                throw ValidationException::withMessages([
                    'redemption' => [$this->statusMessage($redemption->status)],
                ]);
            }

            if ($redemption->isExpired()) {
                $this->expireInside($redemption, null);

                return ['expired' => true];
            }

            $offer = $redemption->offer;
            $coupon = $redemption->coupon;

            if ($offer === null || ! $offer->isAvailable()) {
                throw ValidationException::withMessages([
                    'redemption' => ['This offer is no longer available.'],
                ]);
            }

            if ($coupon === null || ! $coupon->isUsable()) {
                throw ValidationException::withMessages([
                    'redemption' => ['This coupon is no longer valid.'],
                ]);
            }

            if ($billProofPath === null || trim($billProofPath) === '') {
                throw ValidationException::withMessages([
                    'bill_proof' => ['Upload a photo of the bill so Atutu can verify the amount.'],
                ]);
            }

            if ($billAmount < (int) $offer->min_spend) {
                throw ValidationException::withMessages([
                    'bill_amount' => ['The bill must be at least '.number_format((int) $offer->min_spend).' A to use this coupon.'],
                ]);
            }

            $discount = $this->discountFor($offer, $billAmount, $discountAmount);
            $finalAmount = max(0, $billAmount - $discount);

            $redemption->forceFill([
                'status' => MarketRedemption::STATUS_PENDING,
                'bill_amount' => $billAmount,
                'bill_proof_path' => $billProofPath,
                'bill_submitted_at' => now(),
                'bill_reviewed_at' => null,
                'bill_reviewed_by' => null,
                'bill_review_note' => null,
                'discount_amount' => $discount,
                'final_amount' => $finalAmount,
                'validated_by_user_id' => $actor->id,
                'validated_at' => $redemption->validated_at ?? now(),
                'completed_at' => null,
            ])->save();

            $coupon->forceFill([
                'status' => MarketCoupon::STATUS_USED,
                'used_at' => now(),
            ])->save();

            $this->recordEvent($redemption, MarketRedemptionEvent::EVENT_BILL_SUBMITTED, $actor, [
                'bill_amount' => $billAmount,
                'discount_amount' => $discount,
                'final_amount' => $finalAmount,
                'bill_proof_path' => $billProofPath,
            ]);

            return [
                'redemption' => $this->hydrate($redemption),
                'savings' => 0,
                'pending_savings' => $discount,
            ];
        });

        if (($result['expired'] ?? false) === true) {
            throw ValidationException::withMessages([
                'redemption' => ['This coupon has expired.'],
            ]);
        }

        $this->notifications->notify(
            $result['redemption']->user_id,
            'mingalarpar.bill_submitted',
            'Your Mingalarpar bill is being reviewed',
            'You claimed '.number_format($result['pending_savings']).' A off a '
                .number_format((int) $result['redemption']->bill_amount).' A bill at '
                .($result['redemption']->merchant?->name ?? 'the merchant').'. Atutu will confirm it shortly.',
            [
                'redemption_id' => $result['redemption']->id,
                'reference' => $result['redemption']->reference,
                'offer_id' => $result['redemption']->offer_id,
                'merchant_id' => $result['redemption']->merchant_id,
                'bill_amount' => (int) $result['redemption']->bill_amount,
                'discount_amount' => $result['pending_savings'],
            ],
        );

        $this->audit->log('mingalarpar.bill_submitted', $actor, $result['redemption'], [
            'bill_amount' => $billAmount,
            'discount_amount' => $result['pending_savings'],
        ]);

        return $result;
    }

    public function approveBill(User $actor, MarketRedemption $redemption, ?string $note = null): MarketRedemption
    {
        $redemption = DB::transaction(function () use ($actor, $redemption, $note): MarketRedemption {
            $redemption = MarketRedemption::query()
                ->whereKey($redemption->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $redemption->load(['merchant', 'offer', 'coupon']);

            if ($redemption->status !== MarketRedemption::STATUS_PENDING) {
                throw ValidationException::withMessages([
                    'redemption' => [$this->statusMessage($redemption->status)],
                ]);
            }

            $discount = (int) $redemption->discount_amount;

            $redemption->forceFill([
                'status' => MarketRedemption::STATUS_COMPLETED,
                'completed_at' => now(),
                'validated_at' => $redemption->validated_at ?? now(),
                'bill_reviewed_at' => now(),
                'bill_reviewed_by' => $actor->id,
                'bill_review_note' => $note === null ? null : mb_substr($note, 0, 255),
            ])->save();

            $redemption->offer?->increment('redemption_count');

            if ($discount > 0) {
                $savings = MarketSavings::query()->firstOrCreate(
                    ['user_id' => $redemption->user_id],
                    ['lifetime_saved' => 0],
                );
                $savings->increment('lifetime_saved', $discount);

                MarketSavingsTransaction::query()->create([
                    'user_id' => $redemption->user_id,
                    'redemption_id' => $redemption->id,
                    'merchant_id' => $redemption->merchant_id,
                    'offer_id' => $redemption->offer_id,
                    'amount' => $discount,
                    'currency' => $redemption->currency,
                    'occurred_at' => now(),
                ]);
            }

            $this->recordEvent($redemption, MarketRedemptionEvent::EVENT_BILL_APPROVED, $actor, [
                'bill_amount' => (int) $redemption->bill_amount,
                'discount_amount' => $discount,
                'final_amount' => (int) $redemption->final_amount,
                'note' => $note,
            ]);

            return $this->hydrate($redemption);
        });

        $this->notifications->notify(
            $redemption->user_id,
            'mingalarpar.coupon_used',
            'Your Mingalarpar coupon was used',
            'You saved '.number_format((int) $redemption->discount_amount).' A at '
                .($redemption->merchant?->name ?? 'the merchant').'.',
            [
                'redemption_id' => $redemption->id,
                'reference' => $redemption->reference,
                'offer_id' => $redemption->offer_id,
                'merchant_id' => $redemption->merchant_id,
                'discount_amount' => (int) $redemption->discount_amount,
            ],
        );

        $this->audit->log('mingalarpar.bill_approved', $actor, $redemption, [
            'bill_amount' => (int) $redemption->bill_amount,
            'discount_amount' => (int) $redemption->discount_amount,
        ]);

        $this->tripAlerts->cancelForSource(TripAlert::SOURCE_MARKET_REDEMPTION, (int) $redemption->id);

        return $redemption;
    }

    public function rejectBill(User $actor, MarketRedemption $redemption, string $reason): MarketRedemption
    {
        $reason = mb_substr($reason, 0, 255);

        $redemption = DB::transaction(function () use ($actor, $redemption, $reason): MarketRedemption {
            $redemption = MarketRedemption::query()
                ->whereKey($redemption->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $redemption->load(['merchant', 'offer', 'coupon']);

            if ($redemption->status !== MarketRedemption::STATUS_PENDING) {
                throw ValidationException::withMessages([
                    'redemption' => [$this->statusMessage($redemption->status)],
                ]);
            }

            $rejected = [
                'bill_amount' => (int) $redemption->bill_amount,
                'discount_amount' => (int) $redemption->discount_amount,
                'bill_proof_path' => $redemption->bill_proof_path,
            ];

            $redemption->forceFill([
                'status' => MarketRedemption::STATUS_ACTIVE,
                'bill_amount' => null,
                'discount_amount' => 0,
                'final_amount' => null,
                'completed_at' => null,
                'bill_reviewed_at' => now(),
                'bill_reviewed_by' => $actor->id,
                'bill_review_note' => $reason,
            ])->save();

            $coupon = $redemption->coupon;

            if ($coupon !== null) {
                $coupon->forceFill($coupon->isExpired()
                    ? ['status' => MarketCoupon::STATUS_EXPIRED]
                    : ['status' => MarketCoupon::STATUS_ACTIVE, 'used_at' => null]
                )->save();
            }

            $this->recordEvent($redemption, MarketRedemptionEvent::EVENT_BILL_REJECTED, $actor, [
                ...$rejected,
                'reason' => $reason,
            ]);

            return $this->hydrate($redemption);
        });

        $this->notifications->notify(
            $redemption->user_id,
            'mingalarpar.bill_rejected',
            'Your Mingalarpar bill needs another look',
            $reason,
            [
                'redemption_id' => $redemption->id,
                'reference' => $redemption->reference,
                'offer_id' => $redemption->offer_id,
                'merchant_id' => $redemption->merchant_id,
            ],
        );

        $this->audit->log('mingalarpar.bill_rejected', $actor, $redemption, ['reason' => $reason]);

        return $redemption;
    }

    public function cancel(User $actor, MarketRedemption $redemption): MarketRedemption
    {
        if ($redemption->user_id !== $actor->id) {
            throw new AuthorizationException('This coupon belongs to another cardholder.');
        }

        $cancelled = DB::transaction(function () use ($actor, $redemption): MarketRedemption {
            $redemption = MarketRedemption::query()
                ->whereKey($redemption->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($redemption->status !== MarketRedemption::STATUS_ACTIVE) {
                throw ValidationException::withMessages([
                    'redemption' => [$this->statusMessage($redemption->status)],
                ]);
            }

            $redemption->forceFill([
                'status' => MarketRedemption::STATUS_CANCELLED,
                'cancelled_at' => now(),
            ])->save();

            $redemption->coupon?->forceFill(['status' => MarketCoupon::STATUS_VOID])->save();

            $this->recordEvent($redemption, MarketRedemptionEvent::EVENT_CANCELLED, $actor);

            return $this->hydrate($redemption);
        });

        $this->tripAlerts->cancelForSource(TripAlert::SOURCE_MARKET_REDEMPTION, (int) $cancelled->id);

        return $cancelled;
    }

    public function void(User $actor, MarketRedemption $redemption, string $reason): MarketRedemption
    {
        $voided = DB::transaction(function () use ($actor, $redemption, $reason): MarketRedemption {
            $redemption = MarketRedemption::query()
                ->whereKey($redemption->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $redemption->load(['merchant', 'offer', 'coupon']);

            if ($actor->isAdmin() === false
                && ($redemption->merchant === null || ! $redemption->merchant->canManage($actor))) {
                throw new AuthorizationException('This coupon belongs to another merchant.');
            }

            if (! in_array($redemption->status, [
                MarketRedemption::STATUS_ACTIVE,
                MarketRedemption::STATUS_PENDING,
                MarketRedemption::STATUS_COMPLETED,
            ], true)) {
                throw ValidationException::withMessages([
                    'redemption' => [$this->statusMessage($redemption->status)],
                ]);
            }

            if ($redemption->status === MarketRedemption::STATUS_COMPLETED) {
                $transaction = MarketSavingsTransaction::query()
                    ->where('redemption_id', $redemption->id)
                    ->first();

                if ($transaction !== null) {
                    $savings = MarketSavings::query()
                        ->where('user_id', $redemption->user_id)
                        ->lockForUpdate()
                        ->first();

                    if ($savings !== null) {
                        $savings->forceFill([
                            'lifetime_saved' => max(0, (int) $savings->lifetime_saved - (int) $transaction->amount),
                        ])->save();
                    }

                    $transaction->delete();
                }

                if ($redemption->offer !== null && (int) $redemption->offer->redemption_count > 0) {
                    $redemption->offer->decrement('redemption_count');
                }
            }

            $redemption->forceFill([
                'status' => MarketRedemption::STATUS_VOIDED,
                'voided_at' => now(),
                'void_reason' => mb_substr($reason, 0, 255),
            ])->save();

            $redemption->coupon?->forceFill(['status' => MarketCoupon::STATUS_VOID])->save();

            $this->recordEvent($redemption, MarketRedemptionEvent::EVENT_VOIDED, $actor, [
                'reason' => $reason,
                'discount_amount' => $redemption->discount_amount,
            ]);

            return $this->hydrate($redemption);
        });

        $this->tripAlerts->cancelForSource(TripAlert::SOURCE_MARKET_REDEMPTION, (int) $voided->id);

        return $voided;
    }

    public function expireOverdue(): int
    {
        $expired = 0;

        MarketRedemption::query()
            ->where('status', MarketRedemption::STATUS_ACTIVE)
            ->where('expires_at', '<=', now())
            ->orderBy('id')
            ->chunkById(200, function ($redemptions) use (&$expired): void {
                foreach ($redemptions as $redemption) {
                    DB::transaction(function () use ($redemption, &$expired): void {
                        $locked = MarketRedemption::query()
                            ->whereKey($redemption->getKey())
                            ->lockForUpdate()
                            ->first();

                        if ($locked === null
                            || $locked->status !== MarketRedemption::STATUS_ACTIVE
                            || ! $locked->isExpired()) {
                            return;
                        }

                        $this->expireInside($locked, null);
                        $expired++;

                        $this->notifications->notify(
                            $locked->user_id,
                            'mingalarpar.coupon_expired',
                            'Your Mingalarpar coupon expired',
                            'The coupon for '.($locked->offer?->title ?? 'your offer').' is no longer valid.',
                            [
                                'redemption_id' => $locked->id,
                                'reference' => $locked->reference,
                                'offer_id' => $locked->offer_id,
                            ],
                        );
                    });
                }
            });

        return $expired;
    }

    public function discountFor(MarketOffer $offer, int $billAmount, ?int $discountAmount = null): int
    {
        $value = (int) $offer->discount_value;

        $discount = match ($offer->discount_type) {
            MarketOffer::DISCOUNT_PERCENT => intdiv($billAmount * max(0, min(100, $value)), 100),
            MarketOffer::DISCOUNT_FIXED, MarketOffer::DISCOUNT_PROMO_CODE => $value,
            MarketOffer::DISCOUNT_BOGO => $value > 0 ? $value : (int) ($offer->discounted_price ?? $offer->original_price ?? 0),
            MarketOffer::DISCOUNT_FREE_ITEM => $value > 0 ? $value : (int) ($offer->discounted_price ?? 0),
            MarketOffer::DISCOUNT_PACKAGE => $offer->original_price !== null && $offer->discounted_price !== null
                ? max(0, (int) $offer->original_price - (int) $offer->discounted_price)
                : $value,
            MarketOffer::DISCOUNT_CUSTOM => (int) ($discountAmount ?? 0),
            default => 0,
        };

        if ($offer->discount_type === MarketOffer::DISCOUNT_CUSTOM && $discountAmount === null) {
            throw ValidationException::withMessages([
                'discount_amount' => ['A discount amount is required for a custom offer.'],
            ]);
        }

        if ($offer->max_discount !== null) {
            $discount = min($discount, (int) $offer->max_discount);
        }

        return max(0, min($billAmount, $discount));
    }

    public function hydrate(MarketRedemption $redemption): MarketRedemption
    {
        return $redemption->refresh()->load([
            'offer.merchant',
            'offer.category',
            'offer.media',
            'merchant',
            'location',
            'coupon',
            'events',
        ]);
    }

    private function redemptionForCode(string $code, ?string $token): MarketRedemption
    {
        $code = trim($code);

        if ($token !== null && $token !== '') {
            $redemption = MarketRedemption::query()
                ->where('reference', $code)
                ->first();

            if ($redemption === null || ! hash_equals($redemption->token_hash, hash('sha256', $token))) {
                throw ValidationException::withMessages([
                    'code' => ['This coupon code or token is invalid.'],
                ]);
            }

            return $redemption;
        }

        $coupon = MarketCoupon::query()
            ->where('code', mb_strtoupper($code))
            ->with('redemption')
            ->first();

        if ($coupon === null || $coupon->redemption === null) {
            throw ValidationException::withMessages([
                'code' => ['This coupon code is invalid.'],
            ]);
        }

        return $coupon->redemption;
    }

    private function uniqueCode(): string
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

        do {
            $raw = '';
            for ($i = 0; $i < 8; $i++) {
                $raw .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
            $code = 'MP-'.substr($raw, 0, 4).'-'.substr($raw, 4, 4);
        } while (MarketCoupon::query()->where('code', $code)->exists());

        return $code;
    }

    private function couponExpiry(MarketOffer $offer): \Illuminate\Support\Carbon
    {
        $days = max(1, (int) config('mingalarpar.market.coupon_ttl_days', 30));
        $expiresAt = now()->addDays($days);

        if ($offer->ends_at !== null && $offer->ends_at->lt($expiresAt)) {
            $expiresAt = $offer->ends_at->copy();
        }

        return $expiresAt;
    }

    private function expireInside(MarketRedemption $redemption, ?User $actor): void
    {
        $redemption->forceFill(['status' => MarketRedemption::STATUS_EXPIRED])->save();
        $redemption->coupon?->forceFill(['status' => MarketCoupon::STATUS_EXPIRED])->save();
        $this->recordEvent($redemption, MarketRedemptionEvent::EVENT_EXPIRED, $actor);
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function recordEvent(MarketRedemption $redemption, string $event, ?User $actor, array $metadata = []): void
    {
        MarketRedemptionEvent::query()->create([
            'redemption_id' => $redemption->id,
            'event' => $event,
            'actor_user_id' => $actor?->id,
            'metadata' => $metadata === [] ? null : $metadata,
            'created_at' => now(),
        ]);
    }

    private function statusMessage(string $status): string
    {
        return match ($status) {
            MarketRedemption::STATUS_PENDING => 'This coupon is waiting for Atutu to approve the bill.',
            MarketRedemption::STATUS_COMPLETED => 'This coupon has already been used.',
            MarketRedemption::STATUS_EXPIRED => 'This coupon has expired.',
            MarketRedemption::STATUS_CANCELLED => 'This coupon was cancelled by the cardholder.',
            MarketRedemption::STATUS_VOIDED => 'This coupon was voided.',
            default => 'This coupon cannot be used in its current state.',
        };
    }
}
