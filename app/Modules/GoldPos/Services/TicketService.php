<?php

namespace App\Modules\GoldPos\Services;

use App\Modules\Accounting\Models\Party;
use App\Modules\GoldPos\Models\Branch;
use App\Modules\GoldPos\Models\GoldTicket;
use App\Modules\GoldPos\Models\GoldTicketLine;
use App\Modules\GoldPos\Models\Lot;
use App\Modules\GoldPos\Models\Rate;
use App\Modules\GoldPos\Models\StockMovement;
use App\Modules\GoldPos\Support\GoldLedger;
use App\Modules\GoldPos\Support\GoldNumbers;
use App\Modules\GoldPos\Support\GoldUnits;
use App\Modules\MarketPrices\Models\MarketPriceItem;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Services\AutomationService;
use App\Modules\Suite\Support\BusinessSchema;
use App\Modules\Suite\Support\SuiteApps;
use App\Modules\Suite\Support\SuiteContext;
use App\Modules\Suite\Support\SuiteSubjects;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * What happened at the counter, worked out once and never again.
 *
 * The merchant types weights in the units the shop has always used and confirms a
 * price; everything else — the fine gold, the value, the cost the shelf gives up,
 * the money the drawer has to move — is computed here and stored on the ticket. A
 * slip therefore reads in a year exactly as it read this morning, whatever the
 * rate card looks like then.
 *
 * A posted ticket is not edited. A counter that lets a slip change after the
 * customer has left is a counter whose stock figure cannot be trusted; the way to
 * fix one is to void it, which reverses the ledger and the movements with it, and
 * then to write it again.
 *
 * Each kind has one shape, and the shape is what makes the money close:
 *
 *  buy       gold arrives as new lots; the drawer pays what it cost, less any
 *            discount, and the lots are carried at exactly that
 *  sell      named lots leave; the drawer takes what they were sold for
 *  exchange  a named lot leaves and the customer's own piece arrives as a new
 *            lot; the drawer settles only the difference between the two
 *  melt      named lots go into the crucible and the refined gold comes out as a
 *            new lot carrying their cost, so melting changes the shape of the
 *            shop's money and never the amount of it
 *  transfer  named lots walk to another counter; nothing is bought, sold or
 *            earned, and the ledger is deliberately not told about it
 *  adjust    a stock take finds the shelf heavier or lighter than the book, and
 *            the difference is booked as a gain or a cost rather than left as an
 *            unexplained weight
 *
 * The identity every settling kind is accepted on is that the drawer's movement
 * equals what the customer was charged minus what the arriving gold cost the shop
 * — the same identity the ledger posts against, checked here so a mistake is a
 * message at the counter instead of a gap in the books nobody finds until a year
 * later.
 */
class TicketService
{
    /** Kinds where money crosses the counter and the ledger has to balance it. */
    private const SETTLING = [GoldTicket::KIND_BUY, GoldTicket::KIND_SELL, GoldTicket::KIND_EXCHANGE];

    public function __construct(
        private readonly BranchService $branches,
        private readonly RateService $rates,
        private readonly StockService $stock,
        private readonly GoldLedger $ledger,
        private readonly GoldNumbers $numbers,
        private readonly AutomationService $automations,
        private readonly SuiteContext $context,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function post(SuiteWorkspace $workspace, string $kind, array $attributes, ?SuiteMember $actor = null): GoldTicket
    {
        $this->assertKind($kind);

        $branch = $this->branches->resolve($workspace, $attributes['branch_id'] ?? null);
        $date = $this->date($attributes['occurred_on'] ?? null);
        $party = $this->party($workspace, $attributes['party_id'] ?? null);
        $target = $this->target($workspace, $branch, $kind, $attributes['target_branch_id'] ?? null);
        $method = $this->method((string) ($attributes['payment_method'] ?? 'cash'), $party);
        $discount = max(0, (int) ($attributes['discount'] ?? 0));

        $plan = $this->plan($workspace, $kind, $branch, (array) ($attributes['lines'] ?? []), $date, $discount);
        $this->assertCloses($kind, $plan);

        return BusinessSchema::transaction(function () use ($workspace, $kind, $branch, $target, $party, $date, $method, $plan, $attributes, $actor): GoldTicket {
            $ticket = GoldTicket::query()->create([
                'workspace_id' => $workspace->id,
                'branch_id' => $branch->id,
                'target_branch_id' => $target?->id,
                'number' => $this->numbers->ticket($workspace),
                'kind' => $kind,
                'status' => GoldTicket::STATUS_POSTED,
                'party_id' => $party?->id,
                'occurred_on' => $date->toDateString(),
                'currency' => $workspace->currencyCode(),
                'gross_weight_ug' => $plan['gross_weight_ug'],
                'fine_weight_ug' => $plan['fine_weight_ug'],
                'wastage_ug' => $plan['wastage_ug'],
                'stock_in_value' => $plan['stock_in_value'],
                'stock_out_cost' => $plan['stock_out_cost'],
                'sell_value' => $plan['sell_value'],
                'making_charge' => $plan['making_charge'],
                'discount' => $plan['discount'],
                'money_in' => $plan['money_in'],
                'money_out' => $plan['money_out'],
                'payment_method' => $method,
                'payment_reference' => $this->text($attributes['payment_reference'] ?? null, 60),
                'jeweler' => $this->text($attributes['jeweler'] ?? null, 120),
                'note' => $this->text($attributes['note'] ?? null, 300),
                'created_by' => $actor?->id,
            ]);

            // The shelf moves before the lines are written, because a piece of
            // gold arriving has to be a lot before anything can point at it — and
            // a void needs that pointer to find the lot again years later.
            $ticket = $ticket->fresh();
            $rows = $this->weigh($workspace, $ticket, $plan['rows'], $actor);

            foreach ($rows as $position => $row) {
                GoldTicketLine::query()->create([
                    'workspace_id' => $workspace->id,
                    'ticket_id' => $ticket->id,
                    'lot_id' => $row['lot']?->id,
                    'direction' => $row['direction'],
                    'label' => $row['label'],
                    'kind' => $row['kind'],
                    'fineness' => $row['fineness'],
                    'weight_ug' => $row['weight_ug'],
                    'quantity' => $row['quantity'],
                    'rate_per_kyattha' => $row['rate'],
                    'making_charge' => $row['making'],
                    'amount' => $row['amount'],
                    'cost' => $row['cost'],
                    'position' => $position,
                ]);
            }

            $journal = $this->ledger->postTicket($workspace, $ticket);
            $ticket->forceFill(['journal_id' => $journal?->id])->save();

            $this->automations->record($workspace, SuiteSubjects::GOLD_TICKET, (int) $ticket->id, true, $actor);

            return $ticket->fresh();
        });
    }

    /**
     * Reverse a ticket completely: the journal, the movements, and every lot the
     * movements were written against.
     */
    public function void(SuiteWorkspace $workspace, GoldTicket $ticket, string $reason, ?SuiteMember $actor = null): GoldTicket
    {
        if ($ticket->isVoid()) {
            throw ValidationException::withMessages(['ticket' => ['That ticket is already void.']]);
        }

        $reason = trim($reason);

        if (mb_strlen($reason) < 3) {
            throw ValidationException::withMessages(['reason' => ['Say what was wrong with it — whoever reads this next has to know.']]);
        }

        return BusinessSchema::transaction(function () use ($workspace, $ticket, $reason, $actor): GoldTicket {
            $this->ledger->reverseTicket($workspace, $ticket, $actor?->id);
            $lines = $ticket->lines()->with('lot')->get();

            foreach ($lines as $line) {
                foreach ($this->reversals($ticket, $line) as $movement) {
                    [$kind, $branchId, $value] = $movement;

                    $this->stock->move(
                        $workspace,
                        $kind,
                        $line->lot,
                        abs((int) $line->weight_ug),
                        $branchId,
                        $ticket->occurred_on,
                        $value,
                        $ticket,
                        null,
                        $actor,
                        'Void of '.$ticket->number.': '.$reason,
                        (int) $line->fineness,
                    );
                }
            }

            foreach ($lines->pluck('lot')->filter() as $lot) {
                $this->settle($ticket, $lot);
            }

            $ticket->forceFill([
                'status' => GoldTicket::STATUS_VOID,
                'voided_at' => now(),
                'void_reason' => mb_substr($reason, 0, 300),
            ])->save();

            $this->automations->record($workspace, SuiteSubjects::GOLD_TICKET, (int) $ticket->id, false, $actor);

            return $ticket->fresh();
        });
    }

    /**
     * Every line weighed and priced, then the figures the ticket, the shelf and
     * the ledger are all built from.
     *
     * @param  list<array<string, mixed>>  $input
     * @return array<string, mixed>
     */
    private function plan(SuiteWorkspace $workspace, string $kind, Branch $branch, array $input, Carbon $date, int $discount): array
    {
        $rows = $this->planRows($workspace, $kind, $branch, $input, $date);
        $ins = $this->side($rows, GoldTicketLine::DIRECTION_IN);
        $outs = $this->side($rows, GoldTicketLine::DIRECTION_OUT);

        $this->assertShape($kind, $ins, $outs);

        $trades = in_array($kind, [GoldTicket::KIND_SELL, GoldTicket::KIND_EXCHANGE], true);
        $settles = in_array($kind, self::SETTLING, true);

        // A discount on a sale comes off what the customer is charged; a discount
        // on a buy comes off what the gold arriving is carried at, because the
        // shop does not book itself as having paid more for a piece than it gave.
        $charged = array_sum(array_column($outs, 'amount'));
        $off = $settles ? min($discount, $trades ? $charged : array_sum(array_column($ins, 'amount'))) : 0;

        if ($kind === GoldTicket::KIND_BUY && $off > 0) {
            $rows = $this->spreadDiscount($rows, $off);
            $ins = $this->side($rows, GoldTicketLine::DIRECTION_IN);
        }

        if ($kind === GoldTicket::KIND_MELT) {
            $rows = $this->carryMeltCost($rows);
            $ins = $this->side($rows, GoldTicketLine::DIRECTION_IN);
        }

        $outs = $this->side($rows, GoldTicketLine::DIRECTION_OUT);
        $stockIn = array_sum(array_column($ins, 'cost'));
        $stockOut = array_sum(array_column($outs, 'cost'));
        $money = $settles ? ($trades ? $charged - $off : 0) - $stockIn : 0;
        $inWeight = array_sum(array_column($ins, 'weight_ug'));
        $outWeight = array_sum(array_column($outs, 'weight_ug'));

        return [
            'rows' => $rows,
            'gross_weight_ug' => $inWeight,
            'fine_weight_ug' => array_sum(array_column($ins, 'fine_weight_ug')),
            'wastage_ug' => in_array($kind, [GoldTicket::KIND_MELT, GoldTicket::KIND_ADJUST], true)
                ? max(0, $outWeight - $inWeight)
                : 0,
            'stock_in_value' => $stockIn,
            'stock_out_cost' => $stockOut,
            // A melt, a move and a stock correction sell nothing, so nothing here
            // reads as a sale even though weights crossed the counter.
            'sell_value' => $trades ? array_sum(array_column($outs, 'metal')) : 0,
            'making_charge' => $trades ? array_sum(array_column($outs, 'making')) : 0,
            'discount' => $off,
            'money_in' => max(0, $money),
            'money_out' => max(0, -$money),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $input
     * @return list<array<string, mixed>>
     */
    private function planRows(SuiteWorkspace $workspace, string $kind, Branch $branch, array $input, Carbon $date): array
    {
        $ceiling = max(1, (int) config('atutu.suite.gold.lines_max', 60));
        $input = array_is_list($input) ? $input : [];

        if ($input === []) {
            throw ValidationException::withMessages(['lines' => ['Name the gold that crossed the counter.']]);
        }

        if (count($input) > $ceiling) {
            throw ValidationException::withMessages(['lines' => ['One ticket weighs up to '.$ceiling.' pieces.']]);
        }

        $units = $this->units();
        $rows = [];

        foreach ($input as $position => $line) {
            $line = (array) $line;
            $direction = $this->direction($kind, (string) ($line['direction'] ?? ''), $position);
            $lot = $this->lotFor($workspace, $branch, $kind, $direction, $line, $position);
            $weight = $this->weight($line, $units, $lot, $position);
            $card = $this->rates->priceFor(
                $workspace,
                $direction === GoldTicketLine::DIRECTION_IN ? Rate::KIND_BUY : Rate::KIND_SELL,
                $branch->id,
                GoldUnits::fineness((int) ($line['fineness'] ?? $lot?->fineness ?? GoldUnits::PURE)),
                $date,
            );

            $fineness = GoldUnits::fineness((int) ($line['fineness'] ?? $lot?->fineness ?? $card['rate_fineness']));
            $rate = ($line['rate_per_kyattha'] ?? null) === null || $line['rate_per_kyattha'] === ''
                ? $card['price_per_kyattha']
                : max(0, (int) $line['rate_per_kyattha']);
            $rateFineness = GoldUnits::fineness((int) ($line['rate_fineness'] ?? $card['rate_fineness']));
            $making = max(0, (int) ($line['making_charge'] ?? GoldUnits::proportion(
                $card['making_charge_per_kyattha'],
                $weight,
                GoldUnits::KYATTHA_UG,
            )));

            // A rate card line is a price per kyattha at the fineness the card
            // itself names, so the metal figure is the fine weight at that price.
            $metal = GoldUnits::value($weight, $fineness, $rate, $rateFineness);

            // Gold coming in is bought at the metal value less the labour, because
            // a used ornament is worth its gold minus the cost of reshaping it.
            // Gold going out is sold at the metal value plus the labour, because
            // an ornament on the shelf is priced as the work in it too.
            $amount = $direction === GoldTicketLine::DIRECTION_IN
                ? max(0, $metal - $making)
                : $metal + $making;

            $rows[] = [
                'direction' => $direction,
                'lot' => $lot,
                'label' => $this->label($line, $lot),
                'kind' => $this->metalKind($line, $lot),
                'item_id' => $this->itemId($line),
                'fineness' => $fineness,
                'weight_ug' => $weight,
                'fine_weight_ug' => GoldUnits::fineWeight($weight, $fineness),
                'quantity' => max(1, (int) ($line['pieces'] ?? $lot?->quantity ?? 1)),
                'rate' => $rate,
                'rate_fineness' => $rateFineness,
                'making' => $making,
                'metal' => $metal,
                'amount' => $amount,
                // What the shelf gives up is the cost of the piece on the shelf,
                // counted out for the weight that is leaving it.
                'cost' => $direction === GoldTicketLine::DIRECTION_OUT || $kind === GoldTicket::KIND_ADJUST
                    ? GoldUnits::proportion((int) $lot?->cost, $weight, max(1, (int) $lot?->weight_ug))
                    : $amount,
            ];
        }

        return $rows;
    }

    /**
     * The discount spread over the lots arriving, by weight, so no single piece
     * of gold carries a cost that belongs to the whole ticket.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function spreadDiscount(array $rows, int $discount): array
    {
        $indexes = [];

        foreach ($rows as $index => $row) {
            if ($row['direction'] === GoldTicketLine::DIRECTION_IN) {
                $indexes[] = $index;
            }
        }

        if ($indexes === []) {
            return $rows;
        }

        $weight = 0;

        foreach ($indexes as $index) {
            $weight += (int) $rows[$index]['weight_ug'];
        }

        if ($weight <= 0) {
            return $rows;
        }

        $last = $indexes[count($indexes) - 1];
        $left = $discount;

        foreach ($indexes as $index) {
            $share = $index === $last
                // The last lot takes what the shares left over, so the pieces add
                // back up to the ticket instead of drifting by a kyat each time.
                ? $left
                : min($left, GoldUnits::proportion($discount, (int) $rows[$index]['weight_ug'], $weight));

            $rows[$index]['cost'] = max(0, (int) $rows[$index]['cost'] - $share);
            $left -= $share;
        }

        return $rows;
    }

    /**
     * The crucible: what went in was paid for, and what came out is the same
     * money in a different shape — so the refined lot carries the cost of the
     * ornaments that were melted, counted out by the weight each one returned.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function carryMeltCost(array $rows): array
    {
        $outCost = array_sum(array_column($this->side($rows, GoldTicketLine::DIRECTION_OUT), 'cost'));
        $outWeight = array_sum(array_column($this->side($rows, GoldTicketLine::DIRECTION_OUT), 'weight_ug'));

        $indexes = [];

        foreach ($rows as $index => $row) {
            if ($row['direction'] === GoldTicketLine::DIRECTION_IN) {
                $indexes[] = $index;
            }
        }

        if ($outCost <= 0 || $outWeight <= 0 || $indexes === []) {
            return $rows;
        }

        $last = $indexes[count($indexes) - 1];
        $left = $outCost;

        foreach ($indexes as $index) {
            $share = $index === $last
                ? $left
                : min($left, GoldUnits::proportion($outCost, (int) $rows[$index]['weight_ug'], $outWeight));

            $rows[$index]['cost'] = $share;
            $left -= $share;
        }

        return $rows;
    }

    /**
     * The shelf moving, lot by lot, with a dated movement for every piece of it.
     *
     * The rows come back with the lot each one ended up against, which is what
     * lets a void find the gold again without a second bookkeeping of the same
     * event somewhere else.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function weigh(SuiteWorkspace $workspace, GoldTicket $ticket, array $rows, ?SuiteMember $actor): array
    {
        $meltedFrom = null;

        foreach ($rows as $row) {
            if ($ticket->kind === GoldTicket::KIND_MELT && $row['direction'] === GoldTicketLine::DIRECTION_OUT) {
                $meltedFrom ??= $row['lot']?->id;
            }
        }

        foreach ($rows as $index => $row) {
            $incoming = $row['direction'] === GoldTicketLine::DIRECTION_IN;
            $lot = $incoming ? $this->takeIn($workspace, $ticket, $row, $meltedFrom) : $this->giveAway($ticket, $row);
            $rows[$index]['lot'] = $lot;

            foreach ($this->crossings($ticket, $row) as [$kind, $branchId, $value]) {
                $this->stock->move(
                    $workspace,
                    $kind,
                    $lot,
                    (int) $row['weight_ug'],
                    $branchId,
                    $ticket->occurred_on,
                    $value,
                    $ticket,
                    null,
                    $actor,
                    $row['label'],
                    (int) $row['fineness'],
                );
            }
        }

        return $rows;
    }

    /**
     * A transfer is the one ticket whose every line crosses two counters, and it
     * crosses them as a pair: the weight that leaves one shelf has to arrive at
     * the other, or the two branch reports will disagree with each other forever.
     *
     * @param  array<string, mixed>  $row
     * @return list<array{0: string, 1: int, 2: int}>
     */
    private function crossings(GoldTicket $ticket, array $row): array
    {
        $cost = (int) $row['cost'];

        if ($ticket->kind !== GoldTicket::KIND_TRANSFER) {
            return [[$this->movementKind($ticket->kind, $row['direction'] === GoldTicketLine::DIRECTION_IN), (int) $ticket->branch_id, $cost]];
        }

        return [
            [StockMovement::KIND_TRANSFER_OUT, (int) $ticket->branch_id, $cost],
            [StockMovement::KIND_TRANSFER_IN, (int) $ticket->target_branch_id, $cost],
        ];
    }

    /**
     * The movements that take a ticket back, in the same pairs they were written
     * in and from the opposite side of each counter.
     *
     * @return list<array{0: string, 1: int, 2: int}>
     */
    private function reversals(GoldTicket $ticket, GoldTicketLine $line): array
    {
        $cost = (int) $line->cost;

        if ($ticket->kind === GoldTicket::KIND_TRANSFER) {
            return [
                [StockMovement::KIND_TRANSFER_IN, (int) $ticket->branch_id, $cost],
                [StockMovement::KIND_TRANSFER_OUT, (int) $ticket->target_branch_id, $cost],
            ];
        }

        $incoming = $line->isIn();

        return [[
            $incoming ? StockMovement::KIND_ADJUST_OUT : StockMovement::KIND_ADJUST_IN,
            (int) $ticket->branch_id,
            $cost,
        ]];
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function takeIn(SuiteWorkspace $workspace, GoldTicket $ticket, array $row, ?int $meltedFrom): ?Lot
    {
        $lot = $row['lot'];

        if ($lot !== null) {
            $lot->forceFill(['weight_ug' => (int) $lot->weight_ug + (int) $row['weight_ug']])->save();

            return $lot->fresh();
        }

        return Lot::query()->create([
            'workspace_id' => $workspace->id,
            'branch_id' => (int) ($ticket->kind === GoldTicket::KIND_TRANSFER ? $ticket->target_branch_id : $ticket->branch_id),
            'number' => $this->numbers->lot($workspace),
            'label' => $row['label'],
            'kind' => $row['kind'],
            'item_id' => $row['item_id'],
            'fineness' => $row['fineness'],
            'weight_ug' => (int) $row['weight_ug'],
            'quantity' => (int) $row['quantity'],
            'cost' => (int) $row['cost'],
            'status' => Lot::STATUS_IN_STOCK,
            'source' => match ($ticket->kind) {
                GoldTicket::KIND_MELT => Lot::SOURCE_MELT,
                GoldTicket::KIND_EXCHANGE => Lot::SOURCE_EXCHANGE,
                GoldTicket::KIND_ADJUST => Lot::SOURCE_ADJUST,
                default => Lot::SOURCE_BUY,
            },
            'party_id' => $ticket->party_id,
            'melted_from_lot_id' => $meltedFrom,
            'note' => $ticket->note,
        ]);
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function giveAway(GoldTicket $ticket, array $row): ?Lot
    {
        $lot = $row['lot'];

        if ($lot === null) {
            return null;
        }

        $left = max(0, (int) $lot->weight_ug - (int) $row['weight_ug']);
        $isMoving = $ticket->kind === GoldTicket::KIND_TRANSFER;

        // A lot that still has gold on the shelf stays in stock whatever the
        // counter did to it: only a piece that has gone entirely loses its place.
        $lot->forceFill([
            'weight_ug' => $left,
            'branch_id' => $isMoving ? $ticket->target_branch_id : $lot->branch_id,
            'status' => $left > 0 || $isMoving ? Lot::STATUS_IN_STOCK : $this->leavingStatus($ticket->kind),
        ])->save();

        return $lot->fresh();
    }

    /**
     * Put a lot back the way the movements now say it is. Stock is the sum of
     * movements rather than a column, so after a void the running total is the
     * answer and the lot is written from it.
     *
     * A lot that ends up with no gold under it and no other ticket's name against
     * it is a lot this ticket invented, so it goes; one that other tickets have
     * weighed in and out of since stays on file at zero, because deleting it would
     * delete the history of the sales that drained it.
     */
    private function settle(GoldTicket $ticket, Lot $lot): void
    {
        $net = (int) ($lot->movements()->stock()->sum('weight_ug') ?? 0);

        if ($net <= 0 && ! $lot->movements()->where('ticket_id', '!=', $ticket->id)->exists()) {
            $lot->delete();

            return;
        }

        $lot->forceFill([
            'weight_ug' => max(0, $net),
            'branch_id' => $ticket->kind === GoldTicket::KIND_TRANSFER ? $ticket->branch_id : $lot->branch_id,
            'status' => $net > 0 ? Lot::STATUS_IN_STOCK : $lot->status,
        ])->save();
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function side(array $rows, string $direction): array
    {
        return array_values(array_filter(
            $rows,
            static fn (array $row): bool => $row['direction'] === $direction,
        ));
    }

    /**
     * The one identity every settling ticket is accepted on, in the same figures
     * the ledger is about to read.
     *
     * @param  array<string, mixed>  $plan
     */
    private function assertCloses(string $kind, array $plan): void
    {
        $drawer = (int) $plan['money_in'] - (int) $plan['money_out'];
        $charged = (int) $plan['sell_value'] + (int) $plan['making_charge'] - (int) $plan['discount'];

        if (! in_array($kind, self::SETTLING, true)) {
            if ($drawer !== 0) {
                throw ValidationException::withMessages(['payment_method' => ['A '.$kind.' does not move money — take it to the counter as a buy or a sale.']]);
            }

            return;
        }

        // On a buy the charge is the price of the gold arriving, which the plan
        // already carries inside stock_in_value.
        $expected = $kind === GoldTicket::KIND_BUY ? -$plan['stock_in_value'] : $charged - $plan['stock_in_value'];

        if ($drawer !== $expected) {
            throw ValidationException::withMessages([
                'lines' => ['The drawer and the gold do not close: '.$drawer.' against '.$expected.'. Check the weights and the price.'],
            ]);
        }
    }

    /**
     * The directions a kind of ticket may have, and the shape it has to end up
     * in: a melt with nothing going in is a crucible nobody filled, and a transfer
     * that does not balance is a branch that will not reconcile.
     *
     * @param  list<array<string, mixed>>  $ins
     * @param  list<array<string, mixed>>  $outs
     */
    private function assertShape(string $kind, array $ins, array $outs): void
    {
        if ($kind === GoldTicket::KIND_BUY && ($ins === [] || $outs !== [])) {
            throw ValidationException::withMessages(['lines' => ['A buy takes gold in and pays for it — nothing else.']]);
        }

        if ($kind === GoldTicket::KIND_SELL && ($outs === [] || $ins !== [])) {
            throw ValidationException::withMessages(['lines' => ['A sale gives gold out. Take gold in on an exchange instead.']]);
        }

        if ($kind === GoldTicket::KIND_EXCHANGE && ($ins === [] || $outs === [])) {
            throw ValidationException::withMessages(['lines' => ['An exchange needs the piece coming back and the one going out.']]);
        }

        if ($kind === GoldTicket::KIND_MELT) {
            if ($ins === [] || $outs === []) {
                throw ValidationException::withMessages(['lines' => ['A melt names what went into the crucible and what came out of it.']]);
            }

            $lost = array_sum(array_column($outs, 'weight_ug')) - array_sum(array_column($ins, 'weight_ug'));

            if ($lost < 0) {
                throw ValidationException::withMessages([
                    'lines' => ['The crucible gave back '.number_format(-$lost).' micrograms more than it was handed. Weigh it again.'],
                ]);
            }
        }

        if ($kind === GoldTicket::KIND_TRANSFER && $outs === []) {
            throw ValidationException::withMessages(['lines' => ['Name the lots leaving this counter.']]);
        }

        if ($kind === GoldTicket::KIND_TRANSFER && $ins !== []) {
            throw ValidationException::withMessages([
                'lines' => ['A transfer only names what leaves; the other counter receives the same gold by itself.'],
            ]);
        }

        if ($kind === GoldTicket::KIND_ADJUST && $ins === [] && $outs === []) {
            throw ValidationException::withMessages(['lines' => ['Say what the stock take found, heavier or lighter.']]);
        }
    }

    private function direction(string $kind, string $given, int $position): string
    {
        $fixed = match ($kind) {
            GoldTicket::KIND_BUY => GoldTicketLine::DIRECTION_IN,
            GoldTicket::KIND_SELL, GoldTicket::KIND_TRANSFER => GoldTicketLine::DIRECTION_OUT,
            default => null,
        };

        if ($given === '') {
            return $fixed ?? GoldTicketLine::DIRECTION_IN;
        }

        if (! in_array($given, GoldTicketLine::DIRECTIONS, true)) {
            throw ValidationException::withMessages(["lines.{$position}.direction" => ['Gold is either coming in or going out.']]);
        }

        if ($fixed !== null && $given !== $fixed) {
            throw ValidationException::withMessages([
                "lines.{$position}.direction" => match ($kind) {
                    GoldTicket::KIND_BUY => 'A buy takes gold in — money coming back the other way is a sale.',
                    GoldTicket::KIND_TRANSFER => 'A transfer names only the lots leaving this counter.',
                    default => 'A sale gives gold out — take gold in on an exchange instead.',
                },
            ]);
        }

        return $given;
    }

    /**
     * The lot a line points at, checked against where the shelf says it is.
     *
     * @param  array<string, mixed>  $line
     */
    private function lotFor(SuiteWorkspace $workspace, Branch $branch, string $kind, string $direction, array $line, int $position): ?Lot
    {
        $id = (int) ($line['lot_id'] ?? 0);

        if ($direction === GoldTicketLine::DIRECTION_IN && $id > 0 && $kind !== GoldTicket::KIND_ADJUST) {
            throw ValidationException::withMessages([
                "lines.{$position}.lot_id" => ['Gold coming in is a piece the shop is weighing now, not a lot it already has.']]);
        }

        if ($id <= 0) {
            if ($direction === GoldTicketLine::DIRECTION_OUT) {
                throw ValidationException::withMessages(["lines.{$position}.lot_id" => ['Name the lot leaving the shelf.']]);
            }

            return null;
        }

        $lot = Lot::query()->where('workspace_id', $workspace->id)->whereKey($id)->first();

        if ($lot === null) {
            throw ValidationException::withMessages(["lines.{$position}.lot_id" => ['That is not gold of this workspace.']]);
        }

        if ((int) $lot->branch_id !== (int) $branch->id) {
            throw ValidationException::withMessages([
                "lines.{$position}.lot_id" => [$lot->number.' stands at '.$lot->branch?->name.', not at '.$branch->name.'.'],
            ]);
        }

        if ($direction === GoldTicketLine::DIRECTION_OUT && ! $lot->isInStock()) {
            throw ValidationException::withMessages([
                "lines.{$position}.lot_id" => [$lot->number.' is '.$lot->status.', not on the shelf.'],
            ]);
        }

        return $lot;
    }

    /**
     * A line's weight: typed in the shop's own unit, or the lot's own weight when
     * the counter is handing over the whole piece.
     *
     * @param  array<string, mixed>  $line
     * @param  array<string, array{name: string, burmese: string, ug: int}>  $units
     */
    private function weight(array $line, array $units, ?Lot $lot, int $position): int
    {
        $typed = $line['quantity'] ?? null;

        if ($typed !== null && $typed !== '') {
            $weight = GoldUnits::toMicrograms($units, (string) ($line['unit'] ?? GoldUnits::DEFAULT_UNIT), $typed);

            if ($weight <= 0) {
                throw ValidationException::withMessages(["lines.{$position}.quantity" => ['Say how much gold it is, in the units the shop weighs in.']]);
            }

            if ($lot !== null && $weight > (int) $lot->weight_ug) {
                throw ValidationException::withMessages([
                    "lines.{$position}.quantity" => [$lot->number.' weighs '.GoldUnits::format($units, GoldUnits::DEFAULT_UNIT, (int) $lot->weight_ug)
                        .' — the shop cannot give away more than that.'],
                ]);
            }

            return $weight;
        }

        if ($lot === null) {
            throw ValidationException::withMessages(["lines.{$position}.quantity" => ['Weigh it — a lot of gold has a weight.']]);
        }

        return (int) $lot->weight_ug;
    }

    private function assertKind(string $kind): void
    {
        if (! in_array($kind, GoldTicket::KINDS, true)) {
            throw ValidationException::withMessages(['kind' => ['A ticket is a buy, a sell, an exchange, a melt, a transfer or an adjustment.']]);
        }
    }

    private function movementKind(string $ticketKind, bool $incoming): string
    {
        return match (true) {
            $ticketKind === GoldTicket::KIND_BUY => StockMovement::KIND_BUY_IN,
            $ticketKind === GoldTicket::KIND_SELL => StockMovement::KIND_SELL_OUT,
            $ticketKind === GoldTicket::KIND_MELT => $incoming ? StockMovement::KIND_MELT_IN : StockMovement::KIND_MELT_OUT,
            $ticketKind === GoldTicket::KIND_EXCHANGE => $incoming ? StockMovement::KIND_EXCHANGE_IN : StockMovement::KIND_EXCHANGE_OUT,
            $ticketKind === GoldTicket::KIND_TRANSFER => StockMovement::KIND_TRANSFER_OUT,
            default => $incoming ? StockMovement::KIND_ADJUST_IN : StockMovement::KIND_ADJUST_OUT,
        };
    }

    private function leavingStatus(string $ticketKind): string
    {
        return match ($ticketKind) {
            GoldTicket::KIND_EXCHANGE => Lot::STATUS_EXCHANGED,
            GoldTicket::KIND_MELT => Lot::STATUS_MELTED,
            default => Lot::STATUS_SOLD,
        };
    }

    private function party(SuiteWorkspace $workspace, mixed $id): ?Party
    {
        $id = (int) $id;

        if ($id <= 0) {
            // A walk-in paying cash is a real customer; only a tab needs a name.
            return null;
        }

        return Party::query()->where('workspace_id', $workspace->id)->whereKey($id)->first()
            ?? throw ValidationException::withMessages(['party_id' => ['That is not a contact of this workspace.']]);
    }

    private function target(SuiteWorkspace $workspace, Branch $branch, string $kind, mixed $id): ?Branch
    {
        if ($kind !== GoldTicket::KIND_TRANSFER) {
            return null;
        }

        $target = $this->branches->find($workspace, $id);

        if ($target === null) {
            throw ValidationException::withMessages(['target_branch_id' => ['Say which counter the gold is going to.']]);
        }

        if ((int) $target->id === (int) $branch->id) {
            throw ValidationException::withMessages(['target_branch_id' => ['That is the same counter it is already standing at.']]);
        }

        if (! $target->is_active) {
            throw ValidationException::withMessages(['target_branch_id' => [$target->name.' is closed — gold cannot be sent there.']]);
        }

        return $target;
    }

    private function method(string $method, ?Party $party): string
    {
        if (! in_array($method, GoldTicket::PAYMENT_METHODS, true)) {
            throw ValidationException::withMessages(['payment_method' => ['Paid in cash, bank, wallet, card, or on a named account.']]);
        }

        if ($method === 'credit' && $party === null) {
            throw ValidationException::withMessages(['party_id' => ['Gold on a tab needs a name on the tab.']]);
        }

        return $method;
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private function metalKind(array $line, ?Lot $lot): string
    {
        $kind = (string) ($line['kind'] ?? $lot?->kind ?? Lot::KIND_ORNAMENT);

        if (! in_array($kind, Lot::KINDS, true)) {
            throw ValidationException::withMessages(['lines' => ['Gold is an ornament, a bar, raw, flake or scrap.']]);
        }

        return $kind;
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private function label(array $line, ?Lot $lot): string
    {
        $label = trim((string) ($line['label'] ?? ''));

        return mb_substr($label !== '' ? $label : ($lot?->label ?? 'Gold'), 0, 160);
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private function itemId(array $line): ?int
    {
        $id = (int) ($line['item_id'] ?? 0);

        if ($id <= 0) {
            return null;
        }

        return MarketPriceItem::query()->whereKey($id)->exists()
            ? $id
            : throw ValidationException::withMessages(['item_id' => ['That is not an item the shop files gold under.']]);
    }

    private function units(): array
    {
        return GoldUnits::units($this->context->settings(SuiteApps::GOLD_POS, ['units' => []]));
    }

    private function date(mixed $value): Carbon
    {
        if ($value === null || $value === '') {
            return Carbon::today();
        }

        try {
            return Carbon::parse(is_object($value) ? $value->toDateString() : (string) $value)->startOfDay();
        } catch (\Throwable) {
            throw ValidationException::withMessages(['occurred_on' => ['That is not a date.']]);
        }
    }

    private function text(mixed $value, int $max): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, $max);
    }
}
