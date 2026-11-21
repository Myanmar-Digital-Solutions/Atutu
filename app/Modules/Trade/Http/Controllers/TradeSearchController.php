<?php

namespace App\Modules\Trade\Http\Controllers;

use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Trade\Http\Resources\TradeProductResource;
use App\Modules\Trade\Http\Resources\TradeRfqResource;
use App\Modules\Trade\Http\Resources\TradeSupplierResource;
use App\Modules\Trade\Http\Resources\TradeTenderResource;
use App\Modules\Trade\Services\TradeSearchService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class TradeSearchController extends Controller
{
    public function __construct(private readonly TradeSearchService $search) {}

    public function search(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'types' => ['nullable'],
            'types.*' => ['string', Rule::in(TradeSearchService::TYPES)],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $result = $this->search->search($request->user(), $validated);

        return response()->json([
            'data' => [
                'products' => TradeProductResource::collection($result['products'])->resolve($request),
                'suppliers' => TradeSupplierResource::collection($result['suppliers'])->resolve($request),
                'rfqs' => TradeRfqResource::collection($result['rfqs'])->resolve($request),
                'tenders' => TradeTenderResource::collection($result['tenders'])->resolve($request),
            ],
            'meta' => $result['meta'],
        ]);
    }

    public function suggestions(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:20'],
        ]);

        return response()->json([
            'data' => $this->search->suggestions(
                (string) ($validated['q'] ?? ''),
                isset($validated['limit']) ? (int) $validated['limit'] : null,
            ),
        ]);
    }
}
