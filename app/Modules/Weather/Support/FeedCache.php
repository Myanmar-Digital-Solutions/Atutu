<?php

namespace App\Modules\Weather\Support;

use Illuminate\Support\Facades\Cache;

/**
 * Cache wrapper for the hazard feeds.
 *
 * A failed feed is remembered as failed for a short back-off window rather than
 * the full TTL, so one unreachable upstream cannot make every member request
 * wait on it.
 */
final class FeedCache
{
    private const BACKOFF_SECONDS = 120;

    /**
     * @param  callable(): (array<string, mixed>|list<mixed>|null)  $factory  null means the feed failed
     * @return array{ok: bool, value: mixed}
     */
    public static function remember(string $key, int $ttl, callable $factory, ?int $failureTtl = null): array
    {
        $cached = Cache::get($key);

        if (is_array($cached) && array_key_exists('ok', $cached)) {
            return ['ok' => (bool) $cached['ok'], 'value' => $cached['value'] ?? null];
        }

        $value = $factory();

        if ($value === null) {
            $result = ['ok' => false, 'value' => null];
            Cache::put($key, $result, $failureTtl ?? min(self::BACKOFF_SECONDS, $ttl));

            return $result;
        }

        Cache::put($key, ['ok' => true, 'value' => $value], $ttl);

        return ['ok' => true, 'value' => $value];
    }
}
