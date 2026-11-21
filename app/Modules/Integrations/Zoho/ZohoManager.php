<?php

namespace App\Modules\Integrations\Zoho;

use App\Modules\Integrations\Zoho\Contracts\ZohoApiClient;
use App\Modules\Integrations\Zoho\Drivers\DisabledZohoApiClient;
use App\Modules\Integrations\Zoho\Drivers\HttpZohoApiClient;
use App\Modules\Integrations\Zoho\Drivers\LogZohoApiClient;
use App\Modules\Integrations\Zoho\Support\ZohoDataCenter;
use App\Modules\Integrations\Zoho\Support\ZohoTokenVault;

/**
 * Reads config/zoho.php on every call, which is what lets an operator switch the
 * driver or fix the data centre from Settings without restarting anything.
 *
 * `disabled` is what an unrecognised driver resolves to, so a typo refuses to talk
 * to Zoho rather than quietly picking a default account.
 */
class ZohoManager implements ZohoApiClient
{
    public function __construct(private readonly string $driver) {}

    /**
     * The entry point, since nothing here is bound in the container.
     */
    public static function make(): self
    {
        return new self((string) config('zoho.driver', 'http'));
    }

    public function driverName(): string
    {
        return $this->client()->driverName();
    }

    public function connect(string $grantCode): array
    {
        return $this->client()->connect($grantCode);
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    public function get(string $path, array $query = []): array
    {
        return $this->client()->get($path, $query);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    public function post(string $path, array $payload = [], array $query = []): array
    {
        return $this->client()->post($path, $payload, $query);
    }

    private function client(): ZohoApiClient
    {
        $dc = (string) config('zoho.dc', 'com');

        return match ($this->driver) {
            'http' => new HttpZohoApiClient(
                new ZohoTokenVault((string) config('zoho.token_store', 'file')),
                (string) config('zoho.client_id', ''),
                (string) config('zoho.client_secret', ''),
                (string) (config('zoho.accounts_base_url') ?: ZohoDataCenter::accountsBaseUrl($dc)),
                (string) (config('zoho.api_base_url') ?: ZohoDataCenter::apiBaseUrl($dc).'/books/v3'),
                (string) config('zoho.organization_id', ''),
                (string) config('zoho.refresh_token', ''),
                (int) config('zoho.timeout', 30),
            ),
            'log' => new LogZohoApiClient,
            default => new DisabledZohoApiClient,
        };
    }
}
