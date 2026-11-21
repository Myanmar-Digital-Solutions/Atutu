<?php

namespace App\Modules\GoldPos\Services;

use App\Modules\GoldPos\Models\Branch;
use App\Modules\GoldPos\Models\GoldTicket;
use App\Modules\GoldPos\Models\GoldTicketLine;
use App\Modules\GoldPos\Models\Pawn;
use App\Modules\GoldPos\Models\StockMovement;
use App\Modules\GoldPos\Support\GoldUnits;
use App\Modules\Suite\Models\SuiteWorkspace;
use Illuminate\Support\Carbon;

/**
 * ဆိုင်ခွဲအလိုက် Report များ — what each counter did, and what it is holding.
 *
 * Every figure here is read out of the rows the counter already wrote. Nothing is
 * recomputed from a rate card and nothing is carried in a summary table, for the
 * same reason the ledger is built from journals: a report that is worked out again
 * each morning is a report that changes when nobody did anything.
 *
 * Profit in a gold shop has to be stated carefully, because the biggest number on
 * the screen is usually the value of the metal, and the metal belongs to the shop
 * before and after the sale just as it did during it. What a ticket earned is the
 * price it was sold at, less what the same gold was bought at — the making charge
 * and the spread on the rate, not the weight.
 */
class ReportsService
{
    public function __construct(
        private readonly StockService $stock,
        private readonly PawnService $pawns,
        private readonly RateService $rates,
    ) {}

    /**
     * The screen a shop opens first: what is on the shelf, what it is worth today,
     * what went across the counter, and what is owed against other people's gold.
     *
     * @return array<string, mixed>
     */
    public function snapshot(SuiteWorkspace $workspace, mixed $branchId = null, mixed $on = null): array
    {
        $date = $this->date($on);
        $valued = $this->stock->valueAtRates($workspace, $branchId, $date);
        $handled = $this->handled($workspace, $date, $branchId);

        return [
            'as_of' => $date->toDateString(),
            'currency' => $workspace->currencyCode(),
            'branch_id' => $branchId === null || $branchId === '' ? null : (int) $branchId,
            'stock' => $this->stock->onHand($workspace, $branchId, $date),
            'valued' => $valued,
            'custody' => $this->stock->custody($workspace, $branchId),
            'handled' => $handled,
            'pawn_book' => $this->pawns->totals($workspace),
            'by_fineness' => $this->stock->byFineness($workspace, $branchId, $date),
            'by_kind' => $this->stock->byKind($workspace, $branchId, $date),
            'reconcile' => count($this->stock->reconcile($workspace, $branchId)),
        ];
    }

    /**
     * One row per counter, holding and trading side by side — the figure an owner
     * with several shops actually compares.
     *
     * @return list<array<string, mixed>>
     */
    public function byBranch(SuiteWorkspace $workspace, mixed $from = null, mixed $to = null): array
    {
        $rows = [];

        foreach (Branch::query()->where('workspace_id', $workspace->id)->orderByDesc('is_head_office')->orderBy('name')->get() as $branch) {
            $handled = $this->handled($workspace, $this->date($to), (int) $branch->id, $this->date($from));
            $valued = $this->stock->valueAtRates($workspace, $branch->id, $this->date($to));

            $rows[] = [
                'branch' => [
                    'id' => (int) $branch->id,
                    'name' => $branch->name,
                    'code' => $branch->code,
                    'is_head_office' => (bool) $branch->is_head_office,
                    'is_active' => (bool) $branch->is_active,
                ],
                'stock' => $this->stock->onHand($workspace, $branch->id, $this->date($to)),
                'valued' => $valued,
                'custody' => $this->stock->custody($workspace, $branch->id),
                'handled' => $handled,
                'transferred_in_ug' => $this->transferred($workspace, $branch, StockMovement::KIND_TRANSFER_IN, $this->date($from), $this->date($to)),
                'transferred_out_ug' => $this->transferred($workspace, $branch, StockMovement::KIND_TRANSFER_OUT, $this->date($from), $this->date($to)),
                'tickets' => GoldTicket::query()
                    ->where('workspace_id', $workspace->id)
                    ->where('branch_id', $branch->id)
                    ->posted()
                    ->whereDate('occurred_on', '>=', $this->date($from)->toDateString())
                    ->whereDate('occurred_on', '<=', $this->date($to)->toDateString())
                    ->count(),
            ];
        }

        return $rows;
    }

    /**
     * The day's or the month's trade, kind by kind, with what each kind earned.
     *
     * @return array{from: string, to: string, currency: string, rows: list<array<string, mixed>>, totals: array<string, int>}
     */
    public function turnover(SuiteWorkspace $workspace, mixed $from = null, mixed $to = null, mixed $branchId = null): array
    {
        $start = $this->date($from);
        $end = $this->date($to);

        $rows = [];
        $totals = ['money_in' => 0, 'money_out' => 0, 'margin' => 0, 'wastage_ug' => 0, 'tickets' => 0];

        foreach (GoldTicket::KINDS as $kind) {
            $query = $this->tickets($workspace, $start, $end, $branchId)->where('kind', $kind);
            $row = (clone $query)
                ->selectRaw('COUNT(*) AS tickets')
                ->selectRaw('COALESCE(SUM(gross_weight_ug), 0) AS gross_weight_ug')
                ->selectRaw('COALESCE(SUM(fine_weight_ug), 0) AS fine_weight_ug')
                ->selectRaw('COALESCE(SUM(wastage_ug), 0) AS wastage_ug')
                ->selectRaw('COALESCE(SUM(stock_in_value), 0) AS stock_in_value')
                ->selectRaw('COALESCE(SUM(stock_out_cost), 0) AS stock_out_cost')
                ->selectRaw('COALESCE(SUM(sell_value), 0) AS sell_value')
                ->selectRaw('COALESCE(SUM(making_charge), 0) AS making_charge')
                ->selectRaw('COALESCE(SUM(discount), 0) AS discount')
                ->selectRaw('COALESCE(SUM(money_in), 0) AS money_in')
                ->selectRaw('COALESCE(SUM(money_out), 0) AS money_out')
                ->first();

            $tickets = (int) ($row->tickets ?? 0);

            if ($tickets === 0) {
                continue;
            }

            // A sale earns the price less the cost of the gold that went out of
            // the shelf; a purchase earns nothing, and an exchange earns only the
            // difference between the two pieces.
            $margin = in_array($kind, [GoldTicket::KIND_SELL, GoldTicket::KIND_EXCHANGE], true)
                ? (int) $row->sell_value + (int) $row->making_charge - (int) $row->discount - (int) $row->stock_out_cost
                : 0;

            $totals['money_in'] += (int) $row->money_in;
            $totals['money_out'] += (int) $row->money_out;
            $totals['margin'] += $margin;
            $totals['wastage_ug'] += (int) $row->wastage_ug;
            $totals['tickets'] += $tickets;

            $rows[] = [
                'kind' => $kind,
                'tickets' => $tickets,
                'gross_weight_ug' => (int) $row->gross_weight_ug,
                'fine_weight_ug' => (int) $row->fine_weight_ug,
                'wastage_ug' => (int) $row->wastage_ug,
                'stock_in_value' => (int) $row->stock_in_value,
                'stock_out_cost' => (int) $row->stock_out_cost,
                'sell_value' => (int) $row->sell_value,
                'making_charge' => (int) $row->making_charge,
                'discount' => (int) $row->discount,
                'money_in' => (int) $row->money_in,
                'money_out' => (int) $row->money_out,
                'margin' => $margin,
            ];
        }

        return [
            'from' => $start->toDateString(),
            'to' => $end->toDateString(),
            'currency' => $workspace->currencyCode(),
            'rows' => $rows,
            'totals' => $totals,
        ];
    }

    /**
     * What the bench and the crucible lost, by purity, over a window. A shop that
     * cannot see this number cannot tell whether a jeweller is being honest.
     *
     * @return array<string, mixed>
     */
    public function wastage(SuiteWorkspace $workspace, mixed $from = null, mixed $to = null, mixed $branchId = null): array
    {
        $rows = GoldTicketLine::query()
            ->join('gold_pos_tickets', 'gold_pos_tickets.id', '=', 'gold_pos_ticket_lines.ticket_id')
            ->where('gold_pos_tickets.workspace_id', $workspace->id)
            ->whereIn('gold_pos_tickets.kind', [GoldTicket::KIND_MELT, GoldTicket::KIND_ADJUST])
            ->where('gold_pos_tickets.status', GoldTicket::STATUS_POSTED)
            ->whereDate('gold_pos_tickets.occurred_on', '>=', $this->date($from)->toDateString())
            ->whereDate('gold_pos_tickets.occurred_on', '<=', $this->date($to)->toDateString())
            ->when($branchId !== null && $branchId !== '', fn ($q) => $q->where('gold_pos_tickets.branch_id', (int) $branchId))
            ->selectRaw('gold_pos_ticket_lines.fineness AS fineness')
            ->selectRaw('COALESCE(SUM(gold_pos_ticket_lines.weight_ug), 0) AS weight_ug')
            ->selectRaw('COALESCE(SUM(gold_pos_ticket_lines.cost), 0) AS cost')
            ->selectRaw('COUNT(DISTINCT gold_pos_tickets.id) AS tickets')
            ->groupBy('gold_pos_ticket_lines.fineness')
            ->orderByDesc('gold_pos_ticket_lines.fineness')
            ->get();

        $totals = GoldTicket::query()
            ->where('workspace_id', $workspace->id)
            ->posted()
            ->whereIn('kind', [GoldTicket::KIND_MELT, GoldTicket::KIND_ADJUST])
            ->whereDate('occurred_on', '>=', $this->date($from)->toDateString())
            ->whereDate('occurred_on', '<=', $this->date($to)->toDateString())
            ->when($branchId !== null && $branchId !== '', fn ($q) => $q->where('branch_id', (int) $branchId))
            ->selectRaw('COALESCE(SUM(wastage_ug), 0) AS wastage_ug')
            ->first();

        return [
            'wastage_ug' => (int) ($totals->wastage_ug ?? 0),
            'by_fineness' => $rows->map(static fn (GoldTicketLine $row): array => [
                'fineness' => GoldUnits::fineness((int) $row->fineness),
                'carat' => GoldUnits::carat((int) $row->fineness),
                'weight_ug' => (int) $row->weight_ug,
                'cost' => (int) $row->cost,
                'tickets' => (int) $row->tickets,
            ])->all(),
        ];
    }

    /**
     * The money the shop has out on pledge, who owes it, and how late they are.
     *
     * @return array{rows: list<array<string, mixed>>, totals: array<string, int>}
     */
    public function pawnBook(SuiteWorkspace $workspace, mixed $branchId = null): array
    {
        $today = Carbon::today();
        $rows = [];

        $pawns = Pawn::query()
            ->where('workspace_id', $workspace->id)
            ->live()
            ->when($branchId !== null && $branchId !== '', fn ($q) => $q->where('branch_id', (int) $branchId))
            ->with(['branch:id,name,code', 'party:id,name,phone'])
            ->orderBy('due_on')
            ->get();

        foreach ($pawns as $pawn) {
            $interest = $this->pawns->interestDue($pawn, $today);

            $rows[] = [
                'id' => (int) $pawn->id,
                'number' => $pawn->number,
                'description' => $pawn->description,
                'party' => $pawn->party?->name,
                'phone' => $pawn->party?->phone,
                'branch' => $pawn->branch?->name,
                'start_on' => $pawn->start_on?->toDateString(),
                'due_on' => $pawn->due_on?->toDateString(),
                'days_overdue' => $pawn->due_on !== null && $pawn->due_on->lt($today) ? (int) $pawn->due_on->diffInDays($today) : 0,
                'weight_ug' => (int) $pawn->weight_ug,
                'fineness' => (int) $pawn->fineness,
                'valuation' => (int) $pawn->valuation,
                'principal_outstanding' => $pawn->principalOutstanding(),
                'interest_due' => $interest,
                'to_redeem' => $pawn->principalOutstanding() + $interest,
                'is_overdue' => $pawn->isOverdue(),
            ];
        }

        return [
            'rows' => $rows,
            'totals' => [
                'pawns' => count($rows),
                'overdue' => count(array_filter($rows, static fn (array $row): bool => $row['is_overdue'])),
                'principal' => array_sum(array_column($rows, 'principal_outstanding')),
                'interest' => array_sum(array_column($rows, 'interest_due')),
                'weight_ug' => array_sum(array_column($rows, 'weight_ug')),
                'valuation' => array_sum(array_column($rows, 'valuation')),
            ],
        ];
    }

    /**
     * How the counter's takings were paid — the report that tells an owner whether
     * the drawer or the bank has the day's money, and how much of the trade is now
     * sitting on somebody's account.
     *
     * @return list<array<string, mixed>>
     */
    public function byMethod(SuiteWorkspace $workspace, mixed $from = null, mixed $to = null, mixed $branchId = null): array
    {
        $rows = GoldTicket::query()
            ->where('workspace_id', $workspace->id)
            ->posted()
            ->whereDate('occurred_on', '>=', $this->date($from)->toDateString())
            ->whereDate('occurred_on', '<=', $this->date($to)->toDateString())
            ->when($branchId !== null && $branchId !== '', fn ($q) => $q->where('branch_id', (int) $branchId))
            ->selectRaw('payment_method')
            ->selectRaw('COALESCE(SUM(money_in), 0) AS money_in')
            ->selectRaw('COALESCE(SUM(money_out), 0) AS money_out')
            ->selectRaw('COUNT(*) AS tickets')
            ->groupBy('payment_method')
            ->orderByDesc('money_in')
            ->get();

        return $rows->map(static fn (GoldTicket $row): array => [
            'payment_method' => (string) $row->payment_method,
            'tickets' => (int) $row->tickets,
            'money_in' => (int) $row->money_in,
            'money_out' => (int) $row->money_out,
            'net' => (int) $row->money_in - (int) $row->money_out,
        ])->all();
    }

    /**
     * The pieces one counter handled, line by line: the shop's own audit of a
     * shift, and the list a manager reads when a lot goes missing.
     *
     * @return array<string, mixed>
     */
    public function handled(SuiteWorkspace $workspace, Carbon $on, mixed $branchId = null, ?Carbon $since = null): array
    {
        $since ??= $on->copy()->startOfMonth();

        $tickets = GoldTicket::query()
            ->where('workspace_id', $workspace->id)
            ->posted()
            ->when($branchId !== null && $branchId !== '', fn ($q) => $q->where('branch_id', (int) $branchId))
            ->whereDate('occurred_on', '>=', $since->toDateString())
            ->whereDate('occurred_on', '<=', $on->toDateString())
            ->selectRaw('COALESCE(SUM(gross_weight_ug), 0) AS gross_weight_ug')
            ->selectRaw('COALESCE(SUM(fine_weight_ug), 0) AS fine_weight_ug')
            ->selectRaw('COALESCE(SUM(stock_out_cost), 0) AS stock_out_cost')
            ->selectRaw('COALESCE(SUM(money_in), 0) AS money_in')
            ->selectRaw('COALESCE(SUM(money_out), 0) AS money_out')
            ->selectRaw('COUNT(*) AS tickets')
            ->first();

        $traded = GoldTicket::query()
            ->where('workspace_id', $workspace->id)
            ->posted()
            ->whereIn('kind', GoldTicket::TRADING_KINDS)
            ->when($branchId !== null && $branchId !== '', fn ($q) => $q->where('branch_id', (int) $branchId))
            ->whereDate('occurred_on', '>=', $since->toDateString())
            ->whereDate('occurred_on', '<=', $on->toDateString())
            ->selectRaw('COALESCE(SUM(sell_value + making_charge - discount), 0) AS charged')
            ->selectRaw('COALESCE(SUM(stock_out_cost), 0) AS cost')
            ->first();

        return [
            'since' => $since->toDateString(),
            'tickets' => (int) ($tickets->tickets ?? 0),
            'gross_weight_ug' => (int) ($tickets->gross_weight_ug ?? 0),
            'fine_weight_ug' => (int) ($tickets->fine_weight_ug ?? 0),
            'money_in' => (int) ($tickets->money_in ?? 0),
            'money_out' => (int) ($tickets->money_out ?? 0),
            'charged' => (int) ($traded->charged ?? 0),
            'cost' => (int) ($traded->cost ?? 0),
            // The shop's earning on the metal, stated apart from the metal: what
            // gold was sold for, less what the same gold was bought for.
            'margin' => (int) $traded->charged - (int) $traded->cost,
        ];
    }

    /**
     * @return \Illuminate\Database\Eloquent\Builder<GoldTicket>
     */
    private function tickets(SuiteWorkspace $workspace, Carbon $from, Carbon $to, mixed $branchId): \Illuminate\Database\Eloquent\Builder
    {
        return GoldTicket::query()
            ->where('workspace_id', $workspace->id)
            ->posted()
            ->whereDate('occurred_on', '>=', $from->toDateString())
            ->whereDate('occurred_on', '<=', $to->toDateString())
            ->when($branchId !== null && $branchId !== '', fn ($q) => $q->where('branch_id', (int) $branchId));
    }

    private function transferred(SuiteWorkspace $workspace, Branch $branch, string $kind, Carbon $from, Carbon $to): int
    {
        return abs((int) (StockMovement::query()
            ->where('workspace_id', $workspace->id)
            ->where('branch_id', $branch->id)
            ->where('kind', $kind)
            ->whereDate('occurred_on', '>=', $from->toDateString())
            ->whereDate('occurred_on', '<=', $to->toDateString())
            ->sum('weight_ug') ?? 0));
    }

    private function date(mixed $value): Carbon
    {
        if ($value === null || $value === '') {
            return Carbon::today();
        }

        try {
            return Carbon::parse(is_object($value) ? $value->toDateString() : (string) $value)->startOfDay();
        } catch (\Throwable) {
            return Carbon::today();
        }
    }
}
