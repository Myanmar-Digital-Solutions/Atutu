<?php

namespace Tests\Feature;

use App\Modules\Payments\Models\Payment;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\LedgerReconciliation;
use App\Modules\Wallet\Models\Wallet;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\ReconciliationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class GenericWebhookTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'generic-webhook-secret';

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
            'atutu.payments.hosted.wave.backend_result_url' => 'https://staging.example.com/api/v1/webhooks/wave',
            'atutu.payments.hosted.wave.time_to_live' => 600,
        ]);
    }

    private function startTopUp(): Payment
    {
        Http::fake([
            'https://testpayments.wavemoney.io:8107/payment' => Http::response([
                'message' => 'success',
                'transaction_id' => 'TX-GENERIC',
            ]),
        ]);

        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->postJson('/api/v1/wallet/topups/wave', ['amount' => 5000])->assertStatus(202);

        return Payment::query()->firstOrFail();
    }

    public function test_generic_webhook_settles_and_is_idempotent(): void
    {
        $payment = $this->startTopUp();
        $payload = $this->callbackPayload($payment);

        $this->postJson('/api/v1/webhooks/wave', $payload)
            ->assertOk()
            ->assertJsonPath('data.payment_status', Payment::STATUS_SUCCEEDED);

        $this->assertSame(5000, (int) Wallet::query()->where('user_id', $payment->user_id)->value('balance'));
        $this->assertSame(1, WalletTransaction::query()->where('user_id', $payment->user_id)->count());

        // Replay must not credit again.
        $this->postJson('/api/v1/webhooks/wave', $payload)->assertOk();
        $this->assertSame(5000, (int) Wallet::query()->where('user_id', $payment->user_id)->value('balance'));
        $this->assertSame(1, WalletTransaction::query()->where('user_id', $payment->user_id)->count());
    }

    public function test_generic_webhook_rejects_a_tampered_signature(): void
    {
        $payment = $this->startTopUp();
        $payload = $this->callbackPayload($payment);
        $payload['amount'] = '999999';

        $this->postJson('/api/v1/webhooks/wave', $payload)->assertStatus(401);
        $this->assertSame(Payment::STATUS_PENDING, $payment->refresh()->status);
    }

    public function test_unknown_provider_returns_404(): void
    {
        $this->postJson('/api/v1/webhooks/unknown_provider', ['status' => 'PAYMENT_CONFIRMED'])
            ->assertStatus(404);
    }

    public function test_legacy_wave_callback_route_still_settles(): void
    {
        $payment = $this->startTopUp();

        $this->postJson('/api/v1/payments/wave/callback', $this->callbackPayload($payment))
            ->assertOk()
            ->assertJsonPath('data.payment_status', Payment::STATUS_SUCCEEDED);
    }

    public function test_sandbox_payment_completes_end_to_end_with_a_matching_reconciliation(): void
    {
        $payment = $this->startTopUp();

        // request -> provider -> webhook -> two ledger legs -> visible in wallet.
        $this->postJson('/api/v1/webhooks/wave', $this->callbackPayload($payment))->assertOk();

        $this->assertSame(5000, (int) Wallet::query()->where('user_id', $payment->user_id)->value('balance'));
        $this->assertSame(2, WalletTransaction::query()->where('reference_id', $payment->id)->count());

        // The contra leg landed in the per-provider account.
        $this->assertSame(-5000, (int) Wallet::query()->where('code', 'gateway:wave')->value('balance'));

        // ...and reconciliation matches with zero variance.
        $row = app(ReconciliationService::class)->reconcile('wave')->first();
        $this->assertSame(0, $row->variance);
        $this->assertSame(LedgerReconciliation::STATUS_MATCHED, $row->status);

        // The ledger still nets to zero.
        $this->artisan('ledger:verify')->assertExitCode(0);
    }

    /**
     * @return array<string, mixed>
     */
    private function callbackPayload(Payment $payment): array
    {
        $payload = [
            'status' => 'PAYMENT_CONFIRMED',
            'merchantId' => 'wave-merchant',
            'orderId' => (string) $payment->id,
            'merchantReferenceId' => (string) $payment->gateway_reference,
            'frontendResultUrl' => 'https://staging.example.com/wallet',
            'backendResultUrl' => 'https://staging.example.com/api/v1/webhooks/wave',
            'initiatorMsisdn' => '9791000123',
            'amount' => (string) $payment->amount,
            'timeToLiveSeconds' => 600,
            'paymentDescription' => 'Test payment',
            'currency' => 'ATT',
            'transactionId' => 'WAVE-TX-GENERIC',
            'paymentRequestId' => 'WAVE-PR-GENERIC',
            'requestTime' => '2026-11-07T12:00:00',
        ];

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
}
