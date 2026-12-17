<?php

namespace Tests\Feature;

use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\BankTransaction;
use App\Modules\Accounting\Models\Document;
use App\Modules\Accounting\Models\Journal;
use App\Modules\Accounting\Models\Payment;
use App\Modules\Accounting\Services\ChartOfAccounts;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Books, seen the way a merchant sees it: every number must come from a posting,
 * every posting must balance, and the wallet may feed the ledger but never owns it.
 *
 * The fixture workspace opts into ATT, so a total can be read straight off a journal.
 */
class SuiteAccountingTest extends TestCase
{
    use RefreshDatabase;

    private const TABLE_PRICE = 15000;

    private const CHAIR_PRICE = 2500;

    public function test_opening_books_seeds_the_chart_and_shows_the_dashboard(): void
    {
        [$workspace, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $home = $this->getJson($this->books())->assertOk();

        $home->assertJsonPath('data.workspace.name', 'First Co');
        $home->assertJsonPath('data.workspace.currency', 'ATT');
        $home->assertJsonPath('data.settings.invoice_terms_days', 14);
        $home->assertJsonPath('data.accounts', count(ChartOfAccounts::TEMPLATE));
        $home->assertJsonPath('data.dashboard.health.chart_seeded', count(ChartOfAccounts::TEMPLATE));
        $home->assertJsonPath('data.dashboard.health.unbalanced_journals', 0);

        $this->assertSame(count(ChartOfAccounts::TEMPLATE), Account::query()->where('workspace_id', $workspace->id)->count());
        $this->assertDatabaseHas('accounting_accounts', [
            'workspace_id' => $workspace->id,
            'code' => ChartOfAccounts::REVENUE,
            'is_system' => true,
        ], 'business');
    }

    public function test_an_agent_books_a_sale_but_only_a_manager_touches_the_chart(): void
    {
        [$workspace, $owner] = $this->workspace();

        Sanctum::actingAs($this->seat($workspace, SuiteMember::ROLE_VIEWER)->user);

        $this->getJson($this->books())->assertOk();
        $this->getJson($this->books('accounts'))->assertOk();
        $this->postJson($this->books('parties'), ['kind' => 'customer', 'name' => 'Night Market'])->assertForbidden();

        $agent = $this->seat($workspace, SuiteMember::ROLE_AGENT);

        Sanctum::actingAs($agent->user);

        $this->postJson($this->books('parties'), ['kind' => 'customer', 'name' => 'Night Market'])->assertCreated();
        $this->postJson($this->books('accounts'), ['code' => '6100', 'name' => 'Freight', 'type' => 'expense'])->assertForbidden();
        $this->postJson($this->books('mark-overdue'))->assertForbidden();

        Sanctum::actingAs($this->seat($workspace, SuiteMember::ROLE_MANAGER)->user);

        $created = $this->postJson($this->books('accounts'), [
            'code' => '6100',
            'name' => 'Freight',
            'type' => 'expense',
        ])->assertCreated()->json('data.account');

        $this->assertSame(Account::DEBIT, $created['normal_balance']);
        $this->postJson($this->books('mark-overdue'))->assertOk();

        // Even a manager may not re-code a seeded account: documents post against it.
        $chart = $this->chart();

        $this->patchJson($this->books('accounts/'.$chart[ChartOfAccounts::REVENUE]), [
            'name' => 'Renamed revenue',
        ])->assertStatus(422);

        Sanctum::actingAs($owner);

        $this->patchJson($this->books('accounts/'.$created['id']), ['name' => 'Courier freight'])
            ->assertOk()
            ->assertJsonPath('data.account.name', 'Courier freight');
    }

    public function test_a_contact_opening_balance_is_a_real_posting(): void
    {
        [, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $partyId = $this->customer('Golden Valley', ['opening_balance' => 5000, 'terms_days' => 30]);

        $this->assertDatabaseHas('accounting_journals', [
            'source' => Journal::SOURCE_OPENING,
            'source_key' => 'party-'.$partyId,
            'status' => Journal::STATUS_POSTED,
        ], 'business');

        $trial = $this->getJson($this->books('reports/trial-balance'))->assertOk()->json('data');

        $this->assertTrue($trial['balanced']);
        $this->assertSame(
            5000,
            collect($trial['rows'])->firstWhere('code', ChartOfAccounts::RECEIVABLE)['signed'],
        );
    }

    public function test_an_invoice_posts_receivable_revenue_and_tax_when_issued(): void
    {
        [, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $taxRateId = $this->taxRate('Sales 5%', 5);
        $document = $this->document(Document::KIND_INVOICE, $this->customer('Golden Valley'), $this->chairsAndTables($taxRateId));

        $this->assertSame(40000, $document['subtotal']);
        $this->assertSame(500, $document['tax_total']);
        $this->assertSame(40500, $document['grand_total']);
        $this->assertSame(Document::STATUS_ISSUED, $document['status']);
        $this->assertSame(40500, $document['balance']);
        $this->assertSame('in', $document['direction']);
        $this->assertNotNull($document['journal_id']);

        $lines = $this->journalLines((int) $document['journal_id']);

        $this->assertSame(40500, $lines[ChartOfAccounts::RECEIVABLE]['debit']);
        $this->assertSame(40000, $lines[ChartOfAccounts::REVENUE]['credit']);
        $this->assertSame(500, $lines[ChartOfAccounts::TAX_PAYABLE]['credit']);
    }

    public function test_a_draft_waits_outside_the_ledger_until_it_is_issued(): void
    {
        [, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $partyId = $this->customer('Golden Valley');

        $draft = $this->document(Document::KIND_INVOICE, $partyId, [
            ['description' => 'Teak dining table', 'quantity' => 1, 'unit_price' => self::TABLE_PRICE],
        ], [], false);

        $this->assertSame(Document::STATUS_DRAFT, $draft['status']);
        $this->assertNull($draft['journal_id']);
        $this->assertDatabaseCount('accounting_journals', 0, 'business');

        // A draft is still editable, and its totals follow the lines.
        $edited = $this->patchJson($this->books('documents/'.$draft['id']), [
            'items' => [
                ['description' => 'Teak dining table', 'quantity' => 3, 'unit_price' => self::TABLE_PRICE],
            ],
        ])->assertOk()->json('data.document');

        $this->assertSame(45000, $edited['subtotal']);

        $this->postJson($this->books('documents/'.$draft['id']).'/issue')
            ->assertOk()
            ->assertJsonPath('data.document.status', Document::STATUS_ISSUED);

        $this->assertDatabaseHas('accounting_journals', [
            'source' => Journal::SOURCE_INVOICE,
            'source_key' => (string) $draft['id'],
        ], 'business');

        $this->assertFieldError(
            $this->patchJson($this->books('documents/'.$draft['id']), ['notes' => 'an afterthought']),
            'document',
        );
    }

    public function test_a_payment_settles_an_invoice_and_spare_money_is_held_as_credit(): void
    {
        [, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $partyId = $this->customer('Golden Valley');
        $document = $this->document(Document::KIND_INVOICE, $partyId, $this->chairsAndTables($this->taxRate('Sales 5%', 5)));

        $payment = $this->postJson($this->books('payments'), [
            'kind' => Payment::KIND_RECEIPT,
            'party_id' => $partyId,
            'amount' => 20000,
            'method' => 'cash',
            'allocations' => [['document_id' => $document['id']]],
        ])->assertCreated()->json('data.payment');

        $this->assertSame(20000, $payment['allocated']);
        $this->assertSame($document['id'], $payment['documents'][0]['document_id']);

        $after = $this->getJson($this->books('documents/'.$document['id']))->assertOk()->json('data.document');

        $this->assertSame(Document::STATUS_PARTIAL, $after['status']);
        $this->assertSame(20000, $after['amount_paid']);
        $this->assertSame(20500, $after['balance']);

        // Overpaying is not an error: the extra is money we hold for them.
        $this->postJson($this->books('payments'), [
            'kind' => Payment::KIND_RECEIPT,
            'party_id' => $partyId,
            'amount' => 30000,
            'method' => 'cash',
        ])->assertCreated();

        $party = $this->getJson($this->books('parties/'.$partyId))->assertOk()->json('data.party');

        $this->assertSame(30000, $party['credit_held']);
        $this->assertSame(20500, $party['receivable']);
        $this->assertSame(50000, $this->accountBalance(ChartOfAccounts::CASH));

        $trial = $this->getJson($this->books('reports/trial-balance'))->assertOk()->json('data');

        $this->assertTrue($trial['balanced']);
    }

    public function test_a_refund_cannot_exceed_the_credit_held_for_a_contact(): void
    {
        [, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $partyId = $this->customer('Golden Valley');

        $this->postJson($this->books('payments'), [
            'kind' => Payment::KIND_RECEIPT,
            'party_id' => $partyId,
            'amount' => 30000,
            'method' => 'cash',
        ])->assertCreated();

        $this->assertFieldError(
            $this->postJson($this->books('payments'), [
                'kind' => Payment::KIND_REFUND,
                'party_id' => $partyId,
                'amount' => 40000,
                'method' => 'cash',
            ]),
            'amount',
        );

        $this->postJson($this->books('payments'), [
            'kind' => Payment::KIND_REFUND,
            'party_id' => $partyId,
            'amount' => 10000,
            'method' => 'cash',
        ])->assertCreated();

        $this->assertSame(20000, $this->getJson($this->books('parties/'.$partyId))->json('data.party.credit_held'));
    }

    public function test_voiding_a_payment_puts_the_invoice_back_as_owed(): void
    {
        [, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $partyId = $this->customer('Golden Valley');
        $document = $this->document(Document::KIND_INVOICE, $partyId, $this->chairsAndTables($this->taxRate('Sales 5%', 5)));

        $payment = $this->postJson($this->books('payments'), [
            'kind' => Payment::KIND_RECEIPT,
            'party_id' => $partyId,
            'amount' => $document['grand_total'],
            'method' => 'cash',
            'allocations' => [['document_id' => $document['id']]],
        ])->assertCreated()->json('data.payment');

        $this->assertSame(Document::STATUS_PAID, $this->getJson($this->books('documents/'.$document['id']))->json('data.document.status'));

        $this->postJson($this->books('payments/'.$payment['id']).'/void')
            ->assertOk()
            ->assertJsonPath('data.payment.status', Payment::STATUS_VOID);

        $after = $this->getJson($this->books('documents/'.$document['id']))->assertOk()->json('data.document');

        $this->assertSame(0, $after['amount_paid']);
        $this->assertSame(40500, $after['balance']);
        $this->assertSame(Document::STATUS_ISSUED, $after['status']);
        $this->assertSame(0, $this->accountBalance(ChartOfAccounts::CASH));
    }

    public function test_a_credit_note_reduces_what_is_owed_without_losing_the_invoice(): void
    {
        [, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $partyId = $this->customer('Golden Valley');
        $document = $this->document(Document::KIND_INVOICE, $partyId, $this->chairsAndTables($this->taxRate('Sales 5%', 5)));

        $note = $this->postJson($this->books('documents/'.$document['id']).'/note', [
            'amount' => 5000,
            'notes' => 'One chair returned',
        ])->assertCreated()->json('data');

        $this->assertSame(Document::KIND_CREDIT_NOTE, $note['document']['kind']);
        $this->assertSame($document['id'], $note['document']['reverses_document_id']);
        $this->assertSame(5000, $note['document']['grand_total']);
        $this->assertSame(35500, $note['original']['balance']);
        $this->assertSame(Document::STATUS_PARTIAL, $note['original']['status']);

        // The note reduces revenue rather than being paid, and the books still agree.
        $lines = $this->journalLines((int) $note['document']['journal_id']);

        $this->assertSame(5000, $lines[ChartOfAccounts::RETURNS]['debit']);
        $this->assertSame(5000, $lines[ChartOfAccounts::RECEIVABLE]['credit']);

        $this->assertTrue($this->getJson($this->books('reports/trial-balance'))->json('data.balanced'));
        $this->assertTrue($this->getJson($this->books('reports/balance-sheet'))->json('data.balanced'));

        // A return subtracts from what the shop earned; it is not a second sale.
        $profit = $this->getJson($this->books('reports/profit-and-loss'))->assertOk()->json('data');

        $this->assertSame(35000, $profit['income_total']);
        $this->assertSame(35000, $profit['net']);
    }

    public function test_a_part_paid_invoice_is_credited_rather_than_voided(): void
    {
        [, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $partyId = $this->customer('Golden Valley');
        $document = $this->document(Document::KIND_INVOICE, $partyId, $this->chairsAndTables());

        $this->postJson($this->books('payments'), [
            'kind' => Payment::KIND_RECEIPT,
            'party_id' => $partyId,
            'amount' => 10000,
            'method' => 'cash',
            'allocations' => [['document_id' => $document['id']]],
        ])->assertCreated();

        $this->assertFieldError($this->postJson($this->books('documents/'.$document['id']).'/void'), 'document');

        // Nothing paid yet, so withdrawing the document is honest: the journal is
        // reversed, never deleted.
        $other = $this->document(Document::KIND_INVOICE, $partyId, $this->chairsAndTables());

        $voided = $this->postJson($this->books('documents/'.$other['id']).'/void')
            ->assertOk()
            ->assertJsonPath('data.document.status', Document::STATUS_VOID)
            ->json('data.document');

        $this->assertSame(0, $voided['balance']);

        $reversal = Journal::query()->where('reverses_journal_id', $voided['journal_id'])->sole();

        $this->assertSame(Journal::STATUS_POSTED, $reversal->status);
        $this->assertTrue($this->getJson($this->books('reports/trial-balance'))->json('data.balanced'));

        // The void took the second invoice out of the books once, not twice: the
        // written reversal is the record of the undo, not another movement.
        $this->assertSame(30000, $this->getJson($this->books())->json('data.dashboard.receivable'));
    }

    public function test_a_taxed_bill_lands_in_its_expense_account_and_balances(): void
    {
        [, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $chart = $this->chart();
        $taxRateId = $this->taxRate('Purchase 5%', 5, 'purchases');

        $bill = $this->document(Document::KIND_BILL, $this->vendor('Papyrus Print'), [[
            'description' => 'Newsprint reams',
            'quantity' => 1,
            'unit_price' => 80000,
            'tax_rate_id' => $taxRateId,
            'expense_account_id' => $chart[ChartOfAccounts::RENT],
        ]]);

        $this->assertSame(80000, $bill['subtotal']);
        $this->assertSame(4000, $bill['tax_total']);
        $this->assertSame(84000, $bill['grand_total']);
        $this->assertSame('out', $bill['direction']);

        $lines = $this->journalLines((int) $bill['journal_id']);

        $this->assertSame(80000, $lines[ChartOfAccounts::RENT]['debit']);
        $this->assertSame(4000, $lines[ChartOfAccounts::TAX_PAYABLE]['debit']);
        $this->assertSame(84000, $lines[ChartOfAccounts::PAYABLE]['credit']);

        $profit = $this->getJson($this->books('reports/profit-and-loss'))->assertOk()->json('data');

        $this->assertSame(80000, $profit['expense_total']);
        $this->assertSame(-80000, $profit['net']);

        // A bill line may not point at another merchant's chart.
        $this->assertFieldError(
            $this->postJson($this->books('documents'), [
                'kind' => Document::KIND_BILL,
                'party_id' => $bill['party']['id'],
                'items' => [[
                    'description' => 'Stolen code',
                    'unit_price' => 100,
                    'expense_account_id' => 999999,
                ]],
            ]),
            'items',
        );
    }

    public function test_an_estimate_becomes_an_invoice_only_after_the_customer_says_yes(): void
    {
        [, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $partyId = $this->customer('Golden Valley');
        $taxRateId = $this->taxRate('Sales 5%', 5);

        $estimate = $this->document(Document::KIND_ESTIMATE, $partyId, $this->chairsAndTables($taxRateId), [], false);

        $sent = $this->postJson($this->books('documents/'.$estimate['id']).'/issue')
            ->assertOk()
            ->assertJsonPath('data.document.status', Document::STATUS_SENT)
            ->json('data.document');

        // An estimate is a promise, not a sale: nothing reaches the ledger.
        $this->assertNull($sent['journal_id']);
        $this->assertDatabaseCount('accounting_journals', 0, 'business');

        $this->assertFieldError($this->postJson($this->books('documents/'.$estimate['id']).'/convert'), 'document');

        $this->postJson($this->books('documents/'.$estimate['id']).'/reject')
            ->assertOk()
            ->assertJsonPath('data.document.status', Document::STATUS_REJECTED);

        $this->postJson($this->books('documents/'.$estimate['id']).'/accept')
            ->assertOk()
            ->assertJsonPath('data.document.status', Document::STATUS_ACCEPTED);

        $invoice = $this->postJson($this->books('documents/'.$estimate['id']).'/convert')
            ->assertCreated()
            ->json('data.document');

        $this->assertSame(Document::KIND_INVOICE, $invoice['kind']);
        $this->assertSame(Document::STATUS_ISSUED, $invoice['status']);
        $this->assertSame(40500, $invoice['grand_total']);
        $this->assertSame($estimate['number'], $invoice['reference']);
        $this->assertNotNull($invoice['journal_id']);

        // Only an estimate can be answered.
        $this->assertFieldError($this->postJson($this->books('documents/'.$invoice['id']).'/accept'), 'document');
    }

    public function test_the_wallet_feed_is_mirrored_once_however_many_times_books_syncs(): void
    {
        [$workspace, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $this->postJson($this->books('bank-accounts'), [
            'name' => 'Atutu Wallet',
            'kind' => 'wallet',
            'wallet_user_id' => $owner->id,
        ])->assertCreated();

        app(WalletService::class)->credit($owner, 40000, WalletTransaction::REASON_VENDOR_SALE);
        app(WalletService::class)->debit($owner, 2000, WalletTransaction::REASON_PLATFORM_FEE);

        $this->postJson($this->books('sync'))
            ->assertOk()
            ->assertJsonPath('data.posted', 2);

        $this->postJson($this->books('sync'))
            ->assertOk()
            ->assertJsonPath('data.posted', 0);

        $this->assertSame(2, Journal::query()
            ->where('workspace_id', $workspace->id)
            ->where('source', Journal::SOURCE_WALLET)
            ->count());

        // Sales credit revenue; the platform's cut is an expense against the wallet.
        $this->assertSame(38000, $this->accountBalance(ChartOfAccounts::WALLET));
        $this->assertSame(40000, $this->signedTotal(ChartOfAccounts::REVENUE, 'credit'));
        $this->assertSame(2000, $this->signedTotal(ChartOfAccounts::PLATFORM_FEES, 'debit'));

        $walletProfit = $this->getJson($this->books('reports/profit-and-loss'))->json('data');
        $this->assertSame(38000, $walletProfit['net']);

        // The same movements land as feed rows, and a second sync cannot double them.
        $this->assertSame(2, BankTransaction::query()->where('source', BankTransaction::SOURCE_WALLET)->count());

        $this->postJson($this->books('sync'))->assertOk();

        $this->assertSame(2, BankTransaction::query()->where('source', BankTransaction::SOURCE_WALLET)->count());
    }

    public function test_a_wallet_movement_books_cannot_explain_lands_in_suspense(): void
    {
        [$workspace, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        app(WalletService::class)->credit($owner, 5000, WalletTransaction::REASON_RED_PACKET_IN);
        app(WalletService::class)->credit($owner, 700, WalletTransaction::REASON_ADJUSTMENT);

        $this->postJson($this->books('sync'))
            ->assertOk()
            ->assertJsonPath('data.posted', 1)
            ->assertJsonPath('data.skipped', 1);

        $trial = $this->getJson($this->books('reports/trial-balance'))->assertOk()->json('data');

        $this->assertTrue($trial['balanced']);
        $this->assertSame(
            5000,
            collect($trial['rows'])->firstWhere('code', ChartOfAccounts::SUSPENSE)['credit'],
        );

        $this->getJson($this->books())
            ->assertOk()
            ->assertJsonPath('data.dashboard.suspense', 5000);

        // A hand-made adjustment is the platform correcting a balance, not trade.
        $this->assertSame(0, Journal::query()
            ->where('workspace_id', $workspace->id)
            ->where('source', Journal::SOURCE_WALLET)
            ->where('memo', 'like', '%adjustment%')
            ->count());
    }

    public function test_a_statement_row_is_matched_to_the_invoice_it_pays(): void
    {
        [$workspace, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $partyId = $this->customer('Golden Valley');
        $document = $this->document(Document::KIND_INVOICE, $partyId, $this->chairsAndTables($this->taxRate('Sales 5%', 5)));

        $account = $this->postJson($this->books('bank-accounts'), [
            'name' => 'CB Bank',
            'kind' => 'bank',
            'bank_name' => 'Cooperative Bank',
            'account_number' => '01234567890',
        ])->assertCreated()->json('data.bank_account');

        $rows = [[
            'occurred_on' => now()->toDateString(),
            'description' => 'Customer transfer',
            'external_id' => 'TX-1',
            'amount' => 40500,
        ]];

        $import = $this->postJson($this->books('bank-accounts/'.$account['id']).'/import', ['rows' => $rows])
            ->assertOk()
            ->json('data');

        $this->assertSame(1, $import['imported']);
        $this->assertSame(0, $import['skipped']);

        // The same statement pushed twice must not book the money twice.
        $this->postJson($this->books('bank-accounts/'.$account['id']).'/import', ['rows' => $rows])
            ->assertOk()
            ->assertJsonPath('data.skipped', 1);

        $feed = $this->getJson($this->books('bank-transactions'))->assertOk()->json('data');

        $this->assertCount(1, $feed);
        $this->assertSame(BankTransaction::STATUS_UNCLEARED, $feed[0]['status']);

        $matched = $this->postJson($this->books('bank-transactions/'.$feed[0]['id']).'/match', [
            'mode' => 'document',
            'document_id' => $document['id'],
        ])->assertOk()->json('data');

        $this->assertSame(BankTransaction::STATUS_MATCHED, $matched['row']['status']);
        $this->assertSame(Payment::KIND_RECEIPT, $matched['payment']['kind']);
        $this->assertSame(40500, $matched['payment']['amount']);

        $this->assertSame(40500, $this->getJson($this->books('documents/'.$document['id']))->json('data.document.amount_paid'));

        $this->postJson($this->books('bank-accounts/'.$account['id']).'/reconcile')
            ->assertOk()
            ->assertJsonPath('data.statement_balance', 40500)
            ->assertJsonPath('data.variance', 0)
            ->assertJsonPath('data.unmatched', []);

        // A number is never echoed back whole, only the tail that identifies it.
        $listed = $this->getJson($this->books('bank-accounts'))->assertOk()->json('data.0');

        $this->assertSame('7890', $listed['account_number_tail']);
        $this->assertArrayNotHasKey('account_number', $listed);
    }

    public function test_a_manual_journal_must_balance_and_is_reversed_never_edited(): void
    {
        [$workspace, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $chart = $this->chart();

        $this->assertFieldError($this->postJson($this->books('journals'), [
            'memo' => 'Trying to move money from thin air',
            'lines' => [
                ['account_id' => $chart[ChartOfAccounts::CASH], 'debit' => 1000],
                ['account_id' => $chart[ChartOfAccounts::BANK], 'credit' => 500],
            ],
        ]), 'lines');

        $journal = $this->postJson($this->books('journals'), [
            'memo' => 'Cash drawn for the safe',
            'lines' => [
                ['account_id' => $chart[ChartOfAccounts::CASH], 'debit' => 5000],
                ['account_id' => $chart[ChartOfAccounts::BANK], 'credit' => 5000],
            ],
        ])->assertCreated()->json('data.journal');

        $this->assertTrue($journal['is_balanced']);
        $this->assertSame(5000, $journal['debit_total']);

        $reversal = $this->deleteJson($this->books('journals/'.$journal['id']))
            ->assertOk()
            ->json('data.reversal');

        $this->assertSame($journal['id'], $reversal['reverses_journal_id']);
        $this->assertSame(5000, $reversal['debit_total']);
        $this->assertTrue($reversal['is_balanced']);

        $this->assertSame(Journal::STATUS_VOID, Journal::query()->find($journal['id'])->status);
        $this->assertSame(0, $this->accountBalance(ChartOfAccounts::CASH));
        $this->assertSame(0, $this->accountBalance(ChartOfAccounts::BANK));

        // A posting that came from a document is corrected at the document.
        $document = $this->document(Document::KIND_INVOICE, $this->customer('Golden Valley'), $this->chairsAndTables());

        $this->deleteJson($this->books('journals/'.$document['journal_id']))->assertStatus(422);

        // manual + its reversal + the invoice
        $this->assertSame(3, Journal::query()->where('workspace_id', $workspace->id)->count());
    }

    public function test_the_reports_always_agree(): void
    {
        [$workspace, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $chart = $this->chart();
        $taxRateId = $this->taxRate('Sales 5%', 5);

        $customer = $this->customer('Golden Valley');
        $invoice = $this->document(Document::KIND_INVOICE, $customer, $this->chairsAndTables($taxRateId));

        // A bill that is already a month old, so the aged report has something late.
        $this->document(Document::KIND_BILL, $this->vendor('Papyrus Print'), [[
            'description' => 'Newsprint reams',
            'quantity' => 1,
            'unit_price' => 20000,
            'expense_account_id' => $chart[ChartOfAccounts::RENT],
        ]], ['due_date' => now()->subDays(45)->toDateString()]);

        $this->postJson($this->books('payments'), [
            'kind' => Payment::KIND_RECEIPT,
            'party_id' => $customer,
            'amount' => 10000,
            'method' => 'cash',
            'allocations' => [['document_id' => $invoice['id']]],
        ])->assertCreated();

        $this->postJson($this->books('mark-overdue'))->assertOk()->assertJsonPath('data.marked', 1);

        $trial = $this->getJson($this->books('reports/trial-balance'))->assertOk()->json('data');
        $sheet = $this->getJson($this->books('reports/balance-sheet'))->assertOk()->json('data');
        $profit = $this->getJson($this->books('reports/profit-and-loss'))->assertOk()->json('data');
        $aged = $this->getJson($this->books('reports/aged'))->assertOk()->json('data');
        $flow = $this->getJson($this->books('reports/cash-flow'))->assertOk()->json('data');

        $this->assertTrue($trial['balanced']);
        $this->assertSame($trial['debit'], $trial['credit']);

        $this->assertTrue($sheet['balanced']);
        $this->assertSame(
            $sheet['asset_total'],
            $sheet['liability_total'] + $sheet['equity_total'],
        );

        $this->assertSame(40000, $profit['income_total']);
        $this->assertSame(20000, $profit['expense_total']);
        $this->assertSame(20000, $profit['net']);
        $this->assertEqualsWithDelta(50.0, $profit['margin'], 0.01);

        $this->assertSame(30500, $aged['total']);
        $this->assertSame(30500, $aged['buckets']['current']);
        $this->assertSame(0, $aged['overdue']);

        $payables = $this->getJson($this->books('reports/aged?side=payables'))->assertOk()->json('data');

        $this->assertSame(20000, $payables['total']);
        $this->assertSame(20000, $payables['buckets']['31-60']);
        $this->assertSame(20000, $payables['overdue']);
        $this->getJson($this->books('documents?status=overdue'))
            ->assertOk()
            ->assertJsonPath('data.0.direction', Document::DIRECTION_OUT);

        $this->assertSame(10000, $flow['in']);
        $this->assertSame(0, $flow['out']);
        $this->assertSame(10000, $flow['closing']);

        $dashboard = $this->getJson($this->books())->assertOk()->json('data.dashboard');

        $this->assertSame(30500, $dashboard['receivable']);
        $this->assertSame(20000, $dashboard['payable']);
        $this->assertSame(10000, $dashboard['money_held']);
        $this->assertSame(500, $dashboard['tax_due']);
        $this->assertSame(1, $dashboard['overdue_count']);
        $this->assertSame(20000, $dashboard['overdue_amount']);
        $this->assertSame(2, $dashboard['party_count']);
    }

    public function test_another_workspace_cannot_see_these_books(): void
    {
        [, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $partyId = $this->customer('Golden Valley');
        $document = $this->document(Document::KIND_INVOICE, $partyId, $this->chairsAndTables());
        $chart = $this->chart();

        $rival = User::factory()->create(['phone' => '0979555'.random_int(10000, 99999)]);
        $other = SuiteWorkspace::query()->create(['name' => 'Rival Co', 'slug' => 'rival-co', 'owner_id' => $rival->id]);
        $otherSeat = SuiteMember::query()->create([
            'workspace_id' => $other->id,
            'user_id' => $rival->id,
            'role' => SuiteMember::ROLE_OWNER,
            'status' => SuiteMember::STATUS_ACTIVE,
        ]);

        Sanctum::actingAs($otherSeat->user);

        // The rival has a chart of their own, and nothing of ours.
        $this->getJson($this->books())->assertOk()->assertJsonPath('data.dashboard.party_count', 0);

        foreach ([
            'parties/'.$partyId,
            'documents/'.$document['id'],
            'payments/1',
            'journals/'.$document['journal_id'],
        ] as $path) {
            $this->getJson($this->books($path))->assertNotFound();
        }

        $this->postJson($this->books('documents/'.$document['id']).'/void')->assertNotFound();
        $this->patchJson($this->books('parties/'.$partyId), ['name' => 'Taken'])->assertNotFound();
        $this->patchJson($this->books('accounts/'.$chart[ChartOfAccounts::REVENUE]), ['name' => 'Rewritten'])->assertNotFound();
        $this->deleteJson($this->books('journals/'.$document['journal_id']))->assertStatus(404);

        // Writing into their own books still works, so this is scoping, not a block.
        $this->postJson($this->books('parties'), ['kind' => 'customer', 'name' => 'Their Own Co'])->assertCreated();
    }

    public function test_records_that_other_records_depend_on_cannot_be_dropped(): void
    {
        [$workspace, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $taxRateId = $this->taxRate('Sales 5%', 5);
        $spareId = $this->taxRate('Retired 8%', 8);
        $partyId = $this->customer('Golden Valley');

        $this->assertFieldError(
            $this->postJson($this->books('tax-rates'), ['name' => 'Sales 5%', 'rate_percent' => 3]),
            'name',
        );

        $document = $this->document(Document::KIND_INVOICE, $partyId, $this->chairsAndTables($taxRateId));

        // The rate is used, the contact owes money, and the invoice is not a draft.
        $this->assertFieldError($this->deleteJson($this->books('tax-rates/'.$taxRateId)), 'tax_rate');
        $this->assertFieldError($this->deleteJson($this->books('parties/'.$partyId)), 'party');

        // A rate nothing points at can go.
        $this->deleteJson($this->books('tax-rates/'.$spareId))->assertOk();

        $this->assertSame($document['id'], Document::query()->where('workspace_id', $workspace->id)->sole()->id);
    }

    /**
     * The strip over the document table ages what is owed. A draft is in the list
     * and in its value, but it has no posting and so carries no balance, which is
     * why it may never reach the ageing buckets.
     */
    public function test_the_document_list_ages_what_is_still_owed(): void
    {
        [, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $partyId = $this->customer('Riverine Timber');

        $stone = static fn (int $cost): array => [['description' => 'Teak beam', 'quantity' => 1, 'unit_price' => $cost]];

        $this->document(Document::KIND_INVOICE, $partyId, $stone(10000), ['due_date' => now()->toDateString()]);
        $this->document(Document::KIND_INVOICE, $partyId, $stone(20000), ['due_date' => now()->addDays(10)->toDateString()]);
        $this->document(Document::KIND_INVOICE, $partyId, $stone(30000), ['due_date' => now()->subDays(5)->toDateString()]);
        $this->document(Document::KIND_INVOICE, $partyId, $stone(90000), ['due_date' => now()->toDateString()], false);

        $meta = $this->getJson($this->books('documents')
            .'?from='.now()->startOfMonth()->toDateString()
            .'&to='.now()->endOfMonth()->toDateString())->assertOk()->json('meta');

        $this->assertSame(['amount' => 10000, 'documents' => 1], $meta['due_today']);
        $this->assertSame(['amount' => 20000, 'documents' => 1], $meta['due_soon']);
        $this->assertSame(['amount' => 30000, 'documents' => 1], $meta['overdue']);
        $this->assertSame(60000, $meta['outstanding']);
        $this->assertSame(150000, $meta['value']);
        $this->assertSame(4, $meta['total']);
    }

    public function test_the_home_page_splits_a_debt_by_side_and_by_lateness(): void
    {
        [, $owner] = $this->workspace();
        Sanctum::actingAs($owner);

        $customer = $this->customer('Riverine Timber');
        $vendor = $this->vendor('Bagan Steel');
        $beam = static fn (int $cost): array => [['description' => 'Teak beam', 'quantity' => 1, 'unit_price' => $cost]];

        $this->document(Document::KIND_INVOICE, $customer, $beam(30000), ['due_date' => now()->subDays(9)->toDateString()]);
        $this->document(Document::KIND_INVOICE, $customer, $beam(5000), ['due_date' => now()->addDays(20)->toDateString()]);
        $this->document(Document::KIND_BILL, $vendor, $beam(12000), ['due_date' => now()->subDays(3)->toDateString()]);

        $home = $this->getJson($this->books())->assertOk()->json('data.dashboard');

        // Two cards, not one combined figure: what is late on each side of the
        // trade is what a merchant chases, and the other side is somebody else.
        $this->assertSame(2, $home['receivable_unpaid']);
        $this->assertSame(30000, $home['receivable_late']);
        $this->assertSame(1, $home['payable_unpaid']);
        $this->assertSame(12000, $home['payable_late']);
        $this->assertSame(30000 + 5000, $home['receivable']);
        $this->assertSame(12000, $home['payable']);
    }

    public function test_the_cash_line_ends_at_the_money_actually_held(): void
    {
        [, $owner] = $this->workspace();
        Sanctum::actingAs($owner);

        $home = $this->getJson($this->books())->assertOk()->json('data.dashboard');
        $series = $home['cash_series'];

        $this->assertCount(12, $series);
        $this->assertSame(now()->format('Y-m'), end($series)['month']);

        // The line is the ledger walked month by month, so its last point is the
        // money held and its first movement starts from the opening figure.
        $this->assertSame($home['money_held'], $home['cash_now']);
        $this->assertSame($home['cash_now'], end($series)['cash']);
        $this->assertSame($home['cash_opening'], $series[0]['cash'] - $series[0]['in'] + $series[0]['out']);

        foreach ($series as $index => $point) {
            if ($index === 0) {
                continue;
            }

            $this->assertSame(
                $series[$index - 1]['cash'] + $point['in'] - $point['out'],
                $point['cash'],
            );
        }
    }

    /**
     * @return array{0: SuiteWorkspace, 1: User}
     */
    private function workspace(): array
    {
        $owner = User::factory()->create([
            'phone' => '0979000'.random_int(10000, 99999),
            'username' => 'books-'.uniqid(),
        ]);

        $workspace = SuiteWorkspace::query()->create([
            'name' => 'First Co',
            'slug' => 'first-co-'.uniqid(),
            'category' => 'retail',
            'owner_id' => $owner->id,
            'currency' => 'ATT',
        ]);

        SuiteMember::query()->create([
            'workspace_id' => $workspace->id,
            'user_id' => $owner->id,
            'role' => SuiteMember::ROLE_OWNER,
            'status' => SuiteMember::STATUS_ACTIVE,
        ]);

        return [$workspace->fresh(), $owner];
    }

    private function seat(SuiteWorkspace $workspace, string $role): SuiteMember
    {
        $user = User::factory()->create([
            'phone' => '0979'.random_int(1000000, 9999999),
            'username' => 'seat-'.uniqid(),
        ]);

        return SuiteMember::query()->create([
            'workspace_id' => $workspace->id,
            'user_id' => $user->id,
            'role' => $role,
            'status' => SuiteMember::STATUS_ACTIVE,
        ]);
    }

    private function books(string $path = ''): string
    {
        return '/api/v1/suite/accounting'.($path === '' ? '' : '/'.$path);
    }

    /**
     * @return array<string, int>
     */
    private function chart(): array
    {
        return collect($this->getJson($this->books('accounts'))->assertOk()->json('data'))
            ->mapWithKeys(static fn (array $row): array => [$row['code'] => (int) $row['id']])
            ->all();
    }

    private function accountBalance(string $code): int
    {
        return (int) collect($this->getJson($this->books('accounts'))->assertOk()->json('data'))
            ->firstWhere('code', $code)['balance'];
    }

    /**
     * The side of an account that has grown, so a journal can be read without a
     * second copy of the maths.
     */
    private function signedTotal(string $code, string $side): int
    {
        $row = collect($this->getJson($this->books('accounts'))->assertOk()->json('data'))->firstWhere('code', $code);

        return (int) $row[$side.'_total'];
    }

    private function customer(string $name, array $extra = []): int
    {
        return (int) $this->postJson($this->books('parties'), array_merge([
            'kind' => 'customer',
            'name' => $name,
        ], $extra))->assertCreated()->json('data.party.id');
    }

    private function vendor(string $name): int
    {
        return (int) $this->postJson($this->books('parties'), [
            'kind' => 'vendor',
            'name' => $name,
        ])->assertCreated()->json('data.party.id');
    }

    private function taxRate(string $name, float $percent, string $appliesTo = 'sales'): int
    {
        return (int) $this->postJson($this->books('tax-rates'), [
            'name' => $name,
            'rate_percent' => $percent,
            'applies_to' => $appliesTo,
        ])->assertCreated()->json('data.tax_rate.id');
    }

    /**
     * 40,000 ATT of furniture, 5% charged on the chairs alone.
     *
     * @return list<array<string, mixed>>
     */
    private function chairsAndTables(?int $taxRateId = null): array
    {
        return [
            ['description' => 'Teak dining table', 'quantity' => 2, 'unit_price' => self::TABLE_PRICE],
            array_filter([
                'description' => 'Rattan chairs',
                'quantity' => 4,
                'unit_price' => self::CHAIR_PRICE,
                'tax_rate_id' => $taxRateId,
            ], static fn ($value): bool => $value !== null),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function document(string $kind, int $partyId, array $items, array $extra = [], bool $issue = true): array
    {
        return $this->postJson($this->books('documents'), array_merge([
            'kind' => $kind,
            'party_id' => $partyId,
            'items' => $items,
            'issue' => $issue,
        ], $extra))->assertCreated()->json('data.document');
    }

    /**
     * @return array<string, array{debit: int, credit: int}>
     */
    private function journalLines(int $journalId): array
    {
        $journal = $this->getJson($this->books('journals/'.$journalId))->assertOk()->json('data.journal');

        $this->assertSame(Journal::STATUS_POSTED, $journal['status']);

        return collect($journal['lines'])
            ->mapWithKeys(static fn (array $line): array => [
                $line['account_code'] => ['debit' => (int) $line['debit'], 'credit' => (int) $line['credit']],
            ])
            ->all();
    }

    /**
     * Thrown ValidationExceptions land under error.details.<field>; a handler
     * that returns its own 422 nests them under error.details.fields.<field>.
     */
    private function assertFieldError(TestResponse $response, string $field): void
    {
        $response->assertUnprocessable();

        $details = (array) $response->json('error.details');
        $fields = isset($details['fields']) && is_array($details['fields']) ? $details['fields'] : $details;

        $this->assertArrayHasKey($field, $fields);
    }
}
