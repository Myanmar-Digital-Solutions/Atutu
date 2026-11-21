<?php

namespace App\Modules\Trade\Http\Controllers;

use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Trade\Services\TradeAccessService;
use App\Modules\Trade\Services\TradeDashboardService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TradeDashboardController extends Controller
{
    public function __construct(
        private readonly TradeAccessService $access,
        private readonly TradeDashboardService $dashboard,
    ) {}

    public function show(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'organization_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $organization = null;

        if (! empty($validated['organization_id'])) {
            $organization = $this->access->resolveOrganization($request->user(), (int) $validated['organization_id']);
            $this->access->member($request->user(), $organization);
        } else {
            $organization = $this->access->organizations($request->user())->first();
        }

        return response()->json([
            'data' => $this->dashboard->overview($request->user(), $organization),
        ]);
    }
}
