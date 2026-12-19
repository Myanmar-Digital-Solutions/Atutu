<?php

namespace Tests\Feature;

use App\Modules\Accounting\Models\Journal;
use App\Modules\GoldPos\Models\GoldTicket;
use App\Modules\GoldPos\Models\Lot;
use App\Modules\GoldPos\Models\Pawn;
use App\Modules\GoldPos\Models\PawnPayment;
use App\Modules\GoldPos\Models\StockMovement;
use App\Modules\GoldPos\Support\GoldUnits;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Gold POS, seen the way a counter works it: a price is written in the morning,
 * gold is weighed against it, the shelf keeps the sum of what moved, and a piece
 * held as pledge is somebody else's until the borrower comes back — or does not.
 *
 * Every figure asserted here is whole micrograms or whole kyat, because the app's
 * promise is that the drawer, the ticket and the ledger all say the same number.
 */
class SuiteGoldPosTest extends TestCase
{
    use RefreshDatabase;

    private const KYATTHA = GoldUnits::KYATTHA_UG;

    public function test_the_card_holds_one_price_per_purity_and_reads_back_the_spread(): void
    {
        [$workspace, $owner] = $this->shop();
        Sanctum::actingAs($owner);

        $this->publishRates();

        $card = $this->getJson($this->gold('rates/buy'))->assertOk()->json('data');

        $this->assertSame('buy', $card['card']['kind']);
        $this->assertCount(count($card['ladder']), $card['card']['rows']);

        $fine = collect($card['card']['rows'])->firstWhere('fineness', 1000);
        $this->assertSame(1_000_000, $fine['buy']['price_per_kyattha']);
        $this->assertSame(200_000, $fine['spread']);
        $this->assertSame('workspace', $fine['from']);

        // A correction is the same day's price rewritten, not a second line: the
        // card a shop stands on today is one number per purity.
        $this->postJson($this->gold('rates/buy'), [
            'lines' => [['fineness' => 1000, 'price_per_kyattha' => 1_050_000]],
        ])->assertCreated();

        $again = $this->getJson($this->gold('rates/buy'))->assertOk()->json('data.card.rows');
        $this->assertSame(1_050_000, collect($again)->firstWhere('fineness', 1000)['buy']['price_per_kyattha']);
        $this->assertCount(4, $this->getJson($this->gold('rates/buy/history'))->assertOk()->json('data'));

        // A shop cannot weigh gold against a card it has not written.
        [, $neighbour] = $this->workspace('Shwe Bo Counter');
        Sanctum::actingAs($neighbour);

        $this->assertFieldError($this->postJson($this->gold('tickets'), [
            'kind' => 'buy',
            'lines' => [['quantity' => '1.0000', 'fineness' => 1000]],
        ]), 'rate');

        $this->getJson($this->gold('rates/loan'))->assertNotFound();
    }

    public function test_a_piece_bought_is_weighed_held_then_sold_with_the_profit_stated_apart(): void
    {
        [$workspace, $owner] = $this->shop();
        Sanctum::actingAs($owner);
        $this->publishRates();

        $bought = $this->postJson($this->gold('tickets'), [
            'kind' => 'buy',
            'payment_method' => 'cash',
            'lines' => [[
                'label' => 'Suspended necklace',
                'quantity' => '1.0000',
                'unit' => 'kyattha',
                'fineness' => 1000,
            ]],
        ])->assertCreated()->json('data.ticket');

        $this->assertSame('GT-0001', $bought['number']);
        $this->assertSame(self::KYATTHA, $bought['weight_ug']);
        // The wire says what a thing weighs; the slip says how to read it.
        $this->assertSame(1.0, (float) $bought['quantity']);
        $this->assertStringContainsString('ကျပ်သား', $bought['weight_label']);
        // The shop pays the metal less the labour it will spend reshaping it, and
        // the buy card carries no labour: a used ornament is bought at its gold.
        $this->assertSame(1_000_000, $bought['money_out']);
        $this->assertSame(0, $bought['money_in']);
        $this->assertSame(1_000_000, $bought['stock_in_value']);
        $this->assertNotNull($bought['journal_id']);
        $this->assertTrue(Journal::query()->findOrFail($bought['journal_id'])->isBalanced());

        $lot = $bought['lines'][0]['lot'];
        $this->assertSame('GL-0001', $lot['number']);

        $shelf = $this->getJson($this->gold('stock'))->assertOk()->json('data');
        $this->assertSame(self::KYATTHA, $shelf['on_hand']['weight_ug']);
        $this->assertSame(1, $shelf['on_hand']['lots']);
        $this->assertSame(1_000_000, $shelf['on_hand']['cost']);
        // The shelf is worth what the shop would ask for it today — the metal at
        // the sell card plus the work a customer pays for in a finished piece.
        $this->assertSame(1_300_000, $shelf['valued']['value']);
        $this->assertSame(0, $shelf['custody']['weight_ug']);

        // Half of it goes out the front door.
        $sold = $this->postJson($this->gold('tickets'), [
            'kind' => 'sell',
            'payment_method' => 'cash',
            'lines' => [['lot_id' => $lot['id'], 'quantity' => '0.5000']],
        ])->assertCreated()->json('data.ticket');

        $this->assertSame(1_200_000, $sold['sell_value'] * 2);
        $this->assertSame(600_000, $sold['sell_value']);
        $this->assertSame(50_000, $sold['making_charge']);
        $this->assertSame(650_000, $sold['money_in']);
        $this->assertSame(500_000, $sold['stock_out_cost']);
        $this->assertTrue(Journal::query()->findOrFail($sold['journal_id'])->isBalanced());

        $shelf = $this->getJson($this->gold('stock'))->assertOk()->json('data');
        $this->assertSame(self::KYATTHA / 2, $shelf['on_hand']['weight_ug']);
        $this->assertSame(500_000, $shelf['on_hand']['cost']);

        $book = $this->getJson($this->gold('reports/turnover'))->assertOk()->json('data');
        $this->assertSame(150_000, $book['totals']['margin']);
        $this->assertSame(2, $book['totals']['tickets']);

        $ledger = $this->getJson($this->gold('lots/'.$lot['id'].'/ledger'))->assertOk()->json('data');
        $this->assertCount(2, $ledger);
        $this->assertSame('buy_in', $ledger[0]['kind']);
        $this->assertSame(self::KYATTHA, $ledger[0]['running_ug']);
        $this->assertSame('sell_out', $ledger[1]['kind']);
        $this->assertSame(-self::KYATTHA / 2, $ledger[1]['weight_ug']);
        $this->assertSame(self::KYATTHA / 2, $ledger[1]['running_ug']);

        // Nothing was typed into a balance column, so nothing can be out of step.
        $this->assertSame([], $this->getJson($this->gold('stock/reconcile'))->assertOk()->json('data'));
    }

    /**
     * A pledge is the borrower's own metal, held, not owned: it never joins the
     * shelf, and the pawn row itself is the custody record.
     */
    public function test_gold_held_as_pledge_is_lent_repaid_and_released_without_touching_the_shelf(): void
    {
        [$workspace, $owner] = $this->shop();
        Sanctum::actingAs($owner);
        $this->publishRates();
        $party = $this->party('Daw Khin Myo Thet');

        // Gold of the shop's own, so the shelf can be shown not to have moved.
        $lot = $this->buyLot('Bangle, old design', '1.0000');

        $offer = $this->getJson($this->gold('pawns/offer?quantity=1.0000&fineness=1000'))->assertOk()->json('data.offer');
        // Valued at what the shop would pay for the metal, not at what it asks.
        $this->assertSame(1_000_000, $offer['valuation']);
        $this->assertSame(750_000, $offer['advance']);
        $this->assertSame(75, $offer['terms']['pawn_advance_pct']);

        $pawn = $this->postJson($this->gold('pawns'), [
            'party_id' => $party,
            'description' => 'Bangle with two broken links',
            'fineness' => 1000,
            'quantity' => '1.0000',
        ])->assertCreated()->json('data.pawn');

        $this->assertSame('PW-0001', $pawn['number']);
        $this->assertSame(self::KYATTHA, $pawn['weight_ug']);
        $this->assertSame(1_000_000, $pawn['valuation']);
        $this->assertSame(750_000, $pawn['principal']);
        $this->assertSame(300, $pawn['interest_bps']);
        $this->assertSame(Pawn::STATUS_ACTIVE, $pawn['status']);
        $this->assertTrue($pawn['is_live']);
        $this->assertNull($pawn['lot']);

        // The shop is holding the metal; it is not stock.
        $shelf = $this->getJson($this->gold('stock'))->assertOk()->json('data');
        $this->assertSame(self::KYATTHA, $shelf['on_hand']['weight_ug']);
        $this->assertSame(self::KYATTHA, $shelf['custody']['weight_ug']);
        $this->assertSame(1, $shelf['custody']['lots']);
        $this->assertSame(750_000, $shelf['custody']['outstanding']);
        $this->assertSame(Lot::STATUS_IN_STOCK, Lot::query()->findOrFail($lot['id'])->status);

        $movements = $this->getJson($this->gold('stock/movements?custody=1'))->assertOk()->json('data');
        $this->assertCount(1, $movements);
        $this->assertSame(StockMovement::KIND_PAWN_IN, $movements[0]['kind']);
        $this->assertFalse($movements[0]['is_stock']);

        // Fortnight's interest on the whole loan, counted by the day.
        $statement = $this->getJson($this->gold('pawns/'.$pawn['id'].'?on='.now()->addDays(15)->toDateString()))
            ->assertOk()->json('data.statement');
        // 750000 × 300/10000 × 15/30, in one rounding step.
        $this->assertSame(11_250, $statement['interest_due']);
        $this->assertSame(761_250, $statement['to_redeem']);

        // Paying off part of the loan shortens what is owed, it does not stretch the term.
        $this->postJson($this->gold('pawns/'.$pawn['id'].'/payments'), [
            'kind' => 'principal',
            'amount' => 250_000,
        ])->assertCreated();

        $after = $this->getJson($this->gold('pawns/'.$pawn['id']))->assertOk()->json('data.pawn');
        $this->assertSame(500_000, $after['principal_outstanding']);
        $this->assertSame(Pawn::STATUS_ACTIVE, $after['status']);

        $redeemed = $this->postJson($this->gold('pawns/'.$pawn['id'].'/redeem'), [
            'occurred_on' => now()->addDays(15)->toDateString(),
        ])->assertOk()->json('data.pawn');

        $this->assertSame(Pawn::STATUS_REDEEMED, $redeemed['status']);
        $this->assertSame(0, $redeemed['principal_outstanding']);
        $this->assertNotNull($redeemed['closed_at']);

        $shelf = $this->getJson($this->gold('stock'))->assertOk()->json('data');
        $this->assertSame(0, $shelf['custody']['weight_ug']);
        $this->assertSame(0, $shelf['custody']['outstanding']);
        $this->assertSame(self::KYATTHA, $shelf['on_hand']['weight_ug']);
        $this->assertSame(1, Lot::query()->where('workspace_id', $workspace->id)->count());

        // The loan and its clearing are ledger entries, so every one of them closes.
        $journals = Journal::query()->where('workspace_id', $workspace->id)->where('source', Journal::SOURCE_GOLD)->get();
        $this->assertGreaterThanOrEqual(2, $journals->count());
        $journals->each(fn (Journal $journal) => $this->assertTrue($journal->isBalanced()));
    }

    public function test_gold_the_borrower_never_returns_for_becomes_the_shops_and_is_counted_as_stock(): void
    {
        [$workspace, $owner] = $this->shop();
        Sanctum::actingAs($owner);
        $this->publishRates(now()->subDays(90));
        $party = $this->party('U Thaung');

        $pawn = $this->postJson($this->gold('pawns'), [
            'party_id' => $party,
            'description' => 'Ear stud pair',
            'fineness' => 965,
            'quantity' => '2.0000',
            'start_on' => now()->subDays(60)->toDateString(),
            'term_days' => 30,
        ])->assertCreated()->json('data.pawn');

        $this->assertSame(1_930_000, $pawn['valuation']);
        $this->assertSame(1_447_500, $pawn['principal']);
        $this->assertSame(0, $this->getJson($this->gold('stock'))->assertOk()->json('data.on_hand.weight_ug'));

        $forfeited = $this->postJson($this->gold('pawns/'.$pawn['id'].'/forfeit'), [
            'reason' => 'Sixty days past due, no word from the borrower.',
        ])->assertOk()->json('data.pawn');

        $this->assertSame(Pawn::STATUS_FORFEITED, $forfeited['status']);
        $this->assertSame(0, $forfeited['principal_outstanding']);
        $this->assertNotNull($forfeited['lot']);

        $lot = Lot::query()->findOrFail($forfeited['lot']['id']);
        $this->assertSame(Lot::SOURCE_FORFEIT, $lot->source);
        $this->assertSame(2 * self::KYATTHA, (int) $lot->weight_ug);
        $this->assertSame(GoldUnits::fineWeight(2 * self::KYATTHA, 965), $lot->fineWeightUg());
        // It arrives at what the shop would pay for the metal today, not at what
        // it lent against it — the difference is the ledger's business, not the shelf's.
        $this->assertSame(1_930_000, (int) $lot->cost);

        $shelf = $this->getJson($this->gold('stock'))->assertOk()->json('data');
        $this->assertSame(2 * self::KYATTHA, $shelf['on_hand']['weight_ug']);
        $this->assertSame(1_930_000, $shelf['on_hand']['cost']);
        $this->assertSame(0, $shelf['custody']['weight_ug']);
        $this->assertSame([], $this->getJson($this->gold('stock/reconcile'))->assertOk()->json('data'));

        // The new piece's own ledger opens with the single movement that weighed it in.
        $ledger = $this->getJson($this->gold('lots/'.$lot->id.'/ledger'))->assertOk()->json('data');
        $this->assertCount(1, $ledger);
        $this->assertSame(StockMovement::KIND_FORFEIT_IN, $ledger[0]['kind']);
        $this->assertSame(
            [StockMovement::KIND_PAWN_IN, StockMovement::KIND_PAWN_OUT, StockMovement::KIND_FORFEIT_IN],
            StockMovement::query()->where('workspace_id', $workspace->id)->orderBy('id')->pluck('kind')->all(),
        );

        // Forfeiture is the shop's last word, not its first: a loan still in its term cannot be taken.
        $early = $this->postJson($this->gold('pawns'), [
            'party_id' => $party,
            'description' => 'Chain, thin',
            'fineness' => 750,
            'quantity' => '1.0000',
        ])->assertCreated()->json('data.pawn');

        $this->assertFieldError($this->postJson($this->gold('pawns/'.$early['id'].'/forfeit'), [
            'reason' => 'The borrower has not come back yet.',
        ]), 'pawn');
    }

    public function test_a_transfer_moves_the_weight_between_counters_and_posts_nothing(): void
    {
        [$workspace, $owner] = $this->shop();
        Sanctum::actingAs($owner);
        $this->publishRates();

        $lot = $this->buyLot('Ring, plain', '1.0000');
        $counters = $this->getJson($this->gold('branches'))->assertOk()->json('data');
        $home = (int) collect($counters)->firstWhere('is_head_office', true)['id'];
        $city = $this->postJson($this->gold('branches'), ['name' => 'City Hills', 'code' => 'CH'])->assertCreated()->json('data.branch');

        $moved = $this->postJson($this->gold('tickets'), [
            'kind' => 'transfer',
            'target_branch_id' => $city['id'],
            'lines' => [['lot_id' => $lot['id']]],
        ])->assertCreated()->json('data.ticket');

        $this->assertSame(0, $moved['money_in']);
        $this->assertSame(0, $moved['money_out']);
        $this->assertNull($moved['journal_id']);

        $byBranch = collect($this->getJson($this->gold('reports/branches'))->assertOk()->json('data'));
        $this->assertSame(0, (int) $byBranch->firstWhere('branch.id', $home)['stock']['weight_ug']);
        $this->assertSame(self::KYATTHA, (int) $byBranch->firstWhere('branch.id', $city['id'])['stock']['weight_ug']);

        // A transfer is only ever the gold leaving; the arrival is implied, never typed twice.
        $this->assertFieldError($this->postJson($this->gold('tickets'), [
            'kind' => 'transfer',
            'target_branch_id' => $city['id'],
            'lines' => [['quantity' => '1.0000', 'fineness' => 1000, 'direction' => 'in']],
        ]), 'lines.0.direction');
    }

    public function test_a_void_puts_the_shelf_and_the_ledger_back_the_way_they_were(): void
    {
        [$workspace, $owner] = $this->shop();
        Sanctum::actingAs($owner);
        $this->publishRates();

        $bought = $this->postJson($this->gold('tickets'), [
            'kind' => 'buy',
            'lines' => [['quantity' => '1.0000', 'fineness' => 1000, 'label' => 'Chain, heavy']],
        ])->assertCreated()->json('data.ticket');

        $lotId = $bought['lines'][0]['lot']['id'];
        $this->assertSame(self::KYATTHA, $this->getJson($this->gold('stock'))->assertOk()->json('data.on_hand.weight_ug'));

        $this->assertFieldError($this->postJson($this->gold('tickets/'.$bought['id'].'/void'), ['reason' => 'x']), 'reason');

        $voided = $this->postJson($this->gold('tickets/'.$bought['id'].'/void'), [
            'reason' => 'Weighed twice: the scale was not zeroed.',
        ])->assertOk()->json('data.ticket');

        $this->assertSame(GoldTicket::STATUS_VOID, $voided['status']);
        $this->assertSame(0, $this->getJson($this->gold('stock'))->assertOk()->json('data.on_hand.weight_ug'));
        $this->assertNull(Lot::query()->find($lotId));

        // The weight is cancelled by a movement of its own, not by editing the first.
        $this->assertSame(2, StockMovement::query()->where('workspace_id', $workspace->id)->count());
        $this->assertSame(0, (int) StockMovement::query()->where('workspace_id', $workspace->id)->stock()->sum('weight_ug'));

        // The Books convention holds here as everywhere else: the mistaken journal is
        // marked void so it stops counting, and an opposite one is posted beside it.
        // Nothing is deleted, because a counter's mistake is still a day's record.
        $original = Journal::query()->findOrFail($voided['journal_id']);
        $this->assertSame(Journal::STATUS_VOID, $original->status);

        $reversal = Journal::query()->where('workspace_id', $workspace->id)
            ->where('reverses_journal_id', $original->id)
            ->sole();

        $this->assertTrue($reversal->isPosted());
        $this->assertTrue($reversal->isBalanced());

        // Both together leave the shop exactly where it started: nothing owed, nothing held.
        $nets = collect([$original, $reversal])
            ->reduce(static fn (array $carry, Journal $journal): array => [
                'debit' => $carry['debit'] + $journal->totals()['debit'],
                'credit' => $carry['credit'] + $journal->totals()['credit'],
            ], ['debit' => 0, 'credit' => 0]);

        $this->assertSame($nets['debit'], $nets['credit']);
    }

    public function test_the_book_is_answered_only_to_the_workspace_and_the_seat_that_asked(): void
    {
        [$workspace, $owner] = $this->shop();
        Sanctum::actingAs($owner);
        $this->publishRates();

        $lot = $this->buyLot('Pendants', '1.0000');

        [, $neighbour] = $this->workspace('Yangon Gold Mart');
        Sanctum::actingAs($neighbour);
        $this->publishRates();

        $this->getJson($this->gold('lots/'.$lot['id']))->assertNotFound();
        $this->postJson($this->gold('tickets'), [
            'kind' => 'sell',
            'lines' => [['lot_id' => $lot['id']]],
        ])->assertUnprocessable();
        $this->assertSame(0, $this->getJson($this->gold('stock'))->assertOk()->json('data.on_hand.lots'));

        // A viewer reads the shelf; an agent weighs gold; only a manager reverses it.
        $viewer = $this->seat($workspace, SuiteMember::ROLE_VIEWER);
        Sanctum::actingAs($viewer->user);
        $this->getJson($this->gold(''))->assertOk();
        $this->postJson($this->gold('tickets'), ['kind' => 'buy', 'lines' => [['quantity' => '1', 'fineness' => 1000]]])->assertForbidden();

        $agent = $this->seat($workspace, SuiteMember::ROLE_AGENT);
        Sanctum::actingAs($agent->user);
        $this->postJson($this->gold('tickets'), ['kind' => 'buy', 'lines' => [['quantity' => '1', 'fineness' => 1000]]])->assertCreated();
        $this->postJson($this->gold('branches'), ['name' => 'Rangoon Street', 'code' => 'RS'])->assertForbidden();

        $manager = $this->seat($workspace, SuiteMember::ROLE_MANAGER);
        Sanctum::actingAs($manager->user);
        $this->postJson($this->gold('branches'), ['name' => 'Rangoon Street', 'code' => 'RS'])->assertCreated();
    }

    public function test_a_weight_survives_the_ladder_it_was_typed_on(): void
    {
        $units = GoldUnits::units([]);

        $this->assertSame(16_329_300, GoldUnits::toMicrograms($units, 'kyattha', '1.0000'));
        $this->assertSame(1_020_580, GoldUnits::toMicrograms($units, 'petha', '1'));
        $this->assertSame(1_632_930_000, GoldUnits::toMicrograms($units, 'peittha', '1'));
        // Sixteen petha lands twenty micrograms under a kyattha, and that is the
        // trade's own rounding, not a bug the app introduces.
        $this->assertSame(16_329_280, GoldUnits::toMicrograms($units, 'petha', '16'));
        $this->assertSame(100 * self::KYATTHA, GoldUnits::toMicrograms($units, 'peittha', '1'));

        $this->assertSame(1.0, GoldUnits::quantity($units, 'kyattha', 16_329_300));
        $this->assertSame(15_757_775, GoldUnits::fineWeight(16_329_300, 965));
        $this->assertSame(1_000_000, GoldUnits::value(16_329_300, 1000, 1_000_000, 1000));
        // A 22-carat chain reads the same against a 24-carat card at a thousand
        // and a 22-carat card at nine hundred and sixty-five.
        $this->assertSame(965_000, GoldUnits::value(16_329_300, 965, 1_000_000, 1000));
        $this->assertSame(
            GoldUnits::value(16_329_300, 965, 1_000_000, 1000),
            GoldUnits::value(16_329_300, 965, 965_000, 965),
        );
        $this->assertSame(11_250, GoldUnits::interest(750_000, 300, 15));
        $this->assertSame(750_000, GoldUnits::percentOf(1_000_000, 75));

        // A shop that weighs its own way is allowed to say so.
        $restated = GoldUnits::units(['units' => ['kyattha' => 16_000_000]]);
        $this->assertSame(16_000_000, $restated['kyattha']['ug']);
        $this->assertSame(32_000_000, GoldUnits::toMicrograms($restated, 'kyattha', '2'));
        $this->assertSame(16_329_300, GoldUnits::units([])['kyattha']['ug']);
    }

    /**
     * The whole shop in one call, so a screen never has to add up a ledger itself.
     */
    public function test_the_counter_screen_arrives_with_the_shelf_the_card_and_the_arguments(): void
    {
        [$workspace, $owner] = $this->shop();
        Sanctum::actingAs($owner);
        $this->publishRates();
        $this->buyLot('Bracelet', '1.0000');

        $screen = $this->getJson($this->gold(''))->assertOk()->json('data');

        $this->assertSame($workspace->currencyCode(), $screen['snapshot']['currency']);
        $this->assertSame(self::KYATTHA, $screen['snapshot']['stock']['weight_ug']);
        $this->assertSame(0, $screen['snapshot']['reconcile']);
        $this->assertCount(1, $screen['recent']);
        $this->assertCount(1, $screen['branches']);
        $this->assertSame(75, $screen['terms']['pawn_advance_pct']);
        $this->assertContains('kyattha', array_column($screen['units'], 'key'));
        $this->assertSame([], $screen['out_of_step']);
        $this->assertSame([], $screen['overdue']);
        $this->assertSame(1_200_000, $screen['card']['sell']['rows'][0]['sell']['price_per_kyattha']);
    }

    /**
     * The desk's Lists row hands a saved view back to the ticket book, so the
     * view has to narrow the rows and lead their order — a list that only looks
     * saved is a list a counter stops trusting the second time it is opened.
     */
    public function test_a_saved_list_narrows_and_orders_the_ticket_book(): void
    {
        [, $owner] = $this->shop();
        Sanctum::actingAs($owner);
        $this->publishRates();

        $lot = $this->buyLot('Suspended necklace', '1.0000');

        $this->postJson($this->gold('tickets'), [
            'kind' => 'sell',
            'payment_method' => 'cash',
            'lines' => [['lot_id' => $lot['id'], 'quantity' => '0.5000']],
        ])->assertCreated();

        $buys = $this->postJson('/api/v1/suite/views', [
            'subject' => 'gold_ticket',
            'name' => 'Only what came in',
            'filters' => [['field' => 'kind', 'op' => 'eq', 'value' => 'buy']],
        ])->assertCreated()->json('data.view.id');

        $listed = $this->getJson($this->gold('tickets?view='.$buys))->assertOk()->json('data');

        $this->assertSame(['buy'], array_column($listed, 'kind'));

        $byNumber = $this->postJson('/api/v1/suite/views', [
            'subject' => 'gold_ticket',
            'name' => 'Oldest slip first',
            'sort_by' => 'number',
            'sort_dir' => 'asc',
        ])->assertCreated()->json('data.view.id');

        $ordered = $this->getJson($this->gold('tickets?view='.$byNumber))->assertOk()->json('data');

        // Without the view the counter's own habit answers: newest slip first.
        $this->assertSame(['GT-0001', 'GT-0002'], array_column($ordered, 'number'));
        $this->assertSame(
            ['GT-0002', 'GT-0001'],
            array_column($this->getJson($this->gold('tickets'))->assertOk()->json('data'), 'number'),
        );
    }

    public function test_a_pledge_can_be_renewed_but_not_overpaid_or_settled_after_it_closes(): void
    {
        [$workspace, $owner] = $this->shop();
        Sanctum::actingAs($owner);
        $this->publishRates();
        $party = $this->party('Daw Hla');

        $pawn = $this->postJson($this->gold('pawns'), [
            'party_id' => $party,
            'description' => 'Gold chain',
            'fineness' => 1000,
            'quantity' => '1.0000',
            'term_days' => 30,
        ])->assertCreated()->json('data.pawn');

        $this->assertFieldError($this->postJson($this->gold('pawns/'.$pawn['id'].'/payments'), [
            'kind' => 'bribe',
            'amount' => 1000,
        ]), 'kind');

        $this->assertFieldError($this->postJson($this->gold('pawns/'.$pawn['id'].'/payments'), [
            'kind' => 'principal',
            'amount' => 800_000,
        ]), 'amount');

        $this->assertFieldError($this->postJson($this->gold('pawns/'.$pawn['id'].'/payments'), [
            'kind' => 'interest',
            'amount' => 0,
        ]), 'amount');

        // Half the principal back shortens what is owed without closing the loan.
        $this->postJson($this->gold('pawns/'.$pawn['id'].'/payments'), [
            'kind' => 'principal',
            'amount' => 250_000,
        ])->assertCreated();

        $renewed = $this->postJson($this->gold('pawns/'.$pawn['id'].'/extend'), [
            'term_days' => 15,
            'renewal_fee' => 10_000,
            'occurred_on' => now()->toDateString(),
        ])->assertOk()->json('data.pawn');

        $this->assertSame(Pawn::STATUS_EXTENDED, $renewed['status']);
        $this->assertSame(1, $renewed['extensions']);
        $this->assertSame(now()->addDays(15)->toDateString(), $renewed['due_on']);
        $this->assertSame(500_000, $renewed['principal_outstanding']);

        $paymentKinds = collect($renewed['payments'])->pluck('kind')->all();
        $this->assertContains(PawnPayment::KIND_PRINCIPAL, $paymentKinds);
        $this->assertContains(PawnPayment::KIND_RENEWAL_FEE, $paymentKinds);

        $redeemed = $this->postJson($this->gold('pawns/'.$pawn['id'].'/redeem'), [
            'occurred_on' => now()->addDays(15)->toDateString(),
        ])->assertOk()->json('data.pawn');

        $this->assertSame(Pawn::STATUS_REDEEMED, $redeemed['status']);
        $this->assertSame(0, $redeemed['principal_outstanding']);
        $this->assertSame(7_500, $redeemed['interest_repaid'], '15 days on 500000 at 300 bps is 7500');

        $this->assertFieldError($this->postJson($this->gold('pawns/'.$pawn['id'].'/payments'), [
            'kind' => 'principal',
            'amount' => 1,
        ]), 'pawn');
        $this->assertFieldError($this->postJson($this->gold('pawns/'.$pawn['id'].'/extend'), [
            'term_days' => 10,
        ]), 'pawn');
        $this->assertSame([], $this->getJson($this->gold('stock/reconcile'))->assertOk()->json('data'));
    }

    private function publishRates(\DateTimeInterface|string|null $on = null): void
    {
        $date = $on instanceof \DateTimeInterface ? $on->format('Y-m-d') : (string) $on;

        foreach ([['buy', 1_000_000, 0], ['sell', 1_200_000, 100_000]] as [$kind, $price, $making]) {
            $lines = [];

            foreach ([1000, 965, 917, 750] as $fineness) {
                $lines[] = [
                    'fineness' => $fineness,
                    'price_per_kyattha' => (int) round($price * $fineness / 1000),
                    'making_charge_per_kyattha' => $making,
                ];
            }

            $this->postJson($this->gold('rates/'.$kind), [
                'effective_on' => $date === '' ? null : $date,
                'lines' => $lines,
            ])->assertCreated();
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function buyLot(string $label, string $quantity, ?int $branchId = null): array
    {
        $ticket = $this->postJson($this->gold('tickets'), [
            'kind' => 'buy',
            'branch_id' => $branchId,
            'lines' => [['label' => $label, 'quantity' => $quantity, 'fineness' => 1000]],
        ])->assertCreated()->json('data.ticket');

        return $ticket['lines'][0]['lot'];
    }

    private function party(string $name): int
    {
        return (int) $this->postJson($this->books('parties'), [
            'kind' => 'customer',
            'name' => $name,
        ])->assertCreated()->json('data.party.id');
    }

    private function books(string $path = ''): string
    {
        return '/api/v1/suite/accounting'.($path === '' ? '' : '/'.$path);
    }

    private function gold(string $path = ''): string
    {
        return '/api/v1/suite/gold-pos'.($path === '' ? '' : '/'.$path);
    }

    /**
     * A second shop, on its own seat, with nothing in common with the first.
     *
     * @return array{0: SuiteWorkspace, 1: User}
     */
    private function workspace(string $name): array
    {
        $owner = $this->seatUser($name);

        $workspace = SuiteWorkspace::query()->create([
            'name' => $name,
            'slug' => str($name)->slug().'-'.uniqid(),
            'category' => 'retail',
            'owner_id' => $owner->id,
        ]);

        SuiteMember::query()->create([
            'workspace_id' => $workspace->id,
            'user_id' => $owner->id,
            'role' => SuiteMember::ROLE_OWNER,
            'status' => SuiteMember::STATUS_ACTIVE,
        ]);

        return [$workspace->fresh(), $owner];
    }

    private function seatUser(string $name): User
    {
        return User::factory()->create([
            'phone' => '0978'.random_int(1000000, 9999999),
            'username' => str($name)->slug().'-'.uniqid(),
        ]);
    }

    /**
     * @return array{0: SuiteWorkspace, 1: User}
     */
    private function shop(): array
    {
        return $this->workspace('Teak Town Gold');
    }

    private function seat(SuiteWorkspace $workspace, string $role): SuiteMember
    {
        return SuiteMember::query()->create([
            'workspace_id' => $workspace->id,
            'user_id' => $this->seatUser($role)->id,
            'role' => $role,
            'status' => SuiteMember::STATUS_ACTIVE,
        ]);
    }

    /**
     * Thrown ValidationExceptions land under error.details.<field>.
     */
    private function assertFieldError(TestResponse $response, string $field): void
    {
        $response->assertUnprocessable();
        $this->assertArrayHasKey($field, (array) $response->json('error.details'));
    }
}
