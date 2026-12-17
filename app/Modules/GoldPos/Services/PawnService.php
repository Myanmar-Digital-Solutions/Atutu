<?php

namespace App\Modules\GoldPos\Services;

use App\Modules\Accounting\Models\Party;
use App\Modules\GoldPos\Models\Lot;
use App\Modules\GoldPos\Models\Pawn;
use App\Modules\GoldPos\Models\PawnPayment;
use App\Modules\GoldPos\Models\Rate;
use App\Modules\GoldPos\Models\StockMovement;
use App\Modules\GoldPos\Support\GoldLedger;
use App\Modules\GoldPos\Support\GoldNumbers;
use App\Modules\GoldPos\Support\GoldUnits;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Services\AutomationService;
use App\Modules\Suite\Support\BusinessSchema;
use App\Modules\Suite\Support\SuiteApps;
use App\Modules\Suite\Support\SuiteContext;
use App\Modules\Suite\Support\SuiteSubjects;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * အပေါင်လုပ်ငန်းစဉ် — the shop lends money, holds somebody's gold, and waits.
 *
 * Three figures decide everything here, and none of them is typed twice: what the
 * pledge is worth at today's buying price, how much of that the shop will advance,
 * and what the loan runs at per month. The valuation is deliberately the *buy*
 * card, because a pawn is priced for the day the borrower does not come back, and
 * on that day the shop is a buyer of its own shelf.
 *
 * Interest is recomputed from the rows on every reading rather than added into a
 * balance the counter maintains: it runs on the money still owed, in whole days,
 * from the day it was lent, and each principal repayment closes the period it fell
 * in. A pawn book therefore answers the same question the same way whether it is
 * read this afternoon or after three partial payments — which is the one property
 * a shop needs from a book it settles disputes out of.
 *
 * A pawn is closed one of two ways. The borrower comes back and the gold goes home
 * with them; or they do not, and the metal becomes the shop's, at a value the ledger
 * records as a gain or a loss against the loan rather than as a silent weight
 * appearing on the shelf.
 */
class PawnService
{
    public function __construct(
        private readonly GoldNumbers $numbers,
        private readonly BranchService $branches,
        private readonly RateService $rates,
        private readonly StockService $stock,
        private readonly GoldLedger $ledger,
        private readonly AutomationService $automations,
        private readonly SuiteContext $context,
    ) {}

    /**
     * The shop's own lending terms, which every new pawn starts from.
     *
     * @return array{pawn_term_days: int, pawn_interest_bps: int, pawn_advance_pct: int}
     */
    public function terms(SuiteWorkspace $workspace): array
    {
        $stored = $this->context->settings(SuiteApps::GOLD_POS, []);

        return [
            'pawn_term_days' => $this->whole($stored['pawn_term_days'] ?? null, (int) config('atutu.suite.gold.pawn_term_days', 30), 1, 3650),
            'pawn_interest_bps' => $this->whole($stored['pawn_interest_bps'] ?? null, (int) config('atutu.suite.gold.pawn_interest_bps', 300), 0, 5_000),
            'pawn_advance_pct' => $this->whole($stored['pawn_advance_pct'] ?? null, (int) config('atutu.suite.gold.pawn_advance_pct', 75), 1, 100),
        ];
    }

    /**
     * What a piece is worth to the shop and how much of it it will lend, so the
     * counter can show the customer the offer before anything is written down.
     *
     * @return array{fineness: int, carat: float, weight_ug: int, valuation: int, advance: int, price_per_kyattha: int, currency: string, terms: array<string, int>}
     */
    public function offer(SuiteWorkspace $workspace, mixed $branchId, int $fineness, int $weightUg): array
    {
        $branch = $this->branches->resolve($workspace, $branchId);
        $card = $this->rates->priceFor($workspace, Rate::KIND_BUY, $branch->id, $fineness);
        $terms = $this->terms($workspace);
        $valuation = GoldUnits::value($weightUg, $fineness, $card['price_per_kyattha'], $card['rate_fineness']);

        return [
            'fineness' => GoldUnits::fineness($fineness),
            'carat' => GoldUnits::carat($fineness),
            'weight_ug' => max(0, $weightUg),
            'valuation' => $valuation,
            'advance' => GoldUnits::percentOf($valuation, $terms['pawn_advance_pct']),
            'price_per_kyattha' => $card['price_per_kyattha'],
            'currency' => $workspace->currencyCode(),
            'terms' => $terms,
        ];
    }

    /**
     * Lend against a piece of gold the borrower brings in and take it into custody.
     *
     * The metal is not the shop's, so it is not weighed onto the shelf: the pawn
     * row itself is the custody record, with the description, weight and fineness
     * the counter tested. A lot appears only on forfeiture, when the shop owns it.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function issue(SuiteWorkspace $workspace, array $attributes, ?SuiteMember $actor = null): Pawn
    {
        $branch = $this->branches->resolve($workspace, $attributes['branch_id'] ?? null);
        $party = $this->borrower($workspace, $attributes['party_id'] ?? null);
        $terms = $this->terms($workspace);
        $start = $this->date($attributes['start_on'] ?? null);
        $weight = $this->pledgedWeight($attributes);
        $fineness = GoldUnits::fineness((int) ($attributes['fineness'] ?? GoldUnits::PURE));
        $method = $this->method((string) ($attributes['payment_method'] ?? 'cash'));

        $card = $this->rates->priceFor($workspace, Rate::KIND_BUY, $branch->id, $fineness, $start);
        $valuation = GoldUnits::value($weight, $fineness, $card['price_per_kyattha'], $card['rate_fineness']);
        $advance = GoldUnits::percentOf($valuation, $terms['pawn_advance_pct']);
        $principal = ($attributes['principal'] ?? null) === null || $attributes['principal'] === ''
            ? $advance
            : max(1, (int) $attributes['principal']);

        if ($principal > $valuation) {
            throw ValidationException::withMessages([
                'principal' => ['The shop will not lend '.$principal.' against gold worth '.$valuation.'.'],
            ]);
        }

        $pawn = BusinessSchema::transaction(function () use ($workspace, $branch, $party, $attributes, $weight, $fineness, $valuation, $principal, $method, $start, $terms, $actor): Pawn {
            $pawn = Pawn::query()->create([
                'workspace_id' => $workspace->id,
                'branch_id' => $branch->id,
                'number' => $this->numbers->pawn($workspace),
                'party_id' => $party->id,
                'description' => $this->text($attributes['description'] ?? null, 200) ?? 'Gold',
                'fineness' => $fineness,
                'weight_ug' => $weight,
                'fine_weight_ug' => GoldUnits::fineWeight($weight, $fineness),
                'valuation' => $valuation,
                'principal' => $principal,
                'interest_bps' => $this->whole($attributes['interest_bps'] ?? null, $terms['pawn_interest_bps'], 0, 5_000),
                'start_on' => $start->toDateString(),
                'due_on' => $start->copy()->addDays($this->whole($attributes['term_days'] ?? null, $terms['pawn_term_days'], 1, 3650))->toDateString(),
                'status' => Pawn::STATUS_ACTIVE,
                'last_interest_on' => $start->toDateString(),
                'currency' => $workspace->currencyCode(),
                'payment_method' => $method,
                'payment_reference' => $this->text($attributes['payment_reference'] ?? null, 60),
                'note' => $this->text($attributes['note'] ?? null, 300),
                'created_by' => $actor?->id,
            ]);

            $pawn->forceFill(['journal_id' => $this->ledger->postPawnIssue($workspace, $pawn)->id])->save();

            return $pawn->fresh();
        });

        // The metal is taken after the money is posted: a pawn whose loan did not
        // reach the ledger has no business holding a customer's ornament.
        $this->stock->move(
            $workspace,
            StockMovement::KIND_PAWN_IN,
            null,
            $weight,
            (int) $branch->id,
            $pawn->start_on,
            $valuation,
            null,
            $pawn,
            $actor,
            'Pawned by '.$party->name.': '.$pawn->description,
            $fineness,
        );

        $this->automations->record($workspace, SuiteSubjects::GOLD_PAWN, (int) $pawn->id, true, $actor);

        return $pawn->fresh();
    }

    /**
     * Take money back: the interest running on the loan, part of the loan itself,
     * or the fee for keeping the pledge another term.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function pay(SuiteWorkspace $workspace, Pawn $pawn, string $kind, array $attributes = [], ?SuiteMember $actor = null): PawnPayment
    {
        $this->assertLive($pawn);

        if (! in_array($kind, PawnPayment::KINDS, true)) {
            throw ValidationException::withMessages(['kind' => ['A pawn payment is interest, principal, or a renewal fee.']]);
        }

        $on = $this->date($attributes['occurred_on'] ?? null);
        $due = match ($kind) {
            PawnPayment::KIND_INTEREST => $this->interestDue($pawn, $on),
            PawnPayment::KIND_PRINCIPAL => $pawn->principalOutstanding(),
            default => (int) ($attributes['amount'] ?? 0),
        };
        $amount = ($attributes['amount'] ?? null) === null || $attributes['amount'] === ''
            ? $due
            : max(0, (int) $attributes['amount']);

        if ($amount <= 0) {
            throw ValidationException::withMessages(['amount' => ['Nothing is owed — say what the borrower handed over.']]);
        }

        if ($amount > $due) {
            throw ValidationException::withMessages([
                'amount' => [$this->dueLabel($kind).' is '.$due.' '.$pawn->currency.', not '.$amount.'.'],
            ]);
        }

        $method = $this->method((string) ($attributes['payment_method'] ?? 'cash'));

        return BusinessSchema::transaction(function () use ($workspace, $pawn, $kind, $amount, $on, $method, $attributes, $actor): PawnPayment {
            $payment = PawnPayment::query()->create([
                'workspace_id' => $workspace->id,
                'pawn_id' => $pawn->id,
                'kind' => $kind,
                'amount' => $amount,
                'interest_outstanding' => $kind === PawnPayment::KIND_INTEREST ? $this->interestDue($pawn, $on) : 0,
                'occurred_on' => $on->toDateString(),
                'payment_method' => $method,
                'note' => $this->text($attributes['note'] ?? null, 300),
                'actor_member_id' => $actor?->id,
            ]);

            $pawn->forceFill([
                'principal_repaid' => (int) $pawn->principal_repaid + ($kind === PawnPayment::KIND_PRINCIPAL ? $amount : 0),
                'interest_repaid' => (int) $pawn->interest_repaid + ($kind === PawnPayment::KIND_INTEREST ? $amount : 0),
                'last_interest_on' => $kind === PawnPayment::KIND_INTEREST && $this->interestDue($pawn, $on) === $amount
                    ? $on->toDateString()
                    : $pawn->last_interest_on,
            ])->save();

            $payment->forceFill(['journal_id' => $this->ledger->postPawnPayment($workspace, $payment)->id])->save();

            return $payment->fresh();
        });
    }

    /**
     * Roll the due date forward. The interest to date is collected first, because
     * a term extended on top of unpaid interest is a loan quietly growing, and the
     * shop would be counting that growth as time rather than as money.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function extend(SuiteWorkspace $workspace, Pawn $pawn, array $attributes = [], ?SuiteMember $actor = null): Pawn
    {
        $this->assertLive($pawn);

        $on = $this->date($attributes['occurred_on'] ?? null);
        $days = $this->whole($attributes['term_days'] ?? null, $this->terms($workspace)['pawn_term_days'], 1, 3650);
        $fee = max(0, (int) ($attributes['renewal_fee'] ?? 0));
        $outstanding = $this->interestDue($pawn, $on);

        if ($outstanding > 0) {
            $this->pay($workspace, $pawn, PawnPayment::KIND_INTEREST, [
                'amount' => $outstanding,
                'occurred_on' => $on->toDateString(),
                'payment_method' => $attributes['payment_method'] ?? 'cash',
                'note' => 'Interest cleared at renewal of '.$pawn->number,
            ], $actor);
        }

        if ($fee > 0) {
            $this->pay($workspace, $pawn, PawnPayment::KIND_RENEWAL_FEE, [
                'amount' => $fee,
                'occurred_on' => $on->toDateString(),
                'payment_method' => $attributes['payment_method'] ?? 'cash',
                'note' => 'Renewal of '.$pawn->number.' for '.$days.' days',
            ], $actor);
        }

        $pawn->forceFill([
            'due_on' => $on->copy()->addDays($days)->toDateString(),
            'extensions' => (int) $pawn->extensions + 1,
            'status' => Pawn::STATUS_EXTENDED,
        ])->save();

        $this->automations->record($workspace, SuiteSubjects::GOLD_PAWN, (int) $pawn->id, true, $actor);

        return $pawn->fresh();
    }

    /**
     * The borrower came back: clear what is owed, hand the gold back, and close the
     * row. Nothing here is allowed to leave a remainder, because a redeemed pawn
     * that still shows money owing is the figure a customer will dispute.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function redeem(SuiteWorkspace $workspace, Pawn $pawn, array $attributes = [], ?SuiteMember $actor = null): Pawn
    {
        $this->assertLive($pawn);

        $on = $this->date($attributes['occurred_on'] ?? null);
        $method = $this->method((string) ($attributes['payment_method'] ?? 'cash'));
        $settle = ['occurred_on' => $on->toDateString(), 'payment_method' => $method];

        if (($interest = $this->interestDue($pawn, $on)) > 0) {
            $this->pay($workspace, $pawn, PawnPayment::KIND_INTEREST, $settle + ['amount' => $interest, 'note' => 'Interest cleared at redemption'], $actor);
        }

        if (($principal = $pawn->principalOutstanding()) > 0) {
            $this->pay($workspace, $pawn, PawnPayment::KIND_PRINCIPAL, $settle + ['amount' => $principal, 'note' => 'Principal cleared at redemption'], $actor);
        }

        $pawn->forceFill([
            'status' => Pawn::STATUS_REDEEMED,
            'closed_at' => now(),
        ])->save();

        $this->stock->move(
            $workspace,
            StockMovement::KIND_PAWN_OUT,
            null,
            (int) $pawn->weight_ug,
            (int) $pawn->branch_id,
            $on,
            (int) $pawn->valuation,
            null,
            $pawn,
            $actor,
            'Redeemed by '.($pawn->party?->name ?? 'the borrower'),
            (int) $pawn->fineness,
        );

        $this->automations->record($workspace, SuiteSubjects::GOLD_PAWN, (int) $pawn->id, false, $actor);

        return $pawn->fresh();
    }

    /**
     * The borrower did not come back. The metal becomes the shop's at what it is
     * worth to buy today, the loan closes, and the difference between the two goes
     * to the profit and loss where an owner will see it.
     */
    public function forfeit(SuiteWorkspace $workspace, Pawn $pawn, ?string $reason = null, ?SuiteMember $actor = null): Pawn
    {
        $this->assertLive($pawn);

        if (! $pawn->isOverdue()) {
            throw ValidationException::withMessages([
                'pawn' => [$pawn->number.' is not due until '.$pawn->due_on?->toDateString().'. Redeem it, or extend the term instead.'],
            ]);
        }

        $on = Carbon::today();
        $card = $this->rates->priceFor($workspace, Rate::KIND_BUY, (int) $pawn->branch_id, (int) $pawn->fineness, $on);
        $stockValue = GoldUnits::value((int) $pawn->weight_ug, (int) $pawn->fineness, $card['price_per_kyattha'], $card['rate_fineness']);

        return BusinessSchema::transaction(function () use ($workspace, $pawn, $on, $stockValue, $reason, $actor): Pawn {
            // The piece was never the shop's, so it arrives on the shelf now, at
            // what it is worth to buy today — not at what was lent against it.
            $lot = $this->forgeLot($workspace, $pawn, $stockValue);

            $journal = $this->ledger->postForfeit($workspace, $pawn, $stockValue);

            $pawn->forceFill([
                'status' => Pawn::STATUS_FORFEITED,
                'closed_at' => now(),
                'lot_id' => $lot->id,
                'note' => $this->text($pawn->note.($reason ? ' | Forfeited: '.$reason : ''), 300),
            ])->save();

            if ($journal !== null) {
                $pawn->forceFill(['journal_id' => $journal->id])->save();
            }

            // The custody ends and the shelf gains, in that order: the release row
            // belongs to the pawn, not to the lot that has not existed until now,
            // so the new lot's own ledger opens with the one movement that put
            // gold on it.
            $this->stock->move(
                $workspace,
                StockMovement::KIND_PAWN_OUT,
                null,
                (int) $pawn->weight_ug,
                (int) $pawn->branch_id,
                $on,
                0,
                null,
                $pawn,
                $actor,
                'Custody ended by forfeiture',
                (int) $pawn->fineness,
            );

            $this->stock->move(
                $workspace,
                StockMovement::KIND_FORFEIT_IN,
                $lot,
                (int) $pawn->weight_ug,
                (int) $pawn->branch_id,
                $on,
                $stockValue,
                null,
                $pawn,
                $actor,
                'Taken into stock from pawn '.$pawn->number,
                (int) $pawn->fineness,
            );

            $this->automations->record($workspace, SuiteSubjects::GOLD_PAWN, (int) $pawn->id, false, $actor);

            return $pawn->fresh();
        });
    }

    /**
     * Interest owing at a date, worked out of the rows the shop already has: the
     * loan runs against the principal still outstanding, and every principal
     * repayment closes the period it fell in.
     */
    public function interestDue(Pawn $pawn, mixed $on = null): int
    {
        // Interest runs while the loan is open. A forfeited pledge stopped owing
        // the day the shop took the metal, whatever the calendar says after it.
        if (! $pawn->isLive()) {
            return 0;
        }

        $on = $this->date($on);
        $from = $this->date($pawn->start_on);
        $bps = (int) $pawn->interest_bps;
        $principal = (int) $pawn->principal;
        $accrued = 0;

        $repayments = PawnPayment::query()
            ->where('pawn_id', $pawn->id)
            ->where('kind', PawnPayment::KIND_PRINCIPAL)
            ->orderBy('occurred_on')
            ->orderBy('id')
            ->get();

        foreach ($repayments as $repayment) {
            $paidOn = $this->date($repayment->occurred_on);

            if ($paidOn->gt($on)) {
                break;
            }

            $accrued += GoldUnits::interest($principal, $bps, $this->days($from, $paidOn));
            $principal = max(0, $principal - (int) $repayment->amount);
            $from = $paidOn;
        }

        $accrued += GoldUnits::interest($principal, $bps, max(0, $this->days($from, $on)));

        return max(0, $accrued - (int) $pawn->interest_repaid);
    }

    /**
     * @return array<string, mixed>
     */
    public function totals(SuiteWorkspace $workspace): array
    {
        $live = Pawn::query()->where('workspace_id', $workspace->id)->live();
        $row = (clone $live)->selectRaw('COUNT(*) AS pawns')
            ->selectRaw('COALESCE(SUM(principal), 0) AS principal')
            ->selectRaw('COALESCE(SUM(principal_repaid), 0) AS repaid')
            ->selectRaw('COALESCE(SUM(valuation), 0) AS valuation')
            ->selectRaw('COALESCE(SUM(weight_ug), 0) AS weight_ug')
            ->first();

        $overdue = (clone $live)->whereDate('due_on', '<', Carbon::today()->toDateString())->count();

        return [
            'pawns' => (int) ($row->pawns ?? 0),
            'outstanding' => max(0, (int) ($row->principal ?? 0) - (int) ($row->repaid ?? 0)),
            'valuation' => (int) ($row->valuation ?? 0),
            'weight_ug' => (int) ($row->weight_ug ?? 0),
            'overdue' => $overdue,
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function list(SuiteWorkspace $workspace, array $filters = [], int $perPage = 100, int $page = 1): LengthAwarePaginator
    {
        $today = Carbon::today()->toDateString();

        return Pawn::query()
            ->where('workspace_id', $workspace->id)
            ->when(($filters['branch_id'] ?? null), fn ($q) => $q->where('branch_id', (int) $filters['branch_id']))
            ->when(($filters['party_id'] ?? null), fn ($q) => $q->where('party_id', (int) $filters['party_id']))
            ->when(($filters['status'] ?? null), function ($q) use ($filters): void {
                $status = (string) $filters['status'];

                $status === 'live'
                    ? $q->live()
                    : (in_array($status, Pawn::STATUSES, true) ? $q->where('status', $status) : null);
            })
            ->when(($filters['due'] ?? null), fn ($q) => $q->live()->whereDate('due_on', '<=', $today))
            ->when(($filters['q'] ?? null), function ($q) use ($filters): void {
                $like = '%'.str_replace(['%', '_'], ['\%', '\_'], (string) $filters['q']).'%';

                $q->where(function ($inner) use ($like): void {
                    $inner->where('number', 'like', $like)
                        ->orWhere('description', 'like', $like)
                        ->orWhereHas('party', fn ($party) => $party->where('name', 'like', $like));
                });
            })
            ->with(['branch:id,name,code', 'party:id,name,phone', 'lot:id,number,label,weight_ug,fineness', 'creator.user:id,name'])
            ->orderByDesc('id')
            ->paginate($perPage, ['*'], 'page', $page);
    }

    public function find(SuiteWorkspace $workspace, mixed $id): Pawn
    {
        $pawn = Pawn::query()
            ->where('workspace_id', $workspace->id)
            ->with(['branch:id,name,code', 'party', 'lot', 'payments.actor.user:id,name', 'journal'])
            ->find((int) $id);

        if ($pawn === null) {
            abort(404, 'That pawn ticket is not in this workspace.');
        }

        return $pawn;
    }

    /**
     * Everything a screen shows about one loan, computed the way the book computes
     * it, so the interest a customer is quoted is the interest they are charged.
     *
     * @return array<string, mixed>
     */
    public function statement(SuiteWorkspace $workspace, Pawn $pawn, mixed $on = null): array
    {
        $on = $this->date($on);

        return [
            'pawn' => $pawn->only(['id', 'number', 'description', 'status', 'currency', 'fineness', 'weight_ug', 'fine_weight_ug', 'valuation', 'principal', 'interest_bps', 'extensions']),
            'start_on' => $pawn->start_on?->toDateString(),
            'due_on' => $pawn->due_on?->toDateString(),
            'as_of' => $on->toDateString(),
            'days_run' => $this->days($this->date($pawn->start_on), $on),
            'days_to_due' => $on->diffInDays($this->date($pawn->due_on), false),
            'interest_due' => $this->interestDue($pawn, $on),
            'principal_outstanding' => $pawn->principalOutstanding(),
            'interest_repaid' => (int) $pawn->interest_repaid,
            'principal_repaid' => (int) $pawn->principal_repaid,
            'to_redeem' => $pawn->isLive()
                ? $pawn->principalOutstanding() + $this->interestDue($pawn, $on)
                : 0,
            'is_overdue' => $pawn->isOverdue(),
            'party' => $pawn->party === null ? null : ['id' => (int) $pawn->party->id, 'name' => $pawn->party->name, 'phone' => $pawn->party->phone],
            'branch' => $pawn->branch === null ? null : ['id' => (int) $pawn->branch->id, 'name' => $pawn->branch->name, 'code' => $pawn->branch->code],
            'payments' => $pawn->relationLoaded('payments')
                ? $pawn->payments->map(static fn (PawnPayment $payment): array => [
                    'id' => (int) $payment->id,
                    'kind' => $payment->kind,
                    'amount' => (int) $payment->amount,
                    'occurred_on' => $payment->occurred_on->toDateString(),
                    'payment_method' => $payment->payment_method,
                    'note' => $payment->note,
                    'actor' => $payment->actor?->user?->name,
                ])->all()
                : [],
        ];
    }

    /**
     * The piece the shop never had a lot for becomes one, on the day the borrower
     * stops answering: it is the shop's metal now, and has to be weighed against
     * everything else on the shelf. It arrives at what it is worth to buy today,
     * because that is what the shop is giving up to keep it.
     */
    private function forgeLot(SuiteWorkspace $workspace, Pawn $pawn, int $stockValue): Lot
    {
        return Lot::query()->create([
            'workspace_id' => $workspace->id,
            'branch_id' => $pawn->branch_id,
            'number' => $this->numbers->lot($workspace),
            'label' => $pawn->description,
            'kind' => Lot::KIND_ORNAMENT,
            'fineness' => (int) $pawn->fineness,
            'weight_ug' => (int) $pawn->weight_ug,
            'quantity' => 1,
            'cost' => $stockValue,
            'status' => Lot::STATUS_IN_STOCK,
            'source' => Lot::SOURCE_FORFEIT,
            'party_id' => $pawn->party_id,
            'note' => 'Taken from pawn '.$pawn->number,
        ]);
    }

    /**
     * The gold a borrower puts on the counter, weighed from what the counter typed.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function pledgedWeight(array $attributes): int
    {
        $typed = $attributes['quantity'] ?? null;

        if ($typed !== null && $typed !== '') {
            $weight = GoldUnits::toMicrograms(
                GoldUnits::units($this->context->settings(SuiteApps::GOLD_POS, ['units' => []])),
                (string) ($attributes['unit'] ?? GoldUnits::DEFAULT_UNIT),
                $typed,
            );

            if ($weight <= 0) {
                throw ValidationException::withMessages(['quantity' => ['Weigh the gold being pledged.']]);
            }

            return $weight;
        }

        $weight = max(0, (int) ($attributes['weight_ug'] ?? 0));

        if ($weight <= 0) {
            throw ValidationException::withMessages(['quantity' => ['Say how much gold is being pledged.']]);
        }

        return $weight;
    }

    private function borrower(SuiteWorkspace $workspace, mixed $id): Party
    {
        $id = (int) $id;

        if ($id <= 0) {
            throw ValidationException::withMessages(['party_id' => ['A pawn needs a name — the gold is only held until that person comes back.']]);
        }

        return Party::query()->where('workspace_id', $workspace->id)->whereKey($id)->first()
            ?? throw ValidationException::withMessages(['party_id' => ['That is not a contact of this workspace.']]);
    }

    private function method(string $method): string
    {
        if (! in_array($method, Pawn::PAYMENT_METHODS, true)) {
            throw ValidationException::withMessages(['payment_method' => ['A pawn is settled in cash, bank, wallet or card.']]);
        }

        return $method;
    }

    private function assertLive(Pawn $pawn): void
    {
        if (! $pawn->isLive()) {
            throw ValidationException::withMessages(['pawn' => [$pawn->number.' is '.$pawn->status.' — there is nothing left to settle on it.']]);
        }
    }

    private function dueLabel(string $kind): string
    {
        return match ($kind) {
            PawnPayment::KIND_INTEREST => 'The interest owing',
            PawnPayment::KIND_PRINCIPAL => 'The principal still owed',
            default => 'The renewal fee',
        };
    }

    private function days(Carbon $from, Carbon $to): int
    {
        return (int) $from->startOfDay()->diffInDays($to->startOfDay(), false);
    }

    private function whole(mixed $value, int $default, int $min, int $max): int
    {
        if ($value === null || $value === '') {
            return $default;
        }

        return max($min, min($max, (int) $value));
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
