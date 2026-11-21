<?php

namespace App\Modules\Marketplace\Http\Controllers;

use App\Modules\Marketplace\Http\Resources\MarketplaceOfferResource;
use App\Modules\Marketplace\Models\MarketplaceListing;
use App\Modules\Marketplace\Models\MarketplaceOffer;
use App\Modules\Marketplace\Services\MarketplaceService;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class MarketplaceOfferController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'box' => ['nullable', Rule::in(['received', 'sent'])],
            'status' => ['nullable', Rule::in(MarketplaceOffer::STATUSES)],
            'page' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:60'],
        ]);

        $viewer = $request->user();
        $box = $validated['box'] ?? 'received';

        $query = MarketplaceOffer::query()
            ->with(['listing.images', 'buyer'])
            ->when($box === 'received', fn (Builder $query) => $query
                ->whereHas('listing', fn (Builder $query) => $query->where('user_id', $viewer->id)))
            ->when($box === 'sent', fn (Builder $query) => $query->where('user_id', $viewer->id))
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
                ->map(fn (MarketplaceOffer $offer) => (new MarketplaceOfferResource($offer))->resolve($request))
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

    public function store(
        Request $request,
        MarketplaceListing $listing,
        MarketplaceService $service,
    ): JsonResponse {
        $validated = $request->validate([
            'amount' => ['required', 'integer', 'min:1', 'max:1000000000000'],
            'currency' => ['nullable', 'string', 'size:3'],
            'message' => ['nullable', 'string', 'max:500'],
        ]);

        $offer = $service->makeOffer($request->user(), $listing, $validated);

        return response()->json([
            'data' => (new MarketplaceOfferResource($offer))->resolve($request),
        ], 201);
    }

    public function update(
        Request $request,
        MarketplaceOffer $offer,
        MarketplaceService $service,
    ): JsonResponse {
        $validated = $request->validate([
            'status' => ['required', Rule::in([
                MarketplaceOffer::STATUS_ACCEPTED,
                MarketplaceOffer::STATUS_DECLINED,
                MarketplaceOffer::STATUS_WITHDRAWN,
            ])],
        ]);

        $offer = $service->respondToOffer($request->user(), $offer, $validated['status']);

        return response()->json([
            'data' => (new MarketplaceOfferResource($offer))->resolve($request),
        ]);
    }
}
