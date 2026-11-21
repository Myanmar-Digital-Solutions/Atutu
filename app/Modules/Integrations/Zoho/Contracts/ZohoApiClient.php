<?php

namespace App\Modules\Integrations\Zoho\Contracts;

interface ZohoApiClient
{
    /**
     * Trades a one-time grant code from Zoho's consent screen for a token pair.
     *
     * @return array<string, mixed> What was stored, without the tokens themselves.
     */
    public function connect(string $grantCode): array;

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    public function get(string $path, array $query = []): array;

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    public function post(string $path, array $payload = [], array $query = []): array;

    public function driverName(): string;
}
