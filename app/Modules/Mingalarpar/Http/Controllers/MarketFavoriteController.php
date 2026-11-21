<?php

namespace App\Modules\Mingalarpar\Http\Controllers;

use App\Modules\Mingalarpar\Http\Resources\MarketOfferResource;
use App\Modules\Mingalarpar\Models\MarketFavorite;
use App\Modules\Mingalarpar\Models\MarketOffer;
use App\Modules\Mingalarpar\Services\MarketMemberService;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MarketFavoriteController extends Controller
{
    public function index(Request $request, MarketMemberService $members): JsonResponse
    {
        return response()->json([
            'data' => $members->favorites($request->user())
                ->filter(fn (MarketFavorite $favorite) => $favorite->offer !== null)
                ->map(fn (MarketFavorite $favorite) => (new MarketOfferResource($favorite->offer))->resolve($request))
                ->values()
                ->all(),
        ]);
    }

    public function store(Request $request, MarketMemberService $members): JsonResponse
    {
        $validated = $request->validate([
            'offer_id' => ['required', 'integer', 'exists:mingalarpar_market_offers,id'],
        ]);

        $offer = MarketOffer::query()->findOrFail($validated['offer_id']);
        $favorite = $members->addFavorite($request->user(), $offer);

        return response()->json([
            'data' => [
                'offer_id' => $offer->id,
                'saved' => true,
                'created_at' => optional($favorite->created_at)->toIso8601String(),
            ],
        ], 201);
    }

    public function destroy(Request $request, MarketOffer $offer, MarketMemberService $members): JsonResponse
    {
        $removed = $members->removeFavorite($request->user(), $offer);

        return response()->json([
            'data' => [
                'offer_id' => $offer->id,
                'removed' => $removed,
            ],
        ]);
    }
}
