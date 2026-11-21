<?php

namespace App\Modules\Mingalarpar\Http\Controllers;

use App\Modules\Mingalarpar\Http\Resources\MarketRedemptionResource;
use App\Modules\Mingalarpar\Models\MarketRedemption;
use App\Modules\Mingalarpar\Services\MarketMemberService;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

class MarketWalletController extends Controller
{
    public function index(Request $request, MarketMemberService $members): JsonResponse
    {
        $validated = $request->validate([
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $wallet = $members->wallet($request->user(), (int) ($validated['limit'] ?? 30));

        return response()->json([
            'data' => [
                'membership' => $wallet['membership'],
                'savings' => $wallet['savings'],
                'counts' => $wallet['counts'],
                'active' => $this->serialize($request, $wallet['active']),
                'pending' => $this->serialize($request, $wallet['pending']),
                'redeemed' => $this->serialize($request, $wallet['redeemed']),
                'expired' => $this->serialize($request, $wallet['expired']),
                'cancelled' => $this->serialize($request, $wallet['cancelled']),
                'voided' => $this->serialize($request, $wallet['voided']),
            ],
        ]);
    }

    /**
     * @param  Collection<int, MarketRedemption>  $redemptions
     * @return array<int, array<string, mixed>>
     */
    private function serialize(Request $request, Collection $redemptions): array
    {
        return $redemptions
            ->map(fn (MarketRedemption $redemption) => (new MarketRedemptionResource($redemption))->resolve($request))
            ->values()
            ->all();
    }
}
