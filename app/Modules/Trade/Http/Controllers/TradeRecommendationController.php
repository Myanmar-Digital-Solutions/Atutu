<?php

namespace App\Modules\Trade\Http\Controllers;

use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Trade\Http\Resources\TradeProductResource;
use App\Modules\Trade\Http\Resources\TradeRfqResource;
use App\Modules\Trade\Http\Resources\TradeSupplierResource;
use App\Modules\Trade\Http\Resources\TradeTenderResource;
use App\Modules\Trade\Services\TradeRecommendationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TradeRecommendationController extends Controller
{
    public function __construct(private readonly TradeRecommendationService $recommendations) {}

    public function index(Request $request): JsonResponse
    {
        $result = $this->recommendations->forUser($request->user());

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
}
