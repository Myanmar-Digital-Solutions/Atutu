#!/usr/bin/env php
<?php
/**
 * Regenerates the nationwide Myanmar place snapshot that
 * `php artisan places:import-yangon` loads into `areas` and `businesses`.
 *
 * Data comes from OpenStreetMap through the public Overpass API (ODbL 1.0,
 * © OpenStreetMap contributors). Raw responses are cached in a scratch dir so
 * mapping changes can be rebuilt without re-hammering the API.
 *
 * Usage:
 *   php refresh.php                      # fetch everything, rebuild both files
 *   php refresh.php --offline            # rebuild from cache only (no requests)
 *   php refresh.php --force              # ignore cache
 *   php refresh.php --only=townships   # stop after the township list
 */

const AREA_ID_OFFSET = 3600000000;
const COUNTRY_WIKIDATA = 'Q836';
const MIRRORS = [
    'https://overpass-api.de/api/interpreter',
    'https://overpass.kumi.systems/api/interpreter',
    'https://overpass.private.coffee/api/interpreter',
    'https://maps.mail.ru/osm/tools/overpass/api/interpreter',
];
const USER_AGENT = 'Atutu/1.0 (Myanmar place snapshot refresh; local dev tool)';
const POI_KEYS = ['amenity', 'shop', 'tourism', 'leisure', 'craft', 'office', 'historic', 'natural', 'man_made', 'healthcare'];
const POI_VALUE_CLAUSES = [
    '["railway"="station"]',
    '["aeroway"]',
    '["public_transport"="station"]',
];

// Named linear/infra objects whose "center" is meaningless for a city guide.
const NOISY_VALUES = [
    'natural' => ['river', 'stream', 'channel', 'reef', 'tree', 'tree_row'],
    'man_made' => ['surveillance', 'flagpole', 'chimney', 'advertising', 'petroleum_well', 'water_tank'],
    'aeroway' => ['navigationaid', 'runway', 'taxiway', 'apron'],
];

// The 15 states/regions + Naypyitaw as mapped at admin_level 4 (probed 2026-11-17).
// Ranong Province and the two Wa relations are stray/overlapping and excluded.
const REGIONS = [
    ['relation' => 5996473, 'wikidata' => 'Q47047', 'slug' => 'ayeyarwady', 'name' => 'Ayeyarwady'],
    ['relation' => 5996474, 'wikidata' => 'Q800124', 'slug' => 'bago-region', 'name' => 'Bago Region'],
    ['relation' => 5996475, 'wikidata' => 'Q46910', 'slug' => 'chin', 'name' => 'Chin'],
    ['relation' => 5996476, 'wikidata' => 'Q140646', 'slug' => 'kachin-state', 'name' => 'Kachin State'],
    ['relation' => 5996477, 'wikidata' => 'Q652845', 'slug' => 'kayah-state', 'name' => 'Kayah State'],
    ['relation' => 5996478, 'wikidata' => 'Q495342', 'slug' => 'kayin-state', 'name' => 'Kayin State'],
    ['relation' => 5996479, 'wikidata' => 'Q833013', 'slug' => 'magway', 'name' => 'Magway'],
    ['relation' => 5996480, 'wikidata' => 'Q119494', 'slug' => 'mandalay', 'name' => 'Mandalay'],
    ['relation' => 5996481, 'wikidata' => 'Q818742', 'slug' => 'mon-state', 'name' => 'Mon State'],
    ['relation' => 5996482, 'wikidata' => 'Q4796', 'slug' => 'naypyitaw-union-territory', 'name' => 'Naypyitaw Union Territory'],
    ['relation' => 5996483, 'wikidata' => 'Q233838', 'slug' => 'rakhine', 'name' => 'Rakhine'],
    ['relation' => 5996484, 'wikidata' => 'Q847289', 'slug' => 'sagaing-region', 'name' => 'Sagaing Region'],
    ['relation' => 5996485, 'wikidata' => 'Q456847', 'slug' => 'shan-state', 'name' => 'Shan State'],
    ['relation' => 5996486, 'wikidata' => 'Q843954', 'slug' => 'tanintharyi-region', 'name' => 'Tanintharyi Region'],
    ['relation' => 5996487, 'wikidata' => 'Q856781', 'slug' => 'yangon', 'name' => 'Yangon'],
];

// OSM admin_level carrying townships (358 relations nationwide, probed 2026-11-17).
const TOWNSHIP_ADMIN_LEVELS = ['7'];

$root = __DIR__;
$cacheDir = getenv('OSM_CACHE') ?: sys_get_temp_dir().'/atutu-osm-cache';
@mkdir($cacheDir, 0777, true);

$offline = in_array('--offline', $argv ?? [], true);
$force = in_array('--force', $argv ?? [], true);
$only = null;

foreach ($argv ?? [] as $arg) {
    if (str_starts_with((string) $arg, '--only=')) {
        $only = substr((string) $arg, strlen('--only='));
    }
}

// ------------------------------------------------------------------ Overpass I/O

function say(string $line): void
{
    fwrite(STDERR, '['.date('H:i:s').'] '.$line."\n");
}

// Committed snapshot files must never describe different areas, so every write
// lands as a single rename: an interrupted run leaves the previous pair intact.
function commitSnapshot(string $path, string $payload): void
{
    $tmp = $path.'.tmp';
    file_put_contents($tmp, $payload);
    rename($tmp, $path);
}

function overpass(string $query, string $cacheKey): array
{
    global $cacheDir, $offline, $force;
    $file = $cacheDir.'/'.$cacheKey.'.json';

    if (! $force && is_file($file)) {
        $cached = json_decode((string) file_get_contents($file), true);

        if (is_array($cached) && isset($cached['elements'])) {
            say("cached {$cacheKey} (".count($cached['elements']).')');

            return $cached;
        }
    }

    if ($offline) {
        throw new RuntimeException("No cache for {$cacheKey} and --offline was given.");
    }

    $attempts = 0;

    foreach (MIRRORS as $mirror) {
        for ($try = 0; $try < 3; $try++) {
            $attempts++;
            $ch = curl_init($mirror);
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => http_build_query(['data' => $query]),
                CURLOPT_HTTPHEADER => ['User-Agent: '.USER_AGENT],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 1200,
                CURLOPT_CONNECTTIMEOUT => 30,
                CURLOPT_FOLLOWLOCATION => true,
            ]);
            $body = curl_exec($ch);
            $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlError = curl_error($ch);
            curl_close($ch);

            if ($status === 200 && is_string($body) && str_starts_with(ltrim($body), '{')) {
                $json = json_decode($body, true);

                if (is_array($json) && isset($json['elements'])) {
                    file_put_contents($file, $body);
                    say("fetched {$cacheKey} from ".parse_url($mirror, PHP_URL_HOST).' ('.count($json['elements']).' elements, '.$attempts.' attempts)');

                    return $json;
                }
            }

            $wait = min(150, 25 * (2 ** $try));
            say("retry {$cacheKey} http={$status} {$curlError}; sleeping {$wait}s");
            sleep($wait);
        }

        say("mirror failed for {$cacheKey}: ".parse_url($mirror, PHP_URL_HOST));
        sleep(15);
    }

    throw new RuntimeException("Overpass query failed for {$cacheKey} after {$attempts} attempts.");
}

// --------------------------------------------------------------------- helpers

function slugify(string $value): string
{
    $slug = strtolower(preg_replace('/[^a-zA-Z0-9]+/', '-', $value) ?? '');
    $slug = trim(preg_replace('/-+/', '-', $slug) ?? $slug, '-');

    return $slug === '' ? 'yangon' : substr($slug, 0, 140);
}

function normKey(?string $name): string
{
    $value = trim((string) $name);
    $lower = mb_strtolower($value);
    $lower = str_replace(['’', "'", '.', ',', '/', '–', '—'], ['', '', '', '', ' ', '-', '-'], $lower);

    return trim(preg_replace('/\s+/', ' ', $lower) ?? $lower);
}

function haversine(float $lat1, float $lng1, float $lat2, float $lng2): float
{
    $dLat = deg2rad($lat2 - $lat1);
    $dLng = deg2rad($lng2 - $lng1);
    $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

    return 6371.0 * 2 * atan2(sqrt($a), sqrt(1 - $a));
}

// ----------------------------------------------------------------- townships

/**
 * Pick the OSM administrative relations that model townships, per state/region.
 *
 * @return array<string, array<string, mixed>> keyed by slug
 */
function collectTownships(): array
{
    $townships = [];
    $slugOwner = [];

    foreach (REGIONS as $region) {
        try {
            $response = overpass(
                '[out:json][timeout:400];'
                    .'area('.(AREA_ID_OFFSET + (int) $region['relation']).')->.region;'
                    .'rel(area.region)["boundary"="administrative"]["admin_level"="'.TOWNSHIP_ADMIN_LEVELS[0].'"];'
                    .'out tags center bb;',
                'townships-l7-'.$region['relation']
            );
        } catch (Throwable $e) {
            // One flaky region must not sink the whole snapshot; its places
            // will import without a township and can be fixed on a re-run.
            say('township list failed for '.$region['name'].': '.$e->getMessage());
            $response = null;
        }

        $regionTownships = [];

        foreach ($response['elements'] ?? [] as $element) {
            $tags = $element['tags'] ?? [];
            $level = (string) ($tags['admin_level'] ?? '');

            if (! in_array($level, TOWNSHIP_ADMIN_LEVELS, true)) {
                continue;
            }

            $english = trim((string) ($tags['name:en'] ?? ''));
            $local = trim((string) ($tags['name'] ?? ''));
            $display = $english !== '' ? $english : $local;

            if ($display === '') {
                continue;
            }

            $slug = slugify($english !== '' ? $english : $display);

            if (isset($regionTownships[$slug])) {
                say('skipped township #'.$element['id'].' "'.$display.'" (duplicate in '.$region['name'].')');

                continue;
            }

            // Overpass gives relations a bbox but no centre, so the bbox midpoint
            // stands in for the marker position when no center tag came back.
            $bounds = $element['bounds'] ?? null;
            $center = $element['center'] ?? null;
            $regionTownships[$slug] = [
                'slug' => $slug,
                'name' => mb_substr($display, 0, 120),
                'name_local' => $local !== '' && $local !== $display ? mb_substr($local, 0, 120) : null,
                'osm' => 'relation/'.$element['id'],
                'area_id' => AREA_ID_OFFSET + (int) $element['id'],
                'wikidata' => $tags['wikidata'] ?? null,
                'admin_level' => (int) $level,
                'city' => $region['name'],
                'region_slug' => $region['slug'],
                'latitude' => $center !== null
                    ? round((float) $center['lat'], 7)
                    : ($bounds === null ? null : round(((float) $bounds['minlat'] + (float) $bounds['maxlat']) / 2, 7)),
                'longitude' => $center !== null
                    ? round((float) $center['lon'], 7)
                    : ($bounds === null ? null : round(((float) $bounds['minlon'] + (float) $bounds['maxlon']) / 2, 7)),
            ];
        }

        if ($regionTownships === []) {
            // Regions without mapped township boundaries (e.g. Naypyitaw) still
            // get an area so their places are not left without any context.
            say('no level-'.implode('/', TOWNSHIP_ADMIN_LEVELS).' townships in '.$region['name'].'; using the region itself as its area');
            $regionTownships[$region['slug']] = [
                'slug' => $region['slug'],
                'name' => $region['name'],
                'name_local' => null,
                'osm' => 'relation/'.$region['relation'],
                'area_id' => AREA_ID_OFFSET + (int) $region['relation'],
                'wikidata' => $region['wikidata'],
                'admin_level' => 4,
                'city' => $region['name'],
                'region_slug' => $region['slug'],
                'latitude' => null,
                'longitude' => null,
            ];

            try {
                $regionResponse = overpass(
                    '[out:json][timeout:400];'
                        .'rel('.$region['relation'].')["boundary"="administrative"];'
                        .'out tags center bb;',
                    'region-shape-'.$region['relation']
                );
            } catch (Throwable $e) {
                say('region shape failed for '.$region['name'].': '.$e->getMessage());
                $regionResponse = null;
            }

            foreach ($regionResponse['elements'] ?? [] as $element) {
                $bounds = $element['bounds'] ?? null;
                $center = $element['center'] ?? null;

                if ($center !== null || $bounds !== null) {
                    $regionTownships[$region['slug']]['latitude'] = $center !== null
                        ? round((float) $center['lat'], 7)
                        : round(((float) $bounds['minlat'] + (float) $bounds['maxlat']) / 2, 7);
                    $regionTownships[$region['slug']]['longitude'] = $center !== null
                        ? round((float) $center['lon'], 7)
                        : round(((float) $bounds['minlon'] + (float) $bounds['maxlon']) / 2, 7);

                    break;
                }
            }
        }

        foreach ($regionTownships as $slug => $township) {
            // Township names repeat across states; keep the first plain slug and
            // suffix the later ones with the region so slugs stay unique.
            if (isset($slugOwner[$slug]) && $slugOwner[$slug] !== $township['region_slug']) {
                $slug = $township['region_slug'].'-'.$slug;
            }

            $slugOwner[$slug] = $township['region_slug'];
            $township['slug'] = $slug;
            $townships[$slug] = $township;
        }

        say($region['name'].': '.count($regionTownships).' township areas');
        sleep(5);
    }

    say('township candidates at level '.implode('/', TOWNSHIP_ADMIN_LEVELS).': '.count($townships));

    return $townships;
}

/**
 * Overpass area filters resolve containment through the area index, which is
 * far too slow for a whole state/region on the public API (the Yangon-era
 * per-township queries timed out when widened). Coverage is fetched with the
 * region's bounding box instead — fast on Overpass — and places are then
 * matched to the nearest township centre of the same region, which also keeps
 * foreign objects near a border (Thailand, China) out of the snapshot.
 *
 * Split into two lighter queries so each fits the public server comfortably.
 *
 * @return list<array<string, mixed>>
 */
function regionBbox(array $region): array
{
    $response = overpass(
        '[out:json][timeout:300];rel('.$region['relation'].')["boundary"="administrative"];out bb;',
        'region-bbox-'.$region['relation']
    );

    foreach ($response['elements'] as $element) {
        if (isset($element['bounds']['minlat'], $element['bounds']['minlon'], $element['bounds']['maxlat'], $element['bounds']['maxlon'])) {
            return $element['bounds'];
        }
    }

    throw new RuntimeException('region '.$region['name'].' returned no bounding box');
}

function poisForRegion(array $region): array
{
    $b = regionBbox($region);
    $coord = $b['minlat'].','.$b['minlon'].','.$b['maxlat'].','.$b['maxlon'];
    $elements = [];

    $clauseBuilders = [
        // value-less key filters
        'pois-region-'.$region['relation'].'-core' => fn (string $kind): array => array_map(
            fn (string $key): string => $kind.'('.$coord.')["'.$key.'"]["name"];',
            POI_KEYS
        ),
        // value-scoped selectors
        'pois-region-'.$region['relation'].'-extra' => fn (string $kind): array => array_map(
            fn (string $selector): string => $kind.'('.$coord.')'.$selector.'["name"];',
            POI_VALUE_CLAUSES
        ),
    ];

    foreach ($clauseBuilders as $cacheKey => $builder) {
        $clauses = [];
        foreach (['node', 'way', 'rel'] as $kind) {
            $clauses = array_merge($clauses, $builder($kind));
        }

        $response = overpass(
            '[out:json][timeout:600];('.implode('', $clauses).');out center tags;',
            $cacheKey
        );

        $elements = array_merge($elements, $response['elements']);
    }

    return $elements;
}

/**
 * @param  array<string, array<string, mixed>>  $townships
 */
function nearestTownship(array $townships, float $lat, float $lng): ?string
{
    $best = null;
    $bestDistance = INF;

    foreach ($townships as $slug => $township) {
        if ($township['latitude'] === null || $township['longitude'] === null) {
            continue;
        }

        // Cheap degree-box prefilter: rural places can sit far from every
        // township centre, and 50k places × 350 townships is too many
        // haversine calls without one.
        if (abs((float) $township['latitude'] - $lat) > 1.5 || abs((float) $township['longitude'] - $lng) > 1.5) {
            continue;
        }

        $distance = haversine($lat, $lng, (float) $township['latitude'], (float) $township['longitude']);

        if ($distance < $bestDistance) {
            $bestDistance = $distance;
            $best = $slug;
        }
    }

    return $bestDistance <= 35.0 ? $best : null;
}


// ---------------------------------------------------------------- OSM mapping

const CATEGORY_MAP = [
    'amenity=restaurant' => ['restaurant', null],
    'amenity=fast_food' => ['restaurant', 'fast_food'],
    'amenity=food_court' => ['restaurant', 'food_court'],
    'amenity=cafe' => ['cafe', 'coffee_shop'],
    'amenity=ice_cream' => ['cafe', 'dessert'],
    'amenity=bar' => ['entertainment', 'bar_pub'],
    'amenity=pub' => ['entertainment', 'bar_pub'],
    'amenity=nightclub' => ['entertainment', 'bar_pub'],
    'amenity=biergarten' => ['entertainment', 'bar_pub'],
    'amenity=casino' => ['entertainment', 'amusement'],
    'amenity=theatre' => ['entertainment', 'live_music'],
    'amenity=cinema' => ['entertainment', 'cinema'],
    'amenity=bowl' => ['entertainment', 'amusement'],
    'amenity=pharmacy' => ['pharmacy', 'pharmacy'],
    'amenity=clinic' => ['pharmacy', 'clinic'],
    'amenity=dentist' => ['pharmacy', 'dental'],
    'amenity=doctors' => ['pharmacy', 'clinic'],
    'amenity=hospital' => ['pharmacy', 'clinic'],
    'amenity=optician' => ['pharmacy', 'optical'],
    'healthcare=hospital' => ['pharmacy', 'clinic'],
    'healthcare=clinic' => ['pharmacy', 'clinic'],
    'healthcare=doctor' => ['pharmacy', 'clinic'],
    'healthcare=dentist' => ['pharmacy', 'dental'],
    'healthcare=pharmacy' => ['pharmacy', 'pharmacy'],
    'healthcare=laboratory' => ['pharmacy', 'clinic'],
    'healthcare=physiotherapist' => ['pharmacy', 'clinic'],
    'healthcare=optometrist' => ['pharmacy', 'optical'],
    'healthcare=midwife' => ['pharmacy', 'clinic'],
    'amenity=bank' => ['service', 'financial'],
    'amenity=atm' => ['service', 'financial'],
    'amenity=financial' => ['service', 'financial'],
    'amenity=money_transfer' => ['service', 'financial'],
    'amenity=post_office' => ['service', 'government'],
    'amenity=townhall' => ['service', 'government'],
    'amenity=police' => ['service', 'government'],
    'amenity=courthouse' => ['service', 'government'],
    'amenity=community_centre' => ['service', 'government'],
    'amenity=internet_cafe' => ['service', 'it_services'],
    'amenity=coworking_space' => ['service', 'it_services'],
    'amenity=travel_agent' => ['travel', 'travel_agency'],
    'amenity=car_rental' => ['travel', 'car_rental'],
    'amenity=bicycle_rental' => ['travel', 'car_rental'],
    'amenity=fuel' => ['automotive', 'petrol'],
    'amenity=car_repair' => ['automotive', 'garage'],
    'amenity=car_wash' => ['automotive', 'car_wash'],
    'amenity=charging_station' => ['automotive', 'garage'],
    'amenity=parking' => ['automotive', 'garage'],
    'amenity=bicycle_repair_station' => ['automotive', 'garage'],
    'amenity=school' => ['education', 'school'],
    'amenity=kindergarten' => ['education', 'school'],
    'amenity=college' => ['education', 'training'],
    'amenity=university' => ['education', 'training'],
    'amenity=language_school' => ['education', 'language'],
    'amenity=driving_school' => ['education', 'driving'],
    'amenity=training' => ['education', 'training'],
    'amenity=marketplace' => ['market', 'wet_market'],
    'amenity=marketsale' => ['market', 'wet_market'],
    'amenity=veterinary' => ['other', 'other'],
    'amenity=place_of_worship' => ['other', 'other'],
    'amenity=monastery' => ['other', 'other'],
    'amenity=nursing_home' => ['other', 'other'],
    'amenity=social_centre' => ['other', 'other'],
    'shop=supermarket' => ['retail', 'supermarket'],
    'shop=convenience' => ['retail', 'grocery'],
    'shop=chemist' => ['retail', 'grocery'],
    'shop=department_store' => ['retail', 'supermarket'],
    'shop=mall' => ['retail', 'supermarket'],
    'shop=variety_store' => ['retail', 'grocery'],
    'shop=beverages' => ['retail', 'grocery'],
    'shop=deli' => ['retail', 'grocery'],
    'shop=rice' => ['retail', 'grocery'],
    'shop=grain' => ['retail', 'grocery'],
    'shop=spices' => ['retail', 'grocery'],
    'shop=tea' => ['retail', 'grocery'],
    'shop=frozen_food' => ['retail', 'grocery'],
    'shop=wine' => ['retail', 'grocery'],
    'shop=alcohol' => ['retail', 'grocery'],
    'shop=clothes' => ['retail', 'fashion'],
    'shop=shoes' => ['retail', 'fashion'],
    'shop=bags' => ['retail', 'fashion'],
    'shop=hat' => ['retail', 'fashion'],
    'shop=watch' => ['retail', 'fashion'],
    'shop=watches' => ['retail', 'fashion'],
    'shop=laundry' => ['service', 'laundry'],
    'shop=jewelry' => ['retail', 'jewelry'],
    'shop=gold' => ['retail', 'jewelry'],
    'shop=electronics' => ['retail', 'electronics'],
    'shop=computer' => ['retail', 'electronics'],
    'shop=mobile_phone' => ['retail', 'electronics'],
    'shop=photo' => ['retail', 'electronics'],
    'shop=electrical' => ['retail', 'electronics'],
    'shop=houseware' => ['retail', 'home_garden'],
    'shop=furniture' => ['retail', 'home_garden'],
    'shop=interior_decoration' => ['retail', 'home_garden'],
    'shop=kitchen' => ['retail', 'home_garden'],
    'shop=curtain' => ['retail', 'home_garden'],
    'shop=garden_centre' => ['retail', 'home_garden'],
    'shop=hardware' => ['retail', 'home_garden'],
    'shop=doityourself' => ['retail', 'home_garden'],
    'shop=paint' => ['retail', 'home_garden'],
    'shop=books' => ['retail', 'books_stationery'],
    'shop=stationery' => ['retail', 'books_stationery'],
    'shop=newsagent' => ['retail', 'books_stationery'],
    'shop=sports' => ['retail', 'sports'],
    'shop=outdoor' => ['retail', 'sports'],
    'shop=bicycle' => ['retail', 'sports'],
    'shop=fishing' => ['retail', 'sports'],
    'shop=toys' => ['retail', 'toys'],
    'shop=pet' => ['retail', 'pet_supplies'],
    'shop=second_hand' => ['retail', null],
    'shop=gift' => ['retail', null],
    'shop=florist' => ['retail', null],
    'shop=art' => ['retail', null],
    'shop=craft' => ['retail', null],
    'shop=tobacco' => ['retail', null],
    'shop=medical_supply' => ['pharmacy', 'clinic'],
    'shop=optician' => ['pharmacy', 'optical'],
    'shop=hearing_aids' => ['pharmacy', 'optical'],
    'shop=bakery' => ['cafe', 'bakery'],
    'shop=pastry' => ['cafe', 'bakery'],
    'shop=confectionery' => ['cafe', 'dessert'],
    'shop=ice_cream' => ['cafe', 'dessert'],
    'shop=juice' => ['cafe', 'juice_bar'],
    'shop=butcher' => ['market', 'wet_market'],
    'shop=greengrocer' => ['market', 'wet_market'],
    'shop=seafood' => ['market', 'wet_market'],
    'shop=cheese' => ['market', 'wet_market'],
    'shop=massage' => ['beauty', 'massage'],
    'shop=beauty' => ['beauty', 'salon'],
    'shop=hairdresser' => ['beauty', 'salon'],
    'shop=hair_beauty' => ['beauty', 'salon'],
    'shop=cosmetics' => ['beauty', 'nails'],
    'shop=tattoo' => ['beauty', 'tattoo'],
    'shop=car' => ['automotive', 'car_dealer'],
    'shop=car_parts' => ['automotive', 'parts'],
    'shop=tyres' => ['automotive', 'parts'],
    'shop=motorcycle' => ['automotive', 'motorbike'],
    'shop=travel_agency' => ['travel', 'travel_agency'],
    'shop=insurance' => ['service', 'financial'],
    'shop=funeral_directors' => ['service', null],
    'shop=tailor' => ['service', 'repair'],
    'shop=shoemaker' => ['service', 'repair'],
    'shop=watch_repair' => ['service', 'repair'],
    'shop=copyshop' => ['service', 'printing'],
    'shop=printing' => ['service', 'printing'],
    'shop=wholesale' => ['wholesale', 'wholesaler'],
    'shop=auction' => ['wholesale', 'trading'],
    'shop=fabric' => ['wholesale', 'trading'],
    'shop=warehouse' => ['wholesale', 'distributor'],
    'tourism=hotel' => ['hotel', 'hotel'],
    'tourism=motel' => ['hotel', 'hotel'],
    'tourism=guest_house' => ['hotel', 'guesthouse'],
    'tourism=hostel' => ['hotel', 'hostel'],
    'tourism=resort' => ['hotel', 'resort'],
    'tourism=apartment' => ['hotel', 'serviced_apartment'],
    'tourism=chalet' => ['hotel', 'homestay'],
    'tourism=attraction' => ['other', 'other'],
    'tourism=museum' => ['other', 'other'],
    'tourism=gallery' => ['other', 'other'],
    'tourism=artwork' => ['other', 'other'],
    'tourism=view_point' => ['other', 'other'],
    'tourism=information' => ['travel', 'travel_agency'],
    'leisure=fitness_centre' => ['beauty', 'spa'],
    'leisure=fitness_station' => ['beauty', 'spa'],
    'leisure=sports_centre' => ['entertainment', 'amusement'],
    'leisure=stadium' => ['entertainment', 'amusement'],
    'leisure=bowling_alley' => ['entertainment', 'amusement'],
    'leisure=water_park' => ['entertainment', 'amusement'],
    'leisure=amusement_arcade' => ['entertainment', 'gaming'],
    'leisure=miniature_golf' => ['entertainment', 'amusement'],
    'leisure=golf_course' => ['entertainment', 'amusement'],
    'leisure=ice_rink' => ['entertainment', 'amusement'],
    'leisure=swimming_pool' => ['entertainment', 'amusement'],
    'leisure=park' => ['other', 'other'],
    'leisure=garden' => ['other', 'other'],
    'leisure=playground' => ['other', 'other'],
    'leisure=nature_reserve' => ['other', 'other'],
    'leisure=club' => ['other', 'other'],
    'craft=tailor' => ['service', 'repair'],
    'craft=clockmaker' => ['service', 'repair'],
    'craft=shoemaker' => ['service', 'repair'],
    'craft=photographer' => ['service', 'photography'],
    'craft=printshop' => ['service', 'printing'],
    'craft=electronics' => ['service', 'repair'],
    'craft=joiner' => ['service', 'repair'],
    'craft=carpenter' => ['service', 'repair'],
    'craft=stonemason' => ['service', 'repair'],
    'craft=gardener' => ['service', 'cleaning'],
    'craft=house_builder' => ['service', 'repair'],
    'craft=plumber' => ['service', 'repair'],
    'craft=saddler' => ['service', 'repair'],
    'craft=turner' => ['service', 'repair'],
    'office=company' => ['wholesale', 'trading'],
    'office=lawyer' => ['service', 'financial'],
    'office=accountant' => ['service', 'financial'],
    'office=estate_agent' => ['service', null],
    'office=travel_agent' => ['travel', 'travel_agency'],
    'office=newspaper' => ['service', null],
    'office=association' => ['other', 'other'],
    'office=employment_agency' => ['service', null],
    'office=research' => ['education', 'training'],
    'office=it' => ['service', 'it_services'],
    'office=architect' => ['service', null],
    'office=ngo' => ['other', 'other'],
];

const CUISINE_SUBCATS = [
    'shan' => 'shan',
    'burmese' => 'burmese',
    'myanmar' => 'burmese',
    'birmani' => 'burmese',
    'chinese' => 'chinese',
    'cantonese' => 'chinese',
    'sichuan' => 'chinese',
    'szechwan' => 'chinese',
    'thai' => 'thai',
    'indian' => 'indian',
    'japanese' => 'japanese',
    'korean' => 'korean',
    'italian' => 'western',
    'french' => 'western',
    'american' => 'western',
    'pizza' => 'western',
    'burger' => 'fast_food',
    'chicken' => 'fast_food',
    'hot_dog' => 'fast_food',
    'sandwich' => 'fast_food',
    'seafood' => 'seafood',
    'fish' => 'seafood',
    'vegetarian' => 'vegetarian',
    'vegan' => 'vegetarian',
    'noodle' => 'shan',
    'noodles' => 'shan',
    'dumpling' => 'chinese',
    'bbq' => 'hotpot_bbq',
    'barbecue' => 'hotpot_bbq',
    'hotpot' => 'hotpot_bbq',
    'bread' => null,
    'cake' => null,
    'coffee' => null,
    'tea' => null,
    'ice_cream' => null,
    'juice' => null,
    'salad' => null,
    'soup' => null,
    'sweets' => null,
];

const DAY_ORDER = ['MO', 'TU', 'WE', 'TH', 'FR', 'SA', 'SU'];
const DAY_KEYS = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'];

function dayKeysFor(array $codes): array
{
    $keys = [];

    foreach ($codes as $code) {
        $index = array_search(strtoupper($code), DAY_ORDER, true);

        if ($index !== false) {
            $keys[] = DAY_KEYS[$index];
        }
    }

    return $keys;
}

/**
 * "Mo-Su 07:00-20:00" / "Mo-Fr 09:00-12:00,13:00-17:00; Sa 09:00-13:00" / "24/7".
 * Anything the app cannot render stays in hours_note as the OSM string, so the
 * UI never shows an opening window nobody claimed.
 *
 * @return array{0: ?array<string, string>, 1: ?string}
 */
function mapOpeningHours(string $raw): array
{
    $value = trim($raw);

    if ($value === '') {
        return [null, null];
    }

    if (preg_match('#^24/7$#i', $value) === 1) {
        return [array_combine(DAY_KEYS, array_fill(0, 7, '24/7')), null];
    }

    $days = [];
    $notes = [];
    $hadTimes = false;

    foreach (preg_split('/[;]/', $value) ?: [] as $segment) {
        $segment = trim($segment);

        if ($segment === '') {
            continue;
        }

        $hasOff = preg_match('/\boff\b/i', $segment) === 1;
        $slots = [];

        if (preg_match_all('/(\d{1,2}:\d{2})\s*(?:-|–|—|to)\s*(\d{1,2}:\d{2})/i', $segment, $timeMatches) > 0) {
            foreach ($timeMatches[1] as $index => $open) {
                $slots[] = $open.'-'.$timeMatches[2][$index];
            }
        }

        // A window plus an "off" clause in one segment is an exception rule we
        // cannot resolve safely, so it stays a note.
        if ($slots !== [] && $hasOff) {
            $notes[] = $segment;

            continue;
        }

        preg_match_all(
            '/\b((?:Mo|Tu|We|Th|Fr|Sa|Su)(?:-(?:Mo|Tu|We|Th|Fr|Sa|Su))?(?:,(?:Mo|Tu|We|Th|Fr|Sa|Su)(?:-(?:Mo|Tu|We|Th|Fr|Sa|Su))?)*)\b/i',
            $segment,
            $dayMatches
        );

        $codes = [];

        foreach ($dayMatches[1] as $spec) {
            foreach (explode(',', strtoupper(trim($spec))) as $part) {
                if (str_contains($part, '-')) {
                    [$from, $to] = explode('-', $part, 2);
                    $start = array_search($from, DAY_ORDER, true);
                    $end = array_search($to, DAY_ORDER, true);

                    if ($start === false || $end === false) {
                        continue;
                    }

                    $span = $start <= $end
                        ? array_slice(DAY_ORDER, $start, $end - $start + 1)
                        : array_merge(array_slice(DAY_ORDER, $start), array_slice(DAY_ORDER, 0, $end + 1));

                    foreach ($span as $code) {
                        $codes[] = $code;
                    }
                } else {
                    $codes[] = $part;
                }
            }
        }

        $codes = array_values(array_unique(array_filter($codes, fn (string $code): bool => in_array($code, DAY_ORDER, true))));

        if ($slots === []) {
            if ($hasOff && $codes !== []) {
                $slots = ['closed'];
            } elseif (preg_match('/\b24\/7\b/i', $segment) === 1) {
                $slots = ['24/7'];
            } else {
                $notes[] = $segment;

                continue;
            }
        }

        if ($codes === []) {
            // No day selector means "every day".
            $codes = $slots === ['closed'] ? [] : DAY_ORDER;

            if ($codes === []) {
                $notes[] = $segment;

                continue;
            }
        }

        $hours = implode(', ', $slots);
        $hadTimes = $hadTimes || $hours !== 'closed';

        foreach (dayKeysFor($codes) as $key) {
            if ($hours === 'closed') {
                $days[$key] = 'closed';

                continue;
            }

            $current = $days[$key] ?? null;

            if ($current === null || $current === 'closed' || str_contains($current, $hours)) {
                $days[$key] = $hours;

                continue;
            }

            $days[$key] = $current.', '.$hours;
        }
    }

    foreach (['PH', 'SH', 'easter', 'christmas', 'public_holiday'] as $token) {
        if (preg_match('/\b'.preg_quote($token, '/').'\b/i', $value) === 1) {
            $notes[] = $token.' exceptions';
        }
    }

    if ($days === [] || ! $hadTimes) {
        return [null, mb_substr($value, 0, 160)];
    }

    return [$days, $notes === [] ? null : mb_substr(trim($value), 0, 160)];
}

/**
 * @param  array<string, string>  $tags
 * @return array{0: string, 1: ?string}
 */
function mapCategory(array $tags): array
{
    foreach (['amenity', 'shop', 'tourism', 'leisure', 'craft', 'office', 'healthcare', 'historic', 'natural', 'man_made'] as $key) {
        $value = trim((string) ($tags[$key] ?? ''));

        if ($value !== '' && isset(CATEGORY_MAP[$key.'='.$value])) {
            return CATEGORY_MAP[$key.'='.$value];
        }
    }

    return ['other', 'other'];
}

function cleanUrl(mixed $value): ?string
{
    $url = trim((string) $value);

    if ($url === '' || str_contains($url, ' ')) {
        return null;
    }

    if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $url) === 1) {
        return mb_substr($url, 0, 500);
    }

    if (preg_match('#^[a-z0-9][a-z0-9.-]*\.[a-z]{2,}(/.*)?$#i', $url) === 1) {
        return mb_substr('https://'.$url, 0, 500);
    }

    return null;
}

function cleanPhone(mixed $value): ?string
{
    $digits = preg_replace('/[^\d+]/', '', (string) $value) ?? '';

    if ($digits === '') {
        return null;
    }

    if (! str_starts_with($digits, '+')) {
        $plain = ltrim($digits, '0');

        if (str_starts_with($plain, '95')) {
            $digits = '+'.$plain;
        } elseif (preg_match('/^1[2-9]\d{5,7}$|^[1-9]\d{6,9}$/', $plain) === 1) {
            $digits = '+95'.$plain;
        } else {
            $digits = '+'.$digits;
        }
    }

    return strlen($digits) >= 8 && strlen($digits) <= 18 ? mb_substr($digits, 0, 40) : null;
}

function whatsappFor(array $tags): ?string
{
    $value = trim((string) firstTag($tags, ['contact:whatsapp', 'whatsapp']));

    if ($value === '') {
        return null;
    }

    if (preg_match('#wa\.me/(\d+)#', $value, $match) === 1) {
        $value = $match[1];
    }

    return cleanPhone($value);
}

function firstTag(array $tags, array $keys): ?string
{
    foreach ($keys as $key) {
        if (isset($tags[$key]) && trim((string) $tags[$key]) !== '') {
            return trim((string) $tags[$key]);
        }
    }

    return null;
}

function tagIsYes(array $tags, string $key): bool
{
    return in_array(strtolower(trim((string) ($tags[$key] ?? ''))), ['yes', 'customers', 'public', 'fee'], true);
}

/**
 * @return list<string>
 */
function mapAmenities(array $tags): array
{
    $out = [];

    if (tagIsYes($tags, 'parking:available') || tagIsYes($tags, 'amenity_parking')
        || isset($tags['parking']) || tagIsYes($tags, 'parking_space') || ($tags['parking'] ?? '') === 'street_side') {
        $out[] = 'parking';
    }

    if (($tags['parking'] ?? '') === 'free' || strtolower((string) ($tags['charge'] ?? 'yes')) === 'no') {
        $out[] = 'free_parking';
    }

    if (tagIsYes($tags, 'wheelchair') || ($tags['wheelchair'] ?? '') === 'limited') {
        $out[] = 'wheelchair_access';
    }

    if (in_array(strtolower((string) ($tags['internet_access'] ?? '')), ['wlan', 'yes', 'terminal'], true)) {
        $out[] = 'wifi';
    }

    if (tagIsYes($tags, 'air_conditioning') || tagIsYes($tags, 'indoor_seating')) {
        $out[] = 'air_conditioning';
    }

    if (tagIsYes($tags, 'outdoor_seating') || tagIsYes($tags, 'terrace')) {
        $out[] = 'outdoor_seating';
    }

    if (tagIsYes($tags, 'delivery')) {
        $out[] = 'delivery';
    }

    if (tagIsYes($tags, 'takeaway') || tagIsYes($tags, 'take_out')) {
        $out[] = 'takeaway';
    }

    if (tagIsYes($tags, 'reservation') || tagIsYes($tags, 'reservations') || isset($tags['booking_url'])) {
        $out[] = 'reservations';
    }

    if (isset($tags['changing_table']) || tagIsYes($tags, 'family_friendly') || tagIsYes($tags, 'babies')) {
        $out[] = 'family_friendly';
    }

    if (tagIsYes($tags, 'dogs') || tagIsYes($tags, 'pets') || tagIsYes($tags, 'pet_friendly')) {
        $out[] = 'pet_friendly';
    }

    if (tagIsYes($tags, 'payment:credit_cards') || tagIsYes($tags, 'card_payment')
        || tagIsYes($tags, 'payment:visa') || tagIsYes($tags, 'payment:mastercard')) {
        $out[] = 'credit_cards';
    }

    if (strtolower((string) ($tags['payment:cash'] ?? '')) === 'yes'
        && ! isset($tags['payment:credit_cards']) && ! isset($tags['payment:visa'])) {
        $out[] = 'cash_only';
    }

    if (in_array(strtolower((string) ($tags['smoking'] ?? '')), ['outside', 'separated', 'yes'], true)) {
        $out[] = 'smoking_area';
    }

    if (tagIsYes($tags, 'halal') || str_contains(strtolower((string) ($tags['cuisine'] ?? '')), 'halal')) {
        $out[] = 'halal';
    }

    if (tagIsYes($tags, 'diet:vegetarian') || tagIsYes($tags, 'diet:vegan')
        || strtolower((string) ($tags['cuisine'] ?? '')) === 'vegetarian') {
        $out[] = 'vegetarian_options';
    }

    if (tagIsYes($tags, 'live_music') || tagIsYes($tags, 'music')) {
        $out[] = 'live_music';
    }

    if (tagIsYes($tags, 'toilets') || tagIsYes($tags, 'toilets_available')) {
        $out[] = 'restroom';
    }

    if (tagIsYes($tags, 'playground')) {
        $out[] = 'playground';
    }

    return array_values(array_unique($out));
}

/**
 * @return list<string>
 */
function mapPayments(array $tags): array
{
    $map = [
        'payment:cash' => 'cash',
        'payment:credit_cards' => 'credit_card',
        'payment:debit_cards' => 'debit_card',
        'payment:visa' => 'credit_card',
        'payment:mastercard' => 'credit_card',
        'payment:amex' => 'credit_card',
        'payment:wave' => 'wave_money',
        'payment:wave_money' => 'wave_money',
        'payment:mobile_money' => 'wave_money',
        'payment:kbzpay' => 'kbz_pay',
        'payment:kbz_pay' => 'kbz_pay',
        'payment:kbzbank' => 'kbz_bank',
        'payment:kbz' => 'kbz_bank',
        'payment:cb_pay' => 'cb_pay',
        'payment:cb' => 'cb_pay',
        'payment:aya_pay' => 'ayar',
        'payment:ayar_pay' => 'ayar',
        'payment:aya' => 'ayar',
        'payment:uab_pay' => 'uab_pay',
        'payment:uab' => 'uab_pay',
        'payment:qr' => 'qr_code',
        'payment:qr_code' => 'qr_code',
        'payment:bank_transfer' => 'bank_transfer',
        'payment:money_order' => 'bank_transfer',
    ];

    $out = [];

    foreach ($map as $tag => $method) {
        if (strtolower(trim((string) ($tags[$tag] ?? ''))) === 'yes') {
            $out[] = $method;
        }
    }

    return array_values(array_unique($out));
}

function buildAddress(array $tags): ?string
{
    $parts = [];

    foreach (['addr:housenumber', 'addr:street', 'addr:suburb', 'addr:quarter', 'addr:city', 'addr:postcode'] as $key) {
        $value = trim((string) ($tags[$key] ?? ''));

        if ($value !== '') {
            $parts[] = $value;
        }
    }

    if ($parts === []) {
        return null;
    }

    return mb_substr(implode(', ', array_unique($parts)), 0, 300);
}

function buildDescription(string $name, array $tags, string $category, ?string $subcategory, ?string $townshipName): ?string
{
    $bits = [];
    $kind = str_replace('_', ' ', $subcategory !== null && $subcategory !== 'other' ? $subcategory : $category);

    if (isset($tags['cuisine']) && trim((string) $tags['cuisine']) !== '') {
        $bits[] = ucwords(str_replace('_', ' ', trim((string) $tags['cuisine']))).' food';
    }

    if (isset($tags['brand']) && normKey((string) $tags['brand']) !== normKey($name)) {
        $bits[] = 'a '.trim((string) $tags['brand']).' outlet';
    }

    if (isset($tags['operator']) && normKey((string) $tags['operator']) !== normKey($name)) {
        $bits[] = 'operated by '.trim((string) $tags['operator']);
    }

    if (isset($tags['addr:street']) && trim((string) $tags['addr:street']) !== '') {
        $bits[] = 'on '.trim((string) $tags['addr:street']).($townshipName !== null ? ', '.$townshipName : '');
    }

    if (isset($tags['level']) && trim((string) $tags['level']) !== '') {
        $bits[] = 'level '.trim((string) $tags['level']);
    }

    if (isset($tags['rooms']) && preg_match('/^\d+$/', (string) $tags['rooms']) === 1) {
        $bits[] = trim((string) $tags['rooms']).' rooms';
    }

    if (isset($tags['stars']) && preg_match('/^\d+$/', (string) $tags['stars']) === 1) {
        $bits[] = trim((string) $tags['stars']).'-star rated on OpenStreetMap';
    }

    if (isset($tags['historic'])) {
        $bits[] = 'listed historic ('.str_replace('_', ' ', $tags['historic']).')';
    }

    if ($bits === []) {
        return null;
    }

    return ucfirst($name).' — '.implode(', ', $bits).'.';
}

/**
 * @param  array<string, array<string, mixed>>  $townships
 * @return array<string, mixed>|null
 */
function normalisePlace(array $element, array $townships, ?string $townshipSlug = null): ?array
{
    $tags = $element['tags'] ?? [];
    $english = trim((string) ($tags['name:en'] ?? ''));
    $local = trim((string) ($tags['name'] ?? ''));
    $name = $english !== '' ? $english : $local;

    if ($name === '') {
        return null;
    }

    // Objects whose only name is Thai/Bengali/Devanagari are across the border
    // (bbox fetches bleed a few km into Thailand and Bangladesh); Myanmar-side
    // Chinese names (Kokang, Chinese temples) are real and stay.
    if (preg_match('/[\x{0E00}-\x{0E7F}\x{0980}-\x{09FF}\x{0900}-\x{097F}]/u', $name) === 1) {
        return null;
    }

    if (! isset($element['lat'], $element['lon'])) {
        if (isset($element['center']['lat'], $element['center']['lon'])) {
            $element['lat'] = $element['center']['lat'];
            $element['lon'] = $element['center']['lon'];
        } else {
            return null;
        }
    }

    $lat = round((float) $element['lat'], 7);
    $lng = round((float) $element['lon'], 7);

    // Loose sanity bound around Myanmar; the township match, not this box,
    // decides coverage.
    if ($lat < 9.0 || $lat > 28.8 || $lng < 91.9 || $lng > 101.5) {
        return null;
    }

    foreach (NOISY_VALUES as $key => $values) {
        $value = strtolower(trim((string) ($tags[$key] ?? '')));

        if ($value !== '' && in_array($value, $values, true)) {
            return null;
        }
    }

    foreach ($tags as $key => $value) {
        $key = (string) $key;

        foreach (['disused:', 'abandoned:', 'proposed:'] as $prefix) {
            if (str_starts_with($key, $prefix) && strtolower((string) $value) !== 'no') {
                return null;
            }
        }

        if ($key === 'name' && preg_match('/\b(under construction|proposed|planned|closed|shut down)\b/i', (string) $value) === 1) {
            return null;
        }
    }

    [$category, $defaultSubcategory] = mapCategory($tags);

    $subcategory = $defaultSubcategory;

    if ($category === 'restaurant' && isset($tags['cuisine'])) {
        foreach (explode(';', (string) $tags['cuisine']) as $cuisine) {
            $needle = trim(preg_replace('/\s+/', '_', normKey($cuisine)) ?? '');

            if (isset(CUISINE_SUBCATS[$needle])) {
                $subcategory = CUISINE_SUBCATS[$needle] ?? $defaultSubcategory;

                break;
            }
        }
    }

    $townshipSlug = $townshipSlug ?? nearestTownship($townships, $lat, $lng);
    $townshipName = $townshipSlug === null ? null : ($townships[$townshipSlug]['name'] ?? null);
    $rawHours = trim((string) ($tags['opening_hours'] ?? ''));
    [$hours, $hoursNote] = mapOpeningHours($rawHours);

    $tagList = [];

    if (isset($tags['cuisine'])) {
        foreach (explode(';', (string) $tags['cuisine']) as $cuisine) {
            $slug = trim(preg_replace('/[^a-z0-9]+/', '_', normKey($cuisine)) ?? '', '_');

            if ($slug !== '' && strlen($slug) <= 40) {
                $tagList[] = $slug;
            }
        }
    }

    foreach (['organic', 'brunch', 'breakfast', 'rooftop', 'karaoke', 'drive_in', 'by_the_river'] as $hint) {
        if (tagIsYes($tags, $hint)) {
            $tagList[] = $hint;
        }
    }

    if (isset($tags['historic'])) {
        $tagList[] = 'historic';
    }

    if (tagIsYes($tags, 'tourism') === false && isset($tags['tourist']) && tagIsYes($tags, 'tourist')) {
        $tagList[] = 'tourist';
    }

    $established = null;
    $startDate = trim((string) ($tags['start_date'] ?? $tags['established'] ?? ''));

    if (preg_match('/^(1[89]\d{2}|20\d{2})/', $startDate, $yearMatch) === 1) {
        $established = (int) $yearMatch[1];
    }

    $checkIn = trim((string) ($tags['check_in'] ?? ''));
    $checkOut = trim((string) ($tags['check_out'] ?? ''));

    return [
        'osm' => ($element['type'] ?? 'node').'/'.$element['id'],
        'name' => mb_substr($name, 0, 160),
        'name_local' => $local !== '' && normKey($local) !== normKey($name) ? mb_substr($local, 0, 160) : null,
        'category' => $category,
        'subcategory' => $subcategory,
        'business_type' => isset($tags['brand']) ? 'chain' : 'independent',
        'area_slug' => $townshipSlug,
        'township' => $townshipName,
        'latitude' => $lat,
        'longitude' => $lng,
        'description' => buildDescription($name, $tags, $category, $subcategory, $townshipName),
        'phone' => cleanPhone(firstTag($tags, ['phone', 'contact:phone', 'contact:tel', 'mobile'])),
        'secondary_phone' => cleanPhone(firstTag($tags, ['contact:mobile', 'phone:mobile'])),
        'whatsapp' => whatsappFor($tags),
        'email' => mb_substr(trim((string) firstTag($tags, ['email', 'contact:email'])), 0, 120) ?: null,
        'website_url' => cleanUrl(firstTag($tags, ['website', 'url', 'contact:website'])),
        'facebook_url' => cleanUrl(firstTag($tags, ['contact:facebook', 'facebook'])),
        'instagram_url' => cleanUrl(firstTag($tags, ['contact:instagram', 'instagram'])),
        'tiktok_url' => cleanUrl(firstTag($tags, ['contact:tiktok', 'tiktok'])),
        'telegram_url' => cleanUrl(firstTag($tags, ['contact:telegram', 'telegram'])),
        'video_url' => cleanUrl(firstTag($tags, ['contact:youtube', 'youtube'])),
        'booking_url' => cleanUrl(firstTag($tags, ['booking_url', 'reservations'])),
        'menu_url' => cleanUrl(firstTag($tags, ['menu_url', 'menu'])),
        'order_url' => cleanUrl(firstTag($tags, ['order_url', 'delivery_url'])),
        'address' => buildAddress($tags),
        'landmark' => mb_substr(trim((string) ($tags['addr:full'] ?? '')), 0, 160) ?: null,
        'opening_hours' => $hours,
        'hours_note' => $hoursNote,
        'amenities' => mapAmenities($tags),
        'tags' => array_values(array_unique(array_slice($tagList, 0, 10))),
        'payment_methods' => mapPayments($tags),
        'services' => array_values(array_filter([
            tagIsYes($tags, 'takeaway') ? 'takeaway' : null,
            tagIsYes($tags, 'delivery') ? 'delivery' : null,
            tagIsYes($tags, 'drive_in') ? 'drive_in' : null,
            tagIsYes($tags, 'outdoor_seating') ? 'outdoor_seating' : null,
        ])),
        'rooms_count' => preg_match('/^\d{1,4}$/', (string) ($tags['rooms'] ?? '')) === 1 ? (int) $tags['rooms'] : null,
        'check_in_time' => preg_match('/^([01]?\d|2[0-3]):[0-5]\d$/', $checkIn) === 1 ? $checkIn : null,
        'check_out_time' => preg_match('/^([01]?\d|2[0-3]):[0-5]\d$/', $checkOut) === 1 ? $checkOut : null,
        'smoking_policy' => match (strtolower((string) ($tags['smoking'] ?? ''))) {
            'no' => 'none',
            'outside' => 'outdoor_only',
            'separated' => 'designated_area',
            'yes' => 'smoking_allowed',
            default => null,
        },
        'brand' => mb_substr(trim((string) ($tags['brand'] ?? '')), 0, 120) ?: null,
        'stars' => preg_match('/^\d$/', (string) ($tags['stars'] ?? '')) === 1 ? (int) $tags['stars'] : null,
        'established_year' => $established,
        'wikidata' => trim((string) ($tags['wikidata'] ?? '')) ?: null,
        'is_featured' => trim((string) ($tags['wikidata'] ?? '')) !== '',
        'osm_kind' => implode(';', array_filter([
            isset($tags['amenity']) ? 'amenity='.$tags['amenity'] : null,
            isset($tags['shop']) ? 'shop='.$tags['shop'] : null,
            isset($tags['tourism']) ? 'tourism='.$tags['tourism'] : null,
            isset($tags['leisure']) ? 'leisure='.$tags['leisure'] : null,
            isset($tags['craft']) ? 'craft='.$tags['craft'] : null,
            isset($tags['office']) ? 'office='.$tags['office'] : null,
            isset($tags['healthcare']) ? 'healthcare='.$tags['healthcare'] : null,
            isset($tags['historic']) ? 'historic='.$tags['historic'] : null,
            isset($tags['natural']) ? 'natural='.$tags['natural'] : null,
            isset($tags['man_made']) ? 'man_made='.$tags['man_made'] : null,
            isset($tags['railway']) ? 'railway='.$tags['railway'] : null,
            isset($tags['aeroway']) ? 'aeroway='.$tags['aeroway'] : null,
            isset($tags['public_transport']) ? 'public_transport='.$tags['public_transport'] : null,
        ])),
    ];
}

// ------------------------------------------------------------------------ main

// Allow `require` in checks and one-off tests without triggering network calls.
if (PHP_SAPI !== 'cli' || realpath((string) ($argv[0] ?? '')) !== realpath(__FILE__)) {
    return;
}

$townships = collectTownships();

$townshipsPayload = json_encode([
    'meta' => [
        'source' => 'OpenStreetMap (Overpass API), ODbL 1.0',
        'retrieved_at' => date('Y-m-d'),
        'country_wikidata' => COUNTRY_WIKIDATA,
        'admin_level' => TOWNSHIP_ADMIN_LEVELS[0],
        'regions' => count(REGIONS),
        'count' => count($townships),
    ],
    'townships' => array_values($townships),
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

say('townships.json: '.count($townships).' township areas');

if ($only === 'townships') {
    commitSnapshot($root.'/townships.json', $townshipsPayload);
    exit(0);
}

$places = [];
$seen = [];
$droppedFar = 0;
$failures = [];

// One query per state/region: the area filter keeps coverage inside Myanmar,
// and each place is matched to the nearest township centre afterwards.
foreach (REGIONS as $region) {
    try {
        $elements = poisForRegion($region);
    } catch (Throwable $e) {
        $failures[$region['slug']] = $e->getMessage();
        say('FAILED '.$region['slug'].': '.$e->getMessage());

        continue;
    }

    $added = 0;

    foreach ($elements as $element) {
        $identity = ($element['type'] ?? 'node').'/'.$element['id'];

        if (isset($seen[$identity])) {
            continue;
        }

        $row = normalisePlace($element, $townships, null);

        if ($row === null) {
            continue;
        }

        // bbox queries bleed across borders, so a place only survives if the
        // nearest township is in this region; foreign objects near a border
        // and truly rural places beyond 25 km drop out here.
        $areaSlug = $row['area_slug'];

        if ($areaSlug === null || ($townships[$areaSlug]['region_slug'] ?? null) !== $region['slug']) {
            $droppedFar++;

            continue;
        }

        $seen[$identity] = true;
        $row['region_slug'] = $region['slug'];
        $row['region'] = $region['name'];
        $places[] = $row;
        $added++;
    }

    say(str_pad((string) $region['slug'], 26).' +'.str_pad((string) $added, 5, ' ', STR_PAD_LEFT)
        .' total='.count($places).($elements === [] ? '  (empty area?)' : ''));

    if (! $offline) {
        sleep(8);
    }
}

$placesPayload = json_encode([
    'meta' => [
        'source' => 'OpenStreetMap via Overpass API (https://overpass-api.de)',
        'licence' => 'ODbL 1.0 — © OpenStreetMap contributors, https://osm.org/copyright',
        'retrieved_at' => date('Y-m-d'),
        'scope' => 'Myanmar country area ('.COUNTRY_WIKIDATA.'), township areas at admin_level '.TOWNSHIP_ADMIN_LEVELS[0],
        'country_wikidata' => COUNTRY_WIKIDATA,
        'poi_keys' => POI_KEYS,
        'places' => count($places),
        'townships' => count($townships),
        'dropped_far_from_township' => $droppedFar,
        'failed_regions' => array_keys($failures),
        'generator' => 'refresh.php',
    ],
    'places' => $places,
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

if ($failures !== []) {
    commitSnapshot($root.'/places.partial.json', $placesPayload);
    say('places.partial.json: '.count($places).' places — incomplete run, regions failed: '.implode(', ', array_keys($failures)));
    say('the committed townships.json / places.json pair was left untouched; retry or rebuild with --offline, then re-run to commit');

    exit(1);
}

commitSnapshot($root.'/townships.json', $townshipsPayload);
commitSnapshot($root.'/places.json', $placesPayload);

say('places.json: '.count($places).' places, '.round((float) strlen($placesPayload) / 1048576, 2).' MB, '
    .$droppedFar.' dropped as far from any township of their region');
