<?php

namespace App\Modules\Accounting\Http\Controllers;

use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Services\ChartOfAccounts;
use App\Modules\Accounting\Services\MoneyBridge;
use App\Modules\Accounting\Services\ReportsService;
use App\Modules\Accounting\Support\BooksPayload;
use App\Modules\Suite\Support\SuiteAccess;
use App\Modules\Suite\Support\SuiteApps;
use App\Modules\Suite\Support\SuiteContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Books' front page: the numbers, the chart of accounts and the wallet feed.
 */
class BookController extends AccountingController
{
    /**
     * What the merchant sees when Books opens.
     */
    public function show(
        SuiteContext $context,
        ReportsService $reports,
        ChartOfAccounts $chart,
    ): JsonResponse {
        $workspace = $this->authorize($context, SuiteAccess::ACTION_READ);

        return response()->json([
            'workspace' => [
                'id' => (int) $workspace->id,
                'name' => $workspace->name,
                'currency' => $workspace->currencyCode(),
                'fiscal_month_start' => $workspace->fiscalYearStartMonth(),
            ],
            'settings' => $context->settings(SuiteApps::BOOKS, [
                'lock_before' => null,
                'invoice_terms_days' => 14,
                'auto_sync_wallet' => true,
            ]),
            'accounts' => count($chart->ensure($workspace)),
            'dashboard' => $reports->dashboard($workspace),
        ]);
    }

    /**
     * Pull the wallet movements this workspace has not booked yet.
     */
    public function sync(Request $request, SuiteContext $context, MoneyBridge $bridge): JsonResponse
    {
        $workspace = $this->authorize($context);

        $validated = $request->validate([
            'limit' => ['nullable', 'integer', 'min:1', 'max:2000'],
        ]);

        return response()->json($bridge->sync($workspace, (int) ($validated['limit'] ?? 500)));
    }

    /**
     * The chart, with what sits in each account today.
     */
    public function accounts(SuiteContext $context, ReportsService $reports, ChartOfAccounts $chart): JsonResponse
    {
        $workspace = $this->authorize($context, SuiteAccess::ACTION_READ);
        // The chart is a fixture, not user data: anyone who asks for it gets one,
        // whether or not they have opened the front page first.
        $chart->ensure($workspace);
        $sums = $reports->accountSums($workspace);

        $rows = Account::query()
            ->where('workspace_id', $workspace->id)
            ->orderBy('code')
            ->get();

        $accounts = $rows->map(function (Account $account) use ($sums): array {
            $line = $sums[(int) $account->id] ?? ['debit' => 0, 'credit' => 0];

            return BooksPayload::account($account) + [
                'debit_total' => $line['debit'],
                'credit_total' => $line['credit'],
                'balance' => $account->signedBalance($line['debit'], $line['credit']),
            ];
        });

        return response()->json([
            'data' => $accounts->values()->all(),
            'meta' => ['types' => Account::TYPES],
        ]);
    }

    public function storeAccount(Request $request, SuiteContext $context, ChartOfAccounts $chart): JsonResponse
    {
        $workspace = $this->authorize($context, SuiteAccess::ACTION_MANAGE);
        $validated = $this->accountRules($request);

        $account = $chart->add($workspace, $validated);

        return response()->json(['account' => BooksPayload::account($account)], 201);
    }

    public function updateAccount(
        Request $request,
        SuiteContext $context,
        ChartOfAccounts $chart,
        int $account,
    ): JsonResponse {
        $workspace = $this->authorize($context, SuiteAccess::ACTION_MANAGE);
        $row = $this->find($context, Account::class, $account, 'No such account in this workspace.');
        $validated = $this->accountRules($request, false);

        return response()->json(['account' => BooksPayload::account($chart->update($workspace, $row, $validated))]);
    }

    /**
     * @return array<string, mixed>
     */
    private function accountRules(Request $request, bool $create = true): array
    {
        $presence = $create ? 'required' : 'sometimes';

        return $request->validate([
            'code' => [$presence, 'string', 'max:16'],
            'name' => [$presence, 'string', 'min:2', 'max:160'],
            'type' => [$presence, 'string', 'in:'.implode(',', Account::TYPES)],
            'subtype' => ['nullable', 'string', 'max:40'],
            'normal_balance' => ['nullable', 'string', 'in:debit,credit'],
            'parent_id' => ['nullable', 'integer'],
            'description' => ['nullable', 'string', 'max:300'],
            'is_archived' => ['sometimes', 'boolean'],
        ]);
    }
}
