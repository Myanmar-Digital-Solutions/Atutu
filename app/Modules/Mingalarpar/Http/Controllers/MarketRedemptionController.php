<?php

namespace App\Modules\Mingalarpar\Http\Controllers;

use App\Modules\Mingalarpar\Http\Resources\MarketRedemptionResource;
use App\Modules\Mingalarpar\Models\MarketRedemption;
use App\Modules\Mingalarpar\Services\MarketMemberService;
use App\Modules\Mingalarpar\Services\MarketRedemptionService;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MarketRedemptionController extends Controller
{
    public function index(Request $request, MarketMemberService $members): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['nullable', 'string', 'in:active,completed,expired,cancelled,voided'],
            'page' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $paginator = $members->redemptions($request->user(), $validated);

        return response()->json([
            'data' => collect($paginator->items())
                ->map(fn (MarketRedemption $redemption) => (new MarketRedemptionResource($redemption))->resolve($request))
                ->values()
                ->all(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'has_more' => $paginator->hasMorePages(),
            ],
        ]);
    }

    public function show(Request $request, string $reference): JsonResponse
    {
        $redemption = MarketRedemption::query()
            ->where('reference', $reference)
            ->with([
                'offer.merchant',
                'offer.category',
                'offer.media',
                'merchant',
                'location',
                'coupon',
                'events',
            ])
            ->firstOrFail();

        $user = $request->user();

        if ($redemption->user_id !== $user->id
            && ! $user->isAdmin()
            && ! ($redemption->merchant?->canManage($user) ?? false)) {
            abort(403, 'You are not allowed to view this redemption.');
        }

        return response()->json([
            'data' => (new MarketRedemptionResource($redemption))->resolve($request),
        ]);
    }

    public function cancel(Request $request, string $reference, MarketRedemptionService $redemptions): JsonResponse
    {
        $redemption = MarketRedemption::query()
            ->where('reference', $reference)
            ->where('user_id', $request->user()->id)
            ->firstOrFail();

        $redemption = $redemptions->cancel($request->user(), $redemption);

        return response()->json([
            'data' => (new MarketRedemptionResource($redemption))->resolve($request),
        ]);
    }
}
