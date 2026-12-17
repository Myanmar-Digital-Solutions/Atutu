<?php

namespace Tests\Feature;

use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PaymentTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function cardPayload(array $overrides = []): array
    {
        return array_merge([
            'type' => 'card',
            'card_number' => '4242 4242 4242 4242',
            'holder_name' => 'Aung Aung',
            'exp_month' => 12,
            'exp_year' => now()->year + 3,
            'cvv' => '123',
        ], $overrides);
    }

    public function test_users_can_add_store_and_default_payment_methods_safely(): void
    {
        Storage::fake('local');

        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $card = $this->postJson('/api/payment-methods', $this->cardPayload())
            ->assertCreated()
            ->assertJsonPath('type', 'card')
            ->assertJsonPath('brand', 'Visa')
            ->assertJsonPath('last4', '4242')
            ->assertJsonPath('is_default', true)
            ->json();

        $this->assertArrayNotHasKey('token', $card);

        $wallet = $this->post('/api/payment-methods', [
            'type' => 'mobile_wallet',
            'provider' => 'KBZPay',
            'wallet_phone' => '09777777777',
            'receipt' => UploadedFile::fake()->image('slip.png'),
        ], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('is_default', false)
            ->assertJsonPath('status', PaymentMethod::STATUS_PENDING_REVIEW)
            ->assertJsonPath('has_receipt', true)
            ->json();

        $this->assertDatabaseHas('payment_methods', [
            'id' => $wallet['id'],
            'type' => 'mobile_wallet',
            'brand' => 'KBZPAY',
            'status' => PaymentMethod::STATUS_PENDING_REVIEW,
        ]);

        // Pending accounts cannot be used or promoted until a reviewer approves them.
        $this->postJson('/api/payment-methods/'.$wallet['id'].'/default')
            ->assertUnprocessable();

        $reviewer = User::factory()->create(['is_admin' => true]);
        $approved = app(PaymentService::class)->approveMethod(
            PaymentMethod::query()->findOrFail($wallet['id']),
            $reviewer,
        );
        $this->assertSame(PaymentMethod::STATUS_ACTIVE, $approved->status);

        $this->postJson('/api/payment-methods/'.$wallet['id'].'/default')
            ->assertOk()
            ->assertJsonPath('is_default', true);

        $this->assertDatabaseHas('payment_methods', [
            'id' => $card['id'],
            'is_default' => false,
        ]);

        $this->patchJson('/api/payment-methods/'.$wallet['id'], [
            'holder_name' => 'Daw Mya',
        ])
            ->assertOk()
            ->assertJsonPath('holder_name', 'Daw Mya');

        $this->deleteJson('/api/payment-methods/'.$wallet['id'])->assertNoContent();

        $this->assertDatabaseHas('payment_methods', [
            'id' => $wallet['id'],
            'status' => PaymentMethod::STATUS_REVOKED,
        ]);

        $this->assertDatabaseHas('payment_methods', [
            'id' => $card['id'],
            'is_default' => true,
        ]);
    }

    public function test_manual_top_ups_stay_pending_until_a_reviewer_approves_the_receipt(): void
    {
        Storage::fake('local');

        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->post('/api/payment-methods', [
            'type' => 'bank',
            'provider' => 'KBZ Bank',
            'account_number' => '0099887766',
            'receipt' => UploadedFile::fake()->image('proof.png'),
        ], ['Accept' => 'application/json'])->assertCreated();

        $method = PaymentMethod::query()->where('user_id', $user->id)->firstOrFail();
        $reviewer = User::factory()->create(['is_admin' => true]);
        app(PaymentService::class)->approveMethod($method, $reviewer);

        $response = $this->post('/api/wallet/topups', [
            'amount' => 5000,
            'payment_method_id' => $method->id,
            'receipt' => UploadedFile::fake()->image('transfer.png'),
        ], ['Accept' => 'application/json'])
            ->assertStatus(202)
            ->assertJsonPath('pending', true)
            ->assertJsonPath('transaction', null)
            ->assertJsonPath('wallet.balance', 0)
            ->json();

        $payment = Payment::query()->findOrFail($response['payment']['id']);
        $this->assertSame(Payment::STATUS_PENDING, $payment->status);
        $this->assertSame('manual', $payment->gateway);

        app(WalletService::class)->approveTopUp($payment, $reviewer);

        $this->getJson('/api/wallet')->assertOk()->assertJsonPath('balance', 5000);
        $this->getJson('/api/payments')
            ->assertOk()
            ->assertJsonPath('data.0.status', Payment::STATUS_SUCCEEDED);
    }

    public function test_card_numbers_are_validated_and_never_stored_in_full(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->postJson('/api/payment-methods', $this->cardPayload([
            'card_number' => '123',
        ]))->assertUnprocessable();

        $this->postJson('/api/payment-methods', $this->cardPayload([
            'exp_month' => 13,
        ]))->assertUnprocessable();

        $method = $this->postJson('/api/payment-methods', $this->cardPayload())->json();

        $stored = PaymentMethod::query()->findOrFail($method['id']);

        $this->assertStringStartsWith('mock_card_', $stored->token);
        $this->assertStringNotContainsString('4242424242424242', json_encode($stored->getAttributes()));
    }

    public function test_users_cannot_touch_another_users_payment_method(): void
    {
        $owner = User::factory()->create();
        $intruder = User::factory()->create();

        $method = $this->actingAsSanctum($owner)
            ->postJson('/api/payment-methods', $this->cardPayload())
            ->json();

        Sanctum::actingAs($intruder);

        $this->deleteJson('/api/payment-methods/'.$method['id'])->assertNotFound();
        $this->postJson('/api/payment-methods/'.$method['id'].'/default')->assertNotFound();
    }

    public function test_wallet_top_ups_credit_the_ledger_and_respect_limits(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->getJson('/api/wallet')
            ->assertOk()
            ->assertJsonPath('balance', 0);

        $method = $this->postJson('/api/payment-methods', $this->cardPayload())->json();

        $this->postJson('/api/wallet/topups', [
            'amount' => 5000,
            'payment_method_id' => $method['id'],
        ])
            ->assertCreated()
            ->assertJsonPath('wallet.balance', 5000)
            ->assertJsonPath('payment.status', 'succeeded')
            ->assertJsonPath('transaction.reason', 'topup')
            ->assertJsonPath('transaction.balance_after', 5000);

        $this->postJson('/api/wallet/topups', [
            'amount' => 100,
            'payment_method_id' => $method['id'],
        ])->assertUnprocessable();

        $this->getJson('/api/wallet/transactions')
            ->assertOk()
            ->assertJsonPath('data.0.reason', 'topup')
            ->assertJsonPath('data.0.amount', 5000);

        $this->getJson('/api/payments')
            ->assertOk()
            ->assertJsonPath('data.0.amount', 5000);
    }

    public function test_admin_payment_detail_shows_the_wallet_account_it_touched(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $method = $this->postJson('/api/payment-methods', $this->cardPayload())->json();
        $payment = Payment::query()->findOrFail(
            $this->postJson('/api/wallet/topups', [
                'amount' => 5000,
                'payment_method_id' => $method['id'],
            ])->json('payment.id')
        );

        $wallet = app(WalletService::class)->wallet($user);

        $this->actingAs(User::factory()->admin()->create());

        $this->get(route('admin.payments.show', $payment))
            ->assertOk()
            ->assertSee('Wallet account')
            ->assertSee('Open wallet ledger')
            ->assertSee(trim(chunk_split($wallet->account_number, 4, ' ')), false)
            ->assertSee('Wallet ledger entries')
            ->assertSee('Payment gateway clearing')
            ->assertSee('+5,000', false);
    }

    private function actingAsSanctum(User $user): static
    {
        Sanctum::actingAs($user);

        return $this;
    }
}
