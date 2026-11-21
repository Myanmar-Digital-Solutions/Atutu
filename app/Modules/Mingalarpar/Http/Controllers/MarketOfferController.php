<?php

namespace App\Modules\Mingalarpar\Http\Controllers;

use App\Modules\Mingalarpar\Http\Resources\MarketRedemptionResource;
use App\Modules\Mingalarpar\Models\MarketLocation;
use App\Modules\Mingalarpar\Models\MarketOffer;
use App\Modules\Mingalarpar\Services\MarketEligibilityService;
use App\Modules\Mingalarpar\Services\MarketRedemptionService;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MarketOfferController extends Controller
{
    public function eligibility(
        Request $request,
        MarketOffer $offer,
        MarketEligibilityService $eligibility,
    ): JsonResponse {
        $evaluation = $eligibility->evaluate($request->user(), $offer);

        return response()->json([
            'data' => [
                'eligible' => $evaluation['eligible'],
                'reasons' => $evaluation['reasons'],
                'used_by_member' => $evaluation['used_by_member'],
                'remaining_for_member' => $evaluation['remaining_for_member'],
                'remaining_total' => $evaluation['remaining_total'],
                'membership' => [
                    'required' => $offer->requires_membership,
                    'minimum_tier_rank' => $offer->min_tier_rank,
                    'tier_key' => $evaluation['tier']?->key,
                    'tier_name' => $evaluation['tier']?->name,
                    'expires_at' => optional($evaluation['card']?->expires_at)->toIso8601String(),
                    'plan_name' => $evaluation['membership']?->plan?->name,
                    'plan_expires_at' => optional($evaluation['membership']?->ends_at)->toIso8601String(),
                    'via' => $evaluation['card'] !== null
                        ? 'card'
                        : ($evaluation['membership'] !== null ? 'plan' : null),
                ],
            ],
        ]);
    }

    public function redeem(
        Request $request,
        MarketOffer $offer,
        MarketRedemptionService $redemptions,
    ): JsonResponse {
        $validated = $request->validate([
            'location_id' => ['nullable', 'integer', 'exists:mingalarpar_market_locations,id'],
        ]);

        $location = isset($validated['location_id'])
            ? MarketLocation::query()->findOrFail($validated['location_id'])
            : null;

        $result = $redemptions->redeem($request->user(), $offer, $location);

        return response()->json([
            'data' => [
                'redemption' => (new MarketRedemptionResource($result['redemption']))->resolve($request),
                'coupon_code' => $result['coupon']->code,
                'token' => $result['token'],
                'expires_at' => $result['coupon']->expires_at->toIso8601String(),
            ],
        ], 201);
    }
}
