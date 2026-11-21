<?php

namespace App\Modules\Integrations\Zoho\Drivers;

use App\Modules\Integrations\Zoho\Contracts\ZohoApiClient;
use RuntimeException;

class DisabledZohoApiClient implements ZohoApiClient
{
    public function driverName(): string
    {
        return 'disabled';
    }

    public function connect(string $grantCode): array
    {
        throw new RuntimeException('The Zoho integration is disabled. Set ZOHO_DRIVER to http, or to log to build against it without an account.');
    }

    public function get(string $path, array $query = []): array
    {
        $this->connect($path);

        return [];
    }

    public function post(string $path, array $payload = [], array $query = []): array
    {
        $this->connect($path);

        return [];
    }
}
