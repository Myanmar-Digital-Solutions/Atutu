<?php

namespace App\Modules\PointBid\Http\Controllers;

use App\Modules\Marketplace\Models\MarketplaceFavorite;
use App\Modules\Marketplace\Models\MarketplaceListing;
use App\Modules\PointBid\Http\Resources\PointBidAuctionBidResource;
use App\Modules\PointBid\Http\Resources\PointBidAuctionResource;
use App\Modules\PointBid\Http\Resources\PointBidPrivateTransactionResource;
use App\Modules\PointBid\Models\PointBidAuction;
use App\Modules\PointBid\Models\PointBidAuctionBid;
use App\Modules\PointBid\Services\AuctionService;
use App\Modules\PointBid\Services\PrivateTransactionService;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

class PointBidAuctionController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'listing_id' => ['nullable', 'integer', 'min:1'],
            'status' => ['nullable', Rule::in(PointBidAuction::STATUSES)],
            'mine' => ['nullable', Rule::in(['selling', 'bidding', 'watching'])],
            'page' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:60'],
        ]);

        $viewer = $request->user();

        $query = PointBidAuction::query()
            ->with(['listing', 'seller', 'winner', 'currentBid.user'])
            ->when(
                isset($validated['listing_id']),
                fn (Builder $query) => $query->where('marketplace_listing_id', (int) $validated['listing_id']),
            )
            ->when(
                isset($validated['status']),
                fn (Builder $query) => $query->where('status', $validated['status']),
            )
            ->when(
                ($validated['mine'] ?? null) === 'selling',
                fn (Builder $query) => $query->where('seller_id', $viewer->id),
            )
            ->when(
                ($validated['mine'] ?? null) === 'bidding',
                fn (Builder $query) => $query->whereHas(
                    'bids',
                    fn (Builder $bid) => $bid->where('user_id', $viewer->id),
                ),
            )
            ->when(
                ($validated['mine'] ?? null) === 'watching',
                fn (Builder $query) => $query->whereIn(
                    'marketplace_listing_id',
                    MarketplaceFavorite::query()
                        ->where('user_id', $viewer->id)
                        ->select('marketplace_listing_id'),
                ),
            )
            ->latest('id');

        $paginator = $query->paginate(
            (int) ($validated['limit'] ?? 30),
            ['*'],
            'page',
            max(1, (int) ($validated['page'] ?? 1)),
        );

        $auctions = collect($paginator->items());
        $this->attachMyBids($viewer->id, $auctions);
        $this->attachWatching($viewer->id, $auctions);

        return response()->json([
            'data' => $auctions
                ->map(fn (PointBidAuction $auction) => (new PointBidAuctionResource($auction))->resolve($request))
                ->values()
                ->all(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'total' => $paginator->total(),
                'has_more' => $paginator->hasMorePages(),
            ],
        ]);
    }

    public function forListing(
        Request $request,
        MarketplaceListing $listing,
        AuctionService $service,
    ): JsonResponse {
        if (! $service->acceptsAuction($listing)) {
            return response()->json(['data' => []]);
        }

        $auctions = $service->forListing($listing);
        $this->attachMyBids($request->user()->id, $auctions);
        $this->attachWatching($request->user()->id, $auctions);

        return response()->json([
            'data' => $auctions
                ->map(fn (PointBidAuction $auction) => (new PointBidAuctionResource($auction))->resolve($request))
                ->values()
                ->all(),
        ]);
    }

    public function show(Request $request, PointBidAuction $auction): JsonResponse
    {
        $auction->load([
            'listing',
            'seller',
            'winner',
            'currentBid.user',
            'transaction',
            'bids' => fn ($query) => $query->with('user')->limit(50),
        ]);

        $this->attachMyBids($request->user()->id, collect([$auction]));
        $this->attachWatching($request->user()->id, collect([$auction]));

        return response()->json([
            'data' => (new PointBidAuctionResource($auction))->resolve($request),
        ]);
    }

    public function store(
        Request $request,
        MarketplaceListing $listing,
        AuctionService $service,
    ): JsonResponse {
        $validated = $request->validate([
            'starting_bid' => ['required', 'integer', 'min:1', 'max:1000000000000'],
            'min_increment' => ['nullable', 'integer', 'min:1', 'max:1000000000'],
            'reserve_price' => ['nullable', 'integer', 'min:1', 'max:1000000000000'],
            'buy_now_price' => ['nullable', 'integer', 'min:1', 'max:1000000000000'],
            'allow_buy_now' => ['nullable', 'boolean'],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['required', 'date'],
        ]);

        $auction = $service->create($request->user(), $listing, $validated);
        $auction->setAttribute('my_bid', null);
        $auction->setAttribute('is_watching', false);

        return response()->json([
            'data' => (new PointBidAuctionResource($auction))->resolve($request),
        ], 201);
    }

    public function bid(
        Request $request,
        PointBidAuction $auction,
        AuctionService $service,
    ): JsonResponse {
        $validated = $request->validate([
            'amount' => ['required', 'integer', 'min:1', 'max:1000000000000'],
        ]);

        $bid = $service->bid($request->user(), $auction, (int) $validated['amount']);

        return response()->json([
            'data' => (new PointBidAuctionBidResource($bid))->resolve($request),
        ], 201);
    }

    public function bids(Request $request, PointBidAuction $auction): JsonResponse
    {
        $validated = $request->validate([
            'page' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $paginator = PointBidAuctionBid::query()
            ->with('user')
            ->where('pointbid_auction_id', $auction->id)
            ->latest('id')
            ->paginate(
                (int) ($validated['limit'] ?? 30),
                ['*'],
                'page',
                max(1, (int) ($validated['page'] ?? 1)),
            );

        return response()->json([
            'data' => collect($paginator->items())
                ->map(fn (PointBidAuctionBid $bid) => (new PointBidAuctionBidResource($bid))->resolve($request))
                ->values()
                ->all(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'total' => $paginator->total(),
                'has_more' => $paginator->hasMorePages(),
            ],
        ]);
    }

    public function cancel(
        Request $request,
        PointBidAuction $auction,
        AuctionService $service,
    ): JsonResponse {
        $auction = $service->cancel($request->user(), $auction);
        $auction->load(['listing', 'seller']);
        $auction->setAttribute('my_bid', null);
        $this->attachWatching($request->user()->id, collect([$auction]));

        return response()->json([
            'data' => (new PointBidAuctionResource($auction))->resolve($request),
        ]);
    }

    public function buyNow(
        Request $request,
        PointBidAuction $auction,
        PrivateTransactionService $transactions,
    ): JsonResponse {
        $transaction = $transactions->buyNow($request->user(), $auction);

        return response()->json([
            'data' => (new PointBidPrivateTransactionResource($transaction))->resolve($request),
        ], 201);
    }

    public function watch(Request $request, PointBidAuction $auction): JsonResponse
    {
        MarketplaceFavorite::query()->firstOrCreate([
            'marketplace_listing_id' => $auction->marketplace_listing_id,
            'user_id' => $request->user()->id,
        ]);

        return response()->json([
            'data' => ['watching' => true, 'marketplace_listing_id' => $auction->marketplace_listing_id],
        ], 201);
    }

    public function unwatch(Request $request, PointBidAuction $auction): JsonResponse
    {
        MarketplaceFavorite::query()
            ->where('marketplace_listing_id', $auction->marketplace_listing_id)
            ->where('user_id', $request->user()->id)
            ->delete();

        return response()->json([
            'data' => ['watching' => false, 'marketplace_listing_id' => $auction->marketplace_listing_id],
        ]);
    }

    /**
     * @param  Collection<int, PointBidAuction>  $auctions
     */
    private function attachWatching(int $userId, Collection $auctions): void
    {
        $watching = MarketplaceFavorite::query()
            ->where('user_id', $userId)
            ->whereIn('marketplace_listing_id', $auctions->pluck('marketplace_listing_id'))
            ->pluck('marketplace_listing_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        foreach ($auctions as $auction) {
            $auction->setAttribute('is_watching', in_array((int) $auction->marketplace_listing_id, $watching, true));
        }
    }

    /**
     * @param  Collection<int, PointBidAuction>  $auctions
     */
    private function attachMyBids(int $userId, Collection $auctions): void
    {
        $bids = PointBidAuctionBid::query()
            ->with('user')
            ->where('user_id', $userId)
            ->whereIn('pointbid_auction_id', $auctions->pluck('id'))
            ->latest('id')
            ->get()
            ->groupBy('pointbid_auction_id')
            ->map(fn (Collection $group) => $group->first());

        foreach ($auctions as $auction) {
            $auction->setAttribute('my_bid', $bids->get($auction->id));
        }
    }
}
