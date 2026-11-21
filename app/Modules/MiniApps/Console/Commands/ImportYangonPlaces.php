<?php

namespace App\Modules\MiniApps\Console\Commands;

use App\Modules\MiniApps\Http\Controllers\AreaController;
use App\Modules\MiniApps\Models\Area;
use App\Modules\MiniApps\Models\Business;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/**
 * Loads the Yangon OpenStreetMap snapshot (database/data/yangon-osm/) into
 * `areas` and `businesses`, so the guide tiles show places that really exist.
 *
 * The snapshot is the source of truth: re-running is safe, and rows keep the
 * slug they were first given so admin edits, shops and promotions stay linked.
 */
class ImportYangonPlaces extends Command
{
    protected $signature = 'places:import-yangon
        {--places= : places.json path}
        {--townships= : townships.json path}
        {--limit=0 : Import only the first N places (smoke test)}
        {--overwrite : Replace curated fields (description, photos, cover) that are already set}
        {--no-retire : Keep the demo rows the snapshot cannot match}
        {--region= : Import one region of a wider snapshot and leave the rest untouched (e.g. yangon)}
        {--ignore-scope : Import even when the two snapshot files cover different areas}
        {--dry-run : Report the plan without writing}';

    protected $description = 'Import real Myanmar places and township areas from the OpenStreetMap snapshot';

    /**
     * Snapshot township slugs that already exist under a different spelling.
     */
    private const AREA_ALIASES = [
        'kamaryut' => 'kamayut',
    ];

    private const CURATED_FIELDS = ['description', 'photos', 'cover_url', 'logo_url', 'menu_images'];

    /**
     * Contact columns the snapshot can vouch for, and therefore the only ones a
     * seed placeholder may be cleared from.
     */
    private const PLACEHOLDER_FIELDS = ['phone', 'secondary_phone', 'whatsapp', 'email', 'owner_name'];

    /**
     * OpenStreetMap objects that are the same place as a curated row kept under
     * another name, so that row is enriched instead of duplicated.
     */
    private const BUSINESS_ALIASES = [
        'way/23395611' => 'bogyoke-market',
    ];

    public function handle(): int
    {
        // The nationwide snapshot decodes to well over the default 512M once
        // PHP array overhead is counted.
        ini_set('memory_limit', '2G');

        $placesPath = $this->option('places') ?: database_path('data/yangon-osm/places.json');
        $townshipsPath = $this->option('townships') ?: database_path('data/yangon-osm/townships.json');

        foreach ([$placesPath, $townshipsPath] as $path) {
            if (! File::isFile($path)) {
                $this->error("Snapshot missing at {$path}. Run: php database/data/yangon-osm/refresh.php");

                return self::FAILURE;
            }
        }

        $places = json_decode((string) File::get($placesPath), true);
        $townships = json_decode((string) File::get($townshipsPath), true);

        if (! is_array($places) || ! isset($places['places']) || ! is_array($townships) || ! isset($townships['townships'])) {
            $this->error('Snapshot files are malformed; regenerate them with refresh.php.');

            return self::FAILURE;
        }

        $placeScope = $this->snapshotScope((array) ($places['meta'] ?? []));
        $townshipScope = $this->snapshotScope((array) ($townships['meta'] ?? []));
        $region = trim((string) $this->option('region'));

        if ($region !== '') {
            $scoped = $this->scopeToRegion($townships['townships'], $region);

            if ($scoped['townships'] === []) {
                $this->error(sprintf(
                    'No township in %s belongs to "%s". Regions in the snapshot: %s.',
                    $townshipsPath,
                    $region,
                    implode(', ', $scoped['regions']),
                ));

                return self::FAILURE;
            }

            $townships['townships'] = $scoped['townships'];
            $places['places'] = $this->applyRegionSlugs($places['places'], $scoped['aliases']);
        } elseif ($placeScope !== $townshipScope && ! $this->option('ignore-scope')) {
            $this->error(sprintf(
                'The two snapshot files cover different areas: places are %s, townships are %s. A country-wide township list resolves repeated names such as Htantabin to a different township than the Yangon build did, which would move places into the wrong region. Refresh both files together (php database/data/yangon-osm/refresh.php), or pass --ignore-scope if the pairing is deliberate.',
                $placeScope,
                $townshipScope,
            ));

            return self::FAILURE;
        }

        $verifiedAt = date('Y-m-d H:i:s', strtotime((string) ($places['meta']['retrieved_at'] ?? 'now')) ?: time());
        $dryRun = (bool) $this->option('dry-run');
        $limit = max(0, (int) $this->option('limit'));

        if ($limit > 0) {
            $places['places'] = array_slice($places['places'], 0, $limit);
        }

        $this->components->info(sprintf(
            'Snapshot: %d places, %d townships (retrieved %s, © OpenStreetMap contributors, ODbL).',
            count($places['places']),
            count($townships['townships']),
            (string) ($places['meta']['retrieved_at'] ?? 'unknown'),
        ));

        $action = fn (string $verb) => $dryRun ? 'Would '.$verb : Str::ucfirst($verb);

        $townshipRows = $this->townshipsForPlaces($townships['townships'], $places['places']);
        $areas = $this->importAreas($townshipRows, $dryRun);
        $result = $this->importPlaces($places['places'], $areas, $this->syncedAreaSlugs($townshipRows), $verifiedAt, $dryRun);

        $retired = $this->option('no-retire') ? [] : $this->retireDemoRows($dryRun);
        $cleaned = $this->option('no-retire') ? 0 : $this->clearPlaceholderContacts($dryRun);

        if (! $dryRun) {
            Cache::forget(AreaController::CACHE_KEY);
        }

        $this->table(
            ['Step', 'Rows'],
            [
                [$action('created places'), (string) $result['created']],
                [$action('updated places'), (string) $result['updated']],
                ['Skipped as duplicates', (string) $result['duplicates']],
                ['Skipped: outside synced townships', (string) $result['unmatched_area']],
                [$action('synced areas'), (string) count($townshipRows)],
                [$action('retired demo places'), (string) ($retired['businesses'] ?? 0)],
                [$action('deactivated demo areas'), (string) ($retired['areas'] ?? 0)],
                [$action('paused their promotions'), (string) ($retired['promotions'] ?? 0)],
                [$action('cleared placeholder contacts'), (string) $cleaned],
            ],
        );

        if ($dryRun) {
            $this->line('Dry run only — nothing was written.');

            return self::SUCCESS;
        }

        $this->line('Source: OpenStreetMap (ODbL 1.0) — attribution is stored per row in `businesses.source_url`.');
        $this->line('Counts per category: '.implode(', ', array_map(
            fn (string $category, int $total): string => $category.'='.$total,
            array_keys($result['categories']),
            array_values($result['categories']),
        )));

        return self::SUCCESS;
    }

    /**
     * @param  array<int, array<string, mixed>>  $townships
     * @return array<string, int|null> slug => area id, null while the row does not exist yet
     */
    private function importAreas(array $townships, bool $dryRun): array
    {
        $ids = [];

        foreach (Area::query()->get(['id', 'slug']) as $area) {
            $ids[$area->slug] = $area->id;
        }

        foreach ($townships as $position => $township) {
            $snapshotSlug = (string) $township['slug'];
            $slug = self::AREA_ALIASES[$snapshotSlug] ?? $snapshotSlug;
            $name = (string) $township['name'];

            if ($township['latitude'] === null || $township['longitude'] === null) {
                $this->warn("Township {$name} has no centroid in OSM; skipped.");

                continue;
            }

            $payload = [
                'name' => $name,
                'city' => (string) ($township['city'] ?? 'Yangon'),
                'latitude' => (float) $township['latitude'],
                'longitude' => (float) $township['longitude'],
                'position' => $position,
                'is_active' => true,
            ];

            $existing = Area::query()->where('slug', $slug)->first();

            if (! $dryRun) {
                $existing
                    ? $existing->forceFill($payload)->save()
                    : Area::query()->create(array_merge($payload, ['slug' => $slug]));

                $existing ??= Area::query()->where('slug', $slug)->first();
            }

            $ids[$slug] = $existing?->id;
        }

        return $ids;
    }

    /**
     * The township list may describe a wider area than the places snapshot it is
     * paired with. When both files cover the same region every township is real,
     * even the empty ones; otherwise only the townships the places sit in are
     * synced, so a nationwide list cannot add empty tiles to the Yangon guide.
     *
     * @param  array<int, array<string, mixed>>  $townships
     * @param  array<int, array<string, mixed>>  $places
     * @return array<int, array<string, mixed>>
     */
    private function townshipsForPlaces(array $townships, array $places): array
    {
        $box = $this->placeBox($places);

        if ($box === null) {
            return $townships;
        }

        $keep = [];
        $dropped = [];

        foreach ($townships as $township) {
            $lat = $township['latitude'];
            $lng = $township['longitude'];

            if ($lat !== null && $lng !== null && $lat >= $box['min_lat'] && $lat <= $box['max_lat'] && $lng >= $box['min_lng'] && $lng <= $box['max_lng']) {
                $keep[] = $township;

                continue;
            }

            $dropped[] = (string) ($township['slug'] ?? '?');
        }

        if ($dropped !== []) {
            $this->line(sprintf(
                '%d townships sit outside the area these places cover and were not synced: %s.',
                count($dropped),
                implode(', ', array_slice($dropped, 0, 8)).(count($dropped) > 8 ? ', …' : ''),
            ));
        }

        return $keep;
    }

    /**
     * The box the places actually occupy, padded so a township that only shares
     * a border with it is still kept. Yangon Region reaches 400 km south to the
     * Coco Islands, whose marker would otherwise drop off the map.
     *
     * @param  array<int, array<string, mixed>>  $places
     * @return array{min_lat: float, max_lat: float, min_lng: float, max_lng: float}|null
     */
    private function placeBox(array $places): ?array
    {
        $lats = array_filter(array_column($places, 'latitude'), 'is_numeric');
        $lngs = array_filter(array_column($places, 'longitude'), 'is_numeric');

        if ($lats === [] || $lngs === []) {
            return null;
        }

        return [
            'min_lat' => min($lats) - 0.05,
            'max_lat' => max($lats) + 0.05,
            'min_lng' => min($lngs) - 0.05,
            'max_lng' => max($lngs) + 0.05,
        ];
    }

    /**
     * The township slugs the database is expected to know after this run.
     *
     * @param  array<int, array<string, mixed>>  $townships
     * @return array<string, true>
     */
    private function syncedAreaSlugs(array $townships): array
    {
        $set = [];

        foreach ($townships as $township) {
            $snapshotSlug = (string) ($township['slug'] ?? '');
            $set[self::AREA_ALIASES[$snapshotSlug] ?? $snapshotSlug] = true;
        }

        return $set;
    }

    /**
     * The snapshot area a file describes, so two files can be checked against
     * each other before their slugs are trusted to mean the same place.
     *
     * @param  array<string, mixed>  $meta
     */
    private function snapshotScope(array $meta): string
    {
        if (! empty($meta['region_relation'])) {
            return 'relation '.$meta['region_relation'];
        }

        if (preg_match('/relation\s+(\d+)/', (string) ($meta['scope'] ?? ''), $matched)) {
            return 'relation '.$matched[1];
        }

        return empty($meta['country_wikidata']) ? 'unknown' : 'country '.$meta['country_wikidata'];
    }

    /**
     * Take one region out of a wider township list. A nationwide build prefixes
     * township slugs with their region so names that repeat across the country
     * stay unique; inside a single region guide that prefix only breaks slugs
     * this app already stored, so it is dropped where it is not needed.
     *
     * @param  array<int, array<string, mixed>>  $townships
     * @return array{townships: array<int, array<string, mixed>>, aliases: array<string, string>, regions: array<int, string>}
     */
    private function scopeToRegion(array $townships, string $region): array
    {
        $wanted = $this->regionKey($region);
        $prefix = $wanted.'-';
        $matched = [];
        $regions = [];
        $tagged = 0;

        foreach ($townships as $township) {
            $owner = $this->regionKey((string) ($township['region_slug'] ?? $township['city'] ?? ''));

            if ($owner === '') {
                continue;
            }

            $tagged++;
            $regions[$owner] = true;

            if ($owner === $wanted) {
                $matched[] = $township;
            }
        }

        // A single-region build tags nothing, so there is nothing to filter on
        // and every township in it already belongs where it says.
        if ($tagged === 0) {
            $matched = $townships;
        }

        $slugs = array_map(static fn (array $township): string => (string) $township['slug'], $matched);
        $aliases = [];
        $kept = [];

        foreach ($matched as $township) {
            $slug = (string) $township['slug'];

            if (str_starts_with($slug, $prefix)) {
                $plain = substr($slug, strlen($prefix));

                if ($plain !== '' && ! in_array($plain, $slugs, true)) {
                    $township['slug'] = $plain;
                    $aliases[$slug] = $plain;
                }
            }

            $kept[] = $township;
        }

        return [
            'townships' => $kept,
            'aliases' => $aliases,
            'regions' => array_keys($regions),
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $places
     * @param  array<string, string>  $aliases
     * @return array<int, array<string, mixed>>
     */
    private function applyRegionSlugs(array $places, array $aliases): array
    {
        if ($aliases === []) {
            return $places;
        }

        foreach ($places as $index => $place) {
            $slug = (string) ($place['area_slug'] ?? '');

            if (isset($aliases[$slug])) {
                $places[$index]['area_slug'] = $aliases[$slug];
            }
        }

        return $places;
    }

    /**
     * `Yangon Region`, `yangon` and `Yangon` all mean the same region here.
     */
    private function regionKey(string $value): string
    {
        $key = preg_replace('/[^a-z0-9]/', '', strtolower($value)) ?? '';

        return preg_replace('/(region|state|division|unionterritory|territory)$/', '', $key) ?? $key;
    }

    /**
     * @param  array<int, array<string, mixed>>  $places
     * @param  array<string, int|null>  $areas
     * @param  array<string, true>  $synced
     * @return array{created: int, updated: int, duplicates: int, unmatched_area: int, categories: array<string, int>}
     */
    private function importPlaces(array $places, array $areas, array $synced, string $verifiedAt, bool $dryRun): array
    {
        $bySlug = [];
        $byName = [];

        foreach (Business::withTrashed()->get(['id', 'slug', 'name', 'latitude', 'longitude', 'deleted_at']) as $row) {
            if ($row->deleted_at !== null) {
                continue;
            }

            $bySlug[$row->slug] = $row->id;
            $key = $this->nameKey($row->name);

            if ($key !== '' && $row->latitude !== null && $row->longitude !== null) {
                $byName[$key][] = ['id' => $row->id, 'slug' => $row->slug, 'lat' => (float) $row->latitude, 'lng' => (float) $row->longitude];
            }
        }

        $handled = [];
        $rows = [];
        $created = 0;
        $updated = 0;
        $duplicates = 0;
        $unmatchedArea = 0;
        $categories = [];
        $now = now()->toDateTimeString();

        foreach ($places as $place) {
            $slug = self::BUSINESS_ALIASES[(string) ($place['osm'] ?? '')] ?? $this->slugFor($place);
            $target = ['id' => $bySlug[$slug] ?? null, 'slug' => $slug];

            if ($target['id'] === null) {
                $nearby = $this->findLegacyMatch($place, $byName);

                if ($nearby !== null) {
                    $target = ['id' => $nearby['id'], 'slug' => $nearby['slug']];
                }
            }

            if (isset($handled[$target['slug']])) {
                $duplicates++;

                continue;
            }

            $handled[$target['slug']] = true;
            $snapshotSlug = (string) ($place['area_slug'] ?? '');
            $areaSlug = self::AREA_ALIASES[$snapshotSlug] ?? $snapshotSlug;

            // Places in a township this run does not cover belong to another
            // snapshot scope, so they stay out of the guide rather than landing
            // in the database without an area.
            if (! isset($synced[$areaSlug])) {
                $unmatchedArea++;

                continue;
            }

            $areaId = $areas[$areaSlug] ?? null;

            $payload = $this->payloadFor($place, $target['slug'], $areaId, $verifiedAt, $now, $target['id']);

            if ($payload === null) {
                continue;
            }

            $rows[] = $payload;
            $categories[$payload['category']] = ($categories[$payload['category']] ?? 0) + 1;

            $target['id'] === null ? $created++ : $updated++;

            if (! $dryRun && count($rows) >= 400) {
                $this->writeRows($rows);
                $rows = [];
            }
        }

        if ($rows !== [] && ! $dryRun) {
            $this->writeRows($rows);
        }

        return [
            'created' => $created,
            'updated' => $updated,
            'duplicates' => $duplicates,
            'unmatched_area' => $unmatchedArea,
            'categories' => $categories,
        ];
    }

    /**
     * @param  array<string, mixed>  $place
     * @param  int|null  $existingId
     * @return array<string, mixed>|null
     */
    private function payloadFor(array $place, string $slug, ?int $areaId, string $verifiedAt, string $now, ?int $existingId): ?array
    {
        $name = trim((string) ($place['name'] ?? ''));

        if ($name === '') {
            return null;
        }

        $payload = [
            'name' => $name,
            'name_local' => $place['name_local'] ?? null,
            'slug' => $slug,
            'category' => (string) $place['category'],
            'subcategory' => $place['subcategory'],
            'business_type' => (string) ($place['business_type'] ?? 'independent'),
            'description' => $place['description'],
            'phone' => $place['phone'],
            'email' => $place['email'],
            'secondary_phone' => $place['secondary_phone'],
            'whatsapp' => $place['whatsapp'] ?? null,
            'website_url' => $place['website_url'],
            'facebook_url' => $place['facebook_url'],
            'instagram_url' => $place['instagram_url'],
            'tiktok_url' => $place['tiktok_url'],
            'telegram_url' => $place['telegram_url'],
            'video_url' => $place['video_url'],
            'booking_url' => $place['booking_url'],
            'menu_url' => $place['menu_url'],
            'order_url' => $place['order_url'],
            'address' => $place['address'],
            'landmark' => $place['landmark'],
            'area_id' => $areaId,
            'latitude' => (float) $place['latitude'],
            'longitude' => (float) $place['longitude'],
            'rating' => 0,
            'price_level' => 1,
            'established_year' => $place['established_year'],
            'timezone' => 'Asia/Yangon',
            'currency' => 'MMK',
            'opening_hours' => $place['opening_hours'] === null ? null : json_encode($place['opening_hours'], JSON_UNESCAPED_SLASHES),
            'hours_note' => $place['hours_note'],
            'amenities' => json_encode($place['amenities'] ?? [], JSON_UNESCAPED_UNICODE),
            'tags' => json_encode($place['tags'] ?? [], JSON_UNESCAPED_UNICODE),
            'services' => json_encode($place['services'] ?? [], JSON_UNESCAPED_UNICODE),
            'payment_methods' => json_encode($place['payment_methods'] ?? [], JSON_UNESCAPED_UNICODE),
            'smoking_policy' => $place['smoking_policy'],
            'rooms_count' => $place['rooms_count'],
            'check_in_time' => $place['check_in_time'],
            'check_out_time' => $place['check_out_time'],
            'owner_name' => $place['brand'],
            'source_url' => 'https://www.openstreetmap.org/'.(string) $place['osm'],
            'last_verified_at' => $verifiedAt,
            'is_featured' => (bool) ($place['is_featured'] ?? false),
            'is_active' => true,
            'deleted_at' => null,
            'updated_at' => $now,
            'created_at' => $now,
        ];

        if ($existingId !== null && ! $this->option('overwrite')) {
            $curated = Business::withTrashed()
                ->where('slug', $slug)
                ->first(self::CURATED_FIELDS);

            foreach (self::CURATED_FIELDS as $field) {
                $current = $curated?->{$field};
                $hasCurrent = is_array($current) ? $current !== [] : (is_string($current) && trim($current) !== '');

                if ($hasCurrent) {
                    $payload[$field] = is_array($current) ? json_encode($current, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : $current;
                }
            }
        }

        return $payload;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function writeRows(array $rows): void
    {
        $update = array_keys($rows[0]);
        $update = array_values(array_diff($update, ['slug', 'created_at']));

        DB::table('businesses')->upsert($rows, ['slug'], $update);
    }

    /**
     * @param  array<string, mixed>  $place
     */
    private function slugFor(array $place): string
    {
        $osm = (string) ($place['osm'] ?? '');
        $ref = str_replace(['node/', 'way/', 'relation/'], ['n', 'w', 'r'], $osm);
        $base = Str::of((string) $place['name'])->slug()->limit(150, '')->value();

        return $base === '' ? 'yangon-'.$ref : substr($base.'-'.$ref, 0, 180);
    }

    /**
     * Match an OSM place to a row the app already has, so real places seeded by
     * hand keep their slug instead of appearing twice.
     *
     * @param  array<string, mixed>  $place
     * @param  array<string, list<array<string, mixed>>>  $byName
     * @return array<string, mixed>|null
     */
    private function findLegacyMatch(array $place, array $byName): ?array
    {
        foreach ([$place['name'] ?? null, $place['name_local'] ?? null] as $candidate) {
            $key = $this->nameKey((string) $candidate);

            if ($key === '' || ! isset($byName[$key])) {
                continue;
            }

            foreach ($byName[$key] as $row) {
                if ($this->distanceKm((float) $place['latitude'], (float) $place['longitude'], (float) $row['lat'], (float) $row['lng']) <= 0.15) {
                    return $row;
                }
            }
        }

        return null;
    }

    private function nameKey(string $name): string
    {
        $lower = Str::of($name)->lower()->pipe(fn ($value) => Str::of(preg_replace('/\([^)]*\)|\b(the|and)\b/uis', '', $value->value()) ?? ''));
        $slug = $lower->squish()->replace(['.', ',', "'", '’', '-'], [' ', ' ', '', '', ' '])->squish()->trim()->value();

        return $slug === '' ? '' : $slug;
    }

    private function distanceKm(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return 6371.0 * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }

    /**
     * @return array{businesses: int, areas: int, promotions: int}
     */
    private function retireDemoRows(bool $dryRun): array
    {
        $path = database_path('data/yangon-osm/retired.json');

        if (! File::isFile($path)) {
            return ['businesses' => 0, 'areas' => 0, 'promotions' => 0];
        }

        $manifest = json_decode((string) File::get($path), true);

        if (! is_array($manifest)) {
            return ['businesses' => 0, 'areas' => 0, 'promotions' => 0];
        }

        $businessSlugs = array_column($manifest['businesses'] ?? [], 'slug');
        $areaSlugs = array_column($manifest['areas'] ?? [], 'slug');
        $businesses = 0;
        $promotions = 0;

        if ($businessSlugs !== []) {
            $ids = Business::withTrashed()->whereIn('slug', $businessSlugs)->pluck('id')->all();
            $businesses = count($ids);

            if ($ids !== []) {
                $promotions = DB::table('promotions')->whereIn('business_id', $ids)->where('is_active', true)->count();

                if (! $dryRun) {
                    DB::table('promotions')->whereIn('business_id', $ids)->update(['is_active' => false]);
                    Business::withTrashed()->whereIn('id', $ids)->update(['deleted_at' => now(), 'is_active' => false]);
                }
            }
        }

        $areas = 0;

        if ($areaSlugs !== []) {
            $areas = Area::query()->whereIn('slug', $areaSlugs)->count();

            if (! $dryRun) {
                Area::query()->whereIn('slug', $areaSlugs)->update(['is_active' => false]);
            }
        }

        return ['businesses' => $businesses, 'areas' => $areas, 'promotions' => $promotions];
    }

    /**
     * Drop the placeholder contacts the old seed invented on rows that describe
     * real places, so the listing shows no detail that is known to be untrue.
     */
    private function clearPlaceholderContacts(bool $dryRun): int
    {
        $manifest = json_decode((string) File::get(database_path('data/yangon-osm/retired.json')), true);
        $slugs = $manifest['clean']['businesses'] ?? [];
        $fields = array_values(array_intersect($manifest['clean']['fields'] ?? [], self::PLACEHOLDER_FIELDS));

        if ($slugs === [] || $fields === []) {
            return 0;
        }

        $touched = Business::query()->whereIn('slug', $slugs)
            ->where(function ($query) use ($fields): void {
                foreach ($fields as $field) {
                    $query->orWhereNotNull($field);
                }
            })
            ->count();

        if (! $dryRun && $touched > 0) {
            DB::table('businesses')->whereIn('slug', $slugs)->update(array_fill_keys($fields, null));
        }

        return $touched;
    }
}
