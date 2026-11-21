<?php

namespace App\Modules\Trade\Http\Controllers;

use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Trade\Http\Resources\TradeTenderBidResource;
use App\Modules\Trade\Models\TradeTender;
use App\Modules\Trade\Models\TradeTenderBid;
use App\Modules\Trade\Services\EvaluationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TradeTenderEvaluationController extends Controller
{
    public function __construct(
        private readonly EvaluationService $evaluations,
    ) {}

    public function store(Request $request, TradeTender $tender): JsonResponse
    {
        $validated = $request->validate([
            'bid_id' => ['required', 'integer', 'min:1', 'exists:trade_tender_bids,id'],
            'technical_score' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'financial_score' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'comments' => ['nullable', 'string', 'max:4000'],
            'conflict_declared' => ['nullable', 'boolean'],
        ]);

        $bid = TradeTenderBid::query()->findOrFail((int) $validated['bid_id']);
        $evaluation = $this->evaluations->submit($request->user(), $tender, $bid, $validated);

        return response()->json([
            'data' => [
                'id' => $evaluation->id,
                'tender_id' => $evaluation->tender_id,
                'bid_id' => $evaluation->bid_id,
                'committee_user_id' => $evaluation->committee_user_id,
                'technical_score' => (float) $evaluation->technical_score,
                'financial_score' => $evaluation->financial_score === null ? null : (float) $evaluation->financial_score,
                'conflict_declared' => (bool) $evaluation->conflict_declared,
                'comments' => $evaluation->comments,
                'submitted_at' => optional($evaluation->submitted_at)->toIso8601String(),
            ],
        ], 201);
    }

    public function disqualify(Request $request, TradeTender $tender, TradeTenderBid $bid): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
        ]);

        $bid = $this->evaluations->disqualify($request->user(), $tender, $bid, $validated['reason']);

        return response()->json([
            'data' => (new TradeTenderBidResource($bid))->resolve($request),
        ]);
    }

    public function shortlist(Request $request, TradeTender $tender, TradeTenderBid $bid): JsonResponse
    {
        $bid = $this->evaluations->shortlist($request->user(), $tender, $bid);

        return response()->json([
            'data' => (new TradeTenderBidResource($bid))->resolve($request),
        ]);
    }
}
