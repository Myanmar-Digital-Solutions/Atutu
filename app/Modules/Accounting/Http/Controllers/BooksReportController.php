<?php

namespace App\Modules\Accounting\Http\Controllers;

use App\Modules\Accounting\Services\ReportsService;
use App\Modules\Suite\Support\SuiteAccess;
use App\Modules\Suite\Support\SuiteContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The standard reports, read straight off the ledger.
 */
class BooksReportController extends AccountingController
{
    public function trialBalance(Request $request, SuiteContext $context, ReportsService $reports): JsonResponse
    {
        $workspace = $this->authorize($context, SuiteAccess::ACTION_READ);

        return response()->json($reports->trialBalance($workspace, $this->day($request, 'as_at')));
    }

    public function profitAndLoss(Request $request, SuiteContext $context, ReportsService $reports): JsonResponse
    {
        $workspace = $this->authorize($context, SuiteAccess::ACTION_READ);
        [$from, $to] = $this->period($request);

        return response()->json($reports->profitAndLoss($workspace, $from, $to));
    }

    public function balanceSheet(Request $request, SuiteContext $context, ReportsService $reports): JsonResponse
    {
        $workspace = $this->authorize($context, SuiteAccess::ACTION_READ);

        return response()->json($reports->balanceSheet($workspace, $this->day($request, 'as_at')));
    }

    public function aged(Request $request, SuiteContext $context, ReportsService $reports): JsonResponse
    {
        $workspace = $this->authorize($context, SuiteAccess::ACTION_READ);
        $validated = $request->validate([
            'side' => ['nullable', 'string', 'in:receivables,payables'],
        ]);

        return response()->json($reports->aged($workspace, (string) ($validated['side'] ?? 'receivables')));
    }

    public function cashFlow(Request $request, SuiteContext $context, ReportsService $reports): JsonResponse
    {
        $workspace = $this->authorize($context, SuiteAccess::ACTION_READ);
        [$from, $to] = $this->period($request);

        return response()->json($reports->cashFlow($workspace, $from, $to));
    }
}
