<?php

namespace App\Modules\Integrations\Zoho\Support;

use InvalidArgumentException;

/**
 * Zoho runs a separate accounts host and API host per data centre, and refuses a
 * token minted in another one. These are the eight centres the Books API
 * reference lists; the code is the domain, so `com.au` reads as Australia.
 */
final class ZohoDataCenter
{
    /**
     * @var array<string, array{label: string, accounts: string, api: string}>
     */
    public const DATACENTERS = [
        'com' => ['label' => 'United States', 'accounts' => 'https://accounts.zoho.com', 'api' => 'https://www.zohoapis.com'],
        'eu' => ['label' => 'Europe', 'accounts' => 'https://accounts.zoho.eu', 'api' => 'https://www.zohoapis.eu'],
        'in' => ['label' => 'India', 'accounts' => 'https://accounts.zoho.in', 'api' => 'https://www.zohoapis.in'],
        'com.au' => ['label' => 'Australia', 'accounts' => 'https://accounts.zoho.com.au', 'api' => 'https://www.zohoapis.com.au'],
        'jp' => ['label' => 'Japan', 'accounts' => 'https://accounts.zoho.jp', 'api' => 'https://www.zohoapis.jp'],
        'ca' => ['label' => 'Canada', 'accounts' => 'https://accounts.zoho.ca', 'api' => 'https://www.zohoapis.ca'],
        'com.cn' => ['label' => 'China', 'accounts' => 'https://accounts.zoho.com.cn', 'api' => 'https://www.zohoapis.com.cn'],
        'sa' => ['label' => 'Saudi Arabia', 'accounts' => 'https://accounts.zoho.sa', 'api' => 'https://www.zohoapis.sa'],
    ];

    public static function has(string $dc): bool
    {
        return isset(self::DATACENTERS[$dc]);
    }

    /**
     * @return list<string>
     */
    public static function codes(): array
    {
        return array_keys(self::DATACENTERS);
    }

    public static function label(string $dc): string
    {
        return self::entry($dc)['label'];
    }

    public static function accountsBaseUrl(string $dc): string
    {
        return self::entry($dc)['accounts'];
    }

    public static function apiBaseUrl(string $dc): string
    {
        return self::entry($dc)['api'];
    }

    /**
     * @return array{label: string, accounts: string, api: string}
     */
    private static function entry(string $dc): array
    {
        if (! self::has($dc)) {
            throw new InvalidArgumentException(
                'Unknown Zoho data centre ['.$dc.']. Expected one of '.implode(', ', self::codes()).'.'
            );
        }

        return self::DATACENTERS[$dc];
    }
}
