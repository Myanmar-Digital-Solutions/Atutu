<?php

namespace Tests\Feature;

use App\Modules\Payments\Contracts\HostedPaymentGateway;
use App\Modules\Payments\Drivers\WavePaymentGateway;
use Illuminate\Support\Facades\Http;
use Tests\Support\Conformance\HostedPaymentGatewayConformance;

class WavePaymentGatewayConformanceTest extends HostedPaymentGatewayConformance
{
    private const SECRET = 'wave-conformance-secret';

    private const BASE_URL = 'https://testpayments.wavemoney.io:8107';

    protected function hostedGateway(): HostedPaymentGateway
    {
        return new WavePaymentGateway;
    }

    protected function configureProvider(): void
    {
        config([
            'atutu.payments.hosted.wave.enabled' => true,
            'atutu.payments.hosted.wave.base_url' => self::BASE_URL,
            'atutu.payments.hosted.wave.auth_url' => null,
            'atutu.payments.hosted.wave.merchant_id' => 'wave-merchant',
            'atutu.payments.hosted.wave.secret' => self::SECRET,
            'atutu.payments.hosted.wave.merchant_name' => 'Atutu',
            'atutu.payments.hosted.wave.frontend_result_url' => 'https://staging.example.com/wallet',
            'atutu.payments.hosted.wave.backend_result_url' => 'https://staging.example.com/api/v1/webhooks/wave',
            'atutu.payments.hosted.wave.time_to_live' => 600,
        ]);
    }

    protected function fakeCreateSuccess(): void
    {
        Http::fake([
            self::BASE_URL.'/payment' => Http::response([
                'message' => 'success',
                'transaction_id' => 'TX-CONFORMANCE',
            ]),
        ]);
    }

    protected function createPayload(): array
    {
        return [
            'amount' => 5000,
            'currency' => 'ATT',
            'order_id' => '1',
            'merchant_reference_id' => 'PAY-CONF-0001',
            'description' => 'Conformance top-up',
            'items' => [['name' => 'Wallet top-up', 'amount' => 5000]],
        ];
    }

    protected function callbackPayload(array $overrides = []): array
    {
        $payload = array_merge([
            'status' => 'PAYMENT_CONFIRMED',
            'merchantId' => 'wave-merchant',
            'orderId' => '1',
            'merchantReferenceId' => 'PAY-CONF-0001',
            'frontendResultUrl' => 'https://staging.example.com/wallet',
            'backendResultUrl' => 'https://staging.example.com/api/v1/webhooks/wave',
            'initiatorMsisdn' => '9791000123',
            'amount' => '5000',
            'timeToLiveSeconds' => 600,
            'transactionId' => 'WAVE-TX-CONF',
            'paymentRequestId' => 'WAVE-PR-CONF',
            'requestTime' => '2026-11-07T12:00:00',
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

    protected function successStatus(): string
    {
        return 'PAYMENT_CONFIRMED';
    }

    protected function tamperedCallbackPayload(): array
    {
        $payload = $this->callbackPayload();
        $payload['amount'] = '999999';

        return $payload;
    }

    protected function failureStatus(): string
    {
        return 'INSUFFICIENT_BALANCE';
    }
}