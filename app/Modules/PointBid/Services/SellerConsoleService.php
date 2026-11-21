<?php

namespace App\Modules\PointBid\Services;

use App\Modules\Marketplace\Models\MarketplaceFavorite;
use App\Modules\Marketplace\Models\MarketplaceListing;
use App\Modules\PointBid\Models\PointBidAuction;
use App\Modules\PointBid\Models\PointBidAuctionBid;
use App\Modules\PointBid\Models\PointBidPrediction;
use App\Modules\PointBid\Models\PointBidPrivateOffer;
use App\Modules\PointBid\Models\PointBidPrivateTransaction;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Seller-facing numbers for the PointBid console. Private prices are encrypted
 * at rest, so money totals are summed in PHP instead of with SQL aggregates.
 */
class SellerConsoleService
{
    public function __construct(
        private readonly GamificationService $gamification,
    ) {}

    /**
     * @return array{0: Carbon, 1: Carbon}
     */
    public function resolveWindow(?string $from, ?string $to): array
    {
        $windows = config('atutu.pointbid.insights_windows_days', [7, 30, 90, 365]);
        $maxDays = max(array_map('intval', (array) $windows));
        $defaultDays = min($maxDays, max(1, (int) config('atutu.pointbid.insights_default_window_days', 30)));

        $toDate = $to !== null && trim((string) $to) !== '' ? Carbon::parse((string) $to) : now();
        $fromDate = $from !== null && trim((string) $from) !== ''
            ? Carbon::parse((string) $from)
            : $toDate->copy()->subDays($defaultDays - 1);

        $fromDate = $fromDate->startOfDay();
        $toDate = $toDate->endOfDay();

        if ($fromDate->greaterThan($toDate)) {
            throw ValidationException::withMessages([
                'from' => ['The start date must be before the end date.'],
            ]);
        }

        if ((int) floor($fromDate->diffInDays($toDate)) + 1 > $maxDays) {
            throw ValidationException::withMessages([
                'from' => ['Choose a window of at most '.$maxDays.' days.'],
            ]);
        }

        return [$fromDate, $toDate];
    }

    /**
     * @return array<string, mixed>
     */
    public function summary(User $seller, Carbon $from, Carbon $to): array
    {
        $auctionIds = $this->auctionIds($seller);

        $auctionQuery = fn (): Builder => PointBidAuction::query()->where('seller_id', $seller->id);
        $windowed = fn (): Builder => $auctionQuery()->whereBetween('created_at', [$from, $to]);

        $ended = (clone $windowed())->whereIn('status', [
            PointBidAuction::STATUS_CLOSED,
            PointBidAuction::STATUS_SETTLED,
            PointBidAuction::STATUS_VOIDED,
            PointBidAuction::STATUS_CANCELLED,
        ])->count();
        $sold = (clone $windowed())
            ->whereIn('close_reason', [PointBidAuction::CLOSE_SOLD, PointBidAuction::CLOSE_BUY_NOW])
            ->count();
        $bids = PointBidAuctionBid::query()
            ->whereIn('pointbid_auction_id', $auctionIds)
            ->whereBetween('placed_at', [$from, $to]);

        $sales = $this->roleTotals($seller, 'seller_id', $from, $to);
        $purchases = $this->roleTotals($seller, 'buyer_id', $from, $to);
        $stat = $this->gamification->statsFor($seller);
        $listingIds = $this->listingIds($seller);

        $endingSoon = (clone $auctionQuery())
            ->where('status', PointBidAuction::STATUS_OPEN)
            ->whereNotNull('ends_at')
            ->where('ends_at', '>', now())
            ->where('ends_at', '<=', now()->addSeconds(max(0, (int) config('atutu.pointbid.ending_notice_seconds', 900))))
            ->count();

        $overdue = PointBidPrivateTransaction::query()
            ->where('seller_id', $seller->id)
            ->where('status', PointBidPrivateTransaction::STATUS_AWAITING)
            ->whereNotNull('confirmation_deadline')
            ->where('confirmation_deadline', '<', now())
            ->count();

        return [
            'seller_id' => (int) $seller->id,
            'currency' => (string) config('atutu.pointbid.currency', 'MMK'),
            'window' => $this->windowPayload($from, $to),
            'auctions' => [
                'total' => (clone $windowed())->count(),
                'open' => (clone $auctionQuery())->where('status', PointBidAuction::STATUS_OPEN)->count(),
                'ended' => $ended,
                'sold' => $sold,
                'sell_through_rate' => $this->percentage($sold, $ended),
                'cancelled' => (clone $windowed())->where('status', PointBidAuction::STATUS_CANCELLED)->count(),
                'voided' => (clone $windowed())->where('status', PointBidAuction::STATUS_VOIDED)->count(),
                'buy_now_lots' => (clone $auctionQuery())->where('close_reason', PointBidAuction::CLOSE_BUY_NOW)->count(),
                'bids' => (clone $bids)->count(),
                'bidders' => (clone $bids)->distinct()->count('user_id'),
                'average_bids' => $ended < 1 ? 0.0 : round((clone $bids)->count() / $ended, 2),
                'watchers' => MarketplaceFavorite::query()
                    ->whereIn('marketplace_listing_id', $listingIds)
                    ->distinct()
                    ->count('user_id'),
                'ending_soon' => $endingSoon,
            ],
            'sales' => $sales + [
                'awaiting_confirmation' => PointBidPrivateTransaction::query()
                    ->where('seller_id', $seller->id)
                    ->where('status', PointBidPrivateTransaction::STATUS_AWAITING)
                    ->count(),
                'overdue_confirmation' => $overdue,
            ],
            'purchases' => $purchases,
            'offers' => [
                'received' => PointBidPrivateOffer::query()
                    ->whereBetween('created_at', [$from, $to])
                    ->whereIn('marketplace_listing_id', $listingIds)
                    ->count(),
                'pending' => PointBidPrivateOffer::query()
                    ->whereIn('marketplace_listing_id', $listingIds)
                    ->where('status', PointBidPrivateOffer::STATUS_PENDING)
                    ->count(),
            ],
            'predictions' => [
                'published' => PointBidPrediction::query()
                    ->where('created_by', $seller->id)
                    ->whereBetween('created_at', [$from, $to])
                    ->count(),
                'open' => PointBidPrediction::query()
                    ->where('created_by', $seller->id)
                    ->where('status', PointBidPrediction::STATUS_OPEN)
                    ->count(),
            ],
            'gamification' => [
                'score' => (int) $stat->score,
                'wins' => (int) $stat->wins,
                'losses' => (int) $stat->losses,
                'auction_wins' => (int) $stat->auction_wins,
                'current_streak' => (int) $stat->current_streak,
                'best_streak' => (int) $stat->best_streak,
                'rank' => $this->gamification->rankFor($stat),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function analytics(User $seller, Carbon $from, Carbon $to): array
    {
        $auctionIds = $this->auctionIds($seller);

        $auctionDays = PointBidAuction::query()
            ->where('seller_id', $seller->id)
            ->whereBetween('created_at', [$from, $to])
            ->selectRaw('DATE(created_at) as day, COUNT(*) as total')
            ->groupBy('day')
            ->pluck('total', 'day');

        $bidDays = PointBidAuctionBid::query()
            ->whereIn('pointbid_auction_id', $auctionIds)
            ->whereBetween('placed_at', [$from, $to])
            ->selectRaw('DATE(placed_at) as day, COUNT(*) as total')
            ->groupBy('day')
            ->pluck('total', 'day');

        $soldDays = PointBidAuction::query()
            ->where('seller_id', $seller->id)
            ->whereNotNull('closed_at')
            ->whereBetween('closed_at', [$from, $to])
            ->whereIn('close_reason', [PointBidAuction::CLOSE_SOLD, PointBidAuction::CLOSE_BUY_NOW])
            ->selectRaw('DATE(closed_at) as day, COUNT(*) as total')
            ->groupBy('day')
            ->pluck('total', 'day');

        // The price columns are accessors over encrypted blobs, so the rows are hydrated in full.
        $sales = PointBidPrivateTransaction::query()
            ->where('seller_id', $seller->id)
            ->where('status', PointBidPrivateTransaction::STATUS_CONFIRMED)
            ->get();

        $grossDays = [];
        $commissionDays = [];

        foreach ($sales as $transaction) {
            $settledAt = $transaction->confirmed_at ?? $transaction->created_at;

            if ($settledAt === null || $settledAt->lessThan($from) || $settledAt->greaterThan($to)) {
                continue;
            }

            $day = $settledAt->toDateString();

            $grossDays[$day] = ($grossDays[$day] ?? 0) + (int) $transaction->final_price;
            $commissionDays[$day] = ($commissionDays[$day] ?? 0) + (int) $transaction->commission_amount;
        }

        $series = [];
        $cursor = $from->copy()->startOfDay();
        $end = $to->copy()->startOfDay();

        while ($cursor->lessThanOrEqualTo($end)) {
            $day = $cursor->toDateString();
            $series[] = [
                'date' => $day,
                'auctions' => (int) ($auctionDays[$day] ?? 0),
                'bids' => (int) ($bidDays[$day] ?? 0),
                'lots_sold' => (int) ($soldDays[$day] ?? 0),
                'gross' => (int) ($grossDays[$day] ?? 0),
                'commission' => (int) ($commissionDays[$day] ?? 0),
                'net' => (int) ($grossDays[$day] ?? 0) - (int) ($commissionDays[$day] ?? 0),
            ];
            $cursor->addDay();
        }

        $closeReasons = PointBidAuction::query()
            ->where('seller_id', $seller->id)
            ->whereNotNull('close_reason')
            ->selectRaw('close_reason, COUNT(*) as total')
            ->groupBy('close_reason')
            ->orderByDesc('total')
            ->get()
            ->map(fn (PointBidAuction $auction) => [
                'close_reason' => (string) $auction->close_reason,
                'total' => (int) $auction->total,
            ])
            ->all();

        $limit = max(1, (int) config('atutu.pointbid.insights_top_limit', 5));

        $topRows = PointBidAuction::query()
            ->where('seller_id', $seller->id)
            ->whereBetween('created_at', [$from, $to])
            ->selectRaw('marketplace_listing_id, COUNT(*) as lots, SUM(bids_count) as bids, MAX(current_bid) as highest_bid')
            ->groupBy('marketplace_listing_id')
            ->orderByDesc('bids')
            ->limit($limit)
            ->get();

        $titles = MarketplaceListing::query()
            ->whereIn('id', $topRows->pluck('marketplace_listing_id'))
            ->pluck('title', 'id');

        $topListings = $topRows
            ->map(fn (PointBidAuction $row) => [
                'marketplace_listing_id' => (int) $row->marketplace_listing_id,
                'title' => (string) ($titles[$row->marketplace_listing_id] ?? 'Listing #'.$row->marketplace_listing_id),
                'lots' => (int) $row->lots,
                'bids' => (int) $row->bids,
                'highest_bid' => (int) $row->highest_bid,
                'watchers' => MarketplaceFavorite::query()
                    ->where('marketplace_listing_id', $row->marketplace_listing_id)
                    ->count(),
            ])
            ->all();

        return [
            'seller_id' => (int) $seller->id,
            'currency' => (string) config('atutu.pointbid.currency', 'MMK'),
            'window' => $this->windowPayload($from, $to),
            'series' => $series,
            'totals' => [
                'auctions' => array_sum(array_map('intval', $auctionDays->all())),
                'bids' => array_sum(array_map('intval', $bidDays->all())),
                'lots_sold' => array_sum(array_map('intval', $soldDays->all())),
                'gross' => array_sum($grossDays),
                'commission' => array_sum($commissionDays),
            ],
            'close_reasons' => $closeReasons,
            'top_listings' => $topListings,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function roleTotals(User $user, string $column, Carbon $from, Carbon $to): array
    {
        $query = fn (): Builder => PointBidPrivateTransaction::query()
            ->where($column, $user->id)
            ->whereBetween('created_at', [$from, $to]);

        $confirmed = (clone $query())->where('status', PointBidPrivateTransaction::STATUS_CONFIRMED)->get();
        $gross = 0;
        $commission = 0;

        foreach ($confirmed as $transaction) {
            $gross += (int) $transaction->final_price;
            $commission += (int) $transaction->commission_amount;
        }

        $count = $confirmed->count();

        return [
            'deals' => (clone $query())->count(),
            'confirmed' => $count,
            'cancelled' => (clone $query())->where('status', PointBidPrivateTransaction::STATUS_CANCELLED)->count(),
            'expired' => (clone $query())->where('status', PointBidPrivateTransaction::STATUS_EXPIRED)->count(),
            'gross' => $gross,
            'commission' => $commission,
            'net' => $gross - $commission,
            'average_net' => $count < 1 ? 0 : (int) round(($gross - $commission) / $count),
        ];
    }

    /**
     * @return list<int>
     */
    private function auctionIds(User $seller): array
    {
        return PointBidAuction::query()->where('seller_id', $seller->id)->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * @return list<int>
     */
    private function listingIds(User $seller): array
    {
        return MarketplaceListing::query()->where('user_id', $seller->id)->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * @return array{from: string, to: string, days: int}
     */
    private function windowPayload(Carbon $from, Carbon $to): array
    {
        return [
            'from' => $from->toIso8601String(),
            'to' => $to->toIso8601String(),
            'days' => (int) floor($from->diffInDays($to)) + 1,
        ];
    }

    private function percentage(int $numerator, int $denominator): float
    {
        return $denominator < 1 ? 0.0 : round($numerator / $denominator * 100, 1);
    }
}
