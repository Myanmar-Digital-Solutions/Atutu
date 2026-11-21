<?php

namespace App\Modules\GoldPos\Services;

use App\Modules\GoldPos\Models\Branch;
use App\Modules\GoldPos\Models\GoldTicket;
use App\Modules\GoldPos\Models\Lot;
use App\Modules\GoldPos\Models\Pawn;
use App\Modules\GoldPos\Models\Rate;
use App\Modules\GoldPos\Models\StockMovement;
use App\Modules\GoldPos\Support\GoldUnits;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The shelf: what the shop holds, where it holds it, and how it got there.
 *
 * Stock is the sum of movements, not a number somebody maintains. That is the
 * only way the question a shop gets asked — "where did that weight go?" — has an
 * answer: every gram that arrived or left is a dated row naming the ticket or the
 * pawn that moved it, weighed at the fineness it was tested at.
 *
 * Gold held as pawn is counted apart. The shop is holding it, it is not sellable,
 * and a report that mixes the two tells the owner he can buy with money that is
 * actually somebody else's ornament.
 */
class StockService
{
    public function __construct(
        private readonly RateService $rates,
    ) {}

    /**
     * One movement, weighed the way the ledger wants it: signed, with the fine
     * gold computed rather than typed, and named to whatever raised it.
     */
    public function move(
        SuiteWorkspace $workspace,
        string $kind,
        ?Lot $lot,
        int $weightUg,
        int $branchId,
        mixed $on,
        int $value = 0,
        ?GoldTicket $ticket = null,
        ?Pawn $pawn = null,
        ?SuiteMember $actor = null,
        ?string $reason = null,
        ?int $fineness = null,
    ): StockMovement {
        $fineness = GoldUnits::fineness($fineness ?? (int) ($lot?->fineness ?? GoldUnits::PURE));
        $leaving = in_array($kind, [
            StockMovement::KIND_SELL_OUT, StockMovement::KIND_MELT_OUT, StockMovement::KIND_EXCHANGE_OUT,
            StockMovement::KIND_TRANSFER_OUT, StockMovement::KIND_ADJUST_OUT, StockMovement::KIND_PAWN_OUT,
        ], true);

        // Weight and value carry the same sign: a report that adds up the shelf's
        // cost has to give back what the gold that left took with it, or the
        // figure it prints is the shop's whole history rather than what it holds.
        $signed = $leaving ? -abs($weightUg) : abs($weightUg);

        return StockMovement::query()->create([
            'workspace_id' => $workspace->id,
            'branch_id' => $branchId,
            'lot_id' => $lot?->id,
            'ticket_id' => $ticket?->id,
            'pawn_id' => $pawn?->id,
            'kind' => $kind,
            'weight_ug' => $signed,
            'fineness' => $fineness,
            'fine_weight_ug' => $leaving ? -GoldUnits::fineWeight(abs($signed), $fineness) : GoldUnits::fineWeight(abs($signed), $fineness),
            'value' => $leaving ? -abs($value) : abs($value),
            'occurred_on' => $this->date($on)->toDateString(),
            'reason' => $reason === null ? null : mb_substr(trim($reason), 0, 200),
            'actor_member_id' => $actor?->id,
        ]);
    }

    /**
     * What a counter is holding, at a date, as the movements say it is.
     *
     * @return array{lots: int, weight_ug: int, fine_weight_ug: int, cost: int}
     */
    public function onHand(SuiteWorkspace $workspace, mixed $branchId = null, mixed $until = null): array
    {
        $moved = StockMovement::summarize(
            $this->stockQuery($workspace, $branchId, $until),
        );

        $lots = $branchId === null || $branchId === ''
            ? Lot::query()->where('workspace_id', $workspace->id)->inStock()->count()
            : Lot::query()->where('workspace_id', $workspace->id)->where('branch_id', (int) $branchId)->inStock()->count();

        // The movements' own word for a money total is `value`; the shelf's is the
        // cost of what it still holds, which is what a report prints.
        return [
            'lots' => $lots,
            'weight_ug' => $moved['weight_ug'],
            'fine_weight_ug' => $moved['fine_weight_ug'],
            'cost' => $moved['value'],
        ];
    }

    /**
     * The same shelf split by counter — the report a shop with branches opens
     * first, because it is the one that shows where the gold physically is.
     *
     * @return list<array<string, mixed>>
     */
    public function byBranch(SuiteWorkspace $workspace, mixed $until = null): array
    {
        $rows = [];

        foreach ($this->branchesOf($workspace) as $branch) {
            $hand = $this->onHand($workspace, $branch->id, $until);
            $custody = $this->custody($workspace, $branch->id);

            $rows[] = [
                'branch' => ['id' => (int) $branch->id, 'name' => $branch->name, 'code' => $branch->code, 'is_head_office' => (bool) $branch->is_head_office],
                'is_active' => (bool) $branch->is_active,
                'lots' => $hand['lots'],
                'weight_ug' => $hand['weight_ug'],
                'fine_weight_ug' => $hand['fine_weight_ug'],
                'cost' => $hand['cost'],
                'pawned_lots' => $custody['lots'],
                'pawned_weight_ug' => $custody['weight_ug'],
                'lent_out' => $custody['outstanding'],
            ];
        }

        return $rows;
    }

    /**
     * Purity by purity, so a shop can see whether it is holding fine gold or a
     * drawer full of 14-carat rings.
     *
     * @return list<array<string, mixed>>
     */
    public function byFineness(SuiteWorkspace $workspace, mixed $branchId = null, mixed $until = null): array
    {
        $groups = $this->stockQuery($workspace, $branchId, $until)
            ->selectRaw('fineness, COALESCE(SUM(weight_ug), 0) AS weight_ug, COALESCE(SUM(fine_weight_ug), 0) AS fine_weight_ug, COALESCE(SUM(value), 0) AS cost, COUNT(DISTINCT lot_id) AS lots')
            ->groupBy('fineness')
            ->orderByDesc('fineness')
            ->get();

        return $groups->map(static fn (StockMovement $row): array => [
            'fineness' => GoldUnits::fineness((int) $row->fineness),
            'carat' => GoldUnits::carat((int) $row->fineness),
            'weight_ug' => (int) $row->weight_ug,
            'fine_weight_ug' => (int) $row->fine_weight_ug,
            'cost' => (int) $row->cost,
            'lots' => (int) $row->lots,
        ])->all();
    }

    /**
     * Ornament, bar, raw, flake, scrap: what the metal is as much as what it is
     * worth, because a shop plans the bench from this and the purchase from that.
     *
     * @return list<array<string, mixed>>
     */
    public function byKind(SuiteWorkspace $workspace, mixed $branchId = null, mixed $until = null): array
    {
        $groups = $this->stockQuery($workspace, $branchId, $until)
            ->join('gold_pos_lots', 'gold_pos_lots.id', '=', 'gold_pos_movements.lot_id')
            ->selectRaw('gold_pos_lots.kind AS lot_kind, COALESCE(SUM(gold_pos_movements.weight_ug), 0) AS weight_ug')
            ->selectRaw('COALESCE(SUM(gold_pos_movements.fine_weight_ug), 0) AS fine_weight_ug')
            ->selectRaw('COALESCE(SUM(gold_pos_movements.value), 0) AS cost')
            ->selectRaw('COUNT(DISTINCT gold_pos_movements.lot_id) AS lots')
            ->groupBy('gold_pos_lots.kind')
            ->get();

        return $groups->map(static fn (StockMovement $row): array => [
            'kind' => (string) $row->lot_kind,
            'weight_ug' => (int) $row->weight_ug,
            'fine_weight_ug' => (int) $row->fine_weight_ug,
            'cost' => (int) $row->cost,
            'lots' => (int) $row->lots,
        ])->all();
    }

    /**
     * The in-and-out book: every movement, newest first, the way the counter
     * reads it back when the drawer and the shelf disagree.
     */
    public function movements(
        SuiteWorkspace $workspace,
        array $filters = [],
        int $perPage = 30,
        int $page = 1,
    ): LengthAwarePaginator {
        $query = StockMovement::query()
            ->where('workspace_id', $workspace->id)
            ->when(($filters['branch_id'] ?? null), fn ($q) => $q->where('branch_id', (int) $filters['branch_id']))
            ->when(($filters['kind'] ?? null), fn ($q) => $q->where('kind', (string) $filters['kind']))
            ->when(($filters['lot_id'] ?? null), fn ($q) => $q->where('lot_id', (int) $filters['lot_id']))
            ->when(($filters['custody'] ?? null), fn ($q) => $q->whereIn('kind', StockMovement::CUSTODY_KINDS))
            ->when(($filters['from'] ?? null), fn ($q) => $q->whereDate('occurred_on', '>=', (string) $filters['from']))
            ->when(($filters['to'] ?? null), fn ($q) => $q->whereDate('occurred_on', '<=', (string) $filters['to']))
            ->when(($filters['q'] ?? null), function ($q) use ($filters): void {
                $like = '%'.str_replace(['%', '_'], ['\%', '\_'], (string) $filters['q']).'%';

                $q->where(function ($inner) use ($like): void {
                    $inner->where('reason', 'like', $like)
                        ->orWhereHas('lot', fn ($lot) => $lot->where('label', 'like', $like)->orWhere('number', 'like', $like));
                });
            })
            ->with(['branch', 'lot', 'ticket:id,number,kind', 'pawn:id,number', 'actor.user:id,name'])
            ->orderByDesc('occurred_on')
            ->orderByDesc('id');

        return $query->paginate($perPage, ['*'], 'page', $page);
    }

    /**
     * One piece of gold's whole life, with the weight running on beside it. The
     * last figure is what the shelf says the lot weighs; the lot's own column is
     * what the counter believes — reconcile() is the one that compares them.
     *
     * @return list<array<string, mixed>>
     */
    public function ledgerFor(Lot $lot, mixed $until = null): array
    {
        $running = 0;
        $rows = [];

        $movements = StockMovement::query()
            ->where('lot_id', $lot->id)
            ->whereDate('occurred_on', '<=', $this->date($until)->toDateString())
            ->orderBy('occurred_on')
            ->orderBy('id')
            ->with(['ticket:id,number,kind', 'pawn:id,number'])
            ->get();

        foreach ($movements as $movement) {
            $running += (int) $movement->weight_ug;

            $rows[] = [
                'id' => (int) $movement->id,
                'kind' => $movement->kind,
                'occurred_on' => $movement->occurred_on->toDateString(),
                'weight_ug' => (int) $movement->weight_ug,
                'running_ug' => $running,
                'value' => (int) $movement->value,
                'reason' => $movement->reason,
                'ticket' => $movement->ticket === null ? null : ['id' => (int) $movement->ticket->id, 'number' => $movement->ticket->number, 'kind' => $movement->ticket->kind],
                'pawn' => $movement->pawn === null ? null : ['id' => (int) $movement->pawn->id, 'number' => $movement->pawn->number],
            ];
        }

        return $rows;
    }

    /**
     * Gold the shop is holding for somebody else, and the money owed against it.
     *
     * @return array{lots: int, weight_ug: int, fine_weight_ug: int, valuation: int, lent: int, outstanding: int}
     */
    public function custody(SuiteWorkspace $workspace, mixed $branchId = null): array
    {
        $pawns = Pawn::query()
            ->where('workspace_id', $workspace->id)
            ->live()
            ->when($branchId !== null && $branchId !== '', fn ($q) => $q->where('branch_id', (int) $branchId));

        $row = (clone $pawns)
            ->selectRaw('COUNT(*) AS lots')
            ->selectRaw('COALESCE(SUM(weight_ug), 0) AS weight_ug')
            ->selectRaw('COALESCE(SUM(fine_weight_ug), 0) AS fine_weight_ug')
            ->selectRaw('COALESCE(SUM(valuation), 0) AS valuation')
            ->selectRaw('COALESCE(SUM(principal), 0) AS lent')
            ->selectRaw('COALESCE(SUM(principal_repaid), 0) AS repaid')
            ->first();

        $lent = (int) ($row->lent ?? 0);
        $repaid = (int) ($row->repaid ?? 0);

        return [
            'lots' => (int) ($row->lots ?? 0),
            'weight_ug' => (int) ($row->weight_ug ?? 0),
            'fine_weight_ug' => (int) ($row->fine_weight_ug ?? 0),
            'valuation' => (int) ($row->valuation ?? 0),
            'lent' => $lent,
            'outstanding' => max(0, $lent - $repaid),
        ];
    }

    /**
     * The shelf against the book: every lot whose movements no longer add up to
     * the weight the counter is carrying. A non-empty answer is a shop that has a
     * story to find, so it is the first screen a manager opens after a stock take.
     *
     * @return list<array<string, mixed>>
     */
    public function reconcile(SuiteWorkspace $workspace, mixed $branchId = null): array
    {
        $moved = $this->stockQuery($workspace, $branchId, null)
            ->selectRaw('lot_id, COALESCE(SUM(weight_ug), 0) AS moved_ug')
            ->whereNotNull('lot_id')
            ->groupBy('lot_id')
            ->pluck('moved_ug', 'lot_id');

        $rows = [];

        $lots = Lot::query()
            ->where('workspace_id', $workspace->id)
            ->when($branchId !== null && $branchId !== '', fn ($q) => $q->where('branch_id', (int) $branchId))
            ->orderBy('number')
            ->get();

        foreach ($lots as $lot) {
            $book = (int) ($moved[(int) $lot->id] ?? 0);

            // A lot that left the shelf for good should read zero on both sides;
            // one still on it should read its own weight on both. Gold held on
            // pawn is not a lot at all, so it cannot make the two disagree.
            $expected = $lot->isInStock() ? (int) $lot->weight_ug : 0;

            if ($book === $expected) {
                continue;
            }

            $rows[] = [
                'lot' => ['id' => (int) $lot->id, 'number' => $lot->number, 'label' => $lot->label],
                'status' => $lot->status,
                'weight_ug' => (int) $lot->weight_ug,
                'moved_ug' => $book,
                'difference_ug' => $book - $expected,
                'branch_id' => (int) $lot->branch_id,
            ];
        }

        return $rows;
    }

    /**
     * What the shelf is worth at today's card, by purity: the figure a owner uses
     * to decide what to buy, and the one a bank asks for before it lends.
     *
     * @return array{weight_ug: int, fine_weight_ug: int, cost: int, value: int, currency: string, as_of: string}
     */
    public function valueAtRates(SuiteWorkspace $workspace, mixed $branchId = null, mixed $on = null): array
    {
        $hand = $this->onHand($workspace, $branchId, $on);
        $value = 0;

        foreach ($this->byFineness($workspace, $branchId, $on) as $row) {
            try {
                $price = $this->rates->priceFor($workspace, Rate::KIND_SELL, $branchId, $row['fineness'], $on);
            } catch (\Throwable) {
                // No card, no valuation: a shop that has not priced gold today is
                // not going to be shown a number invented from last week's.
                continue;
            }

            $value += GoldUnits::value($row['weight_ug'], $row['fineness'], $price['price_per_kyattha'], $price['rate_fineness'])
                + GoldUnits::value($row['weight_ug'], $row['fineness'], $price['making_charge_per_kyattha'], $price['rate_fineness']);
        }

        return [
            'weight_ug' => $hand['weight_ug'],
            'fine_weight_ug' => $hand['fine_weight_ug'],
            'cost' => $hand['cost'],
            'value' => $value,
            'currency' => $workspace->currencyCode(),
            'as_of' => $this->date($on)->toDateString(),
        ];
    }

    /**
     * @return \Illuminate\Database\Eloquent\Builder<StockMovement>
     */
    private function stockQuery(SuiteWorkspace $workspace, mixed $branchId, mixed $until): \Illuminate\Database\Eloquent\Builder
    {
        // Qualified with the table, because byKind() joins the lot beside the
        // movement and both rows carry a workspace and a branch of their own.
        return StockMovement::query()
            ->where('gold_pos_movements.workspace_id', $workspace->id)
            ->whereIn('gold_pos_movements.kind', StockMovement::STOCK_KINDS)
            ->when($branchId !== null && $branchId !== '', fn ($q) => $q->where('gold_pos_movements.branch_id', (int) $branchId))
            ->whereDate('gold_pos_movements.occurred_on', '<=', $this->date($until)->toDateString());
    }

    /**
     * @return Collection<int, Branch>
     */
    private function branchesOf(SuiteWorkspace $workspace): Collection
    {
        return Branch::query()
            ->where('workspace_id', $workspace->id)
            ->orderByDesc('is_head_office')
            ->orderBy('name')
            ->get();
    }

    private function date(mixed $on): Carbon
    {
        if ($on === null || $on === '') {
            return Carbon::today();
        }

        try {
            return Carbon::parse(is_object($on) ? $on->toDateString() : (string) $on)->startOfDay();
        } catch (\Throwable) {
            return Carbon::today();
        }
    }
}
