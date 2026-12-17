<?php

declare(strict_types=1);

/*
 * Boundary outlines for the territory ladder (မြေနယ်နိမိတ်).
 *
 * townships.json already knows the OSM relation behind every township, so this is an
 * id-addressed fetch rather than the tag-and-bbox scan refresh.php has to do for
 * places: `rel(id.A,id.B,...);out geom;` returns each relation with its member ways
 * already carrying coordinates. Batching keeps it to a handful of requests for all
 * 359 townships instead of 359.
 *
 * What comes back is a multipolygon, and the platform stores one ring per territory.
 * So the outer ways are stitched into closed rings by matching endpoints, and the
 * largest ring is taken as the township's shape. A township with detached pieces
 * therefore arrives with its main body only — which is why every ring is counted and
 * reported, and why an operator's own `drawn` boundary is never overwritten by an
 * import. `--simplify` shrinks the vertex count so a fence stays inside the ring the
 * validation layer will accept.
 *
 * Cache-first and resumable: each batch is written to the OSM cache directory, so an
 * interrupted run finishes where it stopped and a repeat run makes no requests at all.
 *
 * Usage:
 *   php fetch-boundaries.php                 # all townships, writes boundaries.json
 *   php fetch-boundaries.php --region=yangon # one state/region
 *   php fetch-boundaries.php --limit=3       # prove it on a few relations
 *   php fetch-boundaries.php --offline       # from cache only, never the network
 *   php fetch-boundaries.php --simplify=220  # cap corners per ring
 *   php fetch-boundaries.php --noproxy       # ignore HTTP(S)_PROXY for this run
 */

const MIRRORS = [
    'https://overpass-api.de/api/interpreter',
    'https://overpass.kumi.systems/api/interpreter',
    'https://overpass.private.coffee/api/interpreter',
    'https://maps.mail.ru/osm/tools/overpass/api/interpreter',
];

const USER_AGENT = 'Atutu/1.0 (Myanmar boundary outline refresh; local dev tool)';

const BATCH_SIZE = 12;

// A ring this coarse stops describing the border it is supposed to enforce.
const MIN_SIMPLIFY_TARGET = 40;

$snapshotDir = dirname(__FILE__);
$cacheDir = getenv('OSM_CACHE') ?: sys_get_temp_dir().'/atutu-osm-cache';
$offline = in_array('--offline', $argv ?? [], true);
$force = in_array('--force', $argv ?? [], true);
$verbose = in_array('--verbose', $argv ?? [], true);

// This machine routes curl through a local proxy that answers Overpass POSTs with a
// 406 of its own, so `--noproxy` asks libcurl to ignore HTTP(S)_PROXY for this run.
// Left off by default: a machine that only reaches the internet through a proxy
// should keep doing so.
$noProxy = in_array('--noproxy', $argv ?? [], true);

if (! is_dir($cacheDir) && ! mkdir($cacheDir, 0o777, true) && ! is_dir($cacheDir)) {
    fwrite(STDERR, "cannot create cache directory {$cacheDir}\n");
    exit(1);
}

$townships = json_decode((string) file_get_contents($snapshotDir.'/townships.json'), true);

if (! is_array($townships) || ! isset($townships['townships'])) {
    fwrite(STDERR, "townships.json is missing or unreadable; run refresh.php first.\n");
    exit(1);
}

$wanted = value('region', $argv);
$limit = (int) (value('limit', $argv) ?? 0);
$simplify = max(MIN_SIMPLIFY_TARGET, (int) (value('simplify', $argv) ?? 260));

$rows = [];

foreach ($townships['townships'] as $entry) {
    $relation = relationId((string) ($entry['osm'] ?? ''));

    if ($relation === null) {
        continue;
    }

    if ($wanted !== null && ($entry['region_slug'] ?? '') !== $wanted) {
        continue;
    }

    $rows[$entry['slug']] = [
        'relation' => $relation,
        'name' => $entry['name'],
        'region_slug' => $entry['region_slug'] ?? null,
    ];

    if ($limit > 0 && count($rows) >= $limit) {
        break;
    }
}

say('townships with an OSM relation: '.count($rows).($wanted !== null ? " in {$wanted}" : ''));

if ($rows === []) {
    fwrite(STDERR, "nothing to fetch; check --region against townships.json\n");
    exit(1);
}

$fetched = 0;
$rings = [];
$failures = [];

foreach (array_chunk($rows, BATCH_SIZE, true) as $index => $batch) {
    $key = 'boundaries-'.($wanted ?? 'all').'-'.md5(implode(',', array_keys($batch)));
    $response = overpass(
        // `id:` with a comma-separated list is the only form that takes several
        // relations in one statement; `rel(111,222)` is not a query, it is a
        // server-side syntax error.
        '[out:json][timeout:180];rel(id:'.implode(',', array_column($batch, 'relation')).');out geom;',
        $key
    );

    if ($response === null) {
        foreach (array_keys($batch) as $slug) {
            $failures[$slug] = 'batch request failed';
        }

        continue;
    }

    $byRelation = [];

    foreach ($response['elements'] ?? [] as $element) {
        if (($element['type'] ?? '') === 'relation') {
            $byRelation[$element['id']] = $element;
        }
    }

    foreach ($batch as $slug => $meta) {
        $relation = $byRelation[$meta['relation']] ?? null;

        if ($relation === null) {
            $failures[$slug] = 'relation not returned';
            continue;
        }

        $stitched = stitchRings($relation['members'] ?? []);

        if ($stitched === []) {
            $failures[$slug] = 'no closed outer ring could be assembled';
            continue;
        }

        $largest = largestRing($stitched);
        $points = count($largest);
        $largest = simplifyRing($largest, $simplify);

        $rings[$slug] = [
            'osm_relation_id' => $meta['relation'],
            'name' => $meta['name'],
            'ring' => $largest,
            'vertex_count' => count($largest),
            'raw_vertices' => $points,
            'islands' => count($stitched),
            'simplified' => $points > $simplify,
        ];

        $fetched++;
    }

    say(sprintf('batch %d: %d townships, %d rings so far', $index + 1, count($batch), $fetched));
}

$out = [
    'meta' => [
        'source' => 'OpenStreetMap (Overpass API), ODbL 1.0',
        'retrieved_at' => date('Y-m-d'),
        'requested' => count($rows),
        'fetched' => $fetched,
        'failed' => count($failures),
        'simplify_target' => $simplify,
        'note' => 'Largest outer ring per relation; detached parts are counted in "islands" and are not included.',
    ],
    'boundaries' => $rings,
];

if ($rings === []) {
    // A run where every mirror refused must leave the previous snapshot alone;
    // writing an empty file here would read as "the townships have no outlines".
    fwrite(STDERR, "no outlines assembled — boundaries.json left as it was\n");
    exit(1);
}

file_put_contents(
    $snapshotDir.'/boundaries.json',
    json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n"
);

say('wrote boundaries.json with '.count($rings).' outlines');

if ($failures !== []) {
    say('failed: '.count($failures));

    foreach (array_slice($failures, 0, 10, true) as $slug => $why) {
        say('  '.$slug.': '.$why);
    }
}

$multi = count(array_filter($rings, fn (array $r): bool => $r['islands'] > 1));

if ($multi > 0) {
    say($multi.' townships have detached pieces — their outline needs an operator check before it fences merchants');
}

/* ------------------------------------------------------------------ helpers */

function value(string $name, array $argv): ?string
{
    foreach ($argv ?? [] as $arg) {
        if (str_starts_with($arg, '--'.$name.'=')) {
            return substr($arg, strlen($name) + 3);
        }
    }

    return null;
}

function relationId(string $osmRef): ?int
{
    // townships.json stores "relation/5996579"; a way or node reference is not a boundary.
    return preg_match('#^relation/(\d+)$#', $osmRef, $m) === 1 ? (int) $m[1] : null;
}

function say(string $message): void
{
    echo $message."\n";
}

function overpass(string $query, string $cacheKey): ?array
{
    global $cacheDir, $offline, $force, $noProxy;

    $file = $cacheDir.'/'.$cacheKey.'.json';

    if (! $force && is_file($file)) {
        $cached = json_decode((string) file_get_contents($file), true);

        if (is_array($cached) && isset($cached['elements'])) {
            say("cached {$cacheKey} (".count($cached['elements']).' elements)');

            return $cached;
        }
    }

    if ($offline) {
        say("no cache for {$cacheKey} and --offline was given");

        return null;
    }

    foreach (MIRRORS as $mirror) {
        for ($try = 0; $try < 2; $try++) {
            $ch = curl_init($mirror);
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => http_build_query(['data' => $query]),
                CURLOPT_HTTPHEADER => ['User-Agent: '.USER_AGENT],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 200,
                CURLOPT_CONNECTTIMEOUT => 20,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_NOPROXY => $noProxy ? '*' : '',
            ]);

            $body = curl_exec($ch);
            $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $error = curl_error($ch);
            curl_close($ch);

            if ($code !== 200 || ! is_string($body)) {
                // The server normally says what it disliked; without this a rejected
                // query looks exactly like an unreachable mirror.
                $said = is_string($body) ? trim(preg_replace('/\s+/', ' ', substr($body, 0, 140))) : '';

                say('  '.parse_url($mirror, PHP_URL_HOST)." HTTP {$code}".($error !== '' ? " ({$error})" : '').($said !== '' ? " — {$said}" : '').', trying again');
                sleep(5 + $try * 10);

                continue;
            }

            $decoded = json_decode($body, true);

            if (! is_array($decoded) || ! isset($decoded['elements'])) {
                say('  '.$mirror.' returned something that is not Overpass JSON');
                continue 2;
            }

            file_put_contents($file, $body);
            say("fetched {$cacheKey} (".count($decoded['elements']).' elements)');

            return $decoded;
        }
    }

    return null;
}

/**
 * Close the outer ways of a multipolygon into rings.
 *
 * OSM splits a boundary into whatever sections happened to be drawn, so a township
 * arrives as dozens of open ways that have to be joined at matching endpoints before
 * anything encloses an area. `role` tells which are outer and which are holes; only
 * the outers are stitched here, because the platform stores one ring per territory.
 *
 * @param  array<int, array<string, mixed>>  $members
 * @return list<list<array{0: float, 1: float}>>
 */
function stitchRings(array $members): array
{
    $open = [];

    foreach ($members as $member) {
        if (($member['type'] ?? '') !== 'way' || ($member['role'] ?? 'outer') === 'inner') {
            continue;
        }

        $points = [];

        foreach ($member['geometry'] ?? [] as $node) {
            if (! isset($node['lat'], $node['lon'])) {
                continue;
            }

            $points[] = [round((float) $node['lon'], 6), round((float) $node['lat'], 6)];
        }

        if (count($points) >= 2) {
            $open[] = $points;
        }
    }

    $rings = [];

    while ($open !== []) {
        $current = array_shift($open);
        $guard = count($open) + 4;

        while ($guard-- > 0) {
            $head = $current[0];
            $tail = $current[count($current) - 1];

            if ($head === $tail) {
                break;
            }

            foreach ($open as $candidateIndex => $candidate) {
                $cHead = $candidate[0];
                $cTail = $candidate[count($candidate) - 1];

                if ($cHead === $cTail) {
                    continue;
                }

                if ($cHead === $tail) {
                    // The shared node is already the tail of `$current`; take the
                    // candidate from its second point so the corner appears once.
                    $current = array_merge($current, array_slice($candidate, 1));
                    unset($open[$candidateIndex]);
                    $open = array_values($open);

                    continue 2;
                }

                if ($cTail === $tail) {
                    $current = array_merge($current, array_reverse(array_slice($candidate, 0, -1)));
                    unset($open[$candidateIndex]);
                    $open = array_values($open);

                    continue 2;
                }

                if ($cTail === $head) {
                    $current = array_merge(array_slice($candidate, 0, -1), $current);
                    unset($open[$candidateIndex]);
                    $open = array_values($open);

                    continue 2;
                }

                if ($cHead === $head) {
                    $current = array_merge(array_reverse(array_slice($candidate, 1)), $current);
                    unset($open[$candidateIndex]);
                    $open = array_values($open);

                    continue 2;
                }
            }

            // Nothing joins this end. A dangling way means the relation is incomplete
            // on the server, and an open line is not a fence.
            break;
        }

        $start = $current[0] ?? null;
        $finish = end($current);

        if ($start !== null && $start === $finish && count($current) >= 4) {
            $rings[] = $current;
        }
    }

    return $rings;
}

/**
 * @param  list<list<array{0: float, 1: float}>>  $rings
 * @return list<array{0: float, 1: float}>
 */
function largestRing(array $rings): array
{
    usort($rings, fn (array $a, array $b): int => ringSpan($b) <=> ringSpan($a));

    return $rings[0];
}

/**
 * Bounding-box area, enough to rank a main body against a detached sliver without
 * running the full polygon integral on every ring.
 *
 * @param  list<array{0: float, 1: float}>  $ring
 */
function ringSpan(array $ring): float
{
    $lats = array_column($ring, 1);
    $lngs = array_column($ring, 0);

    return (max($lats) - min($lats)) * (max($lngs) - min($lngs));
}

/**
 * Drop corners that do not change the shape, keeping the first point.
 *
 * A Ramer-Douglas-Peucker pass with a tolerance derived from the target count. Public
 * API outlines come back denser than a fence needs, and a several-thousand-point ring
 * is slow to test, heavy to store, and no more accurate on the ground than 260 points.
 *
 * The tolerance is halved and tried again while the ring is still far below the
 * target: a single guess overshoots on a round outline, and a fence that has lost its
 * inlets starts refusing merchants that really are inside the township.
 *
 * @param  list<array{0: float, 1: float}>  $ring
 * @return list<array{0: float, 1: float}>
 */
function simplifyRing(array $ring, int $target): array
{
    if (count($ring) <= $target) {
        return $ring;
    }

    $lats = array_column($ring, 1);
    $lngs = array_column($ring, 0);
    $span = max(max($lats) - min($lats), max($lngs) - min($lngs));
    $tolerance = max($span / max($target, 1) / 2, 1e-6);
    $best = $ring;

    for ($attempt = 0; $attempt < 4; $attempt++) {
        $simplified = rdp($ring, $tolerance);

        if (count($simplified) < 4) {
            break;
        }

        $best = $simplified;

        if (count($simplified) >= (int) ($target * 0.6)) {
            break;
        }

        $tolerance /= 2;
    }

    return $best;
}

/**
 * @param  list<array{0: float, 1: float}>  $points
 * @return list<array{0: float, 1: float}>
 */
function rdp(array $points, float $tolerance): array
{
    $keep = array_fill(0, count($points), false);
    $keep[0] = true;
    $keep[count($points) - 1] = true;

    $stack = [[0, count($points) - 1]];

    while ($stack !== []) {
        [$start, $end] = array_pop($stack);

        if ($end - $start < 2) {
            continue;
        }

        $worst = 0.0;
        $worstIndex = $start;

        [$ax, $ay] = $points[$start];
        [$bx, $by] = $points[$end];

        $dx = $bx - $ax;
        $dy = $by - $ay;
        $length = sqrt($dx * $dx + $dy * $dy);

        for ($i = $start + 1; $i < $end; $i++) {
            [$px, $py] = $points[$i];

            $distance = $length === 0.0
                ? sqrt(($px - $ax) ** 2 + ($py - $ay) ** 2)
                : abs($dy * $px - $dx * $py + $bx * $ay - $by * $ax) / $length;

            if ($distance > $worst) {
                $worst = $distance;
                $worstIndex = $i;
            }
        }

        if ($worst > $tolerance) {
            $keep[$worstIndex] = true;
            $stack[] = [$start, $worstIndex];
            $stack[] = [$worstIndex, $end];
        }
    }

    $kept = [];

    foreach ($points as $i => $point) {
        if ($keep[$i]) {
            $kept[] = $point;
        }
    }

    return $kept;
}
