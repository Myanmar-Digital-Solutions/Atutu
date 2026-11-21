<?php

namespace App\Modules\Payments\Drivers;

use App\Modules\Payments\Contracts\HostedPaymentGateway;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * WavePay hosted payment gateway (Pay with Wave).
 *
 * Requests are HMAC-SHA256 signed and the buyer is redirected to the Wave
 * payment page. Only a callback whose hash verifies and whose status is
 * PAYMENT_CONFIRMED may be treated as a successful payment.
 */
class WavePaymentGateway implements HostedPaymentGateway
{
    public function name(): string
    {
        return 'wave';
    }

    public function mode(): string
    {
        $config = (array) config('atutu.payments.hosted.wave', []);
        $mode = strtolower(trim((string) ($config['mode'] ?? '')));

        if (in_array($mode, ['sandbox', 'live'], true)) {
            return $mode;
        }

        $host = (string) parse_url((string) ($config['base_url'] ?? ''), PHP_URL_HOST);

        return str_contains($host, 'test') ? 'sandbox' : 'live';
    }

    public function createPayment(array $payload): array
    {
        $config = $this->configuration();

        $fields = [
            'time_to_live_in_seconds' => (string) $config['time_to_live'],
            'merchant_id' => $config['merchant_id'],
            'order_id' => (string) $payload['order_id'],
            'merchant_reference_id' => (string) $payload['merchant_reference_id'],
            'frontend_result_url' => $config['frontend_result_url'],
            'backend_result_url' => $config['backend_result_url'],
            'amount' => (string) $payload['amount'],
            'payment_description' => (string) $payload['description'],
            'merchant_name' => $config['merchant_name'],
            'items' => json_encode($payload['items'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ];

        $fields['hash'] = hash_hmac('sha256', implode('', [
            $fields['time_to_live_in_seconds'],
            $fields['merchant_id'],
            $fields['order_id'],
            $fields['amount'],
            $fields['backend_result_url'],
            $fields['merchant_reference_id'],
        ]), $config['secret']);

        $response = Http::asForm()
            ->acceptJson()
            ->timeout(20)
            ->post(rtrim($config['base_url'], '/').'/payment', $fields);

        $body = $response->json();

        if (! $response->successful() || ! is_array($body) || blank($body['transaction_id'] ?? null)) {
            $message = is_array($body)
                ? (string) ($body['message'] ?? 'Wave rejected the payment request.')
                : 'Wave rejected the payment request.';

            throw new RuntimeException('WavePay: '.$message);
        }

        return [
            'transaction_id' => (string) $body['transaction_id'],
            'redirect_url' => $this->authenticateUrl($config, (string) $body['transaction_id']),
        ];
    }

    public function verifyCallback(array $payload): bool
    {
        $config = $this->configuration();
        $merchantId = (string) ($payload['merchantId'] ?? '');
        $hash = (string) ($payload['hashValue'] ?? '');

        if ($merchantId !== $config['merchant_id'] || $hash === '') {
            return false;
        }

        return hash_equals($this->callbackSignature($payload, $config), $hash);
    }

    public function callbackReference(array $payload): ?string
    {
        $reference = $payload['merchantReferenceId'] ?? null;

        return is_scalar($reference) && (string) $reference !== '' ? (string) $reference : null;
    }

    public function isSuccessfulStatus(string $status): bool
    {
        return $status === 'PAYMENT_CONFIRMED';
    }

    public function failureReason(string $status): string
    {
        return match ($status) {
            'TRANSACTION_TIMED_OUT' => 'The Wave payment timed out.',
            'SCHEDULER_TRANSACTION_TIMED_OUT' => 'The Wave payment expired before it was completed.',
            'INSUFFICIENT_BALANCE' => 'The Wave wallet has insufficient balance.',
            'ACCOUNT_LOCKED' => 'The Wave account is locked.',
            'BILL_COLLECTION_FAILED' => 'Wave could not collect the payment.',
            'PAYMENT_REQUEST_CANCELLED' => 'The Wave payment was cancelled.',
            default => 'The Wave payment was not completed ('.$status.').',
        };
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>|null  $config
     */
    public function callbackSignature(array $payload, ?array $config = null): string
    {
        $config ??= $this->configuration();

        return hash_hmac('sha256', implode('', [
            $this->value($payload['status'] ?? null),
            $this->value($payload['timeToLiveSeconds'] ?? null),
            $this->value($payload['merchantId'] ?? null),
            $this->value($payload['orderId'] ?? null),
            $this->value($payload['amount'] ?? null),
            $this->value($payload['backendResultUrl'] ?? null),
            $this->value($payload['merchantReferenceId'] ?? null),
            $this->value($payload['initiatorMsisdn'] ?? null),
            $this->value($payload['transactionId'] ?? null),
            $this->value($payload['paymentRequestId'] ?? null),
            $this->value($payload['requestTime'] ?? null),
        ]), $config['secret']);
    }

    /**
     * @return array<string, mixed>
     */
    private function configuration(): array
    {
        $config = (array) config('atutu.payments.hosted.wave', []);

        if (($config['enabled'] ?? false) !== true) {
            throw new RuntimeException('WavePay is not enabled for this environment.');
        }

        foreach (['merchant_id', 'secret', 'frontend_result_url', 'backend_result_url'] as $key) {
            if (blank($config[$key] ?? null)) {
                throw new RuntimeException("WavePay is missing the {$key} setting.");
            }
        }

        return $config;
    }

    /**
     * Wave hashes null values as the literal string "null".
     */
    private function value(mixed $value): string
    {
        if ($value === null) {
            return 'null';
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        return (string) $value;
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function authenticateUrl(array $config, string $transactionId): string
    {
        $auth = (string) ($config['auth_url'] ?? '');

        if ($auth === '') {
            $auth = rtrim((string) $config['base_url'], '/').'/authenticate';
        }

        return $auth.(str_contains($auth, '?') ? '&' : '?').'transaction_id='.urlencode($transactionId);
    }
}
