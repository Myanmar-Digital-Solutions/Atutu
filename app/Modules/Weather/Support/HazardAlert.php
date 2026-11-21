<?php

namespace App\Modules\Weather\Support;

use Carbon\CarbonImmutable;

/**
 * Builds the one alert shape every hazard producer emits and the mini app reads.
 *
 * `category` is kept alongside `hazard` because shipped clients still key their
 * icons off it; new code should branch on `hazard`.
 */
final class HazardAlert
{
    public const WATCH = 'watch';
    public const WARNING = 'warning';
    public const DANGER = 'danger';

    /**
     * @var array<string, int>
     */
    private const SEVERITY_RANK = [
        self::DANGER => 30,
        self::WARNING => 20,
        self::WATCH => 10,
    ];

    /**
     * @var array<string, string>
     */
    private const LEGACY_CATEGORY = [
        HazardCatalog::EARTHQUAKE => 'quake',
        HazardCatalog::TSUNAMI => 'wave',
        HazardCatalog::CYCLONE => 'storm',
        HazardCatalog::FLOOD => 'flood',
        HazardCatalog::RAIN => 'rain',
        HazardCatalog::WIND => 'storm',
        HazardCatalog::STORM => 'storm',
        HazardCatalog::HEAT => 'heat',
        HazardCatalog::COLD => 'cold',
        HazardCatalog::AIR => 'air',
    ];

    /**
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    public static function make(string $key, string $hazard, string $severity, string $title, string $titleMyanmar, string $body, array $fields = []): array
    {
        $severity = isset(self::SEVERITY_RANK[$severity]) ? $severity : self::WATCH;
        $advice = array_values(array_filter(array_map('strval', (array) ($fields['advice'] ?? []))));

        return array_merge([
            'key' => $key,
            'hazard' => $hazard,
            'hazard_label' => HazardCatalog::label($hazard),
            'hazard_label_myanmar' => HazardCatalog::labelMyanmar($hazard),
            'icon' => HazardCatalog::get($hazard)['icon'] ?? 'warning',
            'category' => self::LEGACY_CATEGORY[$hazard] ?? $hazard,
            'severity' => $severity,
            'severity_rank' => self::severityRank($severity),
            'title' => $title,
            'title_myanmar' => $titleMyanmar,
            'body' => $body,
            'date' => null,
            'starts_at' => null,
            'ends_at' => null,
            'advice' => $advice,
            'source' => null,
            'source_url' => null,
            'place' => null,
            'distance_km' => null,
            'magnitude' => null,
            'depth_km' => null,
            'value' => null,
            'unit' => null,
        ], $fields);
    }

    public static function severityRank(string $severity): int
    {
        return self::SEVERITY_RANK[$severity] ?? 0;
    }

    /**
     * Most severe first, then soonest, then nearest, then the catalog order.
     *
     * @param  array<string, mixed>  $alert
     * @return array{0: int, 1: int, 2: float, 3: int}
     */
    public static function sortKey(array $alert): array
    {
        $startsAt = $alert['starts_at'] ?? null;
        $recency = is_string($startsAt) && $startsAt !== ''
            ? CarbonImmutable::parse($startsAt)->getTimestamp()
            : time();

        return [
            -self::severityRank((string) ($alert['severity'] ?? self::WATCH)),
            -$recency,
            -1.0 / max(0.001, (float) ($alert['distance_km'] ?? 10000)),
            -HazardCatalog::weight((string) ($alert['hazard'] ?? '')),
        ];
    }

    /**
     * Human "x minutes ago" / "in x hours" phrasing used across alert bodies.
     */
    public static function sinceLabel(CarbonImmutable $moment): string
    {
        $now = CarbonImmutable::now();
        $minutes = (int) round(($moment->diffInSeconds($now, false)) / 60);

        if ($minutes < 0) {
            $minutes = abs($minutes);

            return $minutes < 60
                ? "in {$minutes} min"
                : 'in '.round($minutes / 60, 1)." hours";
        }

        return $minutes < 60
            ? "{$minutes} min ago"
            : round($minutes / 60, 1).' hours ago';
    }
}
