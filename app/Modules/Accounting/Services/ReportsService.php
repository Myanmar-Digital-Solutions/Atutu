<?php

namespace App\Modules\Accounting\Services;

use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\BankAccount;
use App\Modules\Accounting\Models\Document;
use App\Modules\Accounting\Models\Journal;
use App\Modules\Accounting\Models\JournalLine;
use App\Modules\Accounting\Models\Party;
use App\Modules\Suite\Models\SuiteWorkspace;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Reading the ledger back as reports.
 *
 * Nothing here is stored: every figure is summed from posted journal lines at read
 * time, so a reversal cannot leave a stale number behind. Money is always whole
 * ATT, and a period is inclusive of both ends — the day a merchant picks is the
 * day the movement counts.
 */
class ReportsService
{
    public function __construct(
        private readonly ChartOfAccounts $chart,
    ) {}

    /**
     * Debits and credits per account over a window, keyed by account id.
     *
     * @return array<int, array{debit: int, credit: int}>
     */
    public function accountSums(SuiteWorkspace $workspace, ?Carbon $from = null, ?Carbon $to = null): array
    {
        $rows = JournalLine::query()
            ->join('accounting_journals', 'accounting_journals.id', '=', 'accounting_journal_lines.journal_id')
            ->where('accounting_journals.workspace_id', $workspace->id)
            ->where('accounting_journals.status', Journal::STATUS_POSTED)
            // A reversal is the written undo of a voided posting; the void already
            // took the original out, so counting the reversal would move it twice.
            ->whereNull('accounting_journals.reverses_journal_id')
            ->when($from !== null, fn ($q) => $q->whereDate('accounting_journals.posted_on', '>=', $from->toDateString()))
            ->when($to !== null, fn ($q) => $q->whereDate('accounting_journals.posted_on', '<=', $to->toDateString()))
            ->groupBy('accounting_journal_lines.account_id')
            ->selectRaw('accounting_journal_lines.account_id as account_id, coalesce(sum(debit), 0) as debit, coalesce(sum(credit), 0) as credit')
            ->get();

        $sums = [];

        foreach ($rows as $row) {
            $sums[(int) $row->account_id] = ['debit' => (int) $row->debit, 'credit' => (int) $row->credit];
        }

        return $sums;
    }

    /**
     * The same sums cut by calendar month, keyed month first.
     *
     * A plan is written a month at a time, so anything comparing a budget to the
     * ledger needs the ledger said that way too. Bucketing the rows here keeps
     * one definition of what counts as a posting — posted, not a reversal — for
     * both this and the window sums above.
     *
     * @return array<string, array<int, array{debit: int, credit: int}>>
     */
    public function monthlySums(SuiteWorkspace $workspace, Carbon $from, Carbon $to): array
    {
        $rows = JournalLine::query()
            ->join('accounting_journals', 'accounting_journals.id', '=', 'accounting_journal_lines.journal_id')
            ->where('accounting_journals.workspace_id', $workspace->id)
            ->where('accounting_journals.status', Journal::STATUS_POSTED)
            ->whereNull('accounting_journals.reverses_journal_id')
            ->whereDate('accounting_journals.posted_on', '>=', $from->toDateString())
            ->whereDate('accounting_journals.posted_on', '<=', $to->toDateString())
            ->selectRaw('accounting_journal_lines.account_id as account_id, accounting_journals.posted_on as posted_on, accounting_journal_lines.debit as debit, accounting_journal_lines.credit as credit')
            ->get();

        $months = [];

        foreach ($rows as $row) {
            $month = Carbon::parse((string) $row->posted_on)->startOfMonth()->toDateString();
            $id = (int) $row->account_id;
            $months[$month][$id] ??= ['debit' => 0, 'credit' => 0];
            $months[$month][$id]['debit'] += (int) $row->debit;
            $months[$month][$id]['credit'] += (int) $row->credit;
        }

        return $months;
    }

    /**
     * Every account with its debit or credit total, and the proof they agree.
     *
     * @return array{rows: list<array<string, mixed>>, debit: int, credit: int, balanced: bool}
     */
    public function trialBalance(SuiteWorkspace $workspace, ?Carbon $asOf = null): array
    {
        $asOf ??= Carbon::today();
        $sums = $this->accountSums($workspace, null, $asOf);

        $rows = [];
        $debit = 0;
        $credit = 0;

        foreach ($this->accounts($workspace) as $account) {
            $line = $sums[(int) $account->id] ?? ['debit' => 0, 'credit' => 0];

            if ($line['debit'] === 0 && $line['credit'] === 0) {
                continue;
            }

            $debit += $line['debit'];
            $credit += $line['credit'];

            $rows[] = [
                'account_id' => (int) $account->id,
                'code' => $account->code,
                'name' => $account->name,
                'type' => $account->type,
                'debit' => $line['debit'],
                'credit' => $line['credit'],
                'signed' => $account->signedBalance($line['debit'], $line['credit']),
            ];
        }

        return ['rows' => $rows, 'debit' => $debit, 'credit' => $credit, 'balanced' => $debit === $credit];
    }

    /**
     * Trading for a window: what came in, what went out, what is left.
     *
     * @return array<string, mixed>
     */
    public function profitAndLoss(SuiteWorkspace $workspace, Carbon $from, Carbon $to): array
    {
        $from = $from->copy()->startOfDay();
        $to = $to->copy()->endOfDay();
        $sums = $this->accountSums($workspace, $from, $to);

        $groups = [Account::TYPE_INCOME => [], Account::TYPE_EXPENSE => []];
        $totals = [Account::TYPE_INCOME => 0, Account::TYPE_EXPENSE => 0];

        foreach ($this->accounts($workspace) as $account) {
            if (! isset($groups[$account->type])) {
                continue;
            }

            $line = $sums[(int) $account->id] ?? ['debit' => 0, 'credit' => 0];
            $signed = $account->signedForType($line['debit'], $line['credit']);

            if ($signed === 0) {
                continue;
            }

            $totals[$account->type] += $signed;
            $groups[$account->type][] = [
                'code' => $account->code,
                'name' => $account->name,
                'amount' => $signed,
            ];
        }

        $net = $totals[Account::TYPE_INCOME] - $totals[Account::TYPE_EXPENSE];

        return [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'income' => $groups[Account::TYPE_INCOME],
            'expenses' => $groups[Account::TYPE_EXPENSE],
            'income_total' => $totals[Account::TYPE_INCOME],
            'expense_total' => $totals[Account::TYPE_EXPENSE],
            'net' => $net,
            'margin' => $totals[Account::TYPE_INCOME] > 0
                ? round($net * 100 / $totals[Account::TYPE_INCOME], 1)
                : 0.0,
        ];
    }

    /**
     * What the business owns, owes and keeps as at a date.
     *
     * The period profit that has not been closed to equity is shown as retained
     * earnings, which is what makes the two sides agree.
     *
     * @return array<string, mixed>
     */
    public function balanceSheet(SuiteWorkspace $workspace, ?Carbon $asOf = null): array
    {
        $asOf = ($asOf ?? Carbon::today())->copy()->endOfDay();
        $sums = $this->accountSums($workspace, null, $asOf);

        $groups = [
            Account::TYPE_ASSET => [],
            Account::TYPE_LIABILITY => [],
            Account::TYPE_EQUITY => [],
        ];
        $totals = array_fill_keys(array_keys($groups), 0);
        $income = 0;
        $expense = 0;

        foreach ($this->accounts($workspace) as $account) {
            $line = $sums[(int) $account->id] ?? ['debit' => 0, 'credit' => 0];
            $signed = $account->signedForType($line['debit'], $line['credit']);

            if ($account->type === Account::TYPE_INCOME) {
                $income += $signed;

                continue;
            }

            if ($account->type === Account::TYPE_EXPENSE) {
                $expense += $signed;

                continue;
            }

            if ($signed === 0) {
                continue;
            }

            $totals[$account->type] += $signed;
            $groups[$account->type][] = [
                'code' => $account->code,
                'name' => $account->name,
                'amount' => $signed,
            ];
        }

        $retained = $income - $expense;
        $assets = $totals[Account::TYPE_ASSET];
        $liabilities = $totals[Account::TYPE_LIABILITY];
        $equity = $totals[Account::TYPE_EQUITY] + $retained;

        return [
            'as_of' => $asOf->toDateString(),
            'assets' => $groups[Account::TYPE_ASSET],
            'liabilities' => $groups[Account::TYPE_LIABILITY],
            'equity' => $groups[Account::TYPE_EQUITY],
            'retained_earnings' => $retained,
            'asset_total' => $assets,
            'liability_total' => $liabilities,
            'equity_total' => $equity,
            'balanced' => $assets === $liabilities + $equity,
        ];
    }

    /**
     * Open documents by how late they are.
     *
     * @return array{side: string, rows: list<array<string, mixed>>, buckets: array<string, int>, total: int, overdue: int}
     */
    public function aged(SuiteWorkspace $workspace, string $side = 'receivables'): array
    {
        $sales = $side !== 'payables';

        $documents = Document::query()
            ->with('party')
            ->where('workspace_id', $workspace->id)
            ->whereIn('kind', $sales ? Document::RECEIVABLE_KINDS : Document::PAYABLE_KINDS)
            ->open()
            ->where('balance', '>', 0)
            ->orderBy('due_date')
            ->get();

        $labels = ['current', '1-30', '31-60', '61-90', '90+'];
        $buckets = array_fill_keys($labels, 0);
        $rows = [];
        $total = 0;
        $overdue = 0;
        $today = Carbon::today();

        foreach ($documents as $document) {
            $balance = (int) $document->balance;
            $late = $document->due_date === null
                ? 0
                : (int) $today->diffInDays($document->due_date, false) * -1;
            $late = max(0, $late);

            $bucket = match (true) {
                $late <= 0 => 'current',
                $late <= 30 => '1-30',
                $late <= 60 => '31-60',
                $late <= 90 => '61-90',
                default => '90+',
            };

            $buckets[$bucket] += $balance;
            $total += $balance;
            $overdue += $late > 0 ? $balance : 0;

            $rows[] = [
                'document_id' => (int) $document->id,
                'number' => $document->number,
                'party' => $document->party?->name,
                'due_on' => $document->due_date?->toDateString(),
                'days_late' => $late,
                'balance' => $balance,
                'bucket' => $bucket,
            ];
        }

        return ['side' => $sales ? 'receivables' : 'payables', 'rows' => $rows, 'buckets' => $buckets, 'total' => $total, 'overdue' => $overdue];
    }

    /**
     * How the money accounts moved, by the kind of event that moved them.
     *
     * @return array<string, mixed>
     */
    public function cashFlow(SuiteWorkspace $workspace, Carbon $from, Carbon $to): array
    {
        $from = $from->copy()->startOfDay();
        $to = $to->copy()->endOfDay();
        $accounts = $this->moneyAccountIds($workspace);

        $bySource = [];

        if ($accounts !== []) {
            $rows = JournalLine::query()
                ->join('accounting_journals', 'accounting_journals.id', '=', 'accounting_journal_lines.journal_id')
                ->whereIn('accounting_journal_lines.account_id', $accounts)
                ->where('accounting_journals.workspace_id', $workspace->id)
                ->where('accounting_journals.status', Journal::STATUS_POSTED)
                ->whereNull('accounting_journals.reverses_journal_id')
                ->whereDate('accounting_journals.posted_on', '>=', $from->toDateString())
                ->whereDate('accounting_journals.posted_on', '<=', $to->toDateString())
                ->groupBy('accounting_journals.source')
                ->selectRaw('accounting_journals.source as source, coalesce(sum(debit), 0) as debit, coalesce(sum(credit), 0) as credit')
                ->get();

            foreach ($rows as $row) {
                $bySource[] = [
                    'source' => $row->source,
                    'in' => (int) $row->debit,
                    'out' => (int) $row->credit,
                    'net' => (int) $row->debit - (int) $row->credit,
                ];
            }
        }

        $opening = $this->accountSums($workspace, null, $from->copy()->subDay());
        $closing = $this->accountSums($workspace, null, $to);

        return [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'lines' => $bySource,
            'in' => array_sum(array_column($bySource, 'in')),
            'out' => array_sum(array_column($bySource, 'out')),
            'opening' => $this->heldIn($opening, $accounts),
            'closing' => $this->heldIn($closing, $accounts),
            'accounts' => count($accounts),
        ];
    }

    /**
     * The numbers a merchant opens Books to see.
     *
     * @return array<string, mixed>
     */
    public function dashboard(SuiteWorkspace $workspace): array
    {
        $today = Carbon::today();
        $monthStart = $today->copy()->startOfMonth();
        $chart = $this->chart->ensure($workspace);
        $sums = $this->accountSums($workspace, null, $today->copy()->endOfDay());
        $accounts = $this->accounts($workspace)->keyBy('id');
        $moneyIds = $this->moneyAccountIds($workspace);

        /*
         * What the drawers, wallets and bank accounts hold at one instant. Read
         * the same way for today and for every month the cash line below walks,
         * so the two figures cannot disagree about what money is.
         */
        $moneyAt = static function (array $lineSums) use ($moneyIds, $accounts): int {
            $total = 0;

            foreach ($moneyIds as $id) {
                $account = $accounts->get($id);
                $line = $lineSums[$id] ?? ['debit' => 0, 'credit' => 0];

                if ($account !== null) {
                    $total += $account->signedBalance($line['debit'], $line['credit']);
                }
            }

            return $total;
        };

        $held = $moneyAt($sums);

        $signed = static function (string $code) use ($chart, $sums, $accounts): int {
            $id = $chart[$code] ?? null;
            $account = $id === null ? null : $accounts->get($id);
            $line = $id === null ? ['debit' => 0, 'credit' => 0] : ($sums[$id] ?? ['debit' => 0, 'credit' => 0]);

            return $account === null ? 0 : $account->signedBalance($line['debit'], $line['credit']);
        };

        $period = $this->profitAndLoss($workspace, $monthStart, $today);
        $overdue = Document::query()
            ->where('workspace_id', $workspace->id)
            ->open()
            ->where('balance', '>', 0)
            ->whereNotNull('due_date')
            ->whereDate('due_date', '<', $today->toDateString())
            ->get(['id', 'balance']);

        /*
         * A debt that has not reached its day and a debt that has are different
         * problems, and the side the document sits on decides which card it
         * belongs to: an unpaid invoice is somebody owing you, an unpaid bill is
         * you owing somebody.
         */
        $side = static function (array $kinds) use ($workspace, $today): array {
            $open = Document::query()
                ->where('workspace_id', $workspace->id)
                ->open()
                ->where('balance', '>', 0)
                ->whereIn('kind', $kinds);

            return [
                'unpaid' => (clone $open)->count(),
                'late' => (int) (clone $open)->whereNotNull('due_date')
                    ->whereDate('due_date', '<', $today->toDateString())->sum('balance'),
            ];
        };

        $receivableSide = $side(Document::RECEIVABLE_KINDS);
        $payableSide = $side(Document::PAYABLE_KINDS);

        /*
         * Cash as a line with two named ends: what was in the money accounts at
         * the start of the window and what is in them now. Each month moves the
         * line by what was posted through those accounts, so the last point IS
         * the money held above rather than a figure drawn beside it.
         */
        $cashFrom = $monthStart->copy()->subMonths(11);
        $cashOpening = $moneyAt($this->accountSums($workspace, null, $cashFrom->copy()->subDay()));
        $posted = $this->monthlySums($workspace, $cashFrom, $today);
        $cashSeries = [];
        $running = $cashOpening;

        for ($forward = 0; $forward < 12; $forward++) {
            $month = $cashFrom->copy()->addMonths($forward);
            $lines = $posted[$month->copy()->startOfMonth()->toDateString()] ?? [];
            $in = 0;
            $out = 0;

            foreach ($moneyIds as $id) {
                $in += (int) ($lines[$id]['debit'] ?? 0);
                $out += (int) ($lines[$id]['credit'] ?? 0);
            }

            $running += $in - $out;

            $cashSeries[] = ['month' => $month->format('Y-m'), 'cash' => $running, 'in' => $in, 'out' => $out];
        }

        $trend = [];

        for ($back = 5; $back >= 0; $back--) {
            $start = $monthStart->copy()->subMonths($back);
            $rows = $this->profitAndLoss($workspace, $start, $start->copy()->endOfMonth());

            $trend[] = [
                'month' => $start->format('Y-m'),
                'income' => $rows['income_total'],
                'expenses' => $rows['expense_total'],
                'net' => $rows['net'],
            ];
        }

        return [
            'wallet_currency' => $workspace->currencyCode(),
            'as_of' => $today->toDateString(),
            'money_held' => $held,
            'receivable' => $signed(ChartOfAccounts::RECEIVABLE),
            'payable' => $signed(ChartOfAccounts::PAYABLE),
            'tax_due' => $signed(ChartOfAccounts::TAX_PAYABLE),
            'advances_held' => $signed(ChartOfAccounts::ADVANCES),
            'suspense' => abs($signed(ChartOfAccounts::SUSPENSE)),
            'month_income' => $period['income_total'],
            'month_expenses' => $period['expense_total'],
            'month_net' => $period['net'],
            'overdue_count' => $overdue->count(),
            'receivable_unpaid' => $receivableSide['unpaid'],
            'receivable_late' => $receivableSide['late'],
            'payable_unpaid' => $payableSide['unpaid'],
            'payable_late' => $payableSide['late'],
            'cash_series' => $cashSeries,
            'cash_opening' => $cashOpening,
            'cash_now' => $running,
            'overdue_amount' => (int) $overdue->sum('balance'),
            'unpaid_count' => Document::query()
                ->where('workspace_id', $workspace->id)
                ->open()
                ->where('balance', '>', 0)
                ->count(),
            'party_count' => Party::query()->where('workspace_id', $workspace->id)->active()->count(),
            'trend' => $trend,
            'health' => $this->health($workspace, $chart),
        ];
    }

    /**
     * The things that mean the books cannot be trusted yet.
     *
     * @param  array<string, int>  $chart
     * @return array<string, mixed>
     */
    private function health(SuiteWorkspace $workspace, array $chart): array
    {
        $unbalanced = 0;

        foreach (Journal::query()
            ->where('workspace_id', $workspace->id)
            ->where('status', Journal::STATUS_POSTED)
            ->with('lines')
            ->latest('id')
            ->limit(200)
            ->get() as $journal) {
            if (! $journal->isBalanced()) {
                $unbalanced++;
            }
        }

        // Wallet ids are stored as text, so the newest posting is the marker, not max().
        $wallet = Journal::query()
            ->where('workspace_id', $workspace->id)
            ->where('source', Journal::SOURCE_WALLET)
            ->orderByDesc('id')
            ->value('source_key');

        return [
            'unbalanced_journals' => $unbalanced,
            'wallet_synced_through' => (int) $wallet,
            'chart_seeded' => count($chart),
        ];
    }

    /**
     * The accounts that hold real money: cash, the wallet, the default bank and
     * every bank account the merchant has linked.
     *
     * @return list<int>
     */
    public function moneyAccountIds(SuiteWorkspace $workspace): array
    {
        $chart = $this->chart->ensure($workspace);

        $ids = array_filter([
            $chart[ChartOfAccounts::CASH] ?? null,
            $chart[ChartOfAccounts::WALLET] ?? null,
            $chart[ChartOfAccounts::BANK] ?? null,
        ]);

        $linked = BankAccount::query()
            ->where('workspace_id', $workspace->id)
            ->whereNotNull('account_id')
            ->pluck('account_id');

        foreach ($linked as $id) {
            $ids[] = (int) $id;
        }

        return array_values(array_unique(array_map('intval', $ids)));
    }

    /**
     * @param  array<int, array{debit: int, credit: int}>  $sums
     * @param  list<int>  $accounts
     */
    private function heldIn(array $sums, array $accounts): int
    {
        $held = 0;

        foreach (Account::query()->whereIn('id', $accounts)->get() as $account) {
            $line = $sums[(int) $account->id] ?? ['debit' => 0, 'credit' => 0];
            $held += $account->signedBalance($line['debit'], $line['credit']);
        }

        return $held;
    }

    /**
     * @return Collection<int, Account>
     */
    private function accounts(SuiteWorkspace $workspace)
    {
        return Account::query()
            ->where('workspace_id', $workspace->id)
            ->orderBy('code')
            ->get();
    }
}
