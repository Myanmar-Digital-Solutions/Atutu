<?php

namespace App\Modules\Integrations\Zoho\Drivers;

use App\Modules\Integrations\Zoho\Contracts\ZohoApiClient;
use Illuminate\Support\Facades\Log;
use Psr\Log\LoggerInterface;

/**
 * Development stand-in: every call is logged and answered with an empty result in
 * the shape Zoho uses, so code written against the integration runs — and fails the
 * same way it would on an empty account — before anyone has credentials.
 */
class LogZohoApiClient implements ZohoApiClient
{
    public function __construct(private readonly ?LoggerInterface $log = null) {}

    public function driverName(): string
    {
        return 'log';
    }

    public function connect(string $grantCode): array
    {
        $this->logger()->info('Zoho log driver: skipped the grant code exchange.');

        return ['connected' => false, 'driver' => 'log'];
    }

    public function get(string $path, array $query = []): array
    {
        $this->logger()->info('Zoho log driver: skipped GET '.$path, ['query' => $query]);

        return ['data' => [], 'links' => []];
    }

    public function post(string $path, array $payload = [], array $query = []): array
    {
        $this->logger()->info('Zoho log driver: skipped POST '.$path, ['payload' => $payload]);

        return ['data' => []];
    }

    private function logger(): LoggerInterface
    {
        return $this->log ?? Log::channel(config('zoho.log_channel'));
    }
}
