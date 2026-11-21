<?php

namespace Tests\Feature;

use App\Modules\Bills\Models\BillAccount;
use App\Modules\Bills\Models\BillPayment;
use App\Modules\Bills\Models\BillProduct;
use App\Modules\Bills\Models\BillProvider;
use App\Modules\Memberships\Models\LoyaltyAccount;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\Wallet;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use Database\Seeders\BillProvidersSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BillsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(BillProvidersSeeder::class);
    }

    private function fund(User $user, int $amount): void
    {
        Sanctum::actingAs($user);

        $method = $this->postJson('/api/payment-methods', [
            'type' => 'card',
            'card_number' => '4242424242424242',
            'exp_month' => 12,
            'exp_year' => now()->year + 2,
            'cvv' => '123',
        ])->assertCreated()->json('id');

        $this->postJson('/api/wallet/topups', [
            'amount' => $amount,
            'payment_method_id' => $method,
        ])->assertCreated();
    }

    private function provider(string $slug): BillProvider
    {
        return BillProvider::query()->where('slug', $slug)->firstOrFail();
    }

    private function walletBalance(User $user): int
    {
        return (int) Wallet::query()->where('user_id', $user->id)->value('balance');
    }

    public function test_home_lists_all_bill_categories_and_data_packages(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $response = $this->getJson('/api/bills')
            ->assertOk()
            ->assertJsonPath('currency', 'ATT')
            ->assertJsonPath('wallet.balance', 0)
            ->assertJsonCount(4, 'groups')
            ->assertJsonPath('groups.0.key', 'mobile')
            ->assertJsonPath('groups.0.providers.0.slug', 'mpt')
            ->assertJsonPath('groups.1.key', 'internet')
            ->assertJsonPath('groups.2.key', 'electricity')
            ->assertJsonPath('groups.3.key', 'water');

        $this->assertNotEmpty($response->json('data_packages'));
        $this->assertSame('data', $response->json('data_packages.0.type'));
    }

    public function test_provider_detail_returns_topup_and_data_products(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $provider = $this->provider('mpt');

        $this->getJson('/api/bills/providers/'.$provider->id)
            ->assertOk()
            ->assertJsonPath('provider.slug', 'mpt')
            ->assertJsonPath('provider.category', 'mobile')
            ->assertJsonCount(7, 'topup_products')
            ->assertJsonCount(5, 'data_products');
    }

    public function test_buying_a_data_package_debits_wallet_and_saves_the_account(): void
    {
        $user = User::factory()->create();
        $this->fund($user, 100000);
        Sanctum::actingAs($user);

        $provider = $this->provider('mpt');
        $product = BillProduct::query()
            ->where('bill_provider_id', $provider->id)
            ->where('type', BillProduct::TYPE_DATA)
            ->orderBy('id')
            ->firstOrFail();

        $response = $this->postJson('/api/bills/payments', [
            'provider_id' => $provider->id,
            'account_number' => '09 771 234 567',
            'product_id' => $product->id,
            'nickname' => 'My phone',
        ])->assertCreated()
            ->assertJsonPath('payment.kind', 'data')
            ->assertJsonPath('payment.account_number', '+959771234567')
            ->assertJsonPath('payment.product.id', $product->id)
            ->assertJsonPath('payment.total', $product->amount)
            ->assertJsonPath('wallet.balance', 100000 - $product->amount);

        $reference = $response->json('payment.reference');
        $this->assertStringStartsWith('BIL-', $reference);
        $this->assertSame(100000 - $product->amount, $this->walletBalance($user));

        $loyalty = LoyaltyAccount::query()->where('user_id', $user->id)->firstOrFail();
        $this->assertSame(intdiv((int) $product->amount, 1000), (int) $loyalty->points_balance);
        $this->assertSame((int) $product->amount, (int) $loyalty->lifetime_spend);

        $this->assertDatabaseHas('bill_payments', [
            'user_id' => $user->id,
            'bill_provider_id' => $provider->id,
            'bill_product_id' => $product->id,
            'kind' => BillPayment::KIND_DATA,
            'status' => BillPayment::STATUS_PAID,
        ]);

        $this->assertDatabaseHas('bill_accounts', [
            'user_id' => $user->id,
            'bill_provider_id' => $provider->id,
            'account_number' => '+959771234567',
            'nickname' => 'My phone',
        ]);

        $transaction = WalletTransaction::query()
            ->where('reason', WalletTransaction::REASON_BILL_PAYMENT)
            ->where('user_id', $user->id)
            ->sole();

        $this->assertSame($product->amount, (int) $transaction->amount);
        $this->assertSame(
            $product->amount,
            (int) app(WalletService::class)->system(WalletService::ACCOUNT_BILL_CLEARING)->balance,
        );

        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $user->id,
            'type' => 'bill.paid',
        ]);
    }

    public function test_custom_topup_amount_is_validated_and_charged(): void
    {
        $user = User::factory()->create();
        $this->fund($user, 50000);
        Sanctum::actingAs($user);

        $provider = $this->provider('atom');

        $this->postJson('/api/bills/payments', [
            'provider_id' => $provider->id,
            'account_number' => '+959 9 123 456',
            'amount' => 15000,
        ])->assertCreated()
            ->assertJsonPath('payment.kind', BillPayment::KIND_TOPUP)
            ->assertJsonPath('payment.total', 15000)
            ->assertJsonPath('wallet.balance', 35000);

        $this->assertSame(35000, $this->walletBalance($user));

        $this->postJson('/api/bills/payments', [
            'provider_id' => $provider->id,
            'account_number' => '099123456',
            'amount' => 100,
        ])->assertStatus(422)
            ->assertJsonValidationErrors('amount');

        $this->postJson('/api/bills/payments', [
            'provider_id' => $provider->id,
            'account_number' => '099123456',
        ])->assertStatus(422)
            ->assertJsonValidationErrors('amount');
    }

    public function test_utility_quote_is_stable_and_payment_uses_the_biller_amount(): void
    {
        $user = User::factory()->create();
        $this->fund($user, 200000);
        Sanctum::actingAs($user);

        $provider = $this->provider('yesc');

        $quote = $this->postJson('/api/bills/quotes', [
            'provider_id' => $provider->id,
            'account_number' => 'YGN 123 456',
        ])->assertOk()
            ->assertJsonPath('quote.kind', BillPayment::KIND_BILL)
            ->assertJsonPath('quote.account_number', 'YGN123456');

        $amount = (int) $quote->json('quote.total');
        $this->assertGreaterThan(0, $amount);
        $this->assertNotEmpty($quote->json('quote.bill.customer_name'));
        $this->assertNotEmpty($quote->json('quote.bill.due_date'));

        $again = $this->postJson('/api/bills/quotes', [
            'provider_id' => $provider->id,
            'account_number' => 'YGN123456',
        ])->assertOk();

        $this->assertSame($amount, (int) $again->json('quote.total'));

        $payment = $this->postJson('/api/bills/payments', [
            'provider_id' => $provider->id,
            'account_number' => 'YGN123456',
            'amount' => 1,
        ])->assertCreated()
            ->assertJsonPath('payment.kind', BillPayment::KIND_BILL)
            ->assertJsonPath('payment.total', $amount)
            ->assertJsonPath('wallet.balance', 200000 - $amount);

        $this->assertNotEmpty($payment->json('payment.customer_name'));
        $this->assertSame(200000 - $amount, $this->walletBalance($user));
    }

    public function test_phone_numbers_are_normalised_and_invalid_numbers_rejected(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $provider = $this->provider('mpt');

        foreach (['09 123 456 789', '+959123456789', '959123456789'] as $number) {
            $this->postJson('/api/bills/quotes', [
                'provider_id' => $provider->id,
                'account_number' => $number,
                'amount' => 1000,
            ])->assertOk()->assertJsonPath('quote.account_number', '+959123456789');
        }

        $this->postJson('/api/bills/quotes', [
            'provider_id' => $provider->id,
            'account_number' => '12345',
            'amount' => 1000,
        ])->assertStatus(422)->assertJsonValidationErrors('account_number');
    }

    public function test_a_package_must_belong_to_the_selected_provider(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $mpt = $this->provider('mpt');
        $atom = $this->provider('atom');
        $atomProduct = BillProduct::query()->where('bill_provider_id', $atom->id)->firstOrFail();

        $this->postJson('/api/bills/quotes', [
            'provider_id' => $mpt->id,
            'account_number' => '09123456789',
            'product_id' => $atomProduct->id,
        ])->assertStatus(422)->assertJsonValidationErrors('product_id');
    }

    public function test_insufficient_wallet_balance_leaves_no_payment_behind(): void
    {
        $user = User::factory()->create();
        $this->fund($user, 3000);
        Sanctum::actingAs($user);

        $provider = $this->provider('mpt');
        $product = BillProduct::query()
            ->where('bill_provider_id', $provider->id)
            ->where('type', BillProduct::TYPE_DATA)
            ->where('amount', 12000)
            ->firstOrFail();

        $this->postJson('/api/bills/payments', [
            'provider_id' => $provider->id,
            'account_number' => '09123456789',
            'product_id' => $product->id,
        ])->assertStatus(422)->assertJsonValidationErrors('wallet');

        $this->assertSame(3000, $this->walletBalance($user));
        $this->assertSame(0, BillPayment::query()->count());
        $this->assertSame(0, BillAccount::query()->count());
    }

    public function test_payment_history_is_owner_only_and_paginates(): void
    {
        $user = User::factory()->create();
        $this->fund($user, 100000);
        Sanctum::actingAs($user);

        $provider = $this->provider('mpt');

        foreach ([1000, 2000] as $amount) {
            $this->postJson('/api/bills/payments', [
                'provider_id' => $provider->id,
                'account_number' => '09123456789',
                'amount' => $amount,
            ])->assertCreated();
        }

        $page = $this->getJson('/api/bills/payments?limit=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('has_more', true);

        $newestId = (int) $page->json('data.0.id');

        $this->getJson('/api/bills/payments?limit=1&before_id='.$newestId)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('has_more', false);

        $other = User::factory()->create();
        Sanctum::actingAs($other);

        $this->getJson('/api/bills/payments/'.$newestId)->assertNotFound();
        $this->getJson('/api/bills/payments')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_saved_accounts_can_be_added_listed_and_removed_by_the_owner(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $provider = $this->provider('ycdc-water');

        $account = $this->postJson('/api/bills/accounts', [
            'provider_id' => $provider->id,
            'account_number' => 'YCDC 9988',
            'nickname' => 'Home',
        ])->assertCreated()
            ->assertJsonPath('account.account_number', 'YCDC9988')
            ->assertJsonPath('account.provider.slug', 'ycdc-water');

        $accountId = (int) $account->json('account.id');

        $this->getJson('/api/bills/accounts')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $accountId);

        $other = User::factory()->create();
        Sanctum::actingAs($other);

        $this->deleteJson('/api/bills/accounts/'.$accountId)->assertNotFound();

        Sanctum::actingAs($user);
        $this->deleteJson('/api/bills/accounts/'.$accountId)->assertNoContent();
        $this->assertDatabaseMissing('bill_accounts', ['id' => $accountId]);
    }

    public function test_bill_endpoints_require_authentication(): void
    {
        $this->getJson('/api/bills')->assertUnauthorized();
        $this->postJson('/api/bills/payments', [])->assertUnauthorized();
    }
}
