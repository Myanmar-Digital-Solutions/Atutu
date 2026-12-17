<?php

namespace Tests\Feature;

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
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SuiteBooksReportsTest extends TestCase
{
    use RefreshDatabase;

    public function test_trade_reports_group_documents_by_item_contact_vendor_and_account(): void
    {
        [, $owner] = $this->workspace();
        Sanctum::actingAs($owner);

        $today = Carbon::today()->toDateString();
        $customer = $this->party('Golden Valley', 'customer');
        $vendor = $this->party('Papyrus Print', 'vendor');
        $chart = $this->chart();

        $this->document(Document::KIND_INVOICE, $customer, [
            ['description' => 'Teak table', 'quantity' => 2, 'unit_price' => 5000],
            ['description' => 'Chair', 'quantity' => 1, 'unit_price' => 3000],
        ]);
        $this->document(Document::KIND_BILL, $vendor, [[
            'description' => 'Newsprint',
            'quantity' => 3,
            'unit_price' => 2000,
            'expense_account_id' => $chart[ChartOfAccounts::RENT],
        ]]);

        $query = '?from='.$today.'&to='.$today;

        $sales = $this->getJson($this->books('reports/sales-by-item'.$query))->assertOk()->json('data');
        $this->assertSame(13000, $sales['total']);
        $this->assertSame(1, $sales['documents']);
        $this->assertSame(10000, collect($sales['rows'])->firstWhere('name', 'Teak table')['amount']);

        $customers = $this->getJson($this->books('reports/sales-by-customer'.$query))->assertOk()->json('data');
        $this->assertSame(13000, $customers['total']);
        $this->assertSame(13000, $customers['rows'][0]['amount']);
        $this->assertSame('Golden Valley', $customers['rows'][0]['name']);

        $vendors = $this->getJson($this->books('reports/purchases-by-vendor'.$query))->assertOk()->json('data');
        $this->assertSame(6000, $vendors['total']);
        $this->assertSame('Papyrus Print', $vendors['rows'][0]['name']);

        $expenses = $this->getJson($this->books('reports/expenses-by-account'.$query))->assertOk()->json('data');
        $this->assertSame(6000, $expenses['total']);
        $this->assertSame('5400', $expenses['rows'][0]['code']);
    }

    public function test_payment_report_counts_recorded_money_by_method_and_keeps_history(): void
    {
        [, $owner] = $this->workspace();
        Sanctum::actingAs($owner);

        $today = Carbon::today()->toDateString();
        $customer = $this->party('Golden Valley', 'customer');
        $invoice = $this->document(Document::KIND_INVOICE, $customer, [[
            'description' => 'Table', 'quantity' => 1, 'unit_price' => 10000,
        ]]);

        $this->postJson($this->books('payments'), [
            'kind' => Payment::KIND_RECEIPT,
            'party_id' => $customer,
            'amount' => 4000,
            'method' => 'cash',
            'paid_on' => $today,
            'allocations' => [['document_id' => $invoice['id'], 'amount' => 4000]],
        ])->assertCreated();

        $report = $this->getJson($this->books('reports/payments?from='.$today.'&to='.$today))
            ->assertOk()
            ->json('data');

        $this->assertSame(1, $report['payments']);
        $this->assertSame(4000, $report['in']);
        $this->assertSame(0, $report['out']);
        $this->assertSame(4000, $report['net']);
        $this->assertSame('cash', $report['rows'][0]['method']);
        $this->assertSame(4000, $report['recent'][0]['amount']);
        $this->assertSame('Golden Valley', $report['recent'][0]['party']);
    }

    public function test_wallet_reconciliation_shows_unbooked_movements_until_books_syncs_them(): void
    {
        [$workspace, $owner] = $this->workspace();
        Sanctum::actingAs($owner);

        $today = Carbon::today()->toDateString();
        app(WalletService::class)->credit($owner, 700, WalletTransaction::REASON_VENDOR_SALE);
        app(WalletService::class)->debit($owner, 250, WalletTransaction::REASON_PLATFORM_FEE);

        $path = $this->books('reports/wallet-reconciliation?from='.$today.'&to='.$today);
        $before = $this->getJson($path)->assertOk()->json('data');

        $this->assertTrue($before['linked']);
        $this->assertSame(450, $before['unbooked']);
        $this->assertSame(2, $before['unbooked_count']);

        $this->postJson($this->books('sync'))->assertOk();
        $after = $this->getJson($path)->assertOk()->json('data');

        $this->assertSame(0, $after['unbooked']);
        $this->assertSame(0, $after['unbooked_count']);
        $this->assertSame(700, $after['booked_in']);
        $this->assertSame(250, $after['booked_out']);
        $this->assertSame(2, Journal::query()->where('workspace_id', $workspace->id)->where('source', Journal::SOURCE_WALLET)->count());
    }

    public function test_the_reports_desk_names_and_builds_each_trade_report(): void
    {
        $client = (string) file_get_contents(public_path('web/app.js'));

        foreach ([
            'sales-by-item',
            'sales-by-customer',
            'purchases-by-vendor',
            'expenses-by-account',
            'payments',
            'wallet-reconciliation',
        ] as $report) {
            $this->assertStringContainsString("value: '{$report}'", $client);
            $this->assertStringContainsString("report === '{$report}'", $client);
            $this->assertStringContainsString('/suite/accounting/reports/', $client);
        }

        $this->assertStringContainsString('const EXPENSE_REPORT_COLUMNS', $client);
    }

    private function document(string $kind, int $party, array $items): array
    {
        return $this->postJson($this->books('documents'), [
            'kind' => $kind,
            'party_id' => $party,
            'issue' => true,
            'issue_date' => Carbon::today()->toDateString(),
            'items' => $items,
        ])->assertCreated()->json('data.document');
    }

    private function party(string $name, string $kind): int
    {
        return (int) $this->postJson($this->books('parties'), [
            'kind' => $kind,
            'name' => $name,
        ])->assertCreated()->json('data.party.id');
    }

    private function chart(): array
    {
        return collect($this->getJson($this->books('accounts'))->assertOk()->json('data'))
            ->mapWithKeys(static fn (array $row): array => [$row['code'] => (int) $row['id']])
            ->all();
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
            'username' => 'reports-'.uniqid(),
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
