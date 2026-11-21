<?php

namespace App\Modules\Payments\Contracts;

interface HostedPaymentGateway
{
    public function name(): string;

    /**
     * The environment the provider is pointed at: "sandbox" for test money,
     * "live" for real settlement. Informational — it must not require the
     * provider to be fully configured or enabled.
     */
    public function mode(): string;

    /**
     * Create a hosted payment request. The driver must never invent a
     * successful result: a provider error is surfaced as an exception.
     *
     * @param  array{amount: int, currency: string, order_id: string, merchant_reference_id: string, description: string, items: list<array{name: string, amount: int}>}  $payload
     * @return array{transaction_id: string, redirect_url: string}
     */
    public function createPayment(array $payload): array;

    /**
     * @param  array<string, mixed>  $payload
     */
    public function verifyCallback(array $payload): bool;

    /**
     * @param  array<string, mixed>  $payload
     */
    public function callbackReference(array $payload): ?string;

    public function isSuccessfulStatus(string $status): bool;

    public function failureReason(string $status): string;
}
