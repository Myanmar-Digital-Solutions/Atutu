<?php

return [
    /*
     * Daily market price finder (banana, cigarettes, snacks, fuel, gold, …).
     * Prices are whole Kyat; the catalogue is reference data and the
     * quote feed is either admin-entered or crowdsourced with review.
     */
    'enabled' => (bool) env('ATUTU_MARKET_PRICES_ENABLED', true),
    'currency' => (string) env('ATUTU_MARKET_PRICES_CURRENCY', env('ATUTU_PRICE_CURRENCY', 'MMK')),
    'default_region' => (string) env('ATUTU_MARKET_PRICES_DEFAULT_REGION', 'yangon'),

    /*
     * Crowdsourced prices stay pending until an admin approves them. Turning
     * this off publishes user reports immediately — only for trusted pilots.
     */
    'require_approval' => (bool) env('ATUTU_MARKET_PRICES_REQUIRE_APPROVAL', true),
    'alerts_enabled' => (bool) env('ATUTU_MARKET_PRICES_ALERTS', true),

    'history_days' => 30,
    'max_history_days' => 180,
    'nearby_radius_km' => 5,
    'max_nearby_radius_km' => 50,
    'report_min' => 50,
    'report_max' => 50000000,

    /*
     * Item photos are public reference images, like shop product covers, so
     * they live on the public disk and are served straight from the URL.
     */
    'image_disk' => (string) env('ATUTU_MARKET_PRICES_IMAGE_DISK', 'public'),
    'image_max_kb' => (int) env('ATUTU_MARKET_PRICES_IMAGE_MAX_KB', 5120),

    /*
     * Camera scanning reads a photo through the configured AI provider and throws
     * it away in the same request. Only the item's *name* comes back from the
     * model; the price shown is always the one in the quote feed. Switching this
     * off leaves the typed-name search inside the same screen working.
     *
     * The size cap is a working limit, not a tidiness one: a 2.2 MB camera file
     * timed out the provider call at 30 seconds, while a 200 KB rescan of the
     * same picture answered in seven. The web client downscales before upload;
     * this catches every client that does not.
     */
    'scan_enabled' => (bool) env('ATUTU_MARKET_PRICES_SCAN', true),
    'scan_image_max_kb' => (int) env('ATUTU_MARKET_PRICES_SCAN_IMAGE_MAX_KB', 2048),

    /*
     * Regions share the quote feed. Coordinates power "nearby shops" and are
     * the same city centres used by the weather and mini-app modules.
     */
    'regions' => [
        ['key' => 'yangon', 'name' => 'Yangon', 'myanmar' => 'ရန်ကုန်', 'latitude' => 16.8409, 'longitude' => 96.1735],
        ['key' => 'mandalay', 'name' => 'Mandalay', 'myanmar' => 'မန္တလေး', 'latitude' => 21.9588, 'longitude' => 96.0891],
        ['key' => 'naypyidaw', 'name' => 'Naypyidaw', 'myanmar' => 'နေပြည်တော်', 'latitude' => 19.7633, 'longitude' => 96.0785],
        ['key' => 'mawlamyine', 'name' => 'Mawlamyine', 'myanmar' => 'မော်လမြိုင်', 'latitude' => 16.4905, 'longitude' => 97.6283],
        ['key' => 'taunggyi', 'name' => 'Taunggyi', 'myanmar' => 'တောင်ကြီး', 'latitude' => 20.7892, 'longitude' => 97.0378],
        ['key' => 'pathein', 'name' => 'Pathein', 'myanmar' => 'ပုသိမ်', 'latitude' => 16.7792, 'longitude' => 94.7333],
    ],

    'sources' => [
        'seed' => 'Catalogue sample',
        'admin' => 'Atutu team',
        'import' => 'CSV import',
        'user' => 'Community report',
        'harvest' => 'Harvested feed',
    ],
];
