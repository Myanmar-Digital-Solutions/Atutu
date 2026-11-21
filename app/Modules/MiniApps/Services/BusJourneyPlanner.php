<?php

namespace App\Modules\MiniApps\Services;

use App\Modules\MiniApps\Models\BusRoute;

/**
 * Plans YBS trips between two stops from the imported route stop lists.
 *
 * The catalogue stores one direction per row, but the buses physically run
 * both ways, so every row is also considered in reverse. Matching ignores
 * parenthetical qualifiers, spacing and Latin case so `ဆူးလေ` and
 * `ဆူးလေ(ပန်းခြံ)` line up across route snapshots.
 */
class BusJourneyPlanner
{
    private const MAX_DIRECT = 4;

    private const MAX_TRANSFERS = 3;

    private const MAX_TWO_TRANSFERS = 2;

    private const MAX_OPTIONS = 8;

    /** How many nearby stops get a full journey search when planning from a point. */
    private const MAX_CANDIDATE_STOPS = 6;

    /** How many nearby stops are reported back to the client. */
    private const MAX_BOARDING_STOPS = 4;

    /** Comfortable walking pace used for the walk-to-stop estimate. */
    private const WALK_KM_PER_HOUR = 4.5;

    /** @var list<array{route: BusRoute, stops: list<array<string, mixed>>, keys: list<string>}>|null */
    private ?array $catalogue = null;

    /** @var array<string, array{stop: array<string, mixed>, lines: list<string>, routes: int}>|null */
    private ?array $index = null;

    /**
     * Stop suggestions for the from/to inputs.
     *
     * @return list<array<string, mixed>>
     */
    public function stops(string $term, int $limit = 12): array
    {
        $needle = $this->normalize($term);
        $rows = [];

        foreach ($this->index() as $entry) {
            $rank = $needle === '' ? 0 : $this->rank($entry, $needle);

            if ($rank === null) {
                continue;
            }

            $rows[] = ['rank' => $rank] + $this->summary($entry);
        }

        usort($rows, static function (array $a, array $b): int {
            return [$a['rank'], $b['route_count'], $a['name']] <=> [$b['rank'], $a['route_count'], $b['name']];
        });

        return array_map(static function (array $row): array {
            unset($row['rank']);

            return $row;
        }, array_slice($rows, 0, $limit));
    }

    /**
     * Popular stop hubs, grouped by base name so that parenthetical variants
     * of one hub appear as a single search term. Ranked by how many routes
     * start or finish there, then by how many routes serve the hub: terminals
     * are what riders search for, and route count alone would rank ambiguous
     * mid-route names such as "in front of school" above real interchanges.
     *
     * @return list<array<string, mixed>>
     */
    public function popular(int $limit = 8): array
    {
        $limit = max(1, min(20, $limit));
        $terminals = [];

        foreach ($this->catalogue() as $route) {
            $keys = $route['keys'];
            $count = count($keys);

            if ($count === 0) {
                continue;
            }

            foreach (array_unique([$keys[0], $keys[$count - 1]]) as $key) {
                $terminals[$key] = ($terminals[$key] ?? 0) + 1;
            }
        }

        $groups = [];

        foreach ($this->index() as $entry) {
            $alias = $entry['alias'] !== '' ? $entry['alias'] : $entry['key'];

            if ($alias === '') {
                continue;
            }

            if (! isset($groups[$alias])) {
                $groups[$alias] = [
                    'best' => $entry,
                    'best_routes' => $entry['routes'],
                    'term' => $this->baseName($entry['stop']['name']),
                    'lines' => $entry['lines'],
                    'route_count' => 0,
                    'terminal_count' => 0,
                    'variant_count' => 0,
                ];
            }

            $group = &$groups[$alias];
            $group['variant_count']++;
            $group['route_count'] += $entry['routes'];
            $group['terminal_count'] += $terminals[$entry['key']] ?? 0;

            if ($entry['routes'] > $group['best_routes']) {
                $group['best'] = $entry;
                $group['best_routes'] = $entry['routes'];
                $group['term'] = $this->baseName($entry['stop']['name']);
            }

            foreach ($entry['lines'] as $line) {
                if (! in_array($line, $group['lines'], true)) {
                    $group['lines'][] = $line;
                }
            }

            unset($group);
        }

        $rows = [];

        foreach ($groups as $group) {
            $row = $this->summary($group['best']);
            $lines = $group['lines'];
            sort($lines, SORT_NATURAL);

            $row['term'] = $group['term'];
            $row['lines'] = $lines;
            $row['route_count'] = $group['route_count'];
            $row['terminal_count'] = $group['terminal_count'];
            $row['variant_count'] = $group['variant_count'];

            $rows[] = $row;
        }

        usort($rows, static function (array $a, array $b): int {
            return [$b['terminal_count'], $b['route_count'], count($b['lines']), $a['name']]
                <=> [$a['terminal_count'], $a['route_count'], count($a['lines']), $b['name']];
        });

        return array_slice($rows, 0, $limit);
    }

    /**
     * Network-wide counts for the guide home and directory headers.
     *
     * @return array<string, mixed>
     */
    public function network(): array
    {
        $townships = [];
        $roads = [];

        foreach ($this->index() as $entry) {
            $township = $this->townshipName($entry);
            $road = $this->roadName($entry);

            if ($township !== null) {
                $townships[$township] = true;
            }

            if ($road !== null) {
                $roads[$road] = true;
            }
        }

        $fares = BusRoute::query()->active()->whereNotNull('fare')->pluck('fare')
            ->map(static fn ($fare): int => (int) $fare)
            ->filter(static fn (int $fare): bool => $fare > 0)
            ->values();

        return [
            'routes' => BusRoute::query()->active()->count(),
            'lines' => BusRoute::query()->active()->distinct()->count('line_number'),
            'stops' => count($this->index()),
            'townships' => count($townships),
            'roads' => count($roads),
            'fare_min' => $fares->isEmpty() ? null : $fares->min(),
            'fare_max' => $fares->isEmpty() ? null : $fares->max(),
        ];
    }

    /**
     * Every stop grouped by township, for the stop and township directories.
     *
     * @return array{groups: list<array<string, mixed>>, meta: array<string, mixed>}
     */
    public function directory(string $term = ''): array
    {
        $term = trim($term);
        $needle = $this->normalize($term);
        $groups = [];
        $lineSet = [];
        $roadSet = [];
        $stopCount = 0;

        foreach ($this->index() as $entry) {
            if ($needle !== '' && $this->directoryRank($entry, $needle) === null) {
                continue;
            }

            $summary = $this->summary($entry);
            $lines = $entry['lines'];
            sort($lines, SORT_NATURAL);
            $summary['lines'] = $lines;
            $summary['line_count'] = count($lines);

            $township = $this->townshipName($entry);
            $townshipEn = $this->clean($entry['stop']['township_en'] ?? null);
            $road = $this->roadName($entry);
            $groupKey = $township ?? 'other';

            if (! isset($groups[$groupKey])) {
                $groups[$groupKey] = [
                    'township' => $township ?? 'Other stops',
                    'township_en' => $townshipEn,
                    'stop_count' => 0,
                    'line_count' => 0,
                    'road_count' => 0,
                    'lines' => [],
                    'roads' => [],
                    'most_served' => null,
                    'stops' => [],
                ];
            }

            $group = &$groups[$groupKey];

            if ($group['township_en'] === null && $townshipEn !== null) {
                $group['township_en'] = $townshipEn;
            }

            foreach ($lines as $line) {
                if (! in_array($line, $group['lines'], true)) {
                    $group['lines'][] = $line;
                }

                $lineSet[$line] = true;
            }

            if ($road !== null && ! in_array($road, $group['roads'], true)) {
                $group['roads'][] = $road;
                $roadSet[$road] = true;
            }

            $group['stop_count']++;
            $group['stops'][] = $summary;
            $stopCount++;

            $candidate = [
                'name' => $summary['name'],
                'name_en' => $summary['name_en'] ?? null,
                'line_count' => count($lines),
            ];

            if ($group['most_served'] === null
                || $candidate['line_count'] > $group['most_served']['line_count']
                || ($candidate['line_count'] === $group['most_served']['line_count']
                    && strnatcasecmp($candidate['name'], $group['most_served']['name']) < 0)) {
                $group['most_served'] = $candidate;
            }

            unset($group);
        }

        $rows = [];

        foreach ($groups as $group) {
            sort($group['lines'], SORT_NATURAL);
            sort($group['roads'], SORT_NATURAL);
            usort($group['stops'], static fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));
            $group['line_count'] = count($group['lines']);
            $group['road_count'] = count($group['roads']);
            $rows[] = $group;
        }

        usort($rows, static function (array $a, array $b): int {
            if ($a['township'] === 'Other stops' || $b['township'] === 'Other stops') {
                return ($a['township'] === 'Other stops') <=> ($b['township'] === 'Other stops');
            }

            return strnatcasecmp($a['township'], $b['township']);
        });

        $knownTownships = count(array_filter($rows, static fn (array $row): bool => $row['township'] !== 'Other stops'));

        return [
            'groups' => $rows,
            'meta' => [
                'query' => $term,
                'stops' => $stopCount,
                'townships' => $knownTownships,
                'lines' => count($lineSet),
                'roads' => count($roadSet),
            ],
        ];
    }

    /**
     * Stops within walking distance of a point, closest first.
     *
     * @return list<array<string, mixed>>
     */
    public function nearby(float $lat, float $lng, float $radiusKm = 2.0, int $limit = 8): array
    {
        $rows = [];

        foreach ($this->index() as $entry) {
            if (! isset($entry['stop']['lat'], $entry['stop']['lng'])) {
                continue;
            }

            $distance = $this->distanceKm([
                [$lat, $lng],
                [(float) $entry['stop']['lat'], (float) $entry['stop']['lng']],
            ], 2);

            if ($distance === null || $distance > $radiusKm) {
                continue;
            }

            $row = $this->summary($entry) + ['distance_km' => $distance];
            $name = $row['name'];

            if (! isset($rows[$name]) || $row['distance_km'] < $rows[$name]['distance_km']) {
                $rows[$name] = $row;
            }
        }

        uasort($rows, static function (array $a, array $b): int {
            return [$a['distance_km'], $b['route_count'], $a['name']]
                <=> [$b['distance_km'], $a['route_count'], $b['name']];
        });

        return array_slice(array_values($rows), 0, $limit);
    }

    /**
     * A single stop with every active line that serves it, in both travel directions.
     *
     * @return array<string, mixed>|null
     */
    public function stop(string $term): ?array
    {
        $match = $this->resolve($term)['stop'];

        if ($match === null) {
            return null;
        }

        $key = $this->normalize($match['name']);
        $entry = $this->index()[$key] ?? null;

        if ($entry === null) {
            return null;
        }

        $routes = [];

        foreach ($this->catalogue() as $catalogEntry) {
            foreach ([false, true] as $reverse) {
                $keys = $reverse ? array_reverse($catalogEntry['keys']) : $catalogEntry['keys'];
                $position = array_search($key, $keys, true);

                if ($position === false) {
                    continue;
                }

                $route = $catalogEntry['route'];

                $routes[] = [
                    'id' => $route->id,
                    'line_number' => $route->line_number,
                    'origin' => $route->origin,
                    'destination' => $route->destination,
                    'fare' => $route->fare,
                    'service_start' => $route->service_start,
                    'service_end' => $route->service_end,
                    'towards' => $reverse ? $route->origin : $route->destination,
                    'stop_index' => $position + 1,
                    'stop_count' => count($keys),
                    'reversed' => $reverse,
                ];
            }
        }

        usort($routes, static function (array $a, array $b): int {
            return [$a['line_number'], $a['reversed'], $a['destination']]
                <=> [$b['line_number'], $b['reversed'], $b['destination']];
        });

        $overview = $this->summary($entry);
        $overview['lines'] = $entry['lines'];
        $overview['routes'] = $routes;
        $overview['direction_count'] = count($routes);

        return $overview;
    }

    /**
     * @return array{from: array<string, mixed>|null, to: array<string, mixed>|null, from_matches: list<array<string, mixed>>, to_matches: list<array<string, mixed>>, time: string|null, options: list<array<string, mixed>>}
     */
    public function plan(string $fromTerm, string $toTerm, ?string $time = null): array
    {
        $from = $this->resolve($fromTerm);
        $to = $this->resolve($toTerm);
        $result = $this->result($from, $to, $time);

        if ($from['stop'] === null || $to['stop'] === null) {
            return $result;
        }

        $result['options'] = $this->optionsBetween(
            $this->normalize($from['stop']['name']),
            $this->normalize($to['stop']['name']),
            $time,
        );

        return $result;
    }

    /**
     * Plan a trip that starts at a free point — home, a hotel or a pin on the
     * map — rather than at a named stop. Every stop within walking distance is
     * checked in travel order against the destination, so a rider standing
     * between two directions of the same line is sent to the boarding stop
     * and the direction that actually heads their way.
     *
     * @return array<string, mixed>
     */
    public function planFromPoint(
        float $lat,
        float $lng,
        string $toTerm,
        ?string $time = null,
        float $radiusKm = 2.0,
        ?string $fromLabel = null,
    ): array {
        $to = $this->resolve($toTerm);

        $result = $this->result(['stop' => null, 'matches' => []], $to, $time);
        $result['origin'] = [
            'lat' => $lat,
            'lng' => $lng,
            'label' => $fromLabel !== null && trim($fromLabel) !== '' ? trim($fromLabel) : 'Your location',
        ];
        $result['boarding_stops'] = [];

        if ($to['stop'] === null) {
            return $result;
        }

        $toKey = $this->normalize($to['stop']['name']);
        $candidates = $this->stopsNearPoint($lat, $lng, $radiusKm, $toKey);

        if ($candidates === []) {
            return $result;
        }

        $pool = [];
        $boarding = [];

        foreach ($candidates as $candidate) {
            $entry = $candidate['entry'];
            $walkMinutes = $this->walkMinutes($candidate['distance_km']);
            $walkPath = [[$lat, $lng], [$candidate['lat'], $candidate['lng']]];
            $options = $this->optionsBetween($entry['key'], $toKey, $time);

            $boarding[] = [
                'name' => $entry['stop']['name'],
                'name_en' => $entry['stop']['name_en'] ?? null,
                'township' => $entry['stop']['township'] ?? null,
                'distance_km' => $candidate['distance_km'],
                'walk_minutes' => $walkMinutes,
                'lines' => array_slice($entry['lines'], 0, 6),
                'route_count' => $entry['routes'],
                'can_reach' => $options !== [],
                'nearest' => false,
                'recommended' => false,
                'walk_path' => $walkPath,
            ];

            foreach ($options as $option) {
                $option['walk'] = [
                    'stop' => $entry['stop']['name'],
                    'distance_km' => $candidate['distance_km'],
                    'minutes' => $walkMinutes,
                    'path' => $walkPath,
                ];
                $option['board_stop'] = $entry['stop']['name'];
                $option['walk_minutes'] = $walkMinutes;
                $option['total_duration_min'] = (int) $option['duration_min'] + $walkMinutes;
                $option['total_distance_km'] = round(
                    $candidate['distance_km'] + (float) ($option['distance_km'] ?? 0),
                    1,
                );
                $pool[] = $option;
            }
        }

        usort($pool, static function (array $a, array $b): int {
            return [
                $a['walk_minutes'] + (int) $a['duration_min'],
                $a['transfers'],
                $a['ride_stops'],
            ] <=> [
                $b['walk_minutes'] + (int) $b['duration_min'],
                $b['transfers'],
                $b['ride_stops'],
            ];
        });

        // The same line, direction and alighting stop can be reached from
        // several nearby stops. Keep only the shortest walk to it.
        $unique = [];

        foreach ($pool as $option) {
            $key = $this->rideSignature($option);

            if (! isset($unique[$key])) {
                $unique[$key] = $option;
            }
        }

        $selected = array_slice(array_values($unique), 0, self::MAX_OPTIONS);

        foreach ($selected as $index => $option) {
            $selected[$index]['recommended'] = $index === 0;
        }

        $result['options'] = $selected;
        $result['boarding_stops'] = $this->boardingStops($boarding, $selected);

        return $result;
    }

    /**
     * Report the stops worth walking to. The stop used by the recommended
     * option always appears, even when a closer stop has nothing heading the
     * rider's way, so the list never hides the walk it just told them to take.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  list<array<string, mixed>>  $options
     * @return list<array<string, mixed>>
     */
    private function boardingStops(array $rows, array $options): array
    {
        if ($rows === []) {
            return [];
        }

        $recommended = $options[0]['walk']['stop'] ?? null;
        $used = [];

        foreach ($options as $option) {
            $stop = $option['walk']['stop'] ?? null;

            if ($stop !== null) {
                $used[$stop] = true;
            }
        }

        $priority = [];
        $rest = [];

        foreach ($rows as $index => $row) {
            $row['nearest'] = $index === 0;
            $row['recommended'] = $recommended !== null && $row['name'] === $recommended;

            if (isset($used[$row['name']])) {
                $priority[] = $row;
            } else {
                $rest[] = $row;
            }
        }

        usort($priority, static fn (array $a, array $b): int => $a['distance_km'] <=> $b['distance_km']);

        return array_slice(array_merge($priority, $rest), 0, self::MAX_BOARDING_STOPS);
    }

    /**
     * Stops with coordinates within the walking radius, closest first. The
     * destination stop itself is excluded so a plan never ends with a walk.
     *
     * @return list<array{entry: array<string, mixed>, distance_km: float, lat: float, lng: float}>
     */
    private function stopsNearPoint(float $lat, float $lng, float $radiusKm, string $skipKey): array
    {
        $candidates = [];

        foreach ($this->index() as $entry) {
            if (! isset($entry['stop']['lat'], $entry['stop']['lng']) || $entry['key'] === $skipKey) {
                continue;
            }

            $stopLat = (float) $entry['stop']['lat'];
            $stopLng = (float) $entry['stop']['lng'];
            $distance = $this->distanceKm([[$lat, $lng], [$stopLat, $stopLng]], 2);

            if ($distance === null || $distance > $radiusKm) {
                continue;
            }

            $candidates[] = [
                'entry' => $entry,
                'distance_km' => $distance,
                'lat' => $stopLat,
                'lng' => $stopLng,
            ];
        }

        usort($candidates, static function (array $a, array $b): int {
            return [$a['distance_km'], $b['entry']['routes'], $a['entry']['stop']['name']]
                <=> [$b['distance_km'], $a['entry']['routes'], $b['entry']['stop']['name']];
        });

        return array_slice($candidates, 0, self::MAX_CANDIDATE_STOPS);
    }

    private function walkMinutes(float $distanceKm): int
    {
        return max(1, (int) round($distanceKm / self::WALK_KM_PER_HOUR * 60));
    }

    /**
     * @param  array{stop: array<string, mixed>|null, matches: list<array<string, mixed>>}  $from
     * @param  array{stop: array<string, mixed>|null, matches: list<array<string, mixed>>}  $to
     * @return array<string, mixed>
     */
    private function result(array $from, array $to, ?string $time): array
    {
        return [
            'from' => $from['stop'],
            'to' => $to['stop'],
            'from_matches' => $from['matches'],
            'to_matches' => $to['matches'],
            'time' => $time,
            'options' => [],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function optionsBetween(string $fromKey, string $toKey, ?string $time): array
    {
        if ($fromKey === $toKey) {
            return [];
        }

        $direct = [];
        $transfers = [];
        $twoTransfers = [];

        // Every route in both travel directions: from-side candidates and
        // to-side candidates are collected first so transfer matching is one pass.
        $directions = [];
        $fromDirs = [];
        $toDirs = [];

        foreach ($this->catalogue() as $entry) {
            foreach ([false, true] as $reverse) {
                $keys = $reverse ? array_reverse($entry['keys']) : $entry['keys'];
                $stops = $reverse ? array_reverse($entry['stops']) : $entry['stops'];
                $direction = [
                    'entry' => $entry,
                    'keys' => $keys,
                    'stops' => $stops,
                    'reverse' => $reverse,
                ];
                $directions[] = $direction;

                $board = array_search($fromKey, $keys, true);

                if ($board !== false) {
                    $fromDirs[] = $direction + ['board' => $board];
                }

                $alight = array_search($toKey, $keys, true);

                if ($alight !== false && $alight > 0) {
                    $toDirs[] = $direction + ['alight' => $alight];
                }
            }
        }

        foreach ($fromDirs as $index => $dir) {
            $keys = $dir['keys'];
            $alight = null;

            for ($i = $dir['board'] + 1, $count = count($keys); $i < $count; $i++) {
                if ($keys[$i] === $toKey) {
                    $alight = $i;
                    break;
                }
            }

            if ($alight === null) {
                continue;
            }

            $option = $this->option([
                $this->leg($dir['entry'], $dir['stops'], $dir['board'], $alight, $dir['reverse'], $time),
            ]);

            $signature = $this->signature($option);

            if (! isset($direct[$signature])) {
                $direct[$signature] = $option;
            }
        }

        foreach ($fromDirs as $fromDir) {
            $keys = $fromDir['keys'];

            foreach ($toDirs as $toDir) {
                $fromEntry = $fromDir['entry'];
                $toEntry = $toDir['entry'];

                if ($fromEntry['route']->id === $toEntry['route']->id && $fromDir['reverse'] === $toDir['reverse']) {
                    continue;
                }

                $upstream = [];

                for ($i = 0; $i < $toDir['alight']; $i++) {
                    $key = $toDir['keys'][$i];

                    if (! isset($upstream[$key])) {
                        $upstream[$key] = $i;
                    }
                }

                $best = null;

                for ($i = $fromDir['board'] + 1, $count = count($keys); $i < $count; $i++) {
                    $key = $keys[$i];

                    if (! isset($upstream[$key])) {
                        continue;
                    }

                    $boardSecond = $upstream[$key];
                    $cost = ($i - $fromDir['board']) + ($toDir['alight'] - $boardSecond);

                    if ($best === null || $cost < $best['cost']) {
                        $best = ['cost' => $cost, 'transfer' => $i, 'board_second' => $boardSecond];
                    }
                }

                if ($best === null) {
                    continue;
                }

                if ($toDir['alight'] - $best['board_second'] < 1) {
                    continue;
                }

                $option = $this->option([
                    $this->leg($fromEntry, $fromDir['stops'], $fromDir['board'], $best['transfer'], $fromDir['reverse'], $time),
                    $this->leg($toEntry, $toDir['stops'], $best['board_second'], $toDir['alight'], $toDir['reverse'], $time),
                ]);

                $signature = $this->signature($option);

                if (! isset($transfers[$signature])) {
                    $transfers[$signature] = $option;
                }
            }
        }

        // Two-transfer trips are a coverage fallback: only look for them when
        // the catalogue has almost nothing simpler, so they never crowd out a
        // direct or one-transfer option.
        if (count($direct) + count($transfers) < 2) {
            $fromStops = [];

            foreach ($fromDirs as $dir) {
                for ($i = $dir['board'] + 1, $count = count($dir['keys']); $i < $count; $i++) {
                    $key = $dir['keys'][$i];
                    $ride = $i - $dir['board'];

                    if (! isset($fromStops[$key]) || $ride < $fromStops[$key]['ride']) {
                        $fromStops[$key] = ['dir' => $dir, 'position' => $i, 'ride' => $ride];
                    }
                }
            }

            if ($fromStops !== []) {
                foreach ($toDirs as $toDir) {
                    $upstream = [];

                    for ($i = 0; $i < $toDir['alight']; $i++) {
                        $upstream[$toDir['keys'][$i]] = $i;
                    }

                    foreach ($directions as $middle) {
                        $middleId = $middle['entry']['route']->id;

                        if ($middleId === $toDir['entry']['route']->id) {
                            continue;
                        }

                        $candidate = null;
                        $best = null;

                        for ($i = 0, $count = count($middle['keys']); $i < $count; $i++) {
                            $key = $middle['keys'][$i];

                            if ($candidate !== null && isset($upstream[$key])) {
                                $yPos = $upstream[$key];
                                $cost = $candidate['from']['ride']
                                    + ($i - $candidate['position'])
                                    + ($toDir['alight'] - $yPos);

                                if ($best === null || $cost < $best['cost']) {
                                    $best = [
                                        'cost' => $cost,
                                        'from' => $candidate['from'],
                                        'x' => $candidate['position'],
                                        'y' => $i,
                                        'y_pos' => $yPos,
                                    ];
                                }
                            }

                            if (! isset($fromStops[$key])) {
                                continue;
                            }

                            $from = $fromStops[$key];

                            if ($from['dir']['entry']['route']->id === $middleId
                                || $from['dir']['entry']['route']->id === $toDir['entry']['route']->id) {
                                continue;
                            }

                            $score = $from['ride'] - $i;

                            if ($candidate === null || $score < $candidate['score']) {
                                $candidate = ['from' => $from, 'position' => $i, 'score' => $score];
                            }
                        }

                        if ($best === null) {
                            continue;
                        }

                        $firstDir = $best['from']['dir'];

                        $option = $this->option([
                            $this->leg($firstDir['entry'], $firstDir['stops'], $firstDir['board'], $best['from']['position'], $firstDir['reverse'], $time),
                            $this->leg($middle['entry'], $middle['stops'], $best['x'], $best['y'], $middle['reverse'], $time),
                            $this->leg($toDir['entry'], $toDir['stops'], $best['y_pos'], $toDir['alight'], $toDir['reverse'], $time),
                        ]);

                        $signature = $this->signature($option);

                        if (! isset($twoTransfers[$signature])) {
                            $twoTransfers[$signature] = $option;
                        }
                    }
                }
            }
        }

        $direct = array_values($direct);
        $transfers = array_values($transfers);
        $twoTransfers = array_values($twoTransfers);

        $this->sortOptions($direct);
        $this->sortOptions($transfers);
        $this->sortOptions($twoTransfers);

        $selected = array_slice(array_merge(
            array_slice($direct, 0, self::MAX_DIRECT),
            array_slice($transfers, 0, self::MAX_TRANSFERS),
            array_slice($twoTransfers, 0, self::MAX_TWO_TRANSFERS),
        ), 0, self::MAX_OPTIONS);

        foreach ($selected as $index => $option) {
            $selected[$index]['recommended'] = $index === 0;
        }

        return $selected;
    }

    /**
     * @param  list<array<string, mixed>>  $legs
     * @return array<string, mixed>
     */
    private function option(array $legs): array
    {
        $path = [];
        $rideStops = 0;
        $rideMinutes = 0;
        $fareTotal = 0;
        $offline = false;
        $known = 0;

        foreach ($legs as $leg) {
            $path = array_merge($path, $leg['path']);
            $rideStops += $leg['ride_stops'];
            $rideMinutes += (int) $leg['ride_minutes'];
            $fareTotal += (int) $leg['route']['fare'];

            if ($leg['running'] === false) {
                $offline = true;
            } elseif ($leg['running'] === true) {
                $known++;
            }
        }

        $running = $offline ? false : ($known === count($legs) ? true : null);
        $transfers = count($legs) - 1;

        return [
            'transfers' => $transfers,
            'ride_stops' => $rideStops,
            'duration_min' => max(3, (int) round($rideMinutes + $transfers * 7 + 3)),
            'distance_km' => $this->distanceKm($path),
            'fare' => $fareTotal > 0 ? $fareTotal : null,
            'running' => $running,
            'legs' => $legs,
            'path' => $path,
        ];
    }

    /**
     * @param  array{route: BusRoute, stops: list<array<string, mixed>>, keys: list<string>}  $entry
     * @param  list<array<string, mixed>>  $stops
     * @return array<string, mixed>
     */
    private function leg(array $entry, array $stops, int $board, int $alight, bool $reverse, ?string $time = null): array
    {
        $slice = array_slice($stops, $board, $alight - $board + 1);
        $route = $entry['route'];
        $rideStops = count($slice) - 1;

        $points = [];

        foreach ($slice as $stop) {
            if (isset($stop['lat'], $stop['lng'])) {
                $points[] = [(float) $stop['lat'], (float) $stop['lng']];
            }
        }

        $boardPayload = $this->stopPayload($slice[0], 0);
        $boardPayload['position'] = $board + 1;

        return [
            'route' => [
                'id' => $route->id,
                'line_number' => $route->line_number,
                'origin' => $route->origin,
                'destination' => $route->destination,
                'fare' => $route->fare,
                'service_start' => $route->service_start,
                'service_end' => $route->service_end,
            ],
            'towards' => $reverse ? $route->origin : $route->destination,
            'board' => $boardPayload,
            'alight' => $this->stopPayload($slice[count($slice) - 1], count($slice) - 1),
            'stops' => array_values(array_map(
                fn (array $stop, int $index) => $this->stopPayload($stop, $index),
                $slice,
                array_keys($slice),
            )),
            'stop_count' => count($slice),
            'route_stop_count' => count($stops),
            'ride_stops' => $rideStops,
            'ride_minutes' => max(1, (int) round($rideStops * 2.5)),
            'running' => $this->runsAt($route->service_start, $route->service_end, $time),
            'reversed' => $reverse,
            'path' => $points,
        ];
    }

    /**
     * @param  array<string, mixed>  $stop
     * @return array<string, mixed>
     */
    private function stopPayload(array $stop, int $index): array
    {
        $payload = ['name' => $stop['name'], 'index' => $index];

        foreach (['name_en', 'road', 'road_en', 'township', 'township_en'] as $field) {
            if (isset($stop[$field]) && trim((string) $stop[$field]) !== '') {
                $payload[$field] = trim((string) $stop[$field]);
            }
        }

        foreach (['lat', 'lng'] as $field) {
            if (isset($stop[$field]) && is_numeric($stop[$field])) {
                $payload[$field] = (float) $stop[$field];
            }
        }

        return $payload;
    }

    /**
     * @param  array{stop: array<string, mixed>, lines: list<string>, routes: int}  $entry
     * @return array<string, mixed>
     */
    private function summary(array $entry): array
    {
        $summary = [
            'name' => $entry['stop']['name'],
            'lines' => array_slice($entry['lines'], 0, 6),
            'route_count' => $entry['routes'],
        ];

        foreach (['name_en', 'road', 'road_en', 'township', 'township_en'] as $field) {
            if (isset($entry['stop'][$field]) && trim((string) $entry['stop'][$field]) !== '') {
                $summary[$field] = trim((string) $entry['stop'][$field]);
            }
        }

        foreach (['lat', 'lng'] as $field) {
            if (isset($entry['stop'][$field]) && is_numeric($entry['stop'][$field])) {
                $summary[$field] = (float) $entry['stop'][$field];
            }
        }

        return $summary;
    }

    /**
     * @return array{stop: array<string, mixed>|null, matches: list<array<string, mixed>>}
     */
    private function resolve(string $term): array
    {
        $needle = $this->normalize($term);

        if ($needle === '') {
            return ['stop' => null, 'matches' => []];
        }

        $exact = null;
        $candidates = [];

        foreach ($this->index() as $entry) {
            $rank = $this->rank($entry, $needle);

            if ($rank === null) {
                continue;
            }

            $summary = $this->summary($entry) + ['starts' => $rank <= 1];

            if ($rank === 0 && ($exact === null || $summary['route_count'] > $exact['route_count'])) {
                $exact = $summary;
            }

            $candidates[] = ['row' => $summary, 'rank' => $rank];
        }

        usort($candidates, static function (array $a, array $b): int {
            return [$a['rank'], $b['row']['starts'], $b['row']['route_count'], $a['row']['name']]
                <=> [$b['rank'], $a['row']['starts'], $a['row']['route_count'], $b['row']['name']];
        });

        $best = $exact ?? ($candidates[0]['row'] ?? null);
        $matches = [];

        foreach ($candidates as $candidate) {
            $name = $candidate['row']['name'];

            if ($best !== null && $name === $best['name']) {
                continue;
            }

            $matches[$name] ??= $candidate['row'];
        }

        return [
            'stop' => $best,
            'matches' => array_slice($best !== null ? array_merge([$best], array_values($matches)) : array_values($matches), 0, 5),
        ];
    }

    /**
     * Rank a stop against the typed term: 0 exact name/alias, 1 exact English
     * name, 2 starts with, 3 contains anywhere. Null when it does not match.
     *
     * @param  array{stop: array<string, mixed>, key: string, alias: string}  $entry
     */
    private function rank(array $entry, string $needle): ?int
    {
        if ($entry['key'] === $needle || $entry['alias'] === $needle) {
            return 0;
        }

        $nameEn = isset($entry['stop']['name_en'])
            ? $this->normalize((string) $entry['stop']['name_en'])
            : '';

        if ($nameEn !== '' && $nameEn === $needle) {
            return 1;
        }

        if (str_starts_with($entry['key'], $needle)
            || str_starts_with($entry['alias'], $needle)
            || ($nameEn !== '' && str_starts_with($nameEn, $needle))) {
            return 2;
        }

        foreach (['name_en', 'township', 'township_en', 'road', 'road_en'] as $field) {
            if (isset($entry['stop'][$field]) && str_contains($this->normalize((string) $entry['stop'][$field]), $needle)) {
                return 3;
            }
        }

        return str_contains($entry['key'], $needle) ? 3 : null;
    }

    /**
     * Directory search also matches line numbers so someone can type "21"
     * into the stop finder without switching to the line directory.
     *
     * @param  array{stop: array<string, mixed>, key: string, alias: string, lines: list<string>}  $entry
     */
    private function directoryRank(array $entry, string $needle): ?int
    {
        $rank = $this->rank($entry, $needle);

        if ($rank !== null) {
            return $rank;
        }

        foreach ($entry['lines'] as $line) {
            $value = $this->normalize($line);

            if ($value === $needle) {
                return 1;
            }

            if (str_starts_with($value, $needle)) {
                return 2;
            }

            if (str_contains($value, $needle)) {
                return 3;
            }
        }

        return null;
    }

    /**
     * @param  array{stop: array<string, mixed>}  $entry
     */
    private function townshipName(array $entry): ?string
    {
        return $this->clean($entry['stop']['township'] ?? null)
            ?? $this->clean($entry['stop']['township_en'] ?? null);
    }

    /**
     * @param  array{stop: array<string, mixed>}  $entry
     */
    private function roadName(array $entry): ?string
    {
        return $this->clean($entry['stop']['road'] ?? null)
            ?? $this->clean($entry['stop']['road_en'] ?? null);
    }

    private function clean(mixed $value): ?string
    {
        $clean = trim((string) ($value ?? ''));

        return $clean !== '' ? $clean : null;
    }

    /**
     * @param  list<array<string, mixed>>  $options
     */
    private function sortOptions(array &$options): void
    {
        usort($options, static function (array $a, array $b): int {
            $offline = [($a['running'] ?? null) === false ? 1 : 0, ($b['running'] ?? null) === false ? 1 : 0];

            if ($offline[0] !== $offline[1]) {
                return $offline[0] <=> $offline[1];
            }

            $rides = [$a['ride_stops'], $b['ride_stops']];

            if ($rides[0] !== $rides[1]) {
                return $rides[0] <=> $rides[1];
            }

            return strnatcasecmp(
                (string) ($a['legs'][0]['route']['line_number'] ?? ''),
                (string) ($b['legs'][0]['route']['line_number'] ?? ''),
            );
        });
    }

    /**
     * @param  array<string, mixed>  $option
     */
    private function signature(array $option): string
    {
        $parts = [];

        foreach ($option['legs'] as $leg) {
            $parts[] = implode(':', [
                $leg['route']['id'],
                $leg['reversed'] ? 'rev' : 'fwd',
                $this->normalize($leg['board']['name']),
                $this->normalize($leg['alight']['name']),
            ]);
        }

        return implode('|', $parts);
    }

    /**
     * Like signature(), but the first boarding stop is ignored so that the
     * same ride from two nearby stops is only offered once.
     *
     * @param  array<string, mixed>  $option
     */
    private function rideSignature(array $option): string
    {
        $parts = [];

        foreach ($option['legs'] as $index => $leg) {
            $parts[] = implode(':', [
                $leg['route']['id'],
                $leg['reversed'] ? 'rev' : 'fwd',
                $index === 0 ? '' : $this->normalize($leg['board']['name']),
                $this->normalize($leg['alight']['name']),
            ]);
        }

        return implode('|', $parts);
    }

    /**
     * @param  list<array{0: float, 1: float}>  $points
     */
    private function distanceKm(array $points, int $precision = 1): ?float
    {
        if (count($points) < 2) {
            return null;
        }

        $total = 0.0;

        for ($i = 1, $count = count($points); $i < $count; $i++) {
            $lat1 = deg2rad($points[$i - 1][0]);
            $lat2 = deg2rad($points[$i][0]);
            $dLat = $lat2 - $lat1;
            $dLng = deg2rad($points[$i][1] - $points[$i - 1][1]);
            $a = sin($dLat / 2) ** 2 + cos($lat1) * cos($lat2) * sin($dLng / 2) ** 2;
            $total += 6371.0 * 2 * atan2(sqrt($a), sqrt(max(0.0, 1 - $a)));
        }

        return round($total, $precision);
    }

    /**
     * Whether a line's listed service window covers the requested time.
     * Windows that cross midnight (start > end) are treated as overnight.
     */
    private function runsAt(?string $start, ?string $end, ?string $time): ?bool
    {
        if ($start === null || $end === null || $time === null) {
            return null;
        }

        $nowMinutes = $this->minutes($time);
        $fromMinutes = $this->minutes($start);
        $toMinutes = $this->minutes($end);

        if ($nowMinutes === null || $fromMinutes === null || $toMinutes === null) {
            return null;
        }

        if ($fromMinutes === $toMinutes) {
            return true;
        }

        return $fromMinutes < $toMinutes
            ? $nowMinutes >= $fromMinutes && $nowMinutes <= $toMinutes
            : $nowMinutes >= $fromMinutes || $nowMinutes <= $toMinutes;
    }

    private function minutes(string $value): ?int
    {
        if (! preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $value, $matches)) {
            return null;
        }

        return (int) $matches[1] * 60 + (int) $matches[2];
    }

    /**
     * @return list<array{route: BusRoute, stops: list<array<string, mixed>>, keys: list<string>}>
     */
    private function catalogue(): array
    {
        if ($this->catalogue !== null) {
            return $this->catalogue;
        }

        $routes = BusRoute::query()->active()->ordered()->get();
        $entries = [];

        foreach ($routes as $route) {
            $details = $route->stopDetails();

            $stops = $details !== []
                ? $details
                : array_map(
                    static fn (string $name) => ['name' => $name],
                    $route->stopList(),
                );

            if (count($stops) < 2) {
                continue;
            }

            $entries[] = [
                'route' => $route,
                'stops' => $stops,
                'keys' => array_map(fn (array $stop) => $this->normalize($stop['name']), $stops),
            ];
        }

        return $this->catalogue = $entries;
    }

    /**
     * @return array<string, array{stop: array<string, mixed>, key: string, alias: string, lines: list<string>, routes: int}>
     */
    private function index(): array
    {
        if ($this->index !== null) {
            return $this->index;
        }

        $index = [];

        foreach ($this->catalogue() as $entry) {
            $seen = [];

            foreach ($entry['keys'] as $position => $key) {
                if ($key === '' || isset($seen[$key])) {
                    continue;
                }

                $seen[$key] = true;
                $stop = $entry['stops'][$position];

                if (! isset($index[$key])) {
                    $index[$key] = [
                        'stop' => $stop,
                        'key' => $key,
                        'alias' => $this->alias($stop['name']),
                        'lines' => [],
                        'routes' => 0,
                    ];
                }

                $current = $index[$key];

                foreach (['name_en', 'road', 'road_en', 'township', 'township_en', 'lat', 'lng'] as $field) {
                    $missing = ! isset($current['stop'][$field])
                        || (is_string($current['stop'][$field]) && trim($current['stop'][$field]) === '');

                    if (! $missing || ! isset($stop[$field])) {
                        continue;
                    }

                    if (is_string($stop[$field]) && trim($stop[$field]) === '') {
                        continue;
                    }

                    $current['stop'][$field] = $stop[$field];
                }

                $line = (string) $entry['route']->line_number;

                if (! in_array($line, $current['lines'], true)) {
                    $current['lines'][] = $line;
                }

                $current['routes']++;
                $index[$key] = $current;
            }
        }

        return $this->index = $index;
    }

    private function normalize(string $value): string
    {
        $value = preg_replace('/\s+/u', '', $value) ?? $value;

        return mb_strtolower(trim($value));
    }

    private function alias(string $value): string
    {
        return $this->normalize(preg_replace('/\([^)]*\)/u', '', $value) ?? $value);
    }

    /**
     * Human-readable version of the alias: parenthetical qualifiers removed,
     * whitespace collapsed, original casing and script kept.
     */
    private function baseName(string $value): string
    {
        $clean = preg_replace('/\([^)]*\)/u', '', $value) ?? $value;
        $clean = trim(preg_replace('/\s+/u', ' ', $clean) ?? $clean);

        return $clean !== '' ? $clean : trim($value);
    }
}
