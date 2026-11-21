<?php

namespace App\Modules\Trade\Http\Controllers;

use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Trade\Http\Resources\TradeOrderResource;
use App\Modules\Trade\Http\Resources\TradeTenderResource;
use App\Modules\Trade\Models\TradeTender;
use App\Modules\Trade\Models\TradeTenderBid;
use App\Modules\Trade\Services\AwardService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TradeTenderAwardController extends Controller
{
    public function __construct(
        private readonly AwardService $awards,
    ) {}

    public function award(Request $request, TradeTender $tender): JsonResponse
    {
        $validated = $request->validate([
            'bid_id' => ['required', 'integer', 'min:1', 'exists:trade_tender_bids,id'],
            'override_reason' => ['nullable', 'string', 'max:500'],
        ]);

        $bid = TradeTenderBid::query()->findOrFail((int) $validated['bid_id']);
        $result = $this->awards->award($request->user(), $tender, $bid, $validated['override_reason'] ?? null);

        return response()->json([
            'data' => [
                'tender' => (new TradeTenderResource($result['tender']))->resolve($request),
                'contract' => $result['contract']->only([
                    'id',
                    'number',
                    'type',
                    'status',
                    'buyer_org_id',
                    'seller_org_id',
                    'value',
                    'currency',
                    'currency_exponent',
                ]),
                'order' => (new TradeOrderResource($result['order']))->resolve($request),
            ],
        ]);
    }

    public function fail(Request $request, TradeTender $tender): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
        ]);

        $tender = $this->awards->fail($request->user(), $tender, $validated['reason']);

        return response()->json([
            'data' => (new TradeTenderResource($tender))->resolve($request),
        ]);
    }
}
