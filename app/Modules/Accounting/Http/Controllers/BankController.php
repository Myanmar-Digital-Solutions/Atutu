<?php

namespace App\Modules\Accounting\Http\Controllers;

use App\Modules\Accounting\Models\BankAccount;
use App\Modules\Accounting\Models\BankTransaction;
use App\Modules\Accounting\Services\BankService;
use App\Modules\Accounting\Services\ReportsService;
use App\Modules\Accounting\Support\BooksPayload;
use App\Modules\Suite\Support\SuiteAccess;
use App\Modules\Suite\Support\SuiteContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The bank and wallet feeds, and the reconciliation they support.
 *
 * A feed row is evidence: it changes the books only when a person (or a match)
 * says which document or contact it belongs to.
 */
class BankController extends AccountingController
{
    public function accounts(SuiteContext $context, ReportsService $reports): JsonResponse
    {
        $workspace = $this->authorize($context, SuiteAccess::ACTION_READ);
        $sums = $reports->accountSums($workspace);

        $accounts = BankAccount::query()
            ->with('account')
            ->where('workspace_id', $workspace->id)
            ->orderByDesc('is_default')
            ->orderBy('name')
            ->get();

        return response()->json([
            'data' => $accounts->map(static function (BankAccount $account) use ($sums): array {
                $gl = $account->account;
                $line = $sums[(int) $gl?->id] ?? ['debit' => 0, 'credit' => 0];

                return BooksPayload::bankAccount($account) + [
                    'balance' => $gl === null ? 0 : $gl->signedBalance($line['debit'], $line['credit']),
                ];
            })->values()->all(),
            'meta' => ['kinds' => BankAccount::KINDS],
        ]);
    }

    public function storeAccount(Request $request, SuiteContext $context, BankService $bank): JsonResponse
    {
        $workspace = $this->authorize($context);
        $validated = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'bank_name' => ['nullable', 'string', 'max:120'],
            // The full number is stored for the merchant's own matching; the API only ever shows the tail.
            'account_number' => ['nullable', 'string', 'max:60'],
            'kind' => ['required', 'string', 'in:'.implode(',', BankAccount::KINDS)],
            'wallet_user_id' => ['nullable', 'integer'],
            'opening_balance' => ['nullable', 'integer', 'between:-1000000000000,1000000000000'],
            'opening_balance_on' => ['nullable', 'date'],
        ]);

        $account = $bank->addAccount($workspace, $validated);

        return response()->json(['bank_account' => BooksPayload::bankAccount($account->load('account'))], 201);
    }

    public function transactions(Request $request, SuiteContext $context): JsonResponse
    {
        $workspace = $this->authorize($context, SuiteAccess::ACTION_READ);
        $validated = $request->validate([
            'bank_account_id' => ['nullable', 'integer'],
            'status' => ['nullable', 'string', 'in:'.implode(',', BankTransaction::STATUSES).',all'],
        ]);

        [$from, $to] = $this->period($request);

        $rows = BankTransaction::query()
            ->where('workspace_id', $workspace->id)
            ->whereDate('occurred_on', '>=', $from->toDateString())
            ->whereDate('occurred_on', '<=', $to->toDateString())
            ->when($validated['bank_account_id'] ?? null, fn ($q, $id) => $q->where('bank_account_id', (int) $id))
            ->when(($validated['status'] ?? 'uncleared') !== 'all', fn ($q) => $q->where('status', $validated['status'] ?? 'uncleared'))
            ->orderBy('occurred_on')
            ->orderByDesc('id')
            ->paginate($this->perPage($request));

        return response()->json($this->page(
            $rows,
            static fn (BankTransaction $row): array => BooksPayload::bankTransaction($row),
            [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'uncleared' => (int) BankTransaction::query()
                    ->where('workspace_id', $workspace->id)
                    ->where('status', BankTransaction::STATUS_UNCLEARED)
                    ->count(),
            ],
        ));
    }

    /**
     * Load statement rows. Re-sending the same batch is harmless.
     */
    public function import(
        Request $request,
        SuiteContext $context,
        BankService $bank,
        int $account,
    ): JsonResponse {
        $workspace = $this->authorize($context);
        $row = $this->find($context, BankAccount::class, $account, 'No such bank account in this workspace.');
        $validated = $request->validate([
            'rows' => ['required', 'array', 'min:1', 'max:2000'],
            'rows.*.occurred_on' => ['nullable', 'date'],
            'rows.*.description' => ['nullable', 'string', 'max:255'],
            'rows.*.reference' => ['nullable', 'string', 'max:80'],
            'rows.*.amount' => ['required', 'integer'],
            'rows.*.source' => ['nullable', 'string', 'in:statement,wallet,manual'],
            'rows.*.external_id' => ['nullable', 'string', 'max:80'],
        ]);

        return response()->json($bank->import($workspace, $row, array_values((array) $validated['rows'])));
    }

    public function match(
        Request $request,
        SuiteContext $context,
        BankService $bank,
        int $transaction,
    ): JsonResponse {
        $workspace = $this->authorize($context);
        $row = $this->find($context, BankTransaction::class, $transaction, 'No such feed row in this workspace.');
        $validated = $request->validate([
            'mode' => ['required', 'string', 'in:document,party,ignore'],
            'document_id' => ['required_if:mode,document', 'nullable', 'integer'],
            'party_id' => ['required_if:mode,party', 'nullable', 'integer'],
        ]);

        $result = $bank->match($workspace, $context->member(), $row, (string) $validated['mode'], $validated);

        return response()->json([
            'row' => BooksPayload::bankTransaction($result['row']),
            'payment' => $result['payment'] === null ? null : BooksPayload::payment($result['payment'], $workspace),
        ]);
    }

    public function reconcile(
        Request $request,
        SuiteContext $context,
        BankService $bank,
        int $account,
    ): JsonResponse {
        $workspace = $this->authorize($context, SuiteAccess::ACTION_READ);
        $row = $this->find($context, BankAccount::class, $account, 'No such bank account in this workspace.');

        return response()->json($bank->reconcile($workspace, $row, $this->day($request, 'as_at')));
    }
}
