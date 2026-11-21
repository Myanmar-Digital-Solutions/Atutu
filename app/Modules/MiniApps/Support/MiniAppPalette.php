<?php

namespace App\Modules\MiniApps\Support;

/**
 * Canonical accent colour for every mini-app module.
 *
 * This is the server-side source of truth used when seeding the launcher
 * registry; the web client mirrors these values in MODULE_PALETTE so a
 * module's tile and its in-module hero always match.
 */
final class MiniAppPalette
{
    /**
     * Neutral accent for launcher tiles that have no pinned module colour.
     */
    public const DEFAULT_COLOR = '#3390EC';

    /**
     * @var array<string, string>
     */
    public const COLORS = [
        'wallet' => '#0F766E',
        'shop' => '#FF6B6B',
        'music' => '#E11D48',
        'books' => '#92400E',
        'restaurants' => '#FF9F43',
        'promotions' => '#EE5A24',
        'nearby' => '#1ABC9C',
        'businesses' => '#4A69BD',
        'locations' => '#9B59B6',
        'bus-guide' => '#2D9CDB',
        'coupons' => '#0EA5E9',
        'membership' => '#6D28D9',
        'mingalarpar' => '#B91C1C',
        'rewards' => '#D97706',
        'red-packet' => '#E23A3A',
        'donation' => '#15803D',
        'jobs' => '#0B6BCB',
        'trade' => '#047857',
        'marketplace' => '#DB2777',
        'advertise' => '#C2410C',
        'learning' => '#A435F0',
        'mindfulness' => '#4D7C0F',
        'taxi' => '#F5A623',
        'stays' => '#0E7490',
        'events' => '#C026D3',
        'dining' => '#D9480F',
        'cinema' => '#9333EA',
        'tours' => '#059669',
        'wellness' => '#65A30D',
        'hireme' => '#7C3AED',
        'bills' => '#1E3A8A',
        'weather' => '#0284C7',
        'delivery' => '#0D9488',
        'dictionary' => '#8B5CF6',
        'market-prices' => '#A16207',
        'moments' => '#07C160',
        'trip-alerts' => '#0891B2',
        'lost-found' => '#9A3412',
        'public-services' => '#B45309',
        'income' => '#B7791F',
        'go' => '#9D174D',
        'resell' => '#4A044E',
        'flight-radar' => '#0C4A6E',
        'awards' => '#EAB308',
        'live' => '#E8112D',
        'shorts' => '#111827',
        'games' => '#12B886',
        'suite' => '#1D4ED8',
        'accounting' => '#0369A1',
        'crm' => '#BE123C',
        'desk' => '#5B21B6',
        'help-center' => '#065F46',
    ];

    public static function color(string $slug): ?string
    {
        return self::COLORS[$slug] ?? null;
    }

    /**
     * @return array{0: string, 1: string}|null
     */
    public static function gradient(string $slug): ?array
    {
        $base = self::color($slug);

        if ($base === null) {
            return null;
        }

        return [$base, self::darken($base)];
    }

    /**
     * The colour pair every client renders for one module: the pinned accent
     * and its darkened partner. Tiles outside the palette keep their stored
     * colour so a custom launcher entry is not forced onto a module accent.
     *
     * @return array{color: string, gradient: array{0: string, 1: string}}
     */
    public static function themeFor(string $slug, ?string $stored = null): array
    {
        $color = self::color($slug) ?? self::hex($stored) ?? self::DEFAULT_COLOR;

        return [
            'color' => $color,
            'gradient' => [$color, self::darken($color)],
        ];
    }

    /**
     * Every pinned module accent, keyed by slug, for clients that render
     * module chrome before the launcher registry has loaded.
     *
     * @return array<string, array{color: string, gradient: array{0: string, 1: string}}>
     */
    public static function map(): array
    {
        $mapped = [];

        foreach (array_keys(self::COLORS) as $slug) {
            $mapped[$slug] = self::themeFor($slug);
        }

        return $mapped;
    }

    /**
     * @return array<string, string>
     */
    public static function normalized(): array
    {
        return array_combine(
            array_keys(self::COLORS),
            array_map(static fn (string $hex): string => strtoupper($hex), array_values(self::COLORS)),
        );
    }

    public static function hex(?string $value): ?string
    {
        $hex = strtoupper(trim((string) $value));

        if (preg_match('/^#([0-9A-F])([0-9A-F])([0-9A-F])$/', $hex, $short) === 1) {
            $hex = '#'.$short[1].$short[1].$short[2].$short[2].$short[3].$short[3];
        }

        return preg_match('/^#[0-9A-F]{6}$/', $hex) === 1 ? $hex : null;
    }

    public static function darken(string $hex, float $amount = 0.28): string
    {
        if (! preg_match('/^#?([0-9a-f]{6})$/i', $hex, $match)) {
            return $hex;
        }

        $value = (int) hexdec($match[1]);
        $channels = [($value >> 16) & 255, ($value >> 8) & 255, $value & 255];
        $channels = array_map(
            static fn (int $channel): int => (int) round($channel * (1 - $amount)),
            $channels,
        );

        return sprintf('#%02x%02x%02x', $channels[0], $channels[1], $channels[2]);
    }
}
