<?php

namespace Tests\Feature;

use App\Modules\Accounting\Models\Document;
use App\Modules\Accounting\Models\Item;
use App\Modules\Accounting\Services\ChartOfAccounts;
use App\Modules\MarketPrices\Models\MarketPriceCategory;
use App\Modules\MarketPrices\Models\MarketPriceItem;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The parts of Books that decide a line before it is written: the item
 * catalogue, the expense that pays itself, the note that takes a purchase back,
 * and the retainer that is held rather than earned.
 *
 * Every one of them still has to leave the ledger balanced, which is the only
 * promise the accounting module makes.
 */
class SuiteBooksItemsTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_item_prices_and_accounts_the_line_it_is_put_on(): void
    {
        [, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $fees = $this->accountId($this->account('4150', 'Service Fees', 'income', 'other_income'));
        $tax = $this->taxRate('Sales 5%', 5);
        $item = $this->item([
            'name' => 'Teak dining table',
            'kind' => 'both',
            'unit' => 'piece',
            'sales_price' => 15000,
            'purchase_price' => 9000,
            'income_account_id' => $fees,
            'tax_rate_id' => $tax,
        ]);

        // The line says nothing but which item and how many: everything else is
        // the catalogue's answer.
        $invoice = $this->postJson($this->books('documents'), [
            'kind' => 'invoice',
            'party_id' => $this->customer('Golden Valley'),
            'items' => [['accounting_item_id' => $item, 'quantity' => 2]],
            'issue' => true,
        ])->assertCreated()->json('data.document');

        $this->assertSame('Teak dining table', $invoice['items'][0]['description']);
        $this->assertSame('piece', $invoice['items'][0]['unit']);
        $this->assertSame(15000, $invoice['items'][0]['unit_price']);
        $this->assertSame($item, $invoice['items'][0]['accounting_item_id']);
        $this->assertSame($fees, $invoice['items'][0]['income_account_id']);
        $this->assertSame(30000, $invoice['subtotal']);
        $this->assertSame(1500, $invoice['tax_total']);
        $this->assertSame(31500, $invoice['grand_total']);

        // The revenue lands in the item's own account, not in Sales Revenue.
        $lines = $this->journalLines((int) $invoice['journal_id']);

        $this->assertSame(31500, $lines[ChartOfAccounts::RECEIVABLE]['debit']);
        $this->assertSame(30000, $lines['4150']['credit']);
        $this->assertSame(1500, $lines[ChartOfAccounts::TAX_PAYABLE]['credit']);
        $this->assertArrayNotHasKey(ChartOfAccounts::REVENUE, $lines);

        $this->assertTrue($this->getJson($this->books('reports/trial-balance'))->json('data.balanced'));
    }

    public function test_an_expense_posts_itself_out_of_the_account_it_was_paid_from(): void
    {
        [, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $cash = $this->chart()[ChartOfAccounts::CASH];
        $power = $this->accountId($this->account('5555', 'Power Bills', 'expense', 'expense'));

        $expense = $this->postJson($this->books('documents'), [
            'kind' => 'expense',
            'paid_account_id' => $cash,
            'items' => [['description' => 'Shop electricity', 'quantity' => 1, 'unit_price' => 12000, 'expense_account_id' => $power]],
            'issue' => true,
        ])->assertCreated()->json('data.document');

        // The money has already left, so there is nothing left to owe.
        $this->assertSame(Document::KIND_EXPENSE, $expense['kind']);
        $this->assertSame(Document::STATUS_PAID, $expense['status']);
        $this->assertSame(0, $expense['balance']);
        $this->assertSame(12000, $expense['amount_paid']);

        $read = $this->getJson($this->books('documents/'.$expense['id']))->assertOk()->json('data.document');

        $this->assertSame($cash, $read['paid_account_id']);
        $this->assertSame('Cash on Hand', $read['paid_account']);
        $this->assertSame(['Power Bills'], $read['categories']);

        $lines = $this->journalLines((int) $expense['journal_id']);

        $this->assertSame(12000, $lines['5555']['debit']);
        $this->assertSame(12000, $lines[ChartOfAccounts::CASH]['credit']);
        $this->assertSame(-12000, $this->accountBalance(ChartOfAccounts::CASH));

        $this->assertTrue($this->getJson($this->books('reports/trial-balance'))->json('data.balanced'));
    }

    public function test_an_expense_cannot_be_issued_until_it_says_where_the_money_came_from(): void
    {
        [, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $expense = $this->postJson($this->books('documents'), [
            'kind' => 'expense',
            'items' => [['description' => 'Taxi to the port', 'quantity' => 1, 'unit_price' => 4000]],
            'issue' => false,
        ])->assertCreated()->json('data.document');

        $this->assertFieldError($this->postJson($this->books('documents/'.$expense['id']).'/issue'), 'paid_account_id');
        $this->assertSame(Document::STATUS_DRAFT, Document::query()->findOrFail($expense['id'])->status);
    }

    public function test_a_debit_note_takes_the_cost_back_off_a_bill(): void
    {
        [, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $bill = $this->postJson($this->books('documents'), [
            'kind' => 'bill',
            'party_id' => $this->vendor('Teak Mill'),
            'items' => [['description' => 'Ten chairs', 'quantity' => 10, 'unit_price' => 4000]],
            'issue' => true,
        ])->assertCreated()->json('data.document');

        $note = $this->postJson($this->books('documents/'.$bill['id']).'/note', [
            'amount' => 12000,
            'notes' => 'Two chairs came back cracked',
        ])->assertCreated()->json('data.document');

        $this->assertSame(Document::KIND_DEBIT_NOTE, $note['kind']);
        $this->assertSame($bill['id'], $note['reverses_document_id']);
        $this->assertSame(12000, $note['grand_total']);

        // Reversing a purchase is a purchase turned inside out: what we owe drops
        // and the cost already booked comes back out of the expense account.
        $lines = $this->journalLines((int) $note['journal_id']);

        $this->assertSame(12000, $lines[ChartOfAccounts::PAYABLE]['debit']);
        $this->assertSame(12000, $lines[ChartOfAccounts::COGS]['credit']);

        $after = $this->getJson($this->books('documents/'.$bill['id']))->assertOk()->json('data.document');

        $this->assertSame(28000, $after['balance']);
        $this->assertSame(Document::STATUS_PARTIAL, $after['status']);
        $this->assertTrue($this->getJson($this->books('reports/trial-balance'))->json('data.balanced'));
    }

    public function test_a_retainer_is_held_as_unearned_money_rather_than_counted_as_income(): void
    {
        [, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $retainer = $this->postJson($this->books('documents'), [
            'kind' => 'retainer',
            'party_id' => $this->customer('Lotus Studio'),
            'items' => [['description' => 'Deposit on the shoot', 'quantity' => 1, 'unit_price' => 20000]],
            'issue' => true,
        ])->assertCreated()->json('data.document');

        $this->assertSame(20000, $retainer['balance']);

        $lines = $this->journalLines((int) $retainer['journal_id']);

        $this->assertSame(20000, $lines[ChartOfAccounts::RECEIVABLE]['debit']);
        $this->assertSame(20000, $lines[ChartOfAccounts::ADVANCES]['credit']);
        $this->assertArrayNotHasKey(ChartOfAccounts::REVENUE, $lines);

        // It is still a debt the customer owes, so it ages with the invoices…
        $aged = $this->getJson($this->books('reports/aged?side=receivables'))->assertOk()->json('data');

        $this->assertSame(20000, $aged['total']);

        // …but the shop has not earned it, so it is not in the income line.
        $profit = $this->getJson($this->books('reports/profit-and-loss'))->assertOk()->json('data');

        $this->assertSame(0, $profit['income_total']);
        $this->assertSame(20000, $this->accountBalance(ChartOfAccounts::ADVANCES));
    }

    public function test_archiving_an_item_never_rewrites_a_line_already_issued(): void
    {
        [, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $item = $this->item([
            'name' => 'Rattan chair',
            'kind' => 'sales',
            'sales_price' => 2500,
            'unit' => 'piece',
        ]);

        $invoice = $this->postJson($this->books('documents'), [
            'kind' => 'invoice',
            'party_id' => $this->customer('Golden Valley'),
            'items' => [['accounting_item_id' => $item, 'quantity' => 4]],
            'issue' => true,
        ])->assertCreated()->json('data.document');

        $this->deleteJson($this->books('items/'.$item))->assertOk();
        $this->assertDatabaseHas('accounting_items', ['id' => $item, 'is_active' => false], 'business');

        // The catalogue entry is archived; the invoice is untouched.
        $after = $this->getJson($this->books('documents/'.$invoice['id']))->assertOk()->json('data.document');

        $this->assertSame('Rattan chair', $after['items'][0]['description']);
        $this->assertSame(2500, $after['items'][0]['unit_price']);
        $this->assertSame(10000, $after['grand_total']);

        $this->assertSame([], $this->getJson($this->books('items/options?direction=in'))->json('data'));
    }

    public function test_the_catalogue_only_offers_items_that_belong_on_that_side(): void
    {
        [, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $sold = $this->item(['name' => 'Wedding shoot', 'kind' => 'sales', 'sales_price' => 150000]);
        $bought = $this->item(['name' => 'Storage box', 'kind' => 'purchase', 'purchase_price' => 900]);
        $both = $this->item(['name' => 'Teak table', 'kind' => 'both', 'sales_price' => 15000, 'purchase_price' => 9000]);

        $sales = collect($this->getJson($this->books('items/options?direction=in'))->json('data'))
            ->pluck('id')->all();
        $purchases = collect($this->getJson($this->books('items/options?direction=out'))->json('data'))
            ->pluck('id')->all();

        $this->assertEqualsCanonicalizing([$sold, $both], $sales);
        $this->assertEqualsCanonicalizing([$bought, $both], $purchases);

        // A supplier-only line typed onto a customer invoice is refused outright.
        $this->assertFieldError($this->postJson($this->books('documents'), [
            'kind' => 'invoice',
            'party_id' => $this->customer('Golden Valley'),
            'items' => [['accounting_item_id' => $bought, 'quantity' => 1]],
        ]), 'items');
    }

    public function test_a_platform_item_can_be_adopted_once_and_only_once(): void
    {
        [, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $master = $this->masterItem('Diesel');

        $found = $this->getJson($this->books('item-master', ['query' => ['q' => 'Diesel']]))->assertOk()->json('data');

        $this->assertSame($master->id, $found[0]['id']);

        $preview = $this->getJson($this->books('item-master/'.$master->id.'/preview'))->assertOk()->json('data.item');

        $this->assertSame('Diesel', $preview['name']);
        $this->assertSame('litre', $preview['unit']);
        $this->assertSame(Item::KIND_SALES, $preview['kind']);

        $item = $this->item($preview);

        $this->assertSame($master->id, Item::query()->findOrFail($item)->item_id);

        // Adopting it twice would leave two catalogue entries for one thing.
        $this->assertFieldError(
            $this->getJson($this->books('item-master/'.$master->id.'/preview')),
            'item_id',
        );
    }

    public function test_a_line_needs_a_price_from_somewhere(): void
    {
        [, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $this->assertFieldError($this->postJson($this->books('documents'), [
            'kind' => 'invoice',
            'party_id' => $this->customer('Golden Valley'),
            'items' => [['description' => 'Something unpriced', 'quantity' => 1]],
        ]), 'items');
    }

    private function item(array $attributes): int
    {
        return (int) $this->postJson($this->books('items'), $attributes)
            ->assertCreated()
            ->json('data.item.id');
    }

    /**
     * @param  array<string, mixed>  $extra
     */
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
     * @return array<string, mixed>
     */
    private function account(string $code, string $name, string $type, string $subtype): array
    {
        return $this->postJson($this->books('accounts'), [
            'code' => $code,
            'name' => $name,
            'type' => $type,
            'subtype' => $subtype,
        ])->assertCreated()->json('data.account');
    }

    private function accountId(array $account): int
    {
        return (int) $account['id'];
    }

    /**
     * The seeded chart, keyed by code, so a test can point at Cash on Hand
     * without inventing a second account that collides with it.
     *
     * @return array<string, int>
     */
    private function chart(): array
    {
        return collect($this->getJson($this->books('accounts'))->assertOk()->json('data'))
            ->mapWithKeys(static fn (array $row): array => [$row['code'] => (int) $row['id']])
            ->all();
    }

    private function masterItem(string $name): MarketPriceItem
    {
        $category = MarketPriceCategory::query()->create([
            'slug' => 'fuel-'.uniqid(),
            'name' => 'Fuel',
            'is_active' => true,
        ]);

        return MarketPriceItem::query()->create([
            'category_id' => $category->id,
            'slug' => 'diesel-'.uniqid(),
            'name' => $name,
            'unit' => 'litre',
            'is_active' => true,
        ]);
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

    private function accountBalance(string $code): int
    {
        return (int) collect($this->getJson($this->books('accounts'))->assertOk()->json('data'))
            ->firstWhere('code', $code)['balance'];
    }

    private function assertFieldError(TestResponse $response, string $field): void
    {
        $response->assertUnprocessable();

        $details = (array) $response->json('error.details');
        $fields = isset($details['fields']) && is_array($details['fields']) ? $details['fields'] : $details;

        $this->assertArrayHasKey($field, $fields);
    }

    private function books(string $path = ''): string
    {
        return '/api/v1/suite/accounting'.($path === '' ? '' : '/'.$path);
    }

    /**
     * @return array{0: SuiteWorkspace, 1: User}
     */
    private function workspace(): array
    {
        $owner = User::factory()->create([
            'phone' => '0979000'.random_int(10000, 99999),
            'username' => 'items-'.uniqid(),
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
}
