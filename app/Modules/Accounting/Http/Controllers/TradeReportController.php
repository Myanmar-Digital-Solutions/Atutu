<?php

namespace App\Modules\Accounting\Http\Controllers;

use App\Modules\Accounting\Services\TradeReportsService;
use App\Modules\Accounting\Services\WalletReconciliationService;
use App\Modules\Suite\Support\SuiteAccess;
use App\Modules\Suite\Support\SuiteContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * What the shop traded, and whether the wallet and the books agree.
 */
class TradeReportController extends AccountingController
{
    public function salesByItem(Request $request, SuiteContext $context, TradeReportsService $reports): JsonResponse
    {
        $workspace = $this->authorize($context, SuiteAccess::ACTION_READ);
        [$from, $to] = $this->period($request);

        return response()->json($reports->salesByItem($workspace, $from, $to));
    }

    public function salesByCustomer(Request $request, SuiteContext $context, TradeReportsService $reports): JsonResponse
    {
        $workspace = $this->authorize($context, SuiteAccess::ACTION_READ);
        [$from, $to] = $this->period($request);

        return response()->json($reports->salesByCustomer($workspace, $from, $to));
    }

    public function purchasesByVendor(Request $request, SuiteContext $context, TradeReportsService $reports): JsonResponse
    {
        $workspace = $this->authorize($context, SuiteAccess::ACTION_READ);
        [$from, $to] = $this->period($request);

        return response()->json($reports->purchasesByVendor($workspace, $from, $to));
    }

    public function expensesByAccount(Request $request, SuiteContext $context, TradeReportsService $reports): JsonResponse
    {
        $workspace = $this->authorize($context, SuiteAccess::ACTION_READ);
        [$from, $to] = $this->period($request);

        return response()->json($reports->expensesByAccount($workspace, $from, $to));
    }

    public function paymentHistory(Request $request, SuiteContext $context, TradeReportsService $reports): JsonResponse
    {
        $workspace = $this->authorize($context, SuiteAccess::ACTION_READ);
        [$from, $to] = $this->period($request);

        return response()->json($reports->paymentHistory($workspace, $from, $to));
    }

    public function walletReconciliation(Request $request, SuiteContext $context, WalletReconciliationService $wallet): JsonResponse
    {
        $workspace = $this->authorize($context, SuiteAccess::ACTION_READ);
        [$from, $to] = $this->period($request);

        return response()->json($wallet->reconcile($workspace, $from, $to));
    }
}
