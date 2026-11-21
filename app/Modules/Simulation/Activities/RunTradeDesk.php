<?php

namespace App\Modules\Simulation\Activities;

use App\Modules\Simulation\Models\SimAction;
use App\Modules\Simulation\Models\SimCitizen;
use App\Modules\Simulation\Support\ActivityOutcome;
use App\Modules\Simulation\Support\Needs;
use App\Modules\Simulation\Support\SimContext;
use App\Modules\Trade\Models\TradeOrganization;
use App\Modules\Trade\Models\TradeQuote;
use App\Modules\Trade\Models\TradeRfq;
use App\Modules\Trade\Services\QuoteService;
use App\Modules\Trade\Services\RfqService;
use App\Modules\Users\Models\User;

/**
 * A trader runs their trading desk for the day.
 *
 * One round per day, in deal priority: award the best quotation sitting on an
 * open RFQ of theirs, otherwise quote an open public tender from another
 * trading house, otherwise draft and publish a fresh buying RFQ. All three
 * legs go through the real Trade services; no wallet money moves until the
 * escrow/payment stage, which the desk round does not reach.
 */
class RunTradeDesk extends SimActivity
{
    /** @var list<array{name: string, unit: string, qty_min: int, qty_max: int, price_min: int, price_max: int}> */
    private const GOODS = [
        ['name' => 'Emata 5% rice', 'unit' => 'tonne', 'qty_min' => 2, 'qty_max' => 8, 'price_min' => 780000, 'price_max' => 950000],
        ['name' => 'Green mung beans', 'unit' => 'tonne', 'qty_min' => 3, 'qty_max' => 10, 'price_min' => 1200000, 'price_max' => 1500000],
        ['name' => 'Black matpe beans', 'unit' => 'tonne', 'qty_min' => 3, 'qty_max' => 10, 'price_min' => 1150000, 'price_max' => 1400000],
        ['name' => 'Groundnut cooking oil', 'unit' => 'drum', 'qty_min' => 2, 'qty_max' => 6, 'price_min' => 320000, 'price_max' => 420000],
        ['name' => 'Dried anchovy (Grade A)', 'unit' => 'tonne', 'qty_min' => 1, 'qty_max' => 4, 'price_min' => 2500000, 'price_max' => 3200000],
        ['name' => 'Natural rubber RSS-3 sheets', 'unit' => 'tonne', 'qty_min' => 2, 'qty_max' => 8, 'price_min' => 1800000, 'price_max' => 2200000],
        ['name' => 'White sesame seeds', 'unit' => 'tonne', 'qty_min' => 2, 'qty_max' => 6, 'price_min' => 2100000, 'price_max' => 2600000],
        ['name' => 'Palm jaggery blocks', 'unit' => 'viss', 'qty_min' => 200, 'qty_max' => 800, 'price_min' => 2500, 'price_max' => 4000],
        ['name' => 'Teak decking timber', 'unit' => 'cubic foot', 'qty_min' => 100, 'qty_max' => 400, 'price_min' => 14000, 'price_max' => 22000],
        ['name' => 'Handwoven cotton longyi', 'unit' => 'dozen', 'qty_min' => 10, 'qty_max' => 60, 'price_min' => 18000, 'price_max' => 32000],
    ];

    public function __construct(
        private readonly RfqService $rfqs,
        private readonly QuoteService $quotes,
    ) {}

    public function key(): string
    {
        return 'work.trade.desk';
    }

    public function title(): string
    {
        return 'run the trading desk';
    }

    public function category(): string
    {
        return SimAction::CATEGORY_WORK;
    }

    public function module(): ?string
    {
        return 'trade';
    }

    /**
     * @return list<string>
     */
    public function professions(): array
    {
        return ['trader'];
    }

    public function earns(): bool
    {
        return true;
    }

    public function minutes(): int
    {
        return 60;
    }

    /**
     * @return array<string, float>
     */
    public function satisfies(): array
    {
        return [Needs::MONEY => 12, Needs::GROWTH => 5];
    }

    /**
     * @return array<string, float>
     */
    public function traits(): array
    {
        return ['frugal' => .7, 'industrious' => .9];
    }

    public function hours(): array
    {
        return [[9, 17]];
    }

    public function estimateGain(SimCitizen $citizen, SimContext $ctx): int
    {
        return max(20000, intdiv((int) $citizen->personaValue('salary', 400000), 20));
    }

    public function blocked(SimCitizen $citizen, SimContext $ctx): ?string
    {
        if ($this->usedToday($citizen, $ctx) >= 1) {
            return 'The trading desk closes after one round a day.';
        }

        if ($this->organization($citizen) === null) {
            return 'Needs a verified trading company first.';
        }

        return null;
    }

    public function perform(SimCitizen $citizen, SimContext $ctx): ActivityOutcome
    {
        $user = $citizen->user;
        $organization = $this->organization($citizen);

        if ($user === null || $organization === null) {
            return ActivityOutcome::skipped($this->title(), 'No trading company on file.');
        }

        $awarded = $this->awardBestQuote($citizen, $ctx, $user, $organization);

        if ($awarded !== null) {
            [$rfq, $quote] = $awarded;

            return ActivityOutcome::acted(
                title: 'awarded '.$rfq->title.' to '.$quote->supplierOrg->name,
                entityType: TradeQuote::class,
                entityId: $quote->id,
                counterpartyUserId: (int) $quote->created_by,
                durationMinutes: $this->minutes(),
                satisfied: $this->satisfies(),
                metadata: [
                    'leg' => 'award',
                    'rfq_id' => $rfq->id,
                    'quote_id' => $quote->id,
                    'total' => (int) $quote->total_amount,
                    'currency' => $rfq->currency,
                ],
            );
        }

        $quoted = $this->quoteOpenTender($citizen, $ctx, $user, $organization);

        if ($quoted !== null) {
            [$rfq, $quote] = $quoted;

            return ActivityOutcome::acted(
                title: 'quoted '.$quote->supplierOrg->name.' for '.$rfq->title,
                entityType: TradeQuote::class,
                entityId: $quote->id,
                counterpartyUserId: (int) $rfq->buyer_user_id,
                durationMinutes: $this->minutes(),
                satisfied: $this->satisfies(),
                metadata: [
                    'leg' => 'quote',
                    'rfq_id' => $rfq->id,
                    'quote_id' => $quote->id,
                    'total' => (int) $quote->total_amount,
                    'currency' => $rfq->currency,
                ],
            );
        }

        return $this->postRfq($citizen, $ctx, $user, $organization);
    }

    private function organization(SimCitizen $citizen): ?TradeOrganization
    {
        if ($citizen->user === null) {
            return null;
        }

        $organization = TradeOrganization::query()
            ->where('created_by', $citizen->user->id)
            ->active()
            ->first();

        return $organization !== null && $organization->canTrade() ? $organization : null;
    }

    /**
     * Accept the cheapest valid sent quotation across the house's open RFQs.
     *
     * @return array{0: TradeRfq, 1: TradeQuote}|null
     */
    private function awardBestQuote(
        SimCitizen $citizen,
        SimContext $ctx,
        User $user,
        TradeOrganization $organization,
    ): ?array {
        $candidate = null;

        TradeRfq::query()
            ->where('buyer_org_id', $organization->id)
            ->where('buyer_user_id', $user->id)
            ->whereIn('status', [TradeRfq::STATUS_OPEN, TradeRfq::STATUS_QUOTING, TradeRfq::STATUS_NEGOTIATING])
            ->with('quotes')
            ->orderByDesc('id')
            ->chunk(50, function ($rfqs) use (&$candidate): void {
                foreach ($rfqs as $rfq) {
                    if (! $rfq->isAcceptingQuotes()) {
                        continue;
                    }

                    foreach ($rfq->quotes as $quote) {
                        if (in_array($quote->status, [TradeQuote::STATUS_SENT, TradeQuote::STATUS_REVISED], true)
                            && $quote->canBeAccepted()
                            && ($candidate === null || $quote->total_amount < $candidate[1]->total_amount)) {
                            $candidate = [$rfq, $quote];
                        }
                    }
                }
            });

        if ($candidate === null) {
            return null;
        }

        [$rfq, $quote] = $candidate;
        $this->quotes->accept($user, $quote);

        return [$rfq, $quote];
    }

    /**
     * Quote an open public tender posted by another trading house.
     *
     * @return array{0: TradeRfq, 1: TradeQuote}|null
     */
    private function quoteOpenTender(
        SimCitizen $citizen,
        SimContext $ctx,
        User $user,
        TradeOrganization $organization,
    ): ?array {
        $run = $this->usedToday($citizen, $ctx);

        $alreadyQuoted = TradeQuote::query()
            ->where('supplier_org_id', $organization->id)
            ->whereIn('status', [TradeQuote::STATUS_DRAFT, TradeQuote::STATUS_SENT, TradeQuote::STATUS_REVISED])
            ->pluck('rfq_id')
            ->all();

        $candidates = TradeRfq::query()
            ->visible()
            ->where('buyer_org_id', '!=', $organization->id)
            ->whereNotIn('id', $alreadyQuoted === [] ? [0] : $alreadyQuoted)
            ->with('items')
            ->orderByDesc('id')
            ->get();

        $rfq = $candidates->get($ctx->rng->between('tenderpick:'.$run, 0, max(0, $candidates->count() - 1)));

        if ($rfq === null) {
            return null;
        }

        $item = $rfq->items->first();

        if ($item === null) {
            return null;
        }

        $band = $this->priceBandFor((string) $item->name);
        $unitPrice = $ctx->rng->between('tenderprice:'.$run, $band['min'], $band['max']);

        $quote = $this->quotes->create($user, $organization, $rfq, [
            'items' => [[
                'name' => $item->name,
                'quantity' => (int) $item->quantity,
                'unit' => $item->unit,
                'unit_price' => $unitPrice,
            ]],
            'lead_time_days' => $ctx->rng->between('tenderlead:'.$run, 7, 45),
            'payment_terms' => $this->pickTerms($ctx, $run),
            'notes' => 'Prices valid per incoterm; goods ex-warehouse Yangon.',
        ]);

        $this->quotes->send($user, $quote);

        return [$rfq, $quote];
    }

    private function postRfq(
        SimCitizen $citizen,
        SimContext $ctx,
        User $user,
        TradeOrganization $organization,
    ): ActivityOutcome {
        $run = $this->usedToday($citizen, $ctx);
        $good = $ctx->rng->pick('good:'.$run, self::GOODS);

        if ($good === null) {
            return ActivityOutcome::skipped($this->title(), 'The desk could not pick a commodity today.');
        }

        $area = (string) $citizen->personaValue('home_area', 'Yangon');
        $quantity = $ctx->rng->between('rfqqty:'.$run, (int) $good['qty_min'], (int) $good['qty_max']);

        $rfq = $this->rfqs->create($user, $organization, [
            'title' => 'Bulk supply of '.$good['name'].' — '.$area,
            'description' => 'Recurring procurement for '.$organization->name.'. Quality documents '
                .'and samples requested before award.',
            'category' => 'other',
            'destination_country' => 'MM',
            'destination_city' => $area,
            'required_lead_days' => $ctx->rng->between('rfqlead:'.$run, 7, 45),
            'visibility' => TradeRfq::VISIBILITY_PUBLIC,
            'deadline_at' => $ctx->now->copy()->addDays($ctx->rng->between('rfqdue:'.$run, 7, 30)),
            'items' => [[
                'name' => $good['name'],
                'quantity' => $quantity,
                'unit' => $good['unit'],
            ]],
        ]);

        $this->rfqs->publish($user, $rfq);

        $otherHouses = TradeOrganization::query()
            ->active()
            ->verified()
            ->whereKeyNot($organization->id)
            ->pluck('id')
            ->all();

        if ($otherHouses !== []) {
            $this->rfqs->invite($user, $rfq, $otherHouses);
        }

        return ActivityOutcome::acted(
            title: 'published a buying RFQ for '.$good['name'],
            entityType: TradeRfq::class,
            entityId: $rfq->id,
            durationMinutes: $this->minutes(),
            satisfied: $this->satisfies(),
            metadata: [
                'leg' => 'post',
                'rfq_id' => $rfq->id,
                'good' => $good['name'],
                'quantity' => $quantity,
                'unit' => $good['unit'],
                'invited_houses' => count($otherHouses),
            ],
        );
    }

    /**
     * @return array{min: int, max: int}
     */
    private function priceBandFor(string $name): array
    {
        $needle = mb_strtolower(trim($name));

        foreach (self::GOODS as $good) {
            $known = mb_strtolower((string) $good['name']);

            if ($needle !== '' && (mb_strpos($known, $needle) !== false || mb_strpos($needle, $known) !== false)) {
                return ['min' => (int) $good['price_min'], 'max' => (int) $good['price_max']];
            }
        }

        return ['min' => 20000, 'max' => 80000];
    }

    private function pickTerms(SimContext $ctx, int $run): string
    {
        return (string) $ctx->rng->pick('terms:'.$run, [
            'Net 30 after delivery',
            '50% advance, balance on delivery',
            'LC at sight',
            'Cash on delivery',
        ]);
    }
}
