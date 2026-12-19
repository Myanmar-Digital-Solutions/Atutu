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
        'wallet' => '#16A34A',
        'shop' => '#F97316',
        'music' => '#8B5CF6',
        'books' => '#92400E',
        'restaurants' => '#EA580C',
        'promotions' => '#E11D48',
        'nearby' => '#0D9488',
        'businesses' => '#0284C7',
        'locations' => '#0891B2',
        'bus-guide' => '#2563EB',
        'coupons' => '#DB2777',
        'membership' => '#A16207',
        'mingalarpar' => '#0F766E',
        'rewards' => '#CA8A04',
        'red-packet' => '#DC2626',
        'donation' => '#E11D48',
        'jobs' => '#1D4ED8',
        'trade' => '#0F766E',
        'marketplace' => '#EA580C',
        'advertise' => '#7C3AED',
        'learning' => '#4F46E5',
        'mindfulness' => '#8B5CF6',
        'taxi' => '#EAB308',
        'stays' => '#0D9488',
        'events' => '#9333EA',
        'dining' => '#B45309',
        'cinema' => '#7C3AED',
        'tours' => '#059669',
        'wellness' => '#16A34A',
        'hireme' => '#7C3AED',
        'bills' => '#2563EB',
        'weather' => '#DC2626',
        'delivery' => '#EA580C',
        'dictionary' => '#0E7490',
        'market-prices' => '#65A30D',
        'moments' => '#EC4899',
        'trip-alerts' => '#DC2626',
        'lost-found' => '#64748B',
        'public-services' => '#0369A1',
        'income' => '#059669',
        'go' => '#14B8A6',
        'resell' => '#C2410C',
        'flight-radar' => '#0284C7',
        'awards' => '#D4A017',
        'live' => '#E11D48',
        'shorts' => '#DB2777',
        'games' => '#6366F1',
        'suite' => '#334155',
        'accounting' => '#0369A1',
        'crm' => '#BE123C',
        'desk' => '#5B21B6',
        'help-center' => '#065F46',
        'legal' => '#475569',
        'grabit' => '#4F46E5',
        'expo' => '#C8102E',
        // A deeper violet than the Music storefront tile: same family, different door.
        'music-player' => '#6D28D9',
        // Amber, but not the stylesheet's warning amber: #F59E0B already paints
        // weather alerts, delivery status and dictionary chrome across every module.
        'voice' => '#E8A317',
        // Coral, and the same value a group carries as its default theme colour, so the
        // tile and the gatherings inside it are unmistakably the same thing.
        'meetup' => '#E5484D',
        // Hot pink, one step from Moments' `#EC4899`: the same social family, a different
        // audience — Mate is strangers, Moments is the people you already know.
        'mate' => '#FF3E8F',
        // A deep cyan no other launcher tile wears: the locker reads as sky and storage,
        // and it must not be mistaken for another door's chrome.
        'cloud-storage' => '#155E75',
        // Sky, worn by no other tile: the locker took the deep cyan and the directories the
        // blues, so the scanner keeps a colour of its own rather than another door's chrome.
        'doc-scanner' => '#0EA5E9',
        // Emerald, one step under Income's `#059669`: the same "this is safe to send" green,
        // a different door — Income moves money, VPN moves the member's own traffic.
        'vpn' => '#0B6BCB',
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
