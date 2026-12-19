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
    'max_history_days' => 365,

    /*
     * The ranges the board offers as chips. Weekly is what someone checking the
     * price of diesel cares about; a year is what shows a gold trend. All four are
     * open to everyone — Atutu does not put reference data behind a paywall, which
     * is the one place this app deliberately differs from the market price apps it
     * resembles.
     */
    'ranges' => [
        ['days' => 7, 'label' => 'Week', 'myanmar' => 'ရက်သား'],
        ['days' => 30, 'label' => 'Month', 'myanmar' => 'လ'],
        ['days' => 180, 'label' => '6 months', 'myanmar' => 'ခြောက်လ'],
        ['days' => 365, 'label' => 'Year', 'myanmar' => 'နှစ်'],
    ],

    /*
     * Every clock the price board shows is Myanmar time, whoever is looking at it
     * from where. The rates are set in Yangon, so a member in Bangkok reading a
     * 15:30 update needs to know that means 15:30 there too and not their own.
     */
    'timezone' => (string) env('ATUTU_MARKET_PRICES_TIMEZONE', 'Asia/Yangon'),

    /*
     * Weights are the arithmetic behind the gold page. Myanmar's kyattha (တစ်ကယ်/ကျပ်သား)
     * is one hundredth of a viss, and a viss is 1.63293 kg, which is what makes the
     * world spot price convertible into the number a Yangon jeweller quotes. The Thai
     * baht is a different weight *and* a different purity, so it converts on its own.
     */
    'weights' => [
        'gram_per_kyattha' => 16.3293,
        'gram_per_troy_ounce' => 31.1034768,
        'gram_per_thai_baht' => 15.244,
        'thai_gold_purity' => 0.965,
    ],

    /*
     * World gold is not a price anyone reports; it is the spot price in dollars times
     * the kyat rate, cut to a local weight. These are the slugs that supply it: the
     * raw ounce in USD, the kyat-per-dollar pair, and the three derived rows written
     * from them by `prices:derive`. Keeping the derivation in config rather than in
     * the seeder means an admin can retire a derived row without editing code.
     */
    'derivation' => [
        'enabled' => (bool) env('ATUTU_MARKET_PRICES_DERIVE_GOLD', true),
        'spot_item' => 'gold-spot-usd',
        'usd_item' => 'usd',
        'targets' => [
            'gold-world-ounce' => ['unit' => 'troy ounce', 'grams' => 'gram_per_troy_ounce'],
            'gold-world-gram' => ['unit' => 'gram', 'grams' => 1.0],
            'gold-world-kyattha' => ['unit' => 'kyattha', 'grams' => 'gram_per_kyattha'],
        ],
    ],

    /*
     * An optional external reading for the spot price and the kyat rate. Off by
     * default: the platform works with admin-entered and community prices.
     *
     * `prices:feed` registers this URL as an ordinary harvest source rather than fetching
     * it here, so the host has to be in `harvest.hosts` (ATUTU_HARVEST_HOSTS) and the
     * rows land in the review queue like any other feed's. The key is sent as a query
     * parameter, because the JSON connector opens no custom headers.
     */
    'feed' => [
        'enabled' => (bool) env('ATUTU_MARKET_PRICES_FEED', false),
        'url' => (string) env('ATUTU_MARKET_PRICES_FEED_URL', ''),
        'key' => (string) env('ATUTU_MARKET_PRICES_FEED_KEY', ''),
    ],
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
        'derive' => 'Derived from world spot',
    ],
];
