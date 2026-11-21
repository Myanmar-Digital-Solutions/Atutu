<?php

return [
    /*
     * Fallback used when neither the request nor the signed-in user carries a
     * location. Modules must not treat this as user-derived.
     */
    'default' => [
        'city' => env('ATUTU_DEFAULT_CITY', 'Yangon'),
        'latitude' => (float) env('ATUTU_DEFAULT_LATITUDE', 16.8409),
        'longitude' => (float) env('ATUTU_DEFAULT_LONGITUDE', 96.1735),
    ],

    'radius_km' => (float) env('ATUTU_DEFAULT_RADIUS_KM', 10),

    'max_radius_km' => (float) env('ATUTU_MAX_RADIUS_KM', 100),

    /*
     * Latest GPS ping used as a fallback when the profile has no coordinates.
     */
    'device_ping' => [
        'max_age_minutes' => (int) env('ATUTU_LOCATION_PING_MAX_AGE', 120),
        'max_accuracy_m' => (float) env('ATUTU_LOCATION_PING_MAX_ACCURACY', 500),
    ],

    /*
     * Coordinates can be mapped to the nearest known city within this radius.
     */
    'city_match_radius_km' => (float) env('ATUTU_CITY_MATCH_RADIUS_KM', 100),

    'cities' => [
        'Yangon' => ['latitude' => 16.8409, 'longitude' => 96.1735],
        'Mandalay' => ['latitude' => 21.9588, 'longitude' => 96.0891],
        'Naypyidaw' => ['latitude' => 19.7633, 'longitude' => 96.0785],
        'Bago' => ['latitude' => 17.3221, 'longitude' => 96.4663],
        'Mawlamyine' => ['latitude' => 16.4905, 'longitude' => 97.6283],
        'Pathein' => ['latitude' => 16.7792, 'longitude' => 94.7321],
        'Monywa' => ['latitude' => 22.1086, 'longitude' => 95.1358],
        'Taunggyi' => ['latitude' => 20.7892, 'longitude' => 97.0378],
        'Myitkyina' => ['latitude' => 25.3833, 'longitude' => 97.3964],
        'Sittwe' => ['latitude' => 20.1500, 'longitude' => 92.9000],
        'Hpa-An' => ['latitude' => 16.8895, 'longitude' => 97.6343],
        'Dawei' => ['latitude' => 14.0823, 'longitude' => 98.1915],
        'Myeik' => ['latitude' => 12.4397, 'longitude' => 98.6003],
        'Magway' => ['latitude' => 20.1496, 'longitude' => 94.9320],
        'Sagaing' => ['latitude' => 21.8787, 'longitude' => 95.9797],
        'Pyin Oo Lwin' => ['latitude' => 22.0350, 'longitude' => 96.4568],
    ],
];
