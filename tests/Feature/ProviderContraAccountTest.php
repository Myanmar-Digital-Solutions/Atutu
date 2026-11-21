<?php

namespace Tests\Feature;

use App\Modules\Payments\Models\Payment;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\Wallet;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProviderContraAccountTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'wave-contra-secret';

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

    public function test_gateway_account_is_idempotent_and_validates_the_provider(): void
    {
        $wallets = app(WalletService::class);

        $account = $wallets->gatewayAccount('wave');
        $this->assertSame('gateway:wave', $account->code);
        $this->assertSame(Wallet::TYPE_SYSTEM, $account->type);
        $this->assertTrue($account->is($wallets->gatewayAccount('WAVE')));

        // The legacy clearing account is a distinct wallet and stays resolvable.
        $this->assertFalse($account->is($wallets->system(WalletService::ACCOUNT_GATEWAY)));

        $this->expectException(InvalidArgumentException::class);
        $wallets->gatewayAccount('bad provider!');
    }

    public function test_unknown_system_account_is_still_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        app(WalletService::class)->system('not_a_real_account');
    }

    public function test_wave_top_up_settles_against_the_provider_contra_account(): void
    {
        Http::fake([
            'https://testpayments.wavemoney.io:8107/payment' => Http::response([
                'message' => 'success',
                'transaction_id' => 'TX-CONTRA',
            ]),
        ]);

        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->postJson('/api/v1/wallet/topups/wave', ['amount' => 5000])->assertStatus(202);

        $payment = Payment::query()->firstOrFail();

        $this->postJson('/api/v1/payments/wave/callback', $this->callbackPayload($payment))
            ->assertOk()
            ->assertJsonPath('data.payment_status', Payment::STATUS_SUCCEEDED);

        $this->assertSame(5000, (int) Wallet::query()->where('user_id', $user->id)->value('balance'));

        $provider = Wallet::query()->where('code', 'gateway:wave')->firstOrFail();
        $this->assertSame(-5000, (int) $provider->balance);

        // The legacy gateway account is untouched by hosted Wave settlements.
        $legacy = Wallet::query()->where('code', 'gateway')->first();
        $this->assertSame(0, (int) ($legacy->balance ?? 0));

        // Two legs, zero sum, same entry group.
        $this->assertSame(0, (int) WalletTransaction::query()->sum(
            DB::raw("CASE WHEN type = 'credit' THEN amount ELSE -amount END")
        ));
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
            'transactionId' => 'WAVE-TX-CONTRA',
            'paymentRequestId' => 'WAVE-PR-CONTRA',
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
