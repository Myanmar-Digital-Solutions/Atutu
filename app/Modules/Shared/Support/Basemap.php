<?php

namespace App\Modules\Shared\Support;

/**
 * The tile host every map surface draws from, in the shape clients expect.
 *
 * Admin > Maps writes these config keys, so one saved row moves the web shell,
 * the Blade admin screens and the mobile app onto another host together — a
 * surface that disagrees about its basemap makes a rider think the map is
 * broken when only that screen's list is stale.
 */
final class Basemap
{
    /**
     * @return array<string, string|int>
     */
    public static function payload(): array
    {
        $primary = self::source(
            (string) config('atutu.taxi.map.tile_url', ''),
            (string) config('atutu.taxi.map.tile_attribution', ''),
        );

        if ($primary === null) {
            return self::defaults();
        }

        $fallback = self::source(
            (string) config('atutu.taxi.map.tile_fallback_url', ''),
            (string) config('atutu.taxi.map.tile_fallback_attribution', ''),
        );

        return array_filter([
            'tile_url' => $primary['url'],
            'tile_attribution' => $primary['attribution'],
            'tile_fallback_url' => $fallback['url'] ?? null,
            'tile_fallback_attribution' => $fallback['attribution'] ?? null,
            'max_zoom' => max(1, (int) config('atutu.taxi.map.max_zoom', 19)),
        ], static fn (mixed $value): bool => $value !== null && $value !== '');
    }

    /**
     * The configured host as one list entry, for surfaces that already ship a
     * fallback chain of their own (the flight radar layer switcher).
     *
     * @return array{url: string, attribution: string}|null
     */
    public static function primary(): ?array
    {
        return self::source(
            (string) config('atutu.taxi.map.tile_url', ''),
            (string) config('atutu.taxi.map.tile_attribution', ''),
        );
    }

    /**
     * @return array{url: string, attribution: string}|null
     */
    private static function source(string $url, string $attribution): ?array
    {
        $url = trim($url);

        // A template without the three coordinates cannot address a tile, and a
        // plain http:// host is refused by the mobile network config anyway.
        if ($url === '' || ! str_starts_with($url, 'https://')) {
            return null;
        }

        foreach (['{z}', '{x}', '{y}'] as $token) {
            if (! str_contains($url, $token)) {
                return null;
            }
        }

        return ['url' => $url, 'attribution' => trim($attribution)];
    }

    /**
     * @return array<string, string|int>
     */
    private static function defaults(): array
    {
        return [
            'max_zoom' => max(1, (int) config('atutu.taxi.map.max_zoom', 19)),
        ];
    }
}
