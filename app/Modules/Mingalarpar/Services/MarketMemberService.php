<?php

namespace App\Modules\Mingalarpar\Services;

use App\Modules\Mingalarpar\Models\MarketFavorite;
use App\Modules\Mingalarpar\Models\MarketMerchant;
use App\Modules\Mingalarpar\Models\MarketOffer;
use App\Modules\Mingalarpar\Models\MarketOfferView;
use App\Modules\Mingalarpar\Models\MarketRedemption;
use App\Modules\Mingalarpar\Models\MarketSavings;
use App\Modules\Mingalarpar\Models\MarketSavingsTransaction;
use App\Modules\Mingalarpar\Models\MingalarparCard;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class MarketMemberService
{
    /**
     * @return Collection<int, MarketFavorite>
     */
    public function favorites(User $user): Collection
    {
        $favorites = MarketFavorite::query()
            ->where('user_id', $user->id)
            ->with([
                'offer.merchant:id,name,slug,logo_url',
                'offer.category:id,slug,name,icon',
                'offer.media',
                'offer.locations:id,name,address,city,township,latitude,longitude,is_primary',
            ])
            ->latest('id')
            ->get();

        $favorites->each(fn (MarketFavorite $favorite) => $favorite->offer?->setAttribute('is_favorite', true));

        return $favorites;
    }

    public function addFavorite(User $user, MarketOffer $offer): MarketFavorite
    {
        return MarketFavorite::query()->firstOrCreate([
            'user_id' => $user->id,
            'offer_id' => $offer->id,
        ]);
    }

    public function removeFavorite(User $user, MarketOffer $offer): bool
    {
        return MarketFavorite::query()
            ->where('user_id', $user->id)
            ->where('offer_id', $offer->id)
            ->delete() > 0;
    }

    /**
     * Remember that a member opened an offer. Repeated views refresh the
     * timestamp instead of stacking rows, so the list stays de-duplicated.
     */
    public function recordView(User $user, MarketOffer $offer): void
    {
        MarketOfferView::query()->updateOrCreate(
            ['user_id' => $user->id, 'offer_id' => $offer->id],
            ['viewed_at' => now()],
        );
    }

    /**
     * @return Collection<int, MarketOffer>
     */
    public function recentlyViewed(User $user, int $limit = 20): Collection
    {
        $views = MarketOfferView::query()
            ->where('user_id', $user->id)
            ->recent()
            ->limit(min(50, max(1, $limit)))
            ->with([
                'offer.merchant:id,name,slug,logo_url',
                'offer.category:id,slug,name,icon',
                'offer.media',
                'offer.locations:id,name,address,city,township,latitude,longitude,is_primary',
            ])
            ->get();

        return $views
            ->map(fn (MarketOfferView $view) => $view->offer)
            ->filter(fn (?MarketOffer $offer) => $offer !== null && $offer->isAvailable())
            ->values()
            ->each(fn (MarketOffer $offer) => $offer->setAttribute('is_favorite', false));
    }

    /**
     * Coupon wallet grouped by lifecycle state. Counts cover every row; each
     * list is capped so the payload stays small on mobile connections.
     *
     * @return array<string, mixed>
     */
    public function wallet(User $user, int $limit = 30): array
    {
        $limit = min(100, max(1, $limit));
        $now = now();

        $base = fn () => MarketRedemption::query()->where('user_id', $user->id);

        $scopes = [
            'active' => fn (Builder $query) => $query
                ->where('status', MarketRedemption::STATUS_ACTIVE)
                ->where('expires_at', '>', $now),
            'pending' => fn (Builder $query) => $query
                ->where('status', MarketRedemption::STATUS_PENDING),
            'redeemed' => fn (Builder $query) => $query
                ->where('status', MarketRedemption::STATUS_COMPLETED),
            'expired' => fn (Builder $query) => $query
                ->where(fn (Builder $query) => $query
                    ->where('status', MarketRedemption::STATUS_EXPIRED)
                    ->orWhere(fn (Builder $query) => $query
                        ->where('status', MarketRedemption::STATUS_ACTIVE)
                        ->where('expires_at', '<=', $now))),
            'cancelled' => fn (Builder $query) => $query
                ->where('status', MarketRedemption::STATUS_CANCELLED),
            'voided' => fn (Builder $query) => $query
                ->where('status', MarketRedemption::STATUS_VOIDED),
        ];

        $counts = [];
        $lists = [];

        foreach ($scopes as $key => $scope) {
            $countQuery = $base();
            $scope($countQuery);
            $counts[$key] = $countQuery->count();

            $listQuery = $base();
            $scope($listQuery);
            $lists[$key] = $listQuery
                ->with([
                    'offer:id,title,slug,cover_url,ends_at,terms,redemption_method',
                    'merchant:id,name,slug,logo_url',
                    'coupon',
                    'location:id,name,address',
                ])
                ->latest('id')
                ->limit($limit)
                ->get();
        }

        $card = MingalarparCard::query()
            ->where('user_id', $user->id)
            ->current()
            ->with('tier')
            ->get()
            ->sortByDesc(fn (MingalarparCard $card): int => (int) ($card->tier?->rank ?? 0))
            ->first();

        $savings = $this->savings($user);

        return [
            'membership' => $card === null ? null : [
                'card_number' => $card->card_number,
                'tier_key' => $card->tier?->key,
                'tier_name' => $card->tier?->name,
                'expires_at' => optional($card->expires_at)->toIso8601String(),
            ],
            'savings' => [
                'lifetime_saved' => $savings['lifetime_saved'],
                'month_saved' => $savings['month_saved'],
                'completed_redemptions' => $savings['completed_redemptions'],
                'currency' => (string) config('mingalarpar.currency', 'MMK'),
            ],
            'counts' => array_merge($counts, [
                'saved_offers' => MarketFavorite::query()->where('user_id', $user->id)->count(),
            ]),
            'active' => $lists['active'],
            'pending' => $lists['pending'],
            'redeemed' => $lists['redeemed'],
            'expired' => $lists['expired'],
            'cancelled' => $lists['cancelled'],
            'voided' => $lists['voided'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function savings(User $user): array
    {
        $account = MarketSavings::query()->firstOrCreate(
            ['user_id' => $user->id],
            ['lifetime_saved' => 0],
        );

        $monthStart = now()->startOfMonth();

        $monthSaved = (int) MarketSavingsTransaction::query()
            ->where('user_id', $user->id)
            ->where('occurred_at', '>=', $monthStart)
            ->sum('amount');

        $byMerchant = MarketSavingsTransaction::query()
            ->where('user_id', $user->id)
            ->selectRaw('merchant_id, SUM(amount) as saved, COUNT(*) as redemptions')
            ->groupBy('merchant_id')
            ->orderByDesc('saved')
            ->limit(5)
            ->get();

        $merchants = MarketMerchant::query()
            ->whereIn('id', $byMerchant->pluck('merchant_id'))
            ->get(['id', 'name', 'slug', 'logo_url'])
            ->keyBy('id');

        $windowStart = Carbon::now()->startOfMonth()->subMonths(5);

        $transactions = MarketSavingsTransaction::query()
            ->where('user_id', $user->id)
            ->where('occurred_at', '>=', $windowStart)
            ->get(['amount', 'occurred_at']);

        $buckets = [];

        for ($offset = 5; $offset >= 0; $offset--) {
            $month = Carbon::now()->startOfMonth()->subMonths($offset);
            $buckets[$month->format('Y-m')] = [
                'month' => $month->format('Y-m'),
                'label' => $month->format('M Y'),
                'saved' => 0,
                'redemptions' => 0,
            ];
        }

        foreach ($transactions as $transaction) {
            $key = $transaction->occurred_at?->format('Y-m');

            if ($key !== null && isset($buckets[$key])) {
                $buckets[$key]['saved'] += (int) $transaction->amount;
                $buckets[$key]['redemptions']++;
            }
        }

        $byCategory = MarketSavingsTransaction::query()
            ->join('mingalarpar_market_offers as market_offers', 'market_offers.id', '=', 'mingalarpar_market_savings_transactions.offer_id')
            ->join('mingalarpar_market_categories as market_categories', 'market_categories.id', '=', 'market_offers.category_id')
            ->where('mingalarpar_market_savings_transactions.user_id', $user->id)
            ->selectRaw('market_categories.id as category_id, market_categories.name as name, market_categories.slug as slug, SUM(mingalarpar_market_savings_transactions.amount) as saved, COUNT(*) as redemptions')
            ->groupBy('market_categories.id', 'market_categories.name', 'market_categories.slug')
            ->orderByDesc('saved')
            ->get()
            ->map(fn ($row) => [
                'category_id' => (int) $row->category_id,
                'name' => (string) $row->name,
                'slug' => (string) $row->slug,
                'saved' => (int) $row->saved,
                'redemptions' => (int) $row->redemptions,
            ])
            ->all();

        $recent = MarketSavingsTransaction::query()
            ->where('user_id', $user->id)
            ->with(['merchant:id,name,slug,logo_url', 'offer:id,title,slug'])
            ->latest('occurred_at')
            ->latest('id')
            ->limit(10)
            ->get()
            ->map(fn (MarketSavingsTransaction $transaction) => [
                'amount' => (int) $transaction->amount,
                'currency' => $transaction->currency,
                'occurred_at' => optional($transaction->occurred_at)->toIso8601String(),
                'merchant' => $transaction->merchant === null ? null : [
                    'id' => $transaction->merchant->id,
                    'name' => $transaction->merchant->name,
                    'slug' => $transaction->merchant->slug,
                    'logo_url' => $transaction->merchant->logo_url,
                ],
                'offer' => $transaction->offer === null ? null : [
                    'id' => $transaction->offer->id,
                    'title' => $transaction->offer->title,
                    'slug' => $transaction->offer->slug,
                ],
            ])
            ->all();

        return [
            'lifetime_saved' => (int) $account->lifetime_saved,
            'month_saved' => $monthSaved,
            'completed_redemptions' => MarketRedemption::query()
                ->where('user_id', $user->id)
                ->where('status', MarketRedemption::STATUS_COMPLETED)
                ->count(),
            'top_merchants' => $byMerchant
                ->map(fn ($row) => [
                    'merchant' => $merchants->get((int) $row->merchant_id),
                    'saved' => (int) $row->saved,
                    'redemptions' => (int) $row->redemptions,
                ])
                ->filter(fn (array $row) => $row['merchant'] !== null)
                ->values()
                ->all(),
            'monthly' => array_values($buckets),
            'by_category' => $byCategory,
            'recent' => $recent,
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function redemptions(User $user, array $filters): LengthAwarePaginator
    {
        return MarketRedemption::query()
            ->where('user_id', $user->id)
            ->when(! empty($filters['status']), fn (Builder $query) => $query->where('status', $filters['status']))
            ->with(['offer:id,title,slug,cover_url', 'merchant:id,name,slug,logo_url', 'coupon', 'location:id,name,address'])
            ->latest('id')
            ->paginate(
                min(100, max(1, (int) ($filters['limit'] ?? 30))),
                ['*'],
                'page',
                max(1, (int) ($filters['page'] ?? 1)),
            );
    }
}
