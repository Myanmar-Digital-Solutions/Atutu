<?php

namespace App\Modules\Weather\Support;

/**
 * Which source can raise each hazard, and whether that source is answering now.
 *
 * The disaster report and the admin panel read this one map so a hazard is only
 * advertised as monitored when something can actually announce it: a machine
 * feed that replied, or the bulletin desk a human has to write into.
 */
final class HazardFeeds
{
    public const FORECAST = 'open-meteo-forecast';
    public const EARTHQUAKE = 'usgs-earthquakes';
    public const AIR = 'open-meteo-air';
    public const RIVER = 'open-meteo-flood';
    public const LANDSLIDE = 'terrain-landslide';
    public const BULLETINS = 'operator-bulletins';

    public const OK = 'ok';

    public const LIVE = 'live';
    public const MANUAL = 'manual';
    public const DEGRADED = 'degraded';
    public const UNAVAILABLE = 'unavailable';
    public const DISABLED = 'disabled';

    /**
     * @var array<string, array{label: string, hazards: list<string>, switch: ?string, human: bool}>
     */
    private const FEEDS = [
        self::FORECAST => [
            'label' => 'Open-Meteo forecast',
            'hazards' => [
                HazardCatalog::RAIN,
                HazardCatalog::WIND,
                HazardCatalog::STORM,
                HazardCatalog::CYCLONE,
                HazardCatalog::HEAT,
                HazardCatalog::COLD,
                HazardCatalog::FLOOD,
            ],
            'switch' => null,
            'human' => false,
        ],
        self::EARTHQUAKE => [
            'label' => 'USGS earthquake catalogue',
            'hazards' => [HazardCatalog::EARTHQUAKE, HazardCatalog::TSUNAMI],
            'switch' => 'weather.hazards.earthquake.enabled',
            'human' => false,
        ],
        self::AIR => [
            'label' => 'Open-Meteo air quality',
            'hazards' => [HazardCatalog::AIR],
            'switch' => 'weather.hazards.air_quality.enabled',
            'human' => false,
        ],
        self::RIVER => [
            'label' => 'Open-Meteo flood grid',
            'hazards' => [HazardCatalog::FLOOD],
            'switch' => 'weather.hazards.river.enabled',
            'human' => false,
        ],
        self::LANDSLIDE => [
            'label' => 'Terrain relief + forecast rain',
            'hazards' => [HazardCatalog::LANDSLIDE],
            'switch' => 'weather.hazards.landslide.enabled',
            'human' => false,
        ],
        // Bulletins answer as long as the desk is switched on, so a hazard with
        // nothing but this source is only ever watched by whoever publishes.
        self::BULLETINS => [
            'label' => 'Department bulletins',
            'hazards' => [HazardCatalog::VOLCANO, HazardCatalog::DROUGHT, HazardCatalog::TSUNAMI, HazardCatalog::CYCLONE],
            'switch' => 'weather.hazards.bulletins.enabled',
            'human' => true,
        ],
    ];

    /**
     * @return array<string, array{label: string, hazards: list<string>, switch: ?string, human: bool}>
     */
    public static function all(): array
    {
        return self::FEEDS;
    }

    /**
     * Feeds that could announce a hazard, in the order they are reported.
     *
     * @return list<string>
     */
    public static function sourcesFor(string $hazard): array
    {
        return array_values(array_keys(array_filter(
            self::FEEDS,
            static fn (array $feed): bool => in_array($hazard, $feed['hazards'], true),
        )));
    }

    /**
     * Feed statuses where nothing is probed: a feed counts as answering unless
     * its switch is off. The admin panel uses this because it never calls home.
     *
     * @return array<string, string>
     */
    public static function configuredStatuses(): array
    {
        $master = (bool) config('weather.hazards.enabled', true);

        $statuses = [];

        foreach (self::FEEDS as $key => $feed) {
            $switch = $feed['switch'];

            $statuses[$key] = $switch === null || ($master && (bool) config($switch, true))
                ? self::OK
                : self::DISABLED;
        }

        return $statuses;
    }

    /**
     * @param  array<string, string>  $statuses
     * @param  array<string, int>  $events
     * @return list<array<string, mixed>>
     */
    public static function report(array $statuses, array $events = []): array
    {
        $rows = [];

        foreach (self::FEEDS as $key => $feed) {
            $row = [
                'key' => $key,
                'label' => $feed['label'],
                'hazards' => $feed['hazards'],
                'status' => $statuses[$key] ?? 'unavailable',
            ];

            if (isset($events[$key])) {
                $row['events'] = $events[$key];
            }

            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * Per-hazard honesty check for the "hazards we monitor" list.
     *
     * @param  array<string, string>  $statuses
     * @return list<array{key: string, label: string, label_myanmar: string, icon: string, status: string, sources: list<string>, note: string}>
     */
    public static function coverage(array $statuses): array
    {
        $rows = [];

        foreach (HazardCatalog::list() as $hazard) {
            $sources = self::sourcesFor($hazard['key']);
            [$status, $deciding] = self::status($sources, $statuses);

            $rows[] = $hazard + [
                'status' => $status,
                'sources' => $sources,
                'note' => self::note($status, $deciding),
            ];
        }

        return $rows;
    }

    /**
     * @param  list<string>  $sources
     * @return array{string, ?string}
     */
    private static function status(array $sources, array $statuses): array
    {
        $machines = array_values(array_filter(
            $sources,
            static fn (string $feed): bool => ! self::FEEDS[$feed]['human'],
        ));

        foreach ($machines as $feed) {
            if (($statuses[$feed] ?? '') === self::OK) {
                return [self::LIVE, $feed];
            }
        }

        foreach ($machines as $feed) {
            if (($statuses[$feed] ?? '') === self::DEGRADED) {
                return [self::DEGRADED, $feed];
            }
        }

        foreach ($sources as $feed) {
            if (self::FEEDS[$feed]['human'] && ($statuses[$feed] ?? '') === self::OK) {
                return [self::MANUAL, $feed];
            }
        }

        $stillConfigured = array_filter(
            $sources,
            static fn (string $feed): bool => ($statuses[$feed] ?? '') !== self::DISABLED,
        );

        return [$sources !== [] && $stillConfigured === [] ? self::DISABLED : self::UNAVAILABLE, null];
    }

    private static function note(string $status, ?string $source): string
    {
        $label = $source === null ? '' : self::FEEDS[$source]['label'];

        return match ($status) {
            self::LIVE => $label.' is answering',
            self::DEGRADED => $label.' is on fallback data',
            self::MANUAL => 'Only staff bulletins announce this — nothing watches it automatically',
            self::DISABLED => 'Switched off under Settings → Disaster feeds',
            default => 'No source is reaching this hazard right now',
        };
    }
}
