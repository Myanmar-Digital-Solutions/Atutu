<?php

namespace App\Modules\PointBid\Http\Controllers;

use App\Modules\Marketplace\Models\MarketplaceListing;
use App\Modules\PointBid\Http\Resources\PointBidPrivateOfferResource;
use App\Modules\PointBid\Http\Resources\PointBidPrivateTransactionResource;
use App\Modules\PointBid\Models\PointBidPrivateOffer;
use App\Modules\PointBid\Services\SealedOfferService;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PointBidOfferController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'box' => ['nullable', Rule::in(['received', 'sent'])],
            'listing_id' => ['nullable', 'integer', 'min:1'],
            'status' => ['nullable', Rule::in(PointBidPrivateOffer::STATUSES)],
            'page' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:60'],
        ]);

        $viewer = $request->user();
        $box = $validated['box'] ?? 'received';

        $query = PointBidPrivateOffer::query()
            ->with(['listing.images', 'buyer'])
            ->when($box === 'received', fn (Builder $query) => $query
                ->whereHas('listing', fn (Builder $listing) => $listing->where('user_id', $viewer->id)))
            ->when($box === 'sent', fn (Builder $query) => $query->where('user_id', $viewer->id))
            ->when(
                isset($validated['listing_id']),
                fn (Builder $query) => $query->where('marketplace_listing_id', (int) $validated['listing_id']),
            )
            ->when(
                isset($validated['status']),
                fn (Builder $query) => $query->where('status', $validated['status']),
            )
            ->latest('id');

        $paginator = $query->paginate(
            (int) ($validated['limit'] ?? 30),
            ['*'],
            'page',
            max(1, (int) ($validated['page'] ?? 1)),
        );

        return response()->json([
            'data' => collect($paginator->items())
                ->map(fn (PointBidPrivateOffer $offer) => (new PointBidPrivateOfferResource($offer))->resolve($request))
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
        SealedOfferService $service,
    ): JsonResponse {
        abort_unless($listing->isOwnedBy($request->user()), 403);

        if (! $listing->isPrivate()) {
            return response()->json(['data' => []]);
        }

        return response()->json([
            'data' => $service->forListing($listing)
                ->map(fn (PointBidPrivateOffer $offer) => (new PointBidPrivateOfferResource($offer))->resolve($request))
                ->values()
                ->all(),
        ]);
    }

    public function store(
        Request $request,
        MarketplaceListing $listing,
        SealedOfferService $service,
    ): JsonResponse {
        $validated = $request->validate([
            'amount' => ['required', 'integer', 'min:1', 'max:1000000000000'],
            'currency' => ['nullable', 'string', 'size:3'],
            'message' => ['nullable', 'string', 'max:'.(int) config('atutu.pointbid.offer_message_limit', 500)],
        ]);

        $offer = $service->submit($request->user(), $listing, $validated);

        return response()->json([
            'data' => (new PointBidPrivateOfferResource($offer))->resolve($request),
        ], 201);
    }

    public function update(
        Request $request,
        PointBidPrivateOffer $offer,
        SealedOfferService $service,
    ): JsonResponse {
        $validated = $request->validate([
            'status' => ['required', Rule::in([PointBidPrivateOffer::STATUS_WITHDRAWN])],
        ]);

        $offer = $service->withdraw($request->user(), $offer);

        return response()->json([
            'data' => (new PointBidPrivateOfferResource($offer))->resolve($request),
        ]);
    }

    public function select(
        Request $request,
        MarketplaceListing $listing,
        SealedOfferService $service,
    ): JsonResponse {
        $validated = $request->validate([
            'offer_id' => ['required', 'integer', 'min:1'],
        ]);

        $offer = PointBidPrivateOffer::query()
            ->where('marketplace_listing_id', $listing->id)
            ->findOrFail((int) $validated['offer_id']);

        $transaction = $service->select($request->user(), $listing, $offer);

        return response()->json([
            'data' => (new PointBidPrivateTransactionResource($transaction))->resolve($request),
        ], 201);
    }
}
