<?php

namespace App\Modules\Trade\Http\Controllers;

use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Trade\Http\Resources\TradeInquiryResource;
use App\Modules\Trade\Models\TradeInquiry;
use App\Modules\Trade\Models\TradeListing;
use App\Modules\Trade\Services\TradeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class TradeInquiryController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'box' => ['nullable', Rule::in(['received', 'sent'])],
            'before_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $box = $validated['box'] ?? 'received';
        $limit = (int) ($validated['limit'] ?? config('atutu.trades.list_limit', 30));

        $query = TradeInquiry::query()
            ->with(['listing', 'buyer'])
            ->orderByDesc('id');

        if ($box === 'received') {
            $query->whereHas('listing', fn ($query) => $query->where('user_id', $request->user()->id));
        } else {
            $query->where('user_id', $request->user()->id);
        }

        if (isset($validated['before_id'])) {
            $query->where('id', '<', (int) $validated['before_id']);
        }

        $inquiries = $query->limit($limit + 1)->get();
        $hasMore = $inquiries->count() > $limit;

        return response()->json([
            'data' => $inquiries
                ->take($limit)
                ->map(fn (TradeInquiry $inquiry) => (new TradeInquiryResource($inquiry))->resolve($request))
                ->values()
                ->all(),
            'has_more' => $hasMore,
        ]);
    }

    public function store(Request $request, TradeListing $trade, TradeService $service): JsonResponse
    {
        $validated = $request->validate([
            'message' => ['required', 'string', 'max:2000'],
            'quantity' => ['nullable', 'integer', 'min:1', 'max:1000000000'],
            'offered_price' => ['nullable', 'integer', 'min:0', 'max:1000000000000'],
        ]);

        $inquiry = $service->inquire($request->user(), $trade, $validated);

        return response()->json([
            'data' => (new TradeInquiryResource($inquiry))->resolve($request),
        ], 201);
    }

    public function update(Request $request, TradeInquiry $inquiry, TradeService $service): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['required', Rule::in(TradeInquiry::STATUSES)],
        ]);

        $inquiry = $service->updateInquiryStatus($request->user(), $inquiry, $validated['status']);

        return response()->json([
            'data' => (new TradeInquiryResource($inquiry))->resolve($request),
        ]);
    }
}
