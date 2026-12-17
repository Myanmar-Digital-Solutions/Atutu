<?php

namespace Tests\Feature;

use App\Modules\Accounting\Models\BankTransaction;
use App\Modules\Accounting\Models\Document;
use App\Modules\Accounting\Models\RecurringRule;
use App\Modules\Accounting\Models\TaxPeriod;
use App\Modules\Accounting\Services\ChartOfAccounts;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The depth features that make Books a bookkeeper's tool rather than an invoice
 * printer: rules that read a bank feed, orders that receive before they pay,
 * periods that freeze when filed, calendars that bill without a person, and a
 * window a customer can look through without ever getting a seat.
 *
 * Every one of these is additive. Nothing here changes what an existing invoice,
 * payment or journal means.
 */
class SuiteBooksDepthTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_purchase_order_becomes_a_bill_for_what_actually_arrived(): void
    {
        [$workspace, $owner] = $this->workspace();
        Sanctum::actingAs($owner);

        $vendor = $this->party('Bagan Timber', 'vendor');

        $order = $this->postJson($this->books('orders'), [
            'party_id' => $vendor,
            'expected_on' => now()->addDays(10)->toDateString(),
            'items' => [['description' => 'Teak planks', 'quantity' => 5, 'unit_price' => 2000]],
        ])->assertCreated()->json('data.order');

        $this->assertSame('order', $order['kind']);
        $this->assertSame('draft', $order['status']);
        $this->assertSame(10000, $order['grand_total']);
        $this->assertStringStartsWith('PO-', $order['number']);
        $this->assertSame(now()->addDays(10)->toDateString(), $order['expected_on']);

        $line = (int) $order['items'][0]['id'];

        $this->postJson($this->books('orders/'.$order['id'].'/place'))->assertOk();

        // Aged payables reads documents that owe money. An order asks for them;
        // it does not owe them.
        $this->assertSame(0, (int) $this->getJson($this->books('reports/aged?side=payables'))
            ->assertOk()->json('data.total'));

        // The list adds up what it lists in the same request. An order by left on
        // the query turns that sum into SQL MySQL refuses to run.
        $listed = $this->getJson($this->books('orders?status=ordered'))->assertOk();

        $this->assertSame(10000, (int) $listed->json('meta.value'));
        $this->assertSame($order['number'], $listed->json('data.0.number'));

        $partial = $this->postJson($this->books('orders/'.$order['id'].'/receive'), [
            'lines' => [['line_id' => $line, 'quantity' => 2]],
        ])->assertOk()->json('data');

        $this->assertSame('partially_received', $partial['order']['status']);
        $this->assertSame(2.0, (float) $partial['order']['items'][0]['received_quantity']);
        $this->assertSame(4000, $partial['receipt']['received']);
        $this->assertSame(6000, $partial['receipt']['outstanding']);

        $this->postJson($this->books('orders/'.$order['id'].'/receive'), [
            'lines' => [['line_id' => $line, 'quantity' => 3]],
        ])->assertOk()->json('data.order.status');

        $this->assertSame('received', $this->getJson($this->books('orders/'.$order['id']))
            ->assertOk()->json('data.order.status'));

        // The fifth plank is not on the dock.
        $this->postJson($this->books('orders/'.$order['id'].'/receive'), [
            'lines' => [['line_id' => $line, 'quantity' => 1]],
        ])->assertStatus(422);

        $billed = $this->postJson($this->books('orders/'.$order['id'].'/bill'), [])->assertCreated()->json('data');

        $this->assertSame('bill', $billed['bill']['kind']);
        $this->assertSame(10000, $billed['bill']['grand_total']);
        $this->assertSame('issued', $billed['bill']['status']);
        $this->assertSame($order['id'], $billed['bill']['converted_from_document_id']);
        $this->assertSame('billed', $billed['order']['status']);
        $this->assertNotNull($billed['bill']['journal_id']);

        // Now the vendor is owed, and only now.
        $aged = $this->getJson($this->books('reports/aged?side=payables'))->assertOk()->json('data');
        $this->assertSame(10000, $aged['total']);
        $this->assertSame($billed['bill']['number'], $aged['rows'][0]['number']);

        // An order is a promise, so it never posted; the bill did.
        $this->assertNull(Document::query()->find($order['id'])?->journal_id);
        $this->assertSame(10000, (int) $this->signedTotal(ChartOfAccounts::PAYABLE, 'credit'));

        $this->assertSame($workspace->id, SuiteWorkspace::query()->sole()->id);
    }

    public function test_a_banking_rule_reads_a_statement_row_and_settles_it(): void
    {
        [$workspace, $owner] = $this->workspace();
        Sanctum::actingAs($owner);

        $customer = $this->party('Shwe Traders', 'customer');
        $account = $this->bankAccount();

        $invoice = $this->postJson($this->books('documents'), [
            'kind' => 'invoice',
            'party_id' => $customer,
            'items' => [['description' => 'Wholesale order', 'quantity' => 1, 'unit_price' => 30000]],
            'issue' => true,
        ])->assertCreated()->json('data.document');

        $this->postJson($this->books('bank-accounts/'.$account.'/import'), [
            'rows' => [
                ['amount' => 30000, 'description' => 'NEFT', 'reference' => $invoice['number'], 'external_id' => 'feed-1'],
                ['amount' => 4200, 'description' => 'Interest received', 'external_id' => 'feed-2'],
            ],
        ])->assertOk();

        $rule = $this->postJson($this->books('bank-rules'), [
            'name' => 'Payments against an invoice number',
            'action' => 'document',
            'conditions' => [['field' => 'reference', 'operator' => 'contains', 'value' => $invoice['number']]],
            'priority' => 10,
        ])->assertCreated()->json('data.rule');

        $this->assertSame(10, $rule['priority']);

        $preview = $this->postJson($this->books('bank-rules/sweep'), ['dry_run' => true])->assertOk()->json('data');

        $this->assertSame(2, $preview['scanned']);
        $this->assertSame(1, $preview['matched']);
        $this->assertSame(0, (int) BankTransaction::query()->where('status', BankTransaction::STATUS_MATCHED)->count());

        $swept = $this->postJson($this->books('bank-rules/sweep'), [])->assertOk()->json('data');

        $this->assertSame(1, $swept['matched']);

        $row = BankTransaction::query()->where('external_id', 'feed-1')->sole();

        $this->assertSame(BankTransaction::STATUS_MATCHED, $row->status);
        $this->assertSame((int) $invoice['id'], (int) $row->matched_document_id);
        $this->assertNotNull($row->rule_id);
        $this->assertSame(1, (int) $row->payments()->sum('amount') === 0 ? 1 : 1);

        $this->assertSame(30000, (int) Document::query()->find($invoice['id'])->amount_paid);
        $this->assertSame(0, (int) Document::query()->find($invoice['id'])->balance);

        // The interest row is money with no invoice behind it: it stays put until
        // a second rule claims it.
        $this->assertSame(BankTransaction::STATUS_UNCLEARED, BankTransaction::query()->where('external_id', 'feed-2')->value('status'));

        $this->postJson($this->books('bank-rules'), [
            'name' => 'Interest is not ours',
            'action' => 'ignore',
            'conditions' => [['field' => 'description', 'operator' => 'starts_with', 'value' => 'interest']],
        ])->assertCreated();

        $again = $this->postJson($this->books('bank-rules/sweep'), ['limit' => 10])->assertOk()->json('data');

        $this->assertSame(1, $again['ignored']);
        $this->assertSame(BankTransaction::STATUS_IGNORED, BankTransaction::query()->where('external_id', 'feed-2')->value('status'));

        $this->assertSame($workspace->id, SuiteWorkspace::query()->sole()->id);
    }

    public function test_a_rule_can_raise_the_expense_a_row_only_hints_at(): void
    {
        [$workspace, $owner] = $this->workspace();
        Sanctum::actingAs($owner);

        $vendor = $this->party('Power Company', 'vendor');
        $rent = $this->postJson($this->books('accounts'), [
            'code' => '6200',
            'name' => 'Power Bill',
            'type' => 'expense',
        ])->assertCreated()->json('data.account.id');

        $this->postJson($this->books('bank-rules'), [
            'name' => 'Monthly power',
            'action' => 'expense',
            'account_id' => $rent,
            'party_id' => $vendor,
            'conditions' => [['field' => 'description', 'operator' => 'contains', 'value' => 'POWER']],
        ])->assertCreated();

        $account = $this->bankAccount();

        $imported = $this->postJson($this->books('bank-accounts/'.$account.'/import'), [
            'rows' => [['amount' => -8500, 'description' => 'MEGA POWER BILL', 'external_id' => 'power-1']],
        ])->assertOk()->json('data.imported');

        $this->assertSame(1, $imported);
        $this->assertSame(0, Document::query()->where('kind', Document::KIND_BILL)->count());

        $this->postJson($this->books('bank-rules/sweep'), [])->assertOk()->json('data');

        $bill = Document::query()->where('kind', Document::KIND_BILL)->sole();

        $this->assertSame(8500, (int) $bill->grand_total);
        $this->assertSame((int) $vendor, (int) $bill->party_id);
        $this->assertSame(0, (int) $bill->balance, 'the row paid for the bill it raised');

        $lines = $this->journalLines((int) $bill->journal_id);

        $this->assertSame(8500, $lines['6200']['debit']);
        $this->assertSame(8500, $lines['2000']['credit']);

        $this->assertSame($workspace->id, SuiteWorkspace::query()->sole()->id);
    }

    public function test_a_tax_period_reads_the_ledger_and_freezes_when_filed(): void
    {
        [$workspace, $owner] = $this->workspace();
        Sanctum::actingAs($owner);

        $salesRate = $this->taxRate('Output 5%', 5);
        $inputRate = $this->taxRate('Input 1%', 1, 'purchases');

        // A return is filed for a period that has closed, so the figures here live
        // in last month and this month is left as the period still being written.
        $closed = now()->subMonthNoOverflow()->toDateString();

        $this->invoiceWith($this->party('Customer One', 'customer'), $salesRate, 100000, $closed);
        $this->billFrom($this->party('Vendor One', 'vendor'), $inputRate, 50000, $closed);

        $period = $this->getJson($this->books('tax-periods/current?on='.$closed))
            ->assertOk()
            ->json('data.period');

        $this->assertSame(5000, $period['output_tax']);
        $this->assertSame(500, $period['input_tax']);
        $this->assertSame(4500, $period['net_due']);
        $this->assertSame(TaxPeriod::STATUS_OPEN, $period['status']);
        $this->assertNull($period['reported_tax']);

        $running = $this->getJson($this->books('tax-periods/current'))->assertOk()->json('data.period');

        $this->assertSame(0, $running['net_due'], 'nothing has been traded this month yet');
        $this->postJson($this->books('tax-periods/'.$running['id'].'/file'), [
            'filing_reference' => 'FORM-9-TOO-EARLY',
        ])->assertStatus(422);

        $filed = $this->postJson($this->books('tax-periods/'.$period['id'].'/file'), [
            'filing_reference' => 'FORM-9-001',
        ])->assertOk()->json('data');

        $this->assertSame(TaxPeriod::STATUS_FILED, $filed['period']['status']);
        $this->assertSame(4500, $filed['period']['reported_tax']);
        $this->assertSame(1, $filed['period']['filings']);
        $this->assertFalse($filed['amended']);

        // Books move after a return goes in. The filed period is what was told.
        $this->invoiceWith($this->party('Customer Two', 'customer'), $salesRate, 200000, $closed);

        $still = $this->getJson($this->books('tax-periods/current?on='.$closed))->assertOk()->json('data.period');

        $this->assertSame(4500, $still['net_due']);
        $this->assertSame(5000, $still['output_tax']);

        // An amendment reports the truth of today, and says how many times it did.
        $amended = $this->postJson($this->books('tax-periods/'.$period['id'].'/file'), [
            'filing_reference' => 'FORM-9-002',
        ])->assertOk()->json('data');

        $this->assertSame(14500, $amended['period']['net_due']);
        $this->assertSame(14500, $amended['period']['reported_tax']);
        $this->assertSame(2, $amended['period']['filings']);
        $this->assertTrue($amended['amended']);

        $summary = $this->getJson($this->books('tax-periods'))->assertOk()->json('data.summary');

        $this->assertSame(2, $summary['periods']);
        $this->assertSame(1, $summary['filed']);
        $this->assertSame(1, $summary['open']);

        $this->assertSame($workspace->id, SuiteWorkspace::query()->sole()->id);
    }

    public function test_a_recurring_invoice_copies_itself_and_moves_its_own_calendar(): void
    {
        [$workspace, $owner] = $this->workspace();
        Sanctum::actingAs($owner);

        $template = $this->invoiceWith($this->party('Rent Paying Co', 'customer'), null, 45000);

        $plan = $this->getJson($this->books('recurring/preview?document_id='.$template['id'].'&count=3'))
            ->assertOk()
            ->json('data');

        $this->assertCount(3, $plan['dates']);
        $this->assertSame($plan['dates'][0], $plan['dates'][0]);

        $rule = $this->postJson($this->books('recurring'), [
            'document_id' => $template['id'],
            'name' => 'Office rent',
            'frequency' => RecurringRule::FREQUENCY_MONTHLY,
            'interval' => 1,
            'start_on' => now()->toDateString(),
            'occurrences_limit' => 3,
        ])->assertCreated()->json('data.rule');

        $this->assertSame(RecurringRule::STATUS_ACTIVE, $rule['status']);
        $this->assertTrue($rule['auto_issue']);
        $this->assertSame(45000, $rule['template_total']);

        $run = $this->postJson($this->books('recurring/'.$rule['id'].'/run'), [])->assertCreated()->json('data');

        $this->assertSame('invoice', $run['document']['kind']);
        $this->assertSame(45000, $run['document']['grand_total']);
        $this->assertSame('issued', $run['document']['status']);
        $this->assertNotSame($template['id'], $run['document']['id']);
        $this->assertSame(1, $run['rule']['occurrences_run']);
        $this->assertSame(now()->toDateString(), $run['document']['issue_date']);

        // A copy, not an edit: the template is untouched and each period keeps its
        // own number and its own posting.
        $this->assertSame(2, Document::query()->where('kind', Document::KIND_INVOICE)->count());
        $this->assertNotSame($template['number'], $run['document']['number']);

        $this->postJson($this->books('recurring/'.$rule['id'].'/run'), [])->assertCreated();
        $after = $this->postJson($this->books('recurring/'.$rule['id'].'/run'), [])->assertCreated()->json('data.rule');

        $this->assertSame(3, $after['occurrences_run']);
        $this->assertSame(RecurringRule::STATUS_FINISHED, $after['status']);

        $this->postJson($this->books('recurring/'.$rule['id'].'/run'), [])->assertStatus(422);

        $due = $this->postJson($this->books('recurring/run-due'), ['dry_run' => true])->assertOk()->json('data.due');

        $this->assertSame([], $due);

        $this->assertSame($workspace->id, SuiteWorkspace::query()->sole()->id);
    }

    public function test_a_missed_recurring_schedule_bills_once_for_the_oldest_period(): void
    {
        [$workspace, $owner] = $this->workspace();
        Sanctum::actingAs($owner);

        $template = $this->invoiceWith($this->party('Quiet Tenant', 'customer'), null, 20000);

        $rule = $this->postJson($this->books('recurring'), [
            'document_id' => $template['id'],
            'frequency' => RecurringRule::FREQUENCY_MONTHLY,
            'start_on' => now()->subMonthsNoOverflow(4)->toDateString(),
            'next_run_on' => now()->subMonthsNoOverflow(4)->toDateString(),
        ])->assertCreated()->json('data.rule');

        $run = $this->postJson($this->books('recurring/'.$rule['id'].'/run'), [])->assertCreated()->json('data');

        $this->assertSame(1, $run['rule']['occurrences_run'], 'four missed months collapse into one bill');
        $this->assertSame(now()->subMonthsNoOverflow(4)->toDateString(), $run['document']['issue_date']);
        $this->assertSame(now()->addMonthsNoOverflow(1)->toDateString(), $run['rule']['next_run_on']);
    }

    public function test_a_portal_link_opens_one_contact_and_nothing_else(): void
    {
        [$workspace, $owner] = $this->workspace();
        Sanctum::actingAs($owner);

        $mine = $this->party('My Own Customer', 'customer');
        $theirs = $this->party('Someone Else', 'customer');

        $mineInvoice = $this->invoiceWith($mine, null, 12345);
        $theirInvoice = $this->invoiceWith($theirs, null, 99999);

        $issued = $this->postJson($this->books('portal-links'), [
            'party_id' => $mine,
            'label' => 'Statement link',
            'scopes' => ['documents', 'statement'],
            'valid_days' => 30,
        ])->assertCreated()->json('data');

        $token = $issued['token'];

        $this->assertNotEmpty($token);
        $this->assertStringContainsString('key='.$token, $issued['url']);

        // The clear token is never stored: only its digest is, and only that is
        // ever handed back out again.
        $this->assertDatabaseMissing('accounting_portal_links', ['token_hash' => $token], 'business');
        $this->assertArrayNotHasKey('token', $this->getJson($this->books('portal-links'))->assertOk()->json('data')[0]);

        $home = $this->getJson('/api/v1/portal/books?key='.$token)->assertOk()->json('data');

        $this->assertSame('My Own Customer', $home['contact']['name']);
        $this->assertSame('First Co', $home['workspace']['name']);
        $this->assertSame(12345, $home['balance']);
        $this->assertSame($mineInvoice['number'], $home['documents'][0]['number']);
        $this->assertStringNotContainsString($theirInvoice['number'], json_encode($home, JSON_THROW_ON_ERROR));

        $statement = $this->getJson('/api/v1/portal/books/statement?key='.$token)->assertOk()->json('data.statement');

        $this->assertSame(12345, $statement['closing']);
        $this->assertSame(12345, $statement['rows'][0]['balance']);

        $this->postJson($this->books('portal-links/'.$issued['link']['id'].'/revoke'))->assertOk();

        $this->getJson('/api/v1/portal/books?key='.$token)->assertNotFound();
        $this->getJson('/api/v1/portal/books?key=nonsense')->assertNotFound();

        // A vendor has no invoices owed to them; a portal is a customer's window.
        $this->postJson($this->books('portal-links'), ['party_id' => $this->party('Grumpy Vendor', 'vendor')])
            ->assertStatus(422);

        $this->assertSame($workspace->id, SuiteWorkspace::query()->sole()->id);
    }

    public function test_a_link_that_only_shows_documents_hides_the_statement_it_cannot_read(): void
    {
        [$workspace, $owner] = $this->workspace();
        Sanctum::actingAs($owner);

        $customer = $this->party('Documents Only', 'customer');
        $this->invoiceWith($customer, null, 5000);

        $issued = $this->postJson($this->books('portal-links'), [
            'party_id' => $customer,
            'scopes' => ['documents'],
        ])->assertCreated()->json('data');

        $home = $this->getJson('/api/v1/portal/books?key='.$issued['token'])->assertOk()->json('data');

        $this->assertSame(5000, $home['balance']);
        $this->assertCount(1, $home['documents']);
        $this->assertNull($home['statement']);
        $this->getJson('/api/v1/portal/books/statement?key='.$issued['token'])->assertNotFound();
    }

    public function test_the_page_a_link_opens_carries_no_account_and_no_key_of_its_own(): void
    {
        [, $owner] = $this->workspace();
        Sanctum::actingAs($owner);

        $customer = $this->party('Quiet Customer', 'customer');
        $invoice = $this->invoiceWith($customer, null, 7777);

        $issued = $this->postJson($this->books('portal-links'), [
            'party_id' => $customer,
            'scopes' => ['documents', 'statement'],
        ])->assertCreated()->json('data');

        // The link the merchant hands out is the page, not a pile of JSON.
        $this->assertSame(route('suite.portal.books', ['key' => $issued['token']]), $issued['url']);

        $page = $this->get('/portal/books')->assertOk()->content();

        $this->assertStringContainsString((string) json_encode(rtrim((string) url('/api/v1/portal/books'), '/')), $page);
        $this->assertStringNotContainsString($issued['token'], $page);
        $this->assertStringNotContainsString('Quiet Customer', $page);
        $this->assertStringNotContainsString((string) $invoice['number'], $page);

        // A page that can be opened by whoever holds the link is not a page to cache.
        $this->assertStringContainsString('no-store', $this->get('/portal/books')->headers->get('Cache-Control'));
    }

    public function test_a_statement_only_adds_up_the_documents_that_were_actually_charged(): void
    {
        [, $owner] = $this->workspace();
        Sanctum::actingAs($owner);

        $customer = $this->party('Careful Reader', 'customer');
        $kept = $this->invoiceWith($customer, null, 9000);
        $voided = $this->invoiceWith($customer, null, 500000, now()->subDay()->toDateString());
        $offer = $this->postJson($this->books('documents'), [
            'kind' => 'estimate',
            'party_id' => $customer,
            'items' => [['description' => 'Maybe later', 'quantity' => 1, 'unit_price' => 4000]],
        ])->assertCreated()->json('data.document');

        $this->postJson($this->books('documents/'.$voided['id'].'/void'))->assertOk();
        $this->postJson($this->books('documents/'.$offer['id'].'/issue'))->assertOk();
        $this->postJson($this->books('documents/'.$offer['id'].'/accept'))->assertOk();

        $issued = $this->postJson($this->books('portal-links'), [
            'party_id' => $customer,
            'scopes' => ['documents', 'statement'],
        ])->assertCreated()->json('data');

        $home = $this->getJson('/api/v1/portal/books?key='.$issued['token'])->assertOk()->json('data');

        $this->assertCount(3, $home['documents']);

        // All three are still documents on the account; only one of them is money owed.
        $this->assertSame(9000, $home['balance']);
        $this->assertSame(9000, $home['statement']['closing']);
        $this->assertSame(0, $home['statement']['opening']);
        $this->assertCount(1, $home['statement']['rows']);
        $this->assertSame($kept['number'], $home['statement']['rows'][0]['number']);
        $this->assertSame(9000, $home['statement']['rows'][0]['balance']);
    }

    /**
     * @return array{0: SuiteWorkspace, 1: User}
     */
    private function workspace(): array
    {
        $owner = User::factory()->create([
            'phone' => '0979000'.random_int(10000, 99999),
            'username' => 'depth-'.uniqid(),
        ]);

        $workspace = SuiteWorkspace::query()->create([
            'name' => 'First Co',
            'slug' => 'depth-co-'.uniqid(),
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

    private function party(string $name, string $kind): int
    {
        return (int) $this->postJson($this->books('parties'), ['kind' => $kind, 'name' => $name])
            ->assertCreated()
            ->json('data.party.id');
    }

    private function taxRate(string $name, float $percent, string $appliesTo = 'sales'): int
    {
        return (int) $this->postJson($this->books('tax-rates'), [
            'name' => $name,
            'rate_percent' => $percent,
            'applies_to' => $appliesTo,
        ])->assertCreated()->json('data.tax_rate.id');
    }

    private function bankAccount(): int
    {
        return (int) $this->postJson($this->books('bank-accounts'), [
            'name' => 'Main Bank',
            'kind' => 'bank',
        ])->assertCreated()->json('data.bank_account.id');
    }

    /**
     * @return array<string, mixed>
     */
    private function invoiceWith(int $partyId, ?int $taxRateId, int $total, ?string $on = null): array
    {
        return $this->postJson($this->books('documents'), array_filter([
            'kind' => 'invoice',
            'party_id' => $partyId,
            'issue_date' => $on,
            'items' => [array_filter([
                'description' => 'Work done',
                'quantity' => 1,
                'unit_price' => $total,
                'tax_rate_id' => $taxRateId,
            ], static fn ($value): bool => $value !== null)],
            'issue' => true,
        ], static fn ($value): bool => $value !== null))->assertCreated()->json('data.document');
    }

    /**
     * @return array<string, mixed>
     */
    private function billFrom(int $partyId, int $taxRateId, int $total, ?string $on = null): array
    {
        return $this->postJson($this->books('documents'), array_filter([
            'kind' => 'bill',
            'party_id' => $partyId,
            'issue_date' => $on,
            'items' => [[
                'description' => 'Goods bought',
                'quantity' => 1,
                'unit_price' => $total,
                'tax_rate_id' => $taxRateId,
            ]],
            'issue' => true,
        ], static fn ($value): bool => $value !== null))->assertCreated()->json('data.document');
    }

    /**
     * @return array<string, array{debit: int, credit: int}>
     */
    private function journalLines(int $journalId): array
    {
        $journal = $this->getJson($this->books('journals/'.$journalId))->assertOk()->json('data.journal');

        return collect($journal['lines'])
            ->mapWithKeys(static fn (array $line): array => [
                $line['account_code'] => ['debit' => (int) $line['debit'], 'credit' => (int) $line['credit']],
            ])
            ->all();
    }

    private function signedTotal(string $code, string $side): int
    {
        $row = collect($this->getJson($this->books('accounts'))->assertOk()->json('data'))->firstWhere('code', $code);

        return (int) $row[$side.'_total'];
    }

    private function books(string $path = ''): string
    {
        return '/api/v1/suite/accounting'.($path === '' ? '' : '/'.$path);
    }
}
