<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\InteractsWithAdminPanel;
use App\Modules\PointBid\Models\PointBidAuction;
use App\Modules\PointBid\Models\PointBidAuctionBid;
use App\Modules\PointBid\Models\PointBidGamificationEvent;
use App\Modules\PointBid\Models\PointBidGamificationStat;
use App\Modules\PointBid\Models\PointBidPrivateTransaction;
use App\Modules\PointBid\Services\AuctionService;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Web console for the private-mode PointBid ledger. Hidden prices are shown
 * here because every route sits behind the admin middleware.
 */
class AdminPointBidController extends Controller
{
    use InteractsWithAdminPanel;

    public function index(Request $request): View
    {
        $auctionCounts = PointBidAuction::query()
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $dealCounts = PointBidPrivateTransaction::query()
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $volume = 0;
        $commission = 0;

        PointBidPrivateTransaction::query()
            ->where('status', PointBidPrivateTransaction::STATUS_CONFIRMED)
            ->cursor()
            ->each(function (PointBidPrivateTransaction $deal) use (&$volume, &$commission): void {
                $volume += (int) $deal->final_price;
                $commission += (int) $deal->commission_amount;
            });

        $stats = [
            'auctions' => (int) $auctionCounts->sum(),
            'open_auctions' => (int) ($auctionCounts[PointBidAuction::STATUS_OPEN] ?? 0),
            'settled_auctions' => (int) ($auctionCounts[PointBidAuction::STATUS_SETTLED] ?? 0),
            'bids' => PointBidAuctionBid::query()->count(),
            'players' => PointBidGamificationStat::query()
                ->where(fn (Builder $query) => $query->where('wins', '>', 0)->orWhere('losses', '>', 0))
                ->count(),
            'events' => PointBidGamificationEvent::query()->count(),
            'deals' => (int) $dealCounts->sum(),
            'awaiting_deals' => (int) ($dealCounts[PointBidPrivateTransaction::STATUS_AWAITING] ?? 0),
            'confirmed_deals' => (int) ($dealCounts[PointBidPrivateTransaction::STATUS_CONFIRMED] ?? 0),
            'confirmed_volume' => $volume,
            'commission' => $commission,
        ];

        $bidSeries = $this->dailySeries($request, 'pointbid_auction_bids', 'placed_at', 'COUNT(*)', 14);
        $eventSeries = $this->dailySeries($request, 'pointbid_gamification_events', 'created_at', 'COUNT(*)', 14);

        $recentAuctions = PointBidAuction::query()
            ->with(['listing', 'seller', 'currentBid.user'])
            ->latest('id')
            ->limit(6)
            ->get();

        $recentDeals = PointBidPrivateTransaction::query()
            ->with(['listing', 'seller', 'buyer', 'auction'])
            ->latest('id')
            ->limit(6)
            ->get();

        $topPlayers = PointBidGamificationStat::query()
            ->with('user')
            ->orderByDesc('score')
            ->orderByDesc('wins')
            ->orderBy('id')
            ->limit(6)
            ->get();

        return view('admin.pointbid.index', compact(
            'stats',
            'bidSeries',
            'eventSeries',
            'recentAuctions',
            'recentDeals',
            'topPlayers',
        ));
    }

    public function auctions(Request $request): View
    {
        $search = trim((string) $request->query('q'));
        $status = (string) $request->query('status', 'all');

        if (! in_array($status, PointBidAuction::STATUSES, true)) {
            $status = 'all';
        }

        $auctions = PointBidAuction::query()
            ->with(['listing', 'seller', 'winner', 'currentBid.user'])
            ->when($status !== 'all', fn (Builder $query) => $query->where('status', $status))
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $query) use ($search): void {
                    $query->whereHas('listing', fn (Builder $listing) => $listing
                        ->where('title', 'like', "%{$search}%"))
                        ->orWhereHas('seller', fn (Builder $seller) => $seller->matchingSearch($search));
                });
            });

        $auctions = $this->applyDateRange($auctions, $request, 'created_at')
            ->latest('id')
            ->paginate(100)
            ->withQueryString();

        $statusCounts = PointBidAuction::query()
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $stats = ['total' => (int) $statusCounts->sum()];

        foreach (PointBidAuction::STATUSES as $option) {
            $stats[$option] = (int) ($statusCounts[$option] ?? 0);
        }

        $stats['bids'] = PointBidAuctionBid::query()->count();

        return view('admin.pointbid.auctions', compact('auctions', 'search', 'status', 'stats'));
    }

    public function auction(PointBidAuction $auction): View
    {
        $auction->load([
            'listing',
            'seller',
            'winner',
            'currentBid.user',
            'transaction',
            'bids.user',
        ]);

        return view('admin.pointbid.show', compact('auction'));
    }

    public function cancelAuction(
        Request $request,
        PointBidAuction $auction,
        AuctionService $service,
    ): RedirectResponse {
        try {
            $service->cancel($request->user(), $auction);
        } catch (ValidationException $exception) {
            return back()->withErrors($exception->errors());
        }

        return back()->with('status', 'Auction #'.$auction->id.' cancelled.');
    }

    public function deals(Request $request): View
    {
        $search = trim((string) $request->query('q'));
        $status = (string) $request->query('status', 'all');

        if (! in_array($status, PointBidPrivateTransaction::STATUSES, true)) {
            $status = 'all';
        }

        $deals = PointBidPrivateTransaction::query()
            ->with(['listing', 'seller', 'buyer', 'auction', 'offer'])
            ->when($status !== 'all', fn (Builder $query) => $query->where('status', $status))
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $query) use ($search): void {
                    $query->whereHas('listing', fn (Builder $listing) => $listing
                        ->where('title', 'like', "%{$search}%"))
                        ->orWhereHas('seller', fn (Builder $seller) => $seller->matchingSearch($search))
                        ->orWhereHas('buyer', fn (Builder $buyer) => $buyer->matchingSearch($search));
                });
            });

        $deals = $this->applyDateRange($deals, $request, 'created_at')
            ->latest('id')
            ->paginate(100)
            ->withQueryString();

        $statusCounts = PointBidPrivateTransaction::query()
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $stats = ['total' => (int) $statusCounts->sum()];

        foreach (PointBidPrivateTransaction::STATUSES as $option) {
            $stats[$option] = (int) ($statusCounts[$option] ?? 0);
        }

        return view('admin.pointbid.deals', compact('deals', 'search', 'status', 'stats'));
    }

    public function deal(PointBidPrivateTransaction $transaction): View
    {
        $transaction->load(['listing', 'seller', 'buyer', 'offer', 'auction', 'ledgerEntries']);

        return view('admin.pointbid.deal', ['deal' => $transaction]);
    }

    public function leaderboard(Request $request): View
    {
        $search = trim((string) $request->query('q'));

        $players = PointBidGamificationStat::query()
            ->with('user')
            ->when($search !== '', fn (Builder $query) => $query
                ->whereHas('user', fn (Builder $user) => $user->matchingSearch($search)))
            ->orderByDesc('score')
            ->orderByDesc('wins')
            ->orderBy('id')
            ->paginate(100)
            ->withQueryString();

        $stats = [
            'players' => PointBidGamificationStat::query()
                ->where(fn (Builder $query) => $query->where('wins', '>', 0)->orWhere('losses', '>', 0))
                ->count(),
            'points' => (int) PointBidGamificationStat::query()->sum('score'),
            'wins' => (int) PointBidGamificationStat::query()->sum('wins'),
            'losses' => (int) PointBidGamificationStat::query()->sum('losses'),
            'auction_wins' => (int) PointBidGamificationStat::query()->sum('auction_wins'),
            'best_streak' => (int) PointBidGamificationStat::query()->max('best_streak'),
        ];

        $recentEvents = PointBidGamificationEvent::query()
            ->with('user')
            ->latest('id')
            ->limit(20)
            ->get();

        return view('admin.pointbid.leaderboard', compact('players', 'search', 'stats', 'recentEvents'));
    }
}
