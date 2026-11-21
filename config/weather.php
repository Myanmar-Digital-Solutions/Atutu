<?php

return [
    'cache_ttl' => (int) env('ATUTU_WEATHER_CACHE_TTL', 900),
    'sample_ttl' => (int) env('ATUTU_WEATHER_SAMPLE_TTL', 60),
    'timeout' => (int) env('ATUTU_WEATHER_TIMEOUT', 8),

    /*
     * The launcher tile reads a compact per-city hazard summary. A scheduled
     * command refreshes it so the home screen never waits on upstream feeds.
     */
    'monitor' => [
        'enabled' => (bool) env('ATUTU_WEATHER_MONITOR', true),
        'cache_ttl' => (int) env('ATUTU_WEATHER_MONITOR_TTL', 3600),
    ],

    /*
     * When the upstream forecast service cannot be reached, a clearly labelled
     * sample forecast keeps the mini app usable instead of showing an empty
     * screen. Set ATUTU_WEATHER_SAMPLE_FALLBACK=false to surface a 503 instead.
     */
    'sample_fallback' => (bool) env('ATUTU_WEATHER_SAMPLE_FALLBACK', true),

    'default_city' => env('ATUTU_WEATHER_DEFAULT_CITY', 'yangon'),

    'cities' => [
        ['key' => 'yangon', 'name' => 'Yangon', 'myanmar' => 'ရန်ကုန်', 'latitude' => 16.8409, 'longitude' => 96.1735],
        ['key' => 'mandalay', 'name' => 'Mandalay', 'myanmar' => 'မန္တလေး', 'latitude' => 21.9588, 'longitude' => 96.0891],
        ['key' => 'naypyidaw', 'name' => 'Naypyidaw', 'myanmar' => 'နေပြည်တော်', 'latitude' => 19.7633, 'longitude' => 96.0785],
        ['key' => 'mawlamyine', 'name' => 'Mawlamyine', 'myanmar' => 'မော်လမြိုင်', 'latitude' => 16.4905, 'longitude' => 97.6283],
        ['key' => 'taunggyi', 'name' => 'Taunggyi', 'myanmar' => 'တောင်ကြီး', 'latitude' => 20.7892, 'longitude' => 97.0378],
        ['key' => 'sittwe', 'name' => 'Sittwe', 'myanmar' => 'စစ်တွေ', 'latitude' => 20.1467, 'longitude' => 92.8986],
        ['key' => 'myitkyina', 'name' => 'Myitkyina', 'myanmar' => 'မြစ်ကြီးနား', 'latitude' => 25.3833, 'longitude' => 97.3964],
        ['key' => 'dawei', 'name' => 'Dawei', 'myanmar' => 'ထားဝယ်', 'latitude' => 14.0828, 'longitude' => 98.1915],
    ],

    /*
     * Forecast thresholds that raise an in-app alert. These are derived from
     * the forecast itself, never presented as official government warnings.
     */
    'thresholds' => [
        'heavy_rain_mm' => (float) env('ATUTU_WEATHER_HEAVY_RAIN_MM', 50),
        'short_rain_mm' => (float) env('ATUTU_WEATHER_SHORT_RAIN_MM', 25),
        'strong_wind_kmh' => (float) env('ATUTU_WEATHER_WIND_KMH', 40),
        'heat_c' => (float) env('ATUTU_WEATHER_HEAT_C', 38),
        'flood_3day_mm' => (float) env('ATUTU_WEATHER_FLOOD_MM', 100),
        'cold_c' => (float) env('ATUTU_WEATHER_COLD_C', 12),
        'thunderstorm_probability' => (int) env('ATUTU_WEATHER_STORM_CHANCE', 70),
        'cyclone_kmh' => (float) env('ATUTU_WEATHER_CYCLONE_KMH', 119),
        'storm_watch_kmh' => (float) env('ATUTU_WEATHER_STORM_WATCH_KMH', 63),
    ],

    /*
     * Multi-hazard feeds. Every source is public and needs no API key, and each
     * one fails on its own: an unreachable feed only drops its own alerts and is
     * reported in the `feeds` block of the response.
     */
    'hazards' => [
        'enabled' => (bool) env('ATUTU_HAZARDS_ENABLED', true),

        // Ceiling on how many alerts one response carries, most severe first.
        'max_alerts' => (int) env('ATUTU_HAZARDS_MAX_ALERTS', 12),

        'earthquake' => [
            'enabled' => (bool) env('ATUTU_HAZARDS_QUAKE_ENABLED', true),
            'endpoint' => env('ATUTU_HAZARDS_QUAKE_ENDPOINT', 'https://earthquake.usgs.gov/fdsnws/event/1/query'),
            // Quakes at or above this magnitude raise an alert.
            'min_magnitude' => (float) env('ATUTU_HAZARDS_QUAKE_MAG', 4.5),
            // Felt-notice magnitude: closer, smaller events still raise a watch.
            'local_magnitude' => (float) env('ATUTU_HAZARDS_QUAKE_LOCAL_MAG', 3.0),
            'local_radius_km' => (float) env('ATUTU_HAZARDS_QUAKE_LOCAL_KM', 150),
            // Everything searched for, and listed under "recent quakes".
            'radius_km' => (float) env('ATUTU_HAZARDS_QUAKE_RADIUS_KM', 800),
            'within_hours' => (int) env('ATUTU_HAZARDS_QUAKE_HOURS', 72),
            'limit' => (int) env('ATUTU_HAZARDS_QUAKE_LIMIT', 10),
            'cache_ttl' => (int) env('ATUTU_HAZARDS_QUAKE_TTL', 300),
        ],

        'tsunami' => [
            'enabled' => (bool) env('ATUTU_HAZARDS_TSUNAMI_ENABLED', true),
            // A seismic event at or above this magnitude is flagged as tsunami risk.
            'min_magnitude' => (float) env('ATUTU_HAZARDS_TSUNAMI_MAG', 6.5),
            // Offshore only — an inland quake never raises a wave warning.
            'max_distance_km' => (float) env('ATUTU_HAZARDS_TSUNAMI_RADIUS_KM', 600),
            'shallow_depth_km' => (float) env('ATUTU_HAZARDS_TSUNAMI_DEPTH_KM', 70),
        ],

        'air_quality' => [
            'enabled' => (bool) env('ATUTU_HAZARDS_AIR_ENABLED', true),
            'endpoint' => env('ATUTU_HAZARDS_AIR_ENDPOINT', 'https://air-quality-api.open-meteo.com/v1/air-quality'),
            // US AQI breakpoints: unhealthy starts at 151, hazardous at 301.
            'unhealthy_aqi' => (int) env('ATUTU_HAZARDS_AIR_UNHEALTHY', 151),
            'sensitive_aqi' => (int) env('ATUTU_HAZARDS_AIR_SENSITIVE', 101),
            'cache_ttl' => (int) env('ATUTU_HAZARDS_AIR_TTL', 1800),
        ],

        'river' => [
            'enabled' => (bool) env('ATUTU_HAZARDS_RIVER_ENABLED', true),
            'endpoint' => env('ATUTU_HAZARDS_RIVER_ENDPOINT', 'https://flood-api.open-meteo.com/v1/flood'),
            // Discharge is grid-specific, so a spike only counts once the river is
            // meaningfully sized and clearly above its own recent baseline.
            'min_discharge_cms' => (float) env('ATUTU_HAZARDS_RIVER_MIN_CMS', 200),
            'spike_ratio' => (float) env('ATUTU_HAZARDS_RIVER_SPIKE', 2.5),
            'baseline_days' => (int) env('ATUTU_HAZARDS_RIVER_BASELINE_DAYS', 10),
            'cache_ttl' => (int) env('ATUTU_HAZARDS_RIVER_TTL', 10800),
        ],

        // Landslide has no feed, so it is derived from the terrain around the
        // member plus the rain heading in. Sample points sit on a compass rose
        // this wide, and flat districts never alert.
        'landslide' => [
            'enabled' => (bool) env('ATUTU_HAZARDS_LANDSLIDE_ENABLED', true),
            'endpoint' => env('ATUTU_HAZARDS_TERRAIN_ENDPOINT', 'https://api.open-meteo.com/v1/elevation'),
            'sample_km' => (float) env('ATUTU_HAZARDS_LANDSLIDE_SAMPLE_KM', 2.5),
            // Relief under this is a plain, not a slope.
            'min_relief_m' => (float) env('ATUTU_HAZARDS_LANDSLIDE_MIN_RELIEF_M', 60),
            'rain_watch_mm' => (float) env('ATUTU_HAZARDS_LANDSLIDE_RAIN_WATCH_MM', 30),
            'rain_warning_mm' => (float) env('ATUTU_HAZARDS_LANDSLIDE_RAIN_WARNING_MM', 60),
            'rain_danger_mm' => (float) env('ATUTU_HAZARDS_LANDSLIDE_RAIN_DANGER_MM', 120),
            'cache_ttl' => (int) env('ATUTU_HAZARDS_LANDSLIDE_TTL', 86400),
        ],

        // Bulletins are published by staff in the admin panel for the hazards
        // with no machine feed at all — volcano, dam breaks, official warnings.
        'bulletins' => [
            'enabled' => (bool) env('ATUTU_HAZARDS_BULLETINS_ENABLED', true),
        ],
    ],
];
