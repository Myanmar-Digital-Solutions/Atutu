<?php

namespace Tests\Feature;

use App\Modules\Payments\Models\Payment;
use App\Modules\Shop\Models\Order;
use App\Modules\Shop\Models\Product;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\Wallet;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class WavePaymentTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'wave-test-secret';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'atutu.payments.hosted.wave.enabled' => true,
            'atutu.payments.hosted.wave.base_url' => 'https://testpayments.wavemoney.io:8107',
            'atutu.payments.hosted.wave.auth_url' => null,
            'atutu.payments.hosted.wave.merchant_id' => 'wave-merchant',
            'atutu.payments.hosted.wave.secret' => self::SECRET,
            'atutu.payments.hosted.wave.merchant_name' => 'Atutu',
            'atutu.payments.hosted.wave.frontend_result_url' => 'https://staging.example.com/wallet',
            'atutu.payments.hosted.wave.backend_result_url' => 'https://staging.example.com/api/v1/payments/wave/callback',
            'atutu.payments.hosted.wave.time_to_live' => 600,
        ]);
    }

    private function product(): Product
    {
        return Product::query()->create([
            'name' => 'Wave Tote',
            'slug' => 'wave-tote-'.uniqid(),
            'sku' => 'WAVE-'.uniqid(),
            'price' => 5000,
            'currency' => 'ATT',
            'stock_quantity' => 3,
            'is_active' => true,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function callbackPayload(Payment $payment, array $overrides = []): array
    {
        $payload = array_merge([
            'status' => 'PAYMENT_CONFIRMED',
            'merchantId' => 'wave-merchant',
            'orderId' => (string) $payment->id,
            'merchantReferenceId' => (string) $payment->gateway_reference,
            'frontendResultUrl' => 'https://staging.example.com/wallet',
            'backendResultUrl' => 'https://staging.example.com/api/v1/payments/wave/callback',
            'initiatorMsisdn' => '9791000123',
            'amount' => (string) $payment->amount,
            'timeToLiveSeconds' => 600,
            'paymentDescription' => 'Test payment',
            'currency' => 'ATT',
            'transactionId' => 'WAVE-TX-1',
            'paymentRequestId' => 'WAVE-PR-1',
            'requestTime' => '2026-11-06T12:00:00',
        ], $overrides);

        $payload['hashValue'] = hash_hmac('sha256', implode('', [
            $payload['status'],
            $payload['timeToLiveSeconds'],
            $payload['merchantId'],
            $payload['orderId'],
            $payload['amount'],
            $payload['backendResultUrl'],
            $payload['merchantReferenceId'],
            $payload['initiatorMsisdn'],
            $payload['transactionId'],
            $payload['paymentRequestId'],
            $payload['requestTime'],
        ]), self::SECRET);

        return $payload;
    }

    public function test_wallet_top_up_starts_a_signed_wave_payment(): void
    {
        Http::fake([
            'https://testpayments.wavemoney.io:8107/payment' => Http::response([
                'message' => 'success',
                'transaction_id' => 'TX-123',
            ]),
        ]);

        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $response = $this->postJson('/api/v1/wallet/topups/wave', ['amount' => 5000]);

        $response->assertStatus(202)
            ->assertJsonPath('data.pending', true)
            ->assertJsonPath('data.payment.status', Payment::STATUS_PENDING)
            ->assertJsonPath('data.payment.gateway', 'wave');

        $this->assertStringContainsString(
            'transaction_id=TX-123',
            (string) $response->json('data.redirect_url'),
        );

        $payment = Payment::query()->firstOrFail();
        $this->assertSame('wave', $payment->gateway);
        $this->assertSame('TX-123', $payment->channel_reference);
        $this->assertSame($payment->reference, $payment->gateway_reference);
        $this->assertSame(5000, $payment->amount);

        Http::assertSent(function ($request): bool {
            $data = $request->data();
            $expected = hash_hmac('sha256', implode('', [
                $data['time_to_live_in_seconds'],
                $data['merchant_id'],
                $data['order_id'],
                $data['amount'],
                $data['backend_result_url'],
                $data['merchant_reference_id'],
            ]), self::SECRET);

            return $request->url() === 'https://testpayments.wavemoney.io:8107/payment'
                && $data['merchant_id'] === 'wave-merchant'
                && $data['hash'] === $expected;
        });
    }

    public function test_verified_callback_credits_the_wallet_once(): void
    {
        Http::fake([
            'https://testpayments.wavemoney.io:8107/payment' => Http::response([
                'message' => 'success',
                'transaction_id' => 'TX-456',
            ]),
        ]);

        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->postJson('/api/v1/wallet/topups/wave', ['amount' => 5000])
            ->assertStatus(202);

        $payment = Payment::query()->firstOrFail();
        $payload = $this->callbackPayload($payment);

        $this->postJson('/api/v1/payments/wave/callback', $payload)
            ->assertOk()
            ->assertJsonPath('data.payment_status', Payment::STATUS_SUCCEEDED);

        $this->assertSame(Payment::STATUS_SUCCEEDED, $payment->refresh()->status);
        $this->assertSame(5000, (int) Wallet::query()->where('user_id', $user->id)->value('balance'));
        $this->assertSame(1, WalletTransaction::query()->where('user_id', $user->id)->count());

        $this->postJson('/api/v1/payments/wave/callback', $payload)->assertOk();

        $this->assertSame(5000, (int) Wallet::query()->where('user_id', $user->id)->value('balance'));
        $this->assertSame(1, WalletTransaction::query()->where('user_id', $user->id)->count());

        $this->assertDatabaseHas('payment_settlements', [
            'payment_id' => $payment->id,
            'module' => 'wallet',
            'event' => 'wallet.topup_settled',
            'status' => 'settled',
            'amount' => 5000,
        ]);
        $this->assertDatabaseCount('payment_settlements', 1);
    }

    public function test_forged_callback_is_rejected(): void
    {
        Http::fake([
            'https://testpayments.wavemoney.io:8107/payment' => Http::response([
                'message' => 'success',
                'transaction_id' => 'TX-789',
            ]),
        ]);

        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->postJson('/api/v1/wallet/topups/wave', ['amount' => 5000])
            ->assertStatus(202);

        $payment = Payment::query()->firstOrFail();
        $payload = $this->callbackPayload($payment);
        $payload['amount'] = '999999';

        $this->postJson('/api/v1/payments/wave/callback', $payload)->assertStatus(401);

        $this->assertSame(Payment::STATUS_PENDING, $payment->refresh()->status);
        $this->assertSame(0, WalletTransaction::query()->where('user_id', $user->id)->count());
    }

    public function test_failed_wave_status_does_not_credit_the_wallet(): void
    {
        Http::fake([
            'https://testpayments.wavemoney.io:8107/payment' => Http::response([
                'message' => 'success',
                'transaction_id' => 'TX-000',
            ]),
        ]);

        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->postJson('/api/v1/wallet/topups/wave', ['amount' => 5000])
            ->assertStatus(202);

        $payment = Payment::query()->firstOrFail();

        $this->postJson('/api/v1/payments/wave/callback', $this->callbackPayload($payment, [
            'status' => 'INSUFFICIENT_BALANCE',
        ]))->assertOk();

        $payment->refresh();
        $this->assertSame(Payment::STATUS_FAILED, $payment->status);
        $this->assertStringContainsString('insufficient balance', (string) $payment->failure_reason);
        $this->assertSame(0, WalletTransaction::query()->where('user_id', $user->id)->count());
    }

    public function test_order_is_paid_only_after_a_verified_callback(): void
    {
        Http::fake([
            'https://testpayments.wavemoney.io:8107/payment' => Http::response([
                'message' => 'success',
                'transaction_id' => 'TX-ORDER',
            ]),
        ]);

        $user = User::factory()->create();
        $product = $this->product();
        Sanctum::actingAs($user);

        $this->postJson('/api/v1/shop/cart', [
            'product_id' => $product->id,
            'quantity' => 1,
        ])->assertOk();

        $orderId = (int) $this->postJson('/api/v1/orders', [
            'shipping_address' => [
                'name' => 'Aung Aung',
                'phone' => '09777777777',
                'address' => 'No. 12, Bogyoke Road',
                'city' => 'Yangon',
            ],
        ])->assertCreated()->json('data.id');

        $this->postJson('/api/v1/orders/'.$orderId.'/pay', ['provider' => 'wave'])
            ->assertStatus(202)
            ->assertJsonPath('data.payment.status', Payment::STATUS_PENDING);

        $order = Order::query()->findOrFail($orderId);
        $payment = Payment::query()->where('subject_id', $order->id)->firstOrFail();
        $this->assertSame(Order::PAYMENT_UNPAID, $order->payment_status);

        $this->postJson('/api/v1/payments/wave/callback', $this->callbackPayload($payment))
            ->assertOk();

        $order->refresh();
        $this->assertSame(Order::PAYMENT_PAID, $order->payment_status);
        $this->assertSame(Order::STATUS_PROCESSING, $order->status);
        $this->assertNotNull($order->paid_at);
        $this->assertSame(Payment::STATUS_SUCCEEDED, $payment->refresh()->status);

        $this->assertDatabaseHas('payment_settlements', [
            'payment_id' => $payment->id,
            'module' => 'shop',
            'event' => 'order.settled',
            'status' => 'settled',
            'handler' => 'ShopOrderSettlementHandler',
            'amount' => $order->total,
            'reference' => $payment->gateway_reference,
        ]);

        $wallets = app(WalletService::class);
        $this->assertSame(-5000, (int) $wallets->system('gateway:wave')->refresh()->balance);
        $this->assertSame(5000, (int) $wallets->system(WalletService::ACCOUNT_SHOP_CLEARING)->refresh()->balance);
    }
}
