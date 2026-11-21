<?php

namespace App\Modules\Mingalarpar\Services;

use App\Modules\Mingalarpar\Models\MingalarparCard;
use App\Modules\Mingalarpar\Models\MingalarparOffer;
use App\Modules\Mingalarpar\Models\MingalarparPartner;
use App\Modules\Mingalarpar\Models\MingalarparRedemption;
use App\Modules\Mingalarpar\Models\MingalarparTier;
use App\Modules\MiniApps\Models\Business;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class MingalarparService
{
    public function __construct(
        private readonly WalletService $wallets,
        private readonly PaymentService $payments,
        private readonly NotificationService $notifications,
        private readonly MingalarparTokenService $tokens,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @return Collection<int, MingalarparOffer>
     */
    public function availableOffers(?User $user = null): Collection
    {
        return MingalarparOffer::query()
            ->available()
            ->whereHas('tier', fn (Builder $query) => $query->where('is_active', true))
            ->with('tier')
            ->withCount('cards')
            ->when($user, fn (Builder $query) => $query->withCount([
                'cards as user_active_cards_count' => fn (Builder $cards) => $cards
                    ->where('user_id', $user->id)
                    ->current(),
            ]))
            ->orderBy('position')
            ->orderBy('price')
            ->get();
    }

    /**
     * @return array<string, mixed>
     */
    public function overview(User $user): array
    {
        $cards = MingalarparCard::query()
            ->where('user_id', $user->id)
            ->with(['tier', 'offer'])
            ->orderByDesc('id')
            ->limit(20)
            ->get()
            ->filter(fn (MingalarparCard $card) => $card->isCurrent())
            ->sortByDesc(fn (MingalarparCard $card) => ((int) ($card->tier?->rank ?? 0) * 1000)
                + (int) ($card->offer?->bonus_discount_percent ?? 0))
            ->values();

        $now = now($this->timezone());
        $monthStart = $this->storageTime($now->copy()->startOfMonth());
        $monthEnd = $this->storageTime($now->copy()->endOfMonth());

        $thisMonth = MingalarparRedemption::query()
            ->confirmed()
            ->where('user_id', $user->id)
            ->whereBetween('redeemed_at', [$monthStart, $monthEnd]);

        $total = MingalarparRedemption::query()
            ->confirmed()
            ->where('user_id', $user->id);

        $primary = $cards->first();
        $monthlyUsed = (int) (clone $thisMonth)->count();
        $primaryMonthlyUsed = $primary === null
            ? 0
            : (int) MingalarparRedemption::query()
                ->confirmed()
                ->where('card_id', $primary->id)
                ->whereBetween('redeemed_at', [$monthStart, $monthEnd])
                ->count();
        $monthlyLimit = $this->positiveLimit($primary?->tier?->monthly_usage_limit);

        $benefit = null;

        if ($primary !== null && $primary->tier !== null) {
            $base = (int) $primary->tier->discount_percent;
            $bonus = max(0, min(100, (int) ($primary->offer?->bonus_discount_percent ?? 0)));
            $percent = max(0, min(100, $base + $bonus));

            $benefit = [
                'card_id' => $primary->id,
                'card_number' => $primary->card_number,
                'tier_key' => $primary->tier->key,
                'tier_name' => $primary->tier->name,
                'discount_percent' => $percent,
                'base_discount_percent' => $base,
                'bonus_discount_percent' => $bonus,
                'max_discount' => $primary->tier->max_discount,
                'min_spend' => $primary->tier->min_spend,
                'monthly_limit' => $monthlyLimit,
                'monthly_used' => $primaryMonthlyUsed,
                'monthly_remaining' => $monthlyLimit === null ? null : max(0, $monthlyLimit - $primaryMonthlyUsed),
                'expires_at' => optional($primary->expires_at)->toIso8601String(),
            ];
        }

        $partnersCount = MingalarparPartner::query()
            ->active()
            ->whereHas('business', fn (Builder $query) => $query
                ->where('is_active', true)
                ->whereNull('deleted_at'))
            ->count();

        return [
            'cards' => $cards,
            'benefit' => $benefit,
            'offers' => $this->availableOffers($user),
            'partner' => $this->partnerForUser($user),
            'stats' => [
                'savings_total' => (int) (clone $total)->sum('discount_amount'),
                'savings_this_month' => (int) (clone $thisMonth)->sum('discount_amount'),
                'visits_total' => (int) (clone $total)->count(),
                'visits_this_month' => $monthlyUsed,
                'partners_count' => $partnersCount,
            ],
            'usage' => [
                'monthly_limit' => $monthlyLimit,
                'monthly_used' => $primaryMonthlyUsed,
                'monthly_remaining' => $monthlyLimit === null ? null : max(0, $monthlyLimit - $primaryMonthlyUsed),
            ],
            'recent_redemptions' => $this->redemptionsFor($user, 10),
        ];
    }

    public function purchase(User $user, MingalarparOffer $offer, bool $useWallet = true): MingalarparCard
    {
        if (! $useWallet) {
            throw ValidationException::withMessages([
                'use_wallet' => ['Mingalarpar cards are paid from your Atutu Wallet.'],
            ]);
        }

        return $this->issueCard($user, $offer, true, null, null);
    }

    public function grant(
        User $admin,
        User $user,
        MingalarparOffer $offer,
        ?CarbonInterface $expiresAt = null,
    ): MingalarparCard {
        if (! $admin->isAdmin()) {
            throw new AuthorizationException('Only administrators can grant Mingalarpar cards.');
        }

        return $this->issueCard($user, $offer, false, $admin, $expiresAt);
    }

    public function renew(User $user, MingalarparCard $card): MingalarparCard
    {
        $this->assertOwner($user, $card);
        $card->loadMissing(['offer', 'tier']);

        if ($card->status === MingalarparCard::STATUS_CANCELLED) {
            throw ValidationException::withMessages([
                'card' => ['A cancelled card cannot be renewed. Buy a new card instead.'],
            ]);
        }

        $offer = $card->offer;

        if ($offer === null || ! $offer->isStandard()) {
            throw ValidationException::withMessages([
                'card' => ['Only annual Mingalarpar cards can be renewed.'],
            ]);
        }

        if (! $offer->is_active || ($offer->ends_at !== null && $offer->ends_at->isPast())) {
            throw ValidationException::withMessages([
                'card' => ['This card product is no longer available for renewal.'],
            ]);
        }

        $price = max(0, (int) $offer->price);
        $base = $card->expires_at !== null && $card->expires_at->isFuture()
            ? $card->expires_at->copy()
            : now();
        $expiresAt = $base->addDays(max(1, (int) $offer->duration_days));

        if ($offer->ends_at !== null && $expiresAt->gt($offer->ends_at)) {
            $expiresAt = $offer->ends_at->copy();
        }

        return DB::transaction(function () use ($user, $card, $offer, $price, $expiresAt): MingalarparCard {
            if ($price > 0) {
                $this->wallets->debit(
                    $user,
                    $price,
                    WalletTransaction::REASON_MEMBERSHIP,
                    $card,
                    'Mingalarpar renewal: '.$offer->name,
                );

                $payment = $this->payments->recordWalletCharge(
                    $user,
                    $price,
                    'Mingalarpar renewal: '.$offer->name,
                    $card,
                    [
                        'purpose' => 'mingalarpar_renewal',
                        'offer_id' => $offer->id,
                        'tier_id' => $card->tier_id,
                    ],
                );

                $card->forceFill(['payment_id' => $payment->id])->save();
            }

            $card->forceFill([
                'status' => MingalarparCard::STATUS_ACTIVE,
                'expires_at' => $expiresAt,
                'cancelled_at' => null,
                'cancel_reason' => null,
            ])->save();

            $this->notifications->notify(
                $user,
                'mingalarpar.card_renewed',
                $card->tier?->name.' card renewed',
                'Your Mingalarpar card is valid until '.$expiresAt->toFormattedDateString().'.',
                [
                    'card_id' => $card->id,
                    'card_number' => $card->card_number,
                    'expires_at' => $expiresAt->toIso8601String(),
                ],
            );

            $this->audit->log('mingalarpar.card_renewed', $user, $card, [
                'offer_id' => $offer->id,
                'price_paid' => $price,
                'expires_at' => $expiresAt->toIso8601String(),
            ]);

            return $card->refresh()->load(['tier', 'offer']);
        });
    }

    public function cancel(User $user, MingalarparCard $card, ?string $reason = null): MingalarparCard
    {
        $this->assertOwner($user, $card);

        if (! $card->isCurrent()) {
            throw ValidationException::withMessages([
                'card' => ['Only an active card can be cancelled.'],
            ]);
        }

        $card->forceFill([
            'status' => MingalarparCard::STATUS_CANCELLED,
            'cancelled_at' => now(),
            'cancel_reason' => $reason === null ? null : mb_substr($reason, 0, 255),
        ])->save();

        $this->notifications->notify(
            $user,
            'mingalarpar.card_cancelled',
            'Mingalarpar card cancelled',
            'Your '.($card->tier?->name ?? 'Mingalarpar').' card is no longer active.',
            ['card_id' => $card->id, 'card_number' => $card->card_number],
        );

        $this->audit->log('mingalarpar.card_cancelled', $user, $card, [
            'reason' => $reason,
        ]);

        return $card->refresh()->load(['tier', 'offer']);
    }

    /**
     * @return array{token: string, expires_at: string, ttl: int, card: MingalarparCard}
     */
    public function qrToken(User $user, MingalarparCard $card): array
    {
        $this->assertOwner($user, $card);
        $card->loadMissing(['tier', 'offer']);

        if (! $card->isCurrent()) {
            throw ValidationException::withMessages([
                'card' => ['This card is not active. Renew it before showing the QR code.'],
            ]);
        }

        return [
            ...$this->tokens->issue($card),
            'card' => $card,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function quote(User $actor, string $token, int $billAmount, ?int $businessId = null): array
    {
        $partner = $this->partnerFor($actor, $businessId);
        $card = $this->cardFromToken($token);

        return $this->evaluate($card, $partner, $billAmount);
    }

    /**
     * @return array<string, mixed>
     */
    public function redeem(
        User $actor,
        string $token,
        int $billAmount,
        ?string $note = null,
        ?int $businessId = null,
    ): MingalarparRedemption {
        $partner = $this->partnerFor($actor, $businessId);
        $payload = $this->tokens->parse($token);

        return DB::transaction(function () use ($actor, $partner, $payload, $billAmount, $note): MingalarparRedemption {
            $card = MingalarparCard::query()
                ->whereKey($payload['card_id'])
                ->lockForUpdate()
                ->first();

            if ($card === null || $card->user_id !== $payload['user_id']) {
                throw ValidationException::withMessages([
                    'token' => ['This card code does not belong to an active Mingalarpar card.'],
                ]);
            }

            $card->load(['tier', 'offer', 'user']);
            $evaluation = $this->evaluate($card, $partner, $billAmount);

            if (! $evaluation['eligible']) {
                throw ValidationException::withMessages([
                    'card' => $evaluation['reasons'],
                ]);
            }

            $redemption = MingalarparRedemption::query()->create([
                'card_id' => $card->id,
                'user_id' => $card->user_id,
                'business_id' => $partner->business_id,
                'partner_id' => $partner->id,
                'offer_id' => $card->offer_id,
                'tier_key' => $evaluation['card']['tier_key'],
                'tier_name' => $evaluation['card']['tier_name'],
                'bill_amount' => $billAmount,
                'base_discount_percent' => $evaluation['base_discount_percent'],
                'bonus_discount_percent' => $evaluation['bonus_discount_percent'],
                'discount_percent' => $evaluation['discount_percent'],
                'discount_amount' => $evaluation['discount_amount'],
                'final_amount' => $evaluation['final_amount'],
                'status' => MingalarparRedemption::STATUS_CONFIRMED,
                'verified_by_user_id' => $actor->id,
                'note' => $note === null ? null : mb_substr($note, 0, 255),
                'redeemed_at' => now(),
            ]);

            $card->forceFill(['last_redeemed_at' => now()])->save();

            $this->notifications->notify(
                $card->user_id,
                'mingalarpar.discount_redeemed',
                'You saved '.number_format($evaluation['discount_amount']).' A',
                'Your '.$evaluation['card']['tier_name'].' card was used at '
                    .($partner->business?->name ?? 'a Mingalarpar partner').'.',
                [
                    'redemption_id' => $redemption->id,
                    'business_id' => $partner->business_id,
                    'discount_amount' => $evaluation['discount_amount'],
                ],
            );

            $this->audit->log('mingalarpar.redeemed', $actor, $redemption, [
                'card_id' => $card->id,
                'business_id' => $partner->business_id,
                'bill_amount' => $billAmount,
                'discount_amount' => $evaluation['discount_amount'],
            ]);

            return $redemption->refresh()->load(['business', 'card', 'user']);
        });
    }

    public function voidRedemption(
        User $actor,
        MingalarparRedemption $redemption,
        string $reason,
        ?int $businessId = null,
    ): MingalarparRedemption {
        $redemption = DB::transaction(function () use ($actor, $redemption, $reason, $businessId): MingalarparRedemption {
            // Lock the card before the redemption, matching redeem()'s lock ordering.
            MingalarparCard::query()
                ->whereKey($redemption->card_id)
                ->lockForUpdate()
                ->first();

            $redemption = MingalarparRedemption::query()
                ->whereKey($redemption->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if (! $actor->isAdmin()) {
                $partner = $this->partnerFor($actor, $businessId);

                if ($redemption->partner_id !== $partner->id) {
                    throw new AuthorizationException('This redemption belongs to another partner.');
                }
            }

            if ($redemption->status !== MingalarparRedemption::STATUS_CONFIRMED) {
                throw ValidationException::withMessages([
                    'redemption' => ['Only a confirmed redemption can be voided.'],
                ]);
            }

            $redemption->forceFill([
                'status' => MingalarparRedemption::STATUS_VOIDED,
                'voided_at' => now(),
                'voided_by_user_id' => $actor->id,
                'void_reason' => mb_substr($reason, 0, 255),
            ])->save();

            return $redemption;
        });

        $this->notifications->notify(
            $redemption->user_id,
            'mingalarpar.redemption_voided',
            'Mingalarpar redemption voided',
            'A discount of '.number_format($redemption->discount_amount)
                .' A at '.($redemption->business?->name ?? 'a partner').' was voided.',
            ['redemption_id' => $redemption->id, 'reason' => $reason],
        );

        $this->audit->log('mingalarpar.redemption_voided', $actor, $redemption, [
            'reason' => $reason,
        ]);

        return $redemption->refresh()->load(['business', 'card', 'user']);
    }

    /**
     * @return array<string, mixed>
     */
    public function partnerSummary(MingalarparPartner $partner): array
    {
        $partner->loadMissing('business.area');
        $now = now($this->timezone());
        $dayStart = $this->storageTime($now->copy()->startOfDay());
        $dayEnd = $this->storageTime($now->copy()->endOfDay());
        $monthStart = $this->storageTime($now->copy()->startOfMonth());
        $monthEnd = $this->storageTime($now->copy()->endOfMonth());

        $todayQuery = MingalarparRedemption::query()
            ->confirmed()
            ->where('partner_id', $partner->id)
            ->whereBetween('redeemed_at', [$dayStart, $dayEnd]);

        $monthQuery = MingalarparRedemption::query()
            ->confirmed()
            ->where('partner_id', $partner->id)
            ->whereBetween('redeemed_at', [$monthStart, $monthEnd]);

        $totalQuery = MingalarparRedemption::query()
            ->confirmed()
            ->where('partner_id', $partner->id);

        return [
            'partner' => $partner,
            'stats' => [
                'today_count' => (int) (clone $todayQuery)->count(),
                'today_members' => (int) (clone $todayQuery)->distinct()->count('user_id'),
                'today_discount' => (int) (clone $todayQuery)->sum('discount_amount'),
                'month_count' => (int) (clone $monthQuery)->count(),
                'month_discount' => (int) (clone $monthQuery)->sum('discount_amount'),
                'total_count' => (int) (clone $totalQuery)->count(),
                'total_discount' => (int) (clone $totalQuery)->sum('discount_amount'),
            ],
            'recent' => $this->partnerRedemptions($partner, 10),
        ];
    }

    /**
     * @return Collection<int, MingalarparRedemption>
     */
    public function partnerRedemptions(MingalarparPartner $partner, int $limit = 30): Collection
    {
        return MingalarparRedemption::query()
            ->where('partner_id', $partner->id)
            ->with(['business', 'card', 'user'])
            ->orderByDesc('redeemed_at')
            ->orderByDesc('id')
            ->limit(max(1, min(100, $limit)))
            ->get();
    }

    /**
     * @return Collection<int, MingalarparRedemption>
     */
    public function redemptionsFor(User $user, int $limit = 30): Collection
    {
        return MingalarparRedemption::query()
            ->where('user_id', $user->id)
            ->with(['business', 'card'])
            ->orderByDesc('redeemed_at')
            ->orderByDesc('id')
            ->limit(max(1, min(100, $limit)))
            ->get();
    }

    /**
     * @return Collection<int, MingalarparPartner>
     */
    public function partners(?string $search = null, ?string $category = null, int $limit = 50): Collection
    {
        $term = trim((string) $search);
        $like = '%'.addcslashes($term, '%_\\').'%';

        return MingalarparPartner::query()
            ->active()
            ->whereHas('business', function (Builder $query) use ($term, $like, $category): void {
                $query->where('is_active', true)
                    ->whereNull('deleted_at')
                    ->when($term !== '', fn (Builder $business) => $business->where('name', 'like', $like))
                    ->when($category !== null && $category !== '', fn (Builder $business) => $business->where('category', $category));
            })
            ->with('business.area')
            ->limit(max(1, min(100, $limit)))
            ->get()
            ->sortBy(fn (MingalarparPartner $partner) => $partner->business?->name ?? '')
            ->values();
    }

    public function partnerForUser(User $user, ?int $businessId = null): ?MingalarparPartner
    {
        $businessIds = $this->linkedBusinessIds($user);

        if ($businessId !== null) {
            $businessIds = array_values(array_intersect($businessIds, [$businessId]));
        }

        if ($businessIds === []) {
            return null;
        }

        return MingalarparPartner::query()
            ->whereIn('business_id', $businessIds)
            ->with('business.area')
            ->first();
    }

    /**
     * @return list<int>
     */
    private function linkedBusinessIds(User $user): array
    {
        $vendor = Vendor::query()->where('user_id', $user->id)->first();

        return $vendor === null
            ? []
            : $vendor->businesses()->pluck('businesses.id')->all();
    }

    public function partnerFor(User $user, ?int $businessId = null): MingalarparPartner
    {
        if ($user->isAdmin()) {
            if ($businessId === null) {
                throw ValidationException::withMessages([
                    'business_id' => ['Administrators must choose a partner business.'],
                ]);
            }

            $partner = MingalarparPartner::query()
                ->where('business_id', $businessId)
                ->with('business.area')
                ->first();
        } else {
            $businessIds = $this->linkedBusinessIds($user);

            if ($businessIds === []) {
                throw new AuthorizationException('Your account is not linked to a Mingalarpar partner business.');
            }

            if ($businessId !== null) {
                $businessIds = array_values(array_intersect($businessIds, [$businessId]));
            }

            $partner = $businessIds === []
                ? null
                : MingalarparPartner::query()
                    ->whereIn('business_id', $businessIds)
                    ->with('business.area')
                    ->first();
        }

        if ($partner === null) {
            throw new AuthorizationException('This business is not a Mingalarpar partner.');
        }

        if (! $partner->isUsable()) {
            throw new AuthorizationException('This Mingalarpar partner is suspended or inactive.');
        }

        return $partner;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function upsertPartner(User $admin, array $data): MingalarparPartner
    {
        if (! $admin->isAdmin()) {
            throw new AuthorizationException('Only administrators can manage Mingalarpar partners.');
        }

        $business = Business::query()
            ->where('is_active', true)
            ->findOrFail($data['business_id']);

        $partner = MingalarparPartner::query()->firstOrNew([
            'business_id' => $business->id,
        ]);

        if (! $partner->exists) {
            $partner->fill([
                'status' => MingalarparPartner::STATUS_ACTIVE,
                'monthly_limit_per_user' => null,
                'daily_limit_per_user' => 1,
                'joined_at' => now(),
                'is_active' => true,
            ]);
        }

        foreach ([
            'status',
            'tier_discounts',
            'max_discount',
            'min_spend',
            'monthly_limit_per_user',
            'daily_limit_per_user',
            'note',
            'joined_at',
            'is_active',
        ] as $attribute) {
            if (! array_key_exists($attribute, $data)) {
                continue;
            }

            $partner->{$attribute} = match ($attribute) {
                'status' => $data['status'] ?? MingalarparPartner::STATUS_ACTIVE,
                'joined_at' => $data['joined_at'] ?? now(),
                'is_active' => $data['is_active'] ?? true,
                default => $data[$attribute],
            };
        }

        $partner->save();

        $this->audit->log('mingalarpar.partner_upserted', $admin, $partner, [
            'business_id' => $business->id,
        ]);

        return $partner->refresh()->load('business.area');
    }

    public function expireOverdue(): int
    {
        return MingalarparCard::query()
            ->where('status', MingalarparCard::STATUS_ACTIVE)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now())
            ->update(['status' => MingalarparCard::STATUS_EXPIRED]);
    }

    /**
     * @return array<string, mixed>
     */
    private function evaluate(MingalarparCard $card, MingalarparPartner $partner, int $billAmount): array
    {
        $card->loadMissing(['tier', 'offer', 'user']);
        $partner->loadMissing('business');
        $tier = $card->tier;
        $offer = $card->offer;

        if ($tier === null || $offer === null) {
            throw ValidationException::withMessages([
                'card' => ['This Mingalarpar card has no benefit configured.'],
            ]);
        }

        $now = now($this->timezone());
        $monthStart = $this->storageTime($now->copy()->startOfMonth());
        $monthEnd = $this->storageTime($now->copy()->endOfMonth());
        $dayStart = $this->storageTime($now->copy()->startOfDay());
        $dayEnd = $this->storageTime($now->copy()->endOfDay());

        $monthlyUsed = MingalarparRedemption::query()
            ->confirmed()
            ->where('card_id', $card->id)
            ->whereBetween('redeemed_at', [$monthStart, $monthEnd])
            ->count();

        $partnerMonthlyUsed = MingalarparRedemption::query()
            ->confirmed()
            ->where('card_id', $card->id)
            ->where('partner_id', $partner->id)
            ->whereBetween('redeemed_at', [$monthStart, $monthEnd])
            ->count();

        $partnerDailyUsed = MingalarparRedemption::query()
            ->confirmed()
            ->where('card_id', $card->id)
            ->where('partner_id', $partner->id)
            ->whereBetween('redeemed_at', [$dayStart, $dayEnd])
            ->count();

        $basePercent = $partner->discountFor($tier->key, (int) $tier->discount_percent);
        $bonusPercent = max(0, min(100, (int) $offer->bonus_discount_percent));
        $percent = max(0, min(100, $basePercent + $bonusPercent));
        $minSpend = max(0, (int) ($partner->min_spend ?? $tier->min_spend));
        $maxDiscount = $partner->max_discount ?? $tier->max_discount;
        $monthlyLimit = $this->positiveLimit($tier->monthly_usage_limit);
        $partnerMonthlyLimit = $this->positiveLimit($partner->monthly_limit_per_user);
        $dailyLimit = $this->positiveLimit($partner->daily_limit_per_user);

        $discountAmount = intdiv(max(0, $billAmount) * $percent, 100);

        if ($maxDiscount !== null) {
            $discountAmount = min($discountAmount, max(0, (int) $maxDiscount));
        }

        $discountAmount = max(0, $discountAmount);
        $finalAmount = max(0, $billAmount - $discountAmount);

        $reasons = [];

        if (! $card->isCurrent()) {
            $reasons[] = 'This Mingalarpar card is expired, cancelled or not yet active.';
        }

        if (! $partner->isUsable()) {
            $reasons[] = 'This partner is not currently accepting Mingalarpar cards.';
        }

        if ($percent <= 0) {
            $reasons[] = 'This card has no discount configured for this partner.';
        }

        if ($billAmount < $minSpend) {
            $reasons[] = 'The bill must be at least '.number_format($minSpend).' A to use this card.';
        }

        if ($monthlyLimit !== null && $monthlyUsed >= $monthlyLimit) {
            $reasons[] = 'This card has reached its '.$monthlyLimit.' visit monthly limit.';
        }

        if ($partnerMonthlyLimit !== null && $partnerMonthlyUsed >= $partnerMonthlyLimit) {
            $reasons[] = 'This card has reached the monthly limit at this partner.';
        }

        if ($dailyLimit !== null && $partnerDailyUsed >= $dailyLimit) {
            $reasons[] = 'This card has already been used at this partner today.';
        }

        return [
            'eligible' => $reasons === [],
            'reasons' => $reasons,
            'message' => $reasons[0] ?? null,
            'card' => [
                'id' => $card->id,
                'card_number' => $card->card_number,
                'holder_name' => $card->user?->displayName() ?? '',
                'tier_key' => $tier->key,
                'tier_name' => $tier->name,
                'tier_color' => $tier->color,
                'offer_name' => $offer->name,
                'offer_kind' => $offer->kind,
                'expires_at' => optional($card->expires_at)->toIso8601String(),
            ],
            'partner' => [
                'business_id' => $partner->business_id,
                'name' => $partner->business?->name ?? '',
                'category' => $partner->business?->category ?? '',
            ],
            'bill_amount' => $billAmount,
            'base_discount_percent' => $basePercent,
            'bonus_discount_percent' => $bonusPercent,
            'discount_percent' => $percent,
            'discount_amount' => $discountAmount,
            'final_amount' => $finalAmount,
            'min_spend' => $minSpend,
            'max_discount' => $maxDiscount,
            'usage' => [
                'monthly_limit' => $monthlyLimit,
                'monthly_used' => $monthlyUsed,
                'monthly_remaining' => $monthlyLimit === null ? null : max(0, $monthlyLimit - $monthlyUsed),
                'partner_monthly_limit' => $partnerMonthlyLimit,
                'partner_monthly_used' => $partnerMonthlyUsed,
                'partner_monthly_remaining' => $partnerMonthlyLimit === null ? null : max(0, $partnerMonthlyLimit - $partnerMonthlyUsed),
                'partner_daily_limit' => $dailyLimit,
                'partner_daily_used' => $partnerDailyUsed,
                'partner_daily_remaining' => $dailyLimit === null ? null : max(0, $dailyLimit - $partnerDailyUsed),
            ],
        ];
    }

    private function cardFromToken(string $token): MingalarparCard
    {
        $payload = $this->tokens->parse($token);

        $card = MingalarparCard::query()
            ->whereKey($payload['card_id'])
            ->with(['tier', 'offer', 'user'])
            ->first();

        if ($card === null || $card->user_id !== $payload['user_id']) {
            throw ValidationException::withMessages([
                'token' => ['This card code does not belong to an active Mingalarpar card.'],
            ]);
        }

        return $card;
    }

    private function issueCard(
        User $user,
        MingalarparOffer $offer,
        bool $useWallet,
        ?User $grantedBy,
        ?CarbonInterface $expiresAt,
    ): MingalarparCard {
        $offer->loadMissing('tier');
        $tier = $offer->tier;

        if ($tier === null || ! $tier->is_active) {
            throw ValidationException::withMessages([
                'offer_id' => ['This Mingalarpar tier is not available.'],
            ]);
        }

        if ($grantedBy === null) {
            if (! $offer->is_active) {
                throw ValidationException::withMessages([
                    'offer_id' => ['This Mingalarpar card is not on sale.'],
                ]);
            }

            if ($offer->starts_at !== null && $offer->starts_at->isFuture()) {
                throw ValidationException::withMessages([
                    'offer_id' => ['This Mingalarpar card is not available yet.'],
                ]);
            }

            if ($offer->ends_at !== null && $offer->ends_at->isPast()) {
                throw ValidationException::withMessages([
                    'offer_id' => ['This Mingalarpar card offer has ended.'],
                ]);
            }

            $issued = MingalarparCard::query()->where('offer_id', $offer->id)->count();

            if ($offer->quota !== null && $issued >= $offer->quota) {
                throw ValidationException::withMessages([
                    'offer_id' => ['This Mingalarpar card is sold out.'],
                ]);
            }

            $activeForUser = MingalarparCard::query()
                ->where('user_id', $user->id)
                ->where('offer_id', $offer->id)
                ->current()
                ->count();

            if ($offer->per_user_limit !== null && $activeForUser >= $offer->per_user_limit) {
                throw ValidationException::withMessages([
                    'offer_id' => ['You already hold the maximum number of this card.'],
                ]);
            }
        }

        $startsAt = now();
        $cardExpiresAt = $expiresAt !== null
            ? $expiresAt->copy()
            : $startsAt->copy()->addDays(max(1, (int) $offer->duration_days));

        if ($offer->ends_at !== null && $cardExpiresAt->gt($offer->ends_at)) {
            $cardExpiresAt = $offer->ends_at->copy();
        }

        if ($cardExpiresAt->lte($startsAt)) {
            throw ValidationException::withMessages([
                'offer_id' => ['This Mingalarpar card offer has already ended.'],
            ]);
        }

        $price = $useWallet ? max(0, (int) $offer->price) : 0;

        return DB::transaction(function () use (
            $user,
            $offer,
            $tier,
            $startsAt,
            $cardExpiresAt,
            $price,
            $useWallet,
            $grantedBy,
        ): MingalarparCard {
            if ($offer->isStandard()) {
                MingalarparCard::query()
                    ->where('user_id', $user->id)
                    ->current()
                    ->where('offer_id', '!=', $offer->id)
                    ->whereHas('offer', fn (Builder $query) => $query
                        ->where('kind', MingalarparOffer::KIND_STANDARD))
                    ->get()
                    ->each(fn (MingalarparCard $old) => $old->forceFill([
                        'status' => MingalarparCard::STATUS_CANCELLED,
                        'cancelled_at' => now(),
                        'cancel_reason' => 'Switched to '.$offer->name,
                    ])->save());
            }

            $card = MingalarparCard::query()->create([
                'user_id' => $user->id,
                'offer_id' => $offer->id,
                'tier_id' => $tier->id,
                'card_number' => $this->cardNumber($tier),
                'status' => MingalarparCard::STATUS_ACTIVE,
                'price_paid' => $price,
                'currency' => $offer->currency,
                'granted_by' => $grantedBy?->id,
                'starts_at' => $startsAt,
                'expires_at' => $cardExpiresAt,
            ]);

            if ($useWallet && $price > 0) {
                $this->wallets->debit(
                    $user,
                    $price,
                    WalletTransaction::REASON_MEMBERSHIP,
                    $card,
                    'Mingalarpar card: '.$offer->name,
                );

                $payment = $this->payments->recordWalletCharge(
                    $user,
                    $price,
                    'Mingalarpar card: '.$offer->name,
                    $card,
                    [
                        'purpose' => 'mingalarpar_card',
                        'offer_id' => $offer->id,
                        'tier_id' => $tier->id,
                    ],
                );

                $card->forceFill(['payment_id' => $payment->id])->save();
            }

            $this->notifications->notify(
                $user,
                'mingalarpar.card_activated',
                $tier->name.' Mingalarpar card active',
                $grantedBy !== null
                    ? 'An administrator gifted you a '.$tier->name.' card, valid until '.$cardExpiresAt->toFormattedDateString().'.'
                    : 'Your '.$tier->name.' card is valid until '.$cardExpiresAt->toFormattedDateString().'.',
                [
                    'card_id' => $card->id,
                    'card_number' => $card->card_number,
                    'offer_id' => $offer->id,
                    'expires_at' => $cardExpiresAt->toIso8601String(),
                ],
            );

            $this->audit->log(
                $grantedBy !== null ? 'mingalarpar.card_granted' : 'mingalarpar.card_purchased',
                $grantedBy ?? $user,
                $card,
                [
                    'user_id' => $user->id,
                    'offer_id' => $offer->id,
                    'price_paid' => $price,
                    'expires_at' => $cardExpiresAt->toIso8601String(),
                ],
            );

            return $card->refresh()->load(['tier', 'offer']);
        });
    }

    private function cardNumber(MingalarparTier $tier): string
    {
        do {
            $number = 'MP-'.strtoupper($tier->key).'-'.strtoupper(Str::random(8));
        } while (MingalarparCard::query()->where('card_number', $number)->exists());

        return $number;
    }

    private function assertOwner(User $user, MingalarparCard $card): void
    {
        if ($card->user_id !== $user->id) {
            throw new AuthorizationException('This Mingalarpar card belongs to another cardholder.');
        }
    }

    private function timezone(): string
    {
        return (string) config('mingalarpar.timezone', 'Asia/Yangon');
    }

    private function storageTime(CarbonInterface $value): CarbonInterface
    {
        return $value->copy()->setTimezone((string) config('app.timezone', 'UTC'));
    }

    /**
     * Null and zero both mean "no limit" so administrators can clear a cap.
     */
    private function positiveLimit(?int $value): ?int
    {
        return $value === null || $value < 1 ? null : $value;
    }
}
