<?php

namespace App\Modules\Accounting\Services;

use App\Modules\Accounting\Models\Document;
use App\Modules\Accounting\Models\Payment;
use App\Modules\Suite\Models\SuiteWorkspace;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * What the shop traded, read from the documents rather than from the ledger.
 *
 * A trial balance says what moved; these say what was bought and sold, by whom
 * and of what. They are read from the documents themselves, so a draft that was
 * never issued is not a sale, and a credit note is the opposite of an invoice
 * rather than a second invoice.
 */
class TradeReportsService
{
    /**
     * The documents a trade report counts: issued, of the kinds that trade, and
     * dated inside the window. An estimate is an offer, not a sale, so it is
     * left out even though it sits on the same side of the desk.
     *
     * @param  list<string>  $kinds
     * @return Collection<int, Document>
     */
    private function documents(SuiteWorkspace $workspace, Carbon $from, Carbon $to, array $kinds, string $direction): Collection
    {
        return Document::query()
            ->with(['party', 'items.catalogItem', 'items.expenseAccount'])
            ->where('workspace_id', $workspace->id)
            ->whereIn('kind', $kinds)
            ->where('direction', $direction)
            ->whereNotIn('status', [Document::STATUS_DRAFT, Document::STATUS_VOID])
            ->whereDate('issue_date', '>=', $from->toDateString())
            ->whereDate('issue_date', '<=', $to->toDateString())
            ->orderBy('issue_date')
            ->get();
    }

    /**
     * What was sold, by the thing that was sold.
     *
     * @return array<string, mixed>
     */
    public function salesByItem(SuiteWorkspace $workspace, Carbon $from, Carbon $to): array
    {
        $documents = $this->documents($workspace, $from, $to, [
            Document::KIND_INVOICE,
            Document::KIND_RETAINER,
            Document::KIND_CREDIT_NOTE,
        ], Document::DIRECTION_IN);

        $rows = [];

        foreach ($documents as $document) {
            foreach ($document->items as $line) {
                $catalog = $line->catalogItem;
                $key = $line->accounting_item_id !== null
                    ? 'item-'.$line->accounting_item_id
                    : 'line-'.strtolower(trim((string) $line->description));

                $rows[$key] ??= [
                    'item_id' => $line->accounting_item_id === null ? null : (int) $line->accounting_item_id,
                    'name' => $catalog?->name ?: trim((string) $line->description),
                    'code' => $catalog?->code,
                    'unit' => $catalog?->unit ?: $line->unit,
                    'quantity' => 0.0,
                    'documents' => 0,
                    'amount' => 0,
                ];

                $sign = $document->kind === Document::KIND_CREDIT_NOTE ? -1 : 1;

                $rows[$key]['quantity'] += $sign * (float) $line->quantity;
                $rows[$key]['amount'] += $sign * (int) $line->line_total;
                $rows[$key]['documents']++;
            }
        }

        $rows = array_values($rows);
        usort($rows, static fn (array $a, array $b): int => $b['amount'] <=> $a['amount']);

        return [
            'rows' => $rows,
            'total' => array_sum(array_column($rows, 'amount')),
            'documents' => $documents->count(),
        ];
    }

    /**
     * What was sold, and to whom.
     *
     * @return array<string, mixed>
     */
    public function salesByCustomer(SuiteWorkspace $workspace, Carbon $from, Carbon $to): array
    {
        $documents = $this->documents($workspace, $from, $to, [
            Document::KIND_INVOICE,
            Document::KIND_RETAINER,
            Document::KIND_CREDIT_NOTE,
        ], Document::DIRECTION_IN);

        $rows = [];

        foreach ($documents as $document) {
            $party = $document->party;
            $key = $party === null ? 'none' : 'party-'.$party->id;

            $rows[$key] ??= [
                'party_id' => $party?->id === null ? null : (int) $party->id,
                'name' => $party?->name ?: 'No contact named',
                'kind' => $party?->kind,
                'documents' => 0,
                'amount' => 0,
                'owed' => 0,
            ];

            $sign = $document->kind === Document::KIND_CREDIT_NOTE ? -1 : 1;

            $rows[$key]['documents']++;
            $rows[$key]['amount'] += $sign * (int) $document->grand_total;
            $rows[$key]['owed'] += (int) $document->balance;
        }

        $rows = array_values($rows);
        usort($rows, static fn (array $a, array $b): int => $b['amount'] <=> $a['amount']);

        return [
            'rows' => $rows,
            'total' => array_sum(array_column($rows, 'amount')),
            'owed' => array_sum(array_column($rows, 'owed')),
            'documents' => $documents->count(),
        ];
    }

    /**
     * What was bought, and from whom.
     *
     * @return array<string, mixed>
     */
    public function purchasesByVendor(SuiteWorkspace $workspace, Carbon $from, Carbon $to): array
    {
        $documents = $this->documents($workspace, $from, $to, [
            Document::KIND_BILL,
            Document::KIND_EXPENSE,
            Document::KIND_DEBIT_NOTE,
        ], Document::DIRECTION_OUT);

        $rows = [];

        foreach ($documents as $document) {
            $party = $document->party;
            $key = $party === null ? 'none' : 'party-'.$party->id;

            $rows[$key] ??= [
                'party_id' => $party?->id === null ? null : (int) $party->id,
                'name' => $party?->name ?: 'No supplier named',
                'kind' => $party?->kind,
                'documents' => 0,
                'amount' => 0,
                'owed' => 0,
            ];

            $sign = $document->kind === Document::KIND_DEBIT_NOTE ? -1 : 1;

            $rows[$key]['documents']++;
            $rows[$key]['amount'] += $sign * (int) $document->grand_total;
            $rows[$key]['owed'] += (int) $document->balance;
        }

        $rows = array_values($rows);
        usort($rows, static fn (array $a, array $b): int => $b['amount'] <=> $a['amount']);

        return [
            'rows' => $rows,
            'total' => array_sum(array_column($rows, 'amount')),
            'owed' => array_sum(array_column($rows, 'owed')),
            'documents' => $documents->count(),
        ];
    }

    /**
     * What was spent, by the account it was spent on.
     *
     * This is the merchant's own view of an expense: the account a line was
     * filed under, not the ledger's balance. A bill that nobody put an account
     * on is counted under the name it was bought under.
     *
     * @return array<string, mixed>
     */
    public function expensesByAccount(SuiteWorkspace $workspace, Carbon $from, Carbon $to): array
    {
        $documents = $this->documents($workspace, $from, $to, [
            Document::KIND_BILL,
            Document::KIND_EXPENSE,
            Document::KIND_DEBIT_NOTE,
        ], Document::DIRECTION_OUT);

        $rows = [];

        foreach ($documents as $document) {
            $sign = $document->kind === Document::KIND_DEBIT_NOTE ? -1 : 1;

            foreach ($document->items as $line) {
                $account = $line->expenseAccount;
                $key = $account === null ? 'none' : 'account-'.$account->id;

                $rows[$key] ??= [
                    'account_id' => $account?->id === null ? null : (int) $account->id,
                    'code' => $account?->code,
                    'name' => $account?->name ?: 'No account chosen',
                    'documents' => 0,
                    'amount' => 0,
                ];

                $rows[$key]['documents']++;
                $rows[$key]['amount'] += $sign * (int) $line->line_total;
            }
        }

        $rows = array_values($rows);
        usort($rows, static fn (array $a, array $b): int => $b['amount'] <=> $a['amount']);

        return [
            'rows' => $rows,
            'total' => array_sum(array_column($rows, 'amount')),
            'documents' => $documents->count(),
        ];
    }

    /**
     * The money that came in and went out, by the way it moved.
     *
     * @return array<string, mixed>
     */
    public function paymentHistory(SuiteWorkspace $workspace, Carbon $from, Carbon $to): array
    {
        $payments = Payment::query()
            ->with('party')
            ->where('workspace_id', $workspace->id)
            ->where('status', Payment::STATUS_RECORDED)
            ->whereDate('paid_on', '>=', $from->toDateString())
            ->whereDate('paid_on', '<=', $to->toDateString())
            ->orderBy('paid_on')
            ->get();

        $rows = [];

        foreach ($payments as $payment) {
            $key = $payment->method;

            $rows[$key] ??= [
                'method' => $payment->method,
                'payments' => 0,
                'in' => 0,
                'out' => 0,
                'net' => 0,
            ];

            $rows[$key]['payments']++;

            if ($payment->kind === Payment::KIND_RECEIPT || $payment->kind === Payment::KIND_ADVANCE) {
                $rows[$key]['in'] += (int) $payment->amount;
            } else {
                $rows[$key]['out'] += (int) $payment->amount;
            }
        }

        foreach ($rows as $key => $row) {
            $rows[$key]['net'] = $row['in'] - $row['out'];
        }

        $rows = array_values($rows);
        usort($rows, static fn (array $a, array $b): int => ($b['in'] + $b['out']) <=> ($a['in'] + $a['out']));

        $in = array_sum(array_column($rows, 'in'));
        $out = array_sum(array_column($rows, 'out'));

        return [
            'rows' => $rows,
            'in' => $in,
            'out' => $out,
            'net' => $in - $out,
            'payments' => $payments->count(),
            'recent' => $payments->map(static fn (Payment $payment): array => [
                'id' => (int) $payment->id,
                'number' => $payment->number,
                'kind' => $payment->kind,
                'method' => $payment->method,
                'party' => $payment->party?->name,
                'amount' => (int) $payment->amount,
                'paid_on' => $payment->paid_on?->toDateString(),
            ])->values()->all(),
        ];
    }
}
