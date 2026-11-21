<?php

namespace App\Modules\PointBid\Http\Controllers;

use App\Modules\PointBid\Services\SellerConsoleService;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Seller-facing console numbers. Private prices stay encrypted; only the
 * aggregate totals the seller already agreed to are exposed here.
 */
class PointBidSellerController extends Controller
{
    public function __construct(private readonly SellerConsoleService $console) {}

    public function summary(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ]);

        [$from, $to] = $this->console->resolveWindow($validated['from'] ?? null, $validated['to'] ?? null);

        return response()->json([
            'data' => $this->console->summary($request->user(), $from, $to),
        ]);
    }

    public function analytics(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ]);

        [$from, $to] = $this->console->resolveWindow($validated['from'] ?? null, $validated['to'] ?? null);

        return response()->json([
            'data' => $this->console->analytics($request->user(), $from, $to),
        ]);
    }
}
