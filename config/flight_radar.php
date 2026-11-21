<?php

/*
 * Flight Radar prototype. Positions come from the free OpenSky Network REST
 * API, which is a research service with a hard credit quota rather than a
 * product feed: an anonymous caller gets roughly 400 requests/day and one
 * bounding-box query per credit as long as the box stays under 25 square
 * degrees. Everything below exists to keep the app inside that budget — the
 * server polls once per snapshot, shares the result with every client, and
 * stops calling upstream when the day's allowance is spent.
 */

$zone = static fn (
    string $key,
    string $name,
    string $myanmar,
    float $south,
    float $west,
    float $north,
    float $east,
): array => [
    'key' => $key,
    'name' => $name,
    'myanmar' => $myanmar,
    'bbox' => ['south' => $south, 'west' => $west, 'north' => $north, 'east' => $east],
];

return [
    'enabled' => (bool) env('ATUTU_FLIGHT_RADAR_ENABLED', true),

    'endpoint' => env('ATUTU_FLIGHT_RADAR_ENDPOINT', 'https://opensky-network.org/api/states/all'),
    'token_endpoint' => env('ATUTU_FLIGHT_RADAR_TOKEN_ENDPOINT', 'https://auth.opensky-network.org/auth/realms/opensky/protocol/openid-connect/token'),

    // Registered credentials lift the ceiling from ~400 to ~4,000 calls/day.
    'username' => env('ATUTU_OPENSKY_USERNAME'),
    'password' => env('ATUTU_OPENSKY_PASSWORD'),

    'timeout' => (int) env('ATUTU_FLIGHT_RADAR_TIMEOUT', 8),

    // OpenSky tokens last half an hour; reuse one a minute short of that.
    'token_ttl' => (int) env('ATUTU_FLIGHT_RADAR_TOKEN_TTL', 1740),

    /*
     * OpenSky rebuilds its dataset every ~10 seconds, so a fresher snapshot
     * would only burn credits. The stale window is how old the last good
     * snapshot may get before it is still served, clearly labelled, instead of
     * returning nothing.
     */
    'snapshot_ttl' => max(15, (int) env('ATUTU_FLIGHT_RADAR_SNAPSHOT_TTL', 120)),
    'stale_ttl' => max(300, (int) env('ATUTU_FLIGHT_RADAR_STALE_TTL', 3600)),

    /*
     * Daily upstream call budget, kept below the anonymous quota so a busy day
     * degrades to stale data instead of a 429 storm.
     */
    'daily_call_budget' => (int) env('ATUTU_FLIGHT_RADAR_DAILY_BUDGET', 360),

    // Hard ceiling so one large terminal area cannot bloat the response.
    'max_aircraft' => (int) env('ATUTU_FLIGHT_RADAR_MAX_AIRCRAFT', 250),

    'default_zone' => env('ATUTU_FLIGHT_RADAR_DEFAULT_ZONE', 'yangon'),

    // Radius used when a caller asks around its own coordinates instead of a zone.
    'default_radius_km' => (int) env('ATUTU_FLIGHT_RADAR_RADIUS_KM', 150),
    'max_radius_km' => (int) env('ATUTU_FLIGHT_RADAR_MAX_RADIUS_KM', 200),

    /*
     * Basemap layers. The client draws tiles itself, so only public, key-free
     * endpoints belong here — a provider token would have to ship in the
     * browser. Satellite is Esri World Imagery with a label overlay on top.
     */
    'map' => [
        'min_zoom' => (int) env('ATUTU_FLIGHT_RADAR_MIN_ZOOM', 4),
        'max_zoom' => (int) env('ATUTU_FLIGHT_RADAR_MAX_ZOOM', 17),
        'default_center' => [
            'latitude' => (float) env('ATUTU_FLIGHT_RADAR_CENTER_LAT', 19.75),
            'longitude' => (float) env('ATUTU_FLIGHT_RADAR_CENTER_LNG', 96.1),
        ],
        'default_zoom' => (int) env('ATUTU_FLIGHT_RADAR_CENTER_ZOOM', 6),
        'layers' => [
            [
                'key' => 'street',
                'name' => 'Map',
                'url' => env('ATUTU_FLIGHT_RADAR_STREET_TILE_URL', 'https://basemaps.cartocdn.com/rastertiles/voyager/{z}/{x}/{y}{r}.png'),
                'attribution' => '© OpenStreetMap contributors © CARTO',
                'max_zoom' => 19,
            ],
            [
                'key' => 'satellite',
                'name' => 'Satellite',
                'url' => env('ATUTU_FLIGHT_RADAR_SATELLITE_TILE_URL', 'https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}'),
                'attribution' => 'Imagery © Esri, Maxar, Earthstar Geographics',
                'max_zoom' => 18,
                'overlay' => [
                    'url' => env('ATUTU_FLIGHT_RADAR_LABEL_TILE_URL', 'https://server.arcgisonline.com/ArcGIS/rest/services/Reference/World_Boundaries_and_Places/MapServer/tile/{z}/{y}/{x}'),
                    'attribution' => 'Labels © Esri',
                    'max_zoom' => 18,
                ],
            ],
        ],
    ],

    /*
     * Short history for the selected flight. OpenSky only charges for the
     * bounding-box poll, so the track is assembled from the positions we have
     * already received rather than from a second upstream call.
     */
    'trail' => [
        'depth' => max(2, (int) env('ATUTU_FLIGHT_RADAR_TRAIL_DEPTH', 12)),
        'ttl' => max(60, (int) env('ATUTU_FLIGHT_RADAR_TRAIL_TTL', 900)),
        // A busy terminal area would otherwise write hundreds of cache keys.
        'max_tracks' => max(10, (int) env('ATUTU_FLIGHT_RADAR_TRAIL_TRACKS', 80)),
    ],

    // How often a client may ask again without burning an extra lookup.
    'refresh_seconds' => max(15, (int) env('ATUTU_FLIGHT_RADAR_REFRESH_SECONDS', 60)),

    /*
     * Aircraft colours follow the convention radar apps use: airborne, on the
     * ground, and an emergency squawk. These are glyph states, not module
     * accents, so they stay clear of the launcher palette.
     */
    'glyph' => [
        'airborne' => '#FFD400',
        'on_ground' => '#9AA6B2',
        'emergency' => '#E03131',
        'selected' => '#FFFFFF',
    ],

    /*
     * Watch areas. Every box is under 25 square degrees, which is what keeps
     * one poll at exactly one credit.
     */
    'zones' => [
        $zone('yangon', 'Yangon Region', 'ရန်ကုန်တိုင်းဒေသကြီး', 15.5, 95.5, 18.5, 97.5),
        $zone('naypyidaw', 'Naypyidaw Union Territory', 'နေပြည်တော်', 18.0, 95.0, 20.5, 97.5),
        $zone('mandalay', 'Mandalay Region', 'မန္တလေးတိုင်းဒေသကြီး', 20.0, 94.5, 23.0, 97.0),
        $zone('rakhine', 'Rakhine State', 'ရခိုင်ပြည်နယ်', 18.0, 92.5, 21.5, 95.0),
        $zone('shan', 'Shan State', 'ရှမ်းပြည်နယ်', 19.5, 96.5, 23.5, 99.5),
        $zone('kachin', 'Kachin State', 'ကချင်ပြည်နယ်', 23.5, 96.0, 27.5, 98.5),
        $zone('tanintharyi', 'Tanintharyi Region', 'တနင်္သာရီတိုင်းဒေသကြီး', 9.5, 97.5, 15.5, 99.5),
        $zone('bago', 'Bago and Mon', 'ပဲခူးနှင့် မွန်ပြည်နယ်', 15.5, 96.5, 18.5, 98.5),
    ],

    /*
     * Reference airfields, used to name the closest field to each track. Civil
     * scheduled-service fields only; the surveyed positions come from the ICAO
     * identity data rather than memory.
     */
    'airports' => [
        ['icao' => 'VYYY', 'iata' => 'RGN', 'name' => 'Yangon International', 'latitude' => 16.9073, 'longitude' => 96.1332],
        ['icao' => 'VYMD', 'iata' => 'MDL', 'name' => 'Mandalay International', 'latitude' => 21.7022, 'longitude' => 95.9779],
        ['icao' => 'VYNT', 'iata' => 'NYT', 'name' => 'Nay Pyi Taw International', 'latitude' => 19.6235, 'longitude' => 96.2010],
        ['icao' => 'VYHH', 'iata' => 'HEH', 'name' => 'Heho', 'latitude' => 20.7471, 'longitude' => 96.7920],
        ['icao' => 'VYME', 'iata' => 'MGZ', 'name' => 'Myeik', 'latitude' => 12.4398, 'longitude' => 98.6215],
        ['icao' => 'VYKT', 'iata' => 'KAW', 'name' => 'Kawthoung', 'latitude' => 10.0493, 'longitude' => 98.5380],
        ['icao' => 'VYDW', 'iata' => 'TVY', 'name' => 'Dawei', 'latitude' => 14.1039, 'longitude' => 98.2036],
        ['icao' => 'VYNS', 'iata' => 'NMS', 'name' => 'Namsang', 'latitude' => 20.8905, 'longitude' => 97.7359],
        ['icao' => 'VYTD', 'iata' => 'SNW', 'name' => 'Thandwe', 'latitude' => 18.4607, 'longitude' => 94.3001],
        ['icao' => 'VYSW', 'iata' => 'AKY', 'name' => 'Sittwe', 'latitude' => 20.1332, 'longitude' => 92.8707],
        ['icao' => 'VYKP', 'iata' => 'KYP', 'name' => 'Kyaukpyu', 'latitude' => 19.4264, 'longitude' => 93.5348],
        ['icao' => 'VYLK', 'iata' => 'LIW', 'name' => 'Loikaw', 'latitude' => 19.6915, 'longitude' => 97.2148],
        ['icao' => 'VYLS', 'iata' => 'LSH', 'name' => 'Lashio', 'latitude' => 22.9779, 'longitude' => 97.7522],
        ['icao' => 'VYMK', 'iata' => 'MYT', 'name' => 'Myitkyina', 'latitude' => 25.3836, 'longitude' => 97.3519],
        ['icao' => 'VYPT', 'iata' => 'PBU', 'name' => 'Putao', 'latitude' => 27.3299, 'longitude' => 97.4263],
        ['icao' => 'VYKG', 'iata' => 'KET', 'name' => 'Kengtung', 'latitude' => 21.3016, 'longitude' => 99.6360],
        ['icao' => 'VYTL', 'iata' => 'THL', 'name' => 'Tachileik', 'latitude' => 20.4838, 'longitude' => 99.9354],
        ['icao' => 'VYMO', 'iata' => 'MOE', 'name' => 'Momeik', 'latitude' => 23.0925, 'longitude' => 96.6453],
        ['icao' => 'VYMS', 'iata' => 'MOG', 'name' => 'Mong Hsat', 'latitude' => 20.5168, 'longitude' => 99.2568],
    ],

    /*
     * Static sample tracks for the fallback path. They are labelled `sample` in
     * the response and never presented as live positions.
     */
    'sample' => [
        'enabled' => (bool) env('ATUTU_FLIGHT_RADAR_SAMPLE_FALLBACK', true),
        'ttl' => max(15, (int) env('ATUTU_FLIGHT_RADAR_SAMPLE_TTL', 60)),
    ],

    'attribution' => [
        'label' => 'Aircraft positions by OpenSky Network',
        'url' => 'https://opensky-network.org',
        'notice' => 'Prototype feed. Positions are unvalidated ADS-B broadcasts and are not for navigation or operational use.',
    ],
];
