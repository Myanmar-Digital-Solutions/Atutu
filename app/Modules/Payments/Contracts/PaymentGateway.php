<?php

namespace App\Modules\Payments\Contracts;

interface PaymentGateway
{
    public function name(): string;

    /**
     * Stores payment details with the provider and returns a reusable token.
     * Raw card numbers, CVVs, and full bank accounts must never be persisted.
     *
     * @param  array<string, mixed>  $payload
     * @return array{token: string, brand: ?string, last4: ?string, exp_month: ?int, exp_year: ?int}
     */
    public function tokenize(array $payload): array;

    /**
     * @param  array<string, mixed>  $intent
     * @return array{status: string, reference: ?string, message: ?string}
     */
    public function charge(array $intent): array;

    /**
     * @param  array<string, mixed>  $metadata
     * @return array{status: string, reference: ?string, message: ?string}
     */
    public function refund(string $reference, int $amount, array $metadata = []): array;
}
