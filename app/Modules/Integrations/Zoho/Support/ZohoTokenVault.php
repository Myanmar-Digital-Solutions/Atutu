<?php

namespace App\Modules\Integrations\Zoho\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Holds the token pair Zoho issues for this installation.
 *
 * A refresh costs one of only ten access tokens Zoho allows per refresh token per
 * ten minutes, so the pair is kept between requests instead of being re-minted.
 * Zoho never rotates the refresh token on a refresh, so whatever consent gave us is
 * what has to survive.
 */
final class ZohoTokenVault
{
    private const KEY = 'zoho:tokens';

    /** The refresh token is good until it is revoked, so outlive any realistic deploy gap. */
    private const RETENTION = 90;

    public function __construct(private readonly ?string $store = null) {}

    /**
     * @return array<string, mixed>
     */
    public function get(): array
    {
        $tokens = Cache::store($this->store)->get(self::KEY);

        return is_array($tokens) ? $tokens : [];
    }

    /**
     * @param  array<string, mixed>  $issued  Raw response from Zoho's token endpoint.
     */
    public function put(array $issued): void
    {
        $current = $this->get();

        Cache::store($this->store)->put(self::KEY, [
            'access_token' => (string) ($issued['access_token'] ?? $current['access_token'] ?? ''),
            'refresh_token' => (string) ($issued['refresh_token'] ?? $current['refresh_token'] ?? ''),
            'expires_at' => Carbon::now()->addSeconds(max(60, (int) ($issued['expires_in'] ?? 3600)))->timestamp,
        ], Carbon::now()->addDays(self::RETENTION));
    }

    public function flush(): void
    {
        Cache::store($this->store)->forget(self::KEY);
    }
}
