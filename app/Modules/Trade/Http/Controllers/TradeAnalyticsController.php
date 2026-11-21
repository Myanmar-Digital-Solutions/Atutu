<?php

namespace App\Modules\Trade\Http\Controllers;

use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Trade\Services\TradeAccessService;
use App\Modules\Trade\Services\TradeAnalyticsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TradeAnalyticsController extends Controller
{
    public function __construct(
        private readonly TradeAnalyticsService $analytics,
        private readonly TradeAccessService $access,
    ) {}

    public function show(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'organization_id' => ['nullable', 'integer', 'min:1'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ]);

        $organization = $this->access->resolveOrganization(
            $request->user(),
            $validated['organization_id'] ?? null,
        );
        $this->access->member($request->user(), $organization);

        [$from, $to] = $this->analytics->resolveWindow(
            $validated['from'] ?? null,
            $validated['to'] ?? null,
        );

        return response()->json([
            'data' => $this->analytics->organization($organization, $from, $to),
        ]);
    }
}
