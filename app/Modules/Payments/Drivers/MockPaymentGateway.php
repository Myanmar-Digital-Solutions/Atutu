<?php

namespace App\Modules\Payments\Drivers;

use App\Modules\Payments\Contracts\PaymentGateway;
use Illuminate\Support\Str;

/**
 * Deterministic local gateway: tokenizes and settles without external calls.
 * Pass metadata.simulate_failure = true to exercise decline handling.
 */
class MockPaymentGateway implements PaymentGateway
{
    public function name(): string
    {
        return 'mock';
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{token: string, brand: ?string, last4: ?string, exp_month: ?int, exp_year: ?int}
     */
    public function tokenize(array $payload): array
    {
        $type = (string) ($payload['type'] ?? 'card');

        if ($type === 'card') {
            $digits = $this->digits((string) ($payload['card_number'] ?? ''));
            $brand = match (true) {
                str_starts_with($digits, '4') => 'Visa',
                str_starts_with($digits, '5') => 'Mastercard',
                str_starts_with($digits, '62') => 'UnionPay',
                default => 'Card',
            };

            return [
                'token' => 'mock_card_'.Str::random(32),
                'brand' => $brand,
                'last4' => substr($digits, -4),
                'exp_month' => isset($payload['exp_month']) ? (int) $payload['exp_month'] : null,
                'exp_year' => isset($payload['exp_year']) ? (int) $payload['exp_year'] : null,
            ];
        }

        if ($type === 'mobile_wallet') {
            $digits = $this->digits((string) ($payload['wallet_phone'] ?? ''));

            return [
                'token' => 'mock_wallet_'.Str::random(32),
                'brand' => Str::upper((string) ($payload['provider'] ?? 'Wallet')),
                'last4' => $digits === '' ? null : substr($digits, -4),
                'exp_month' => null,
                'exp_year' => null,
            ];
        }

        $digits = $this->digits((string) ($payload['account_number'] ?? ''));

        return [
            'token' => 'mock_bank_'.Str::random(32),
            'brand' => 'Bank transfer',
            'last4' => $digits === '' ? null : substr($digits, -4),
            'exp_month' => null,
            'exp_year' => null,
        ];
    }

    /**
     * @param  array<string, mixed>  $intent
     * @return array{status: string, reference: ?string, message: ?string}
     */
    public function charge(array $intent): array
    {
        if (($intent['metadata']['simulate_failure'] ?? false) === true) {
            return [
                'status' => 'failed',
                'reference' => null,
                'message' => 'Simulated decline.',
            ];
        }

        return [
            'status' => 'succeeded',
            'reference' => 'mock_'.Str::random(32),
            'message' => null,
        ];
    }

    /**
     * @param  array<string, mixed>  $metadata
     * @return array{status: string, reference: ?string, message: ?string}
     */
    public function refund(string $reference, int $amount, array $metadata = []): array
    {
        return [
            'status' => 'succeeded',
            'reference' => 'mockref_'.Str::random(24),
            'message' => null,
        ];
    }

    private function digits(string $value): string
    {
        return preg_replace('/\D+/', '', $value) ?? '';
    }
}
