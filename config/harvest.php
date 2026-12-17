<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Internet harvest
|--------------------------------------------------------------------------
|
| The catalogues below the chat — businesses, bus routes, events, dictionary
| words, market prices, fixtures, clips — are useful only if they are current,
| and nobody is going to type them by hand every week. So the platform reads
| them from sources that publish them, keeps the raw shape, and puts a
| human in front of the write.
|
| Two rules hold the whole thing back:
|
|  1. A request only leaves this box when its host is named in `hosts` below
|     and the URL is https. Everything a fetch returns is data this app will
|     store and show to members, so an unlisted host is refused before the
|     socket opens — the same posture `atutu.live_hub.import.hosts` takes.
|  2. Nothing an automated run collected is public until an admin approves the
|     `harvest_items` row. Approval is the moment the catalogue table is
|     written, which is why there is no `is_pending` column to add to the
|     seven target tables and no half-published record to filter out of every
|     query in the app.
|
| Licensing is not a detail here: a harvested row carries `source_url`,
| `license` and `attribution` from fetch to publish, and the publishers put
| them where members can see them (a business page, a clip caption, a word).
*/

return [

    'enabled' => (bool) env('ATUTU_HARVEST_ENABLED', true),

    // Every run, source and item is gated by this switch; the admin queue still
    // opens so an operator can approve what was already collected.
    'harvesting_enabled' => (bool) env('ATUTU_HARVEST_RUN', true),

    'user_agent' => (string) env('ATUTU_HARVEST_USER_AGENT', 'AtutuBot/1.0 (+https://atutu.app)'),

    'timeout_seconds' => max(1, (int) env('ATUTU_HARVEST_TIMEOUT', 20)),

    // A response larger than this is refused rather than buffered: harvest
    // reads feeds and pages, not archives.
    'max_response_bytes' => max(65536, (int) env('ATUTU_HARVEST_MAX_BYTES', 3145728)),

    // Rows a single source run may turn into queue items, so one bad feed
    // cannot bury the review queue.
    'max_items_per_run' => max(1, (int) env('ATUTU_HARVEST_MAX_ITEMS', 120)),

    // Approved/failed items are kept this long for the audit trail, then pruned.
    'history_days' => max(7, (int) env('ATUTU_HARVEST_HISTORY_DAYS', 120)),

    // Hosts a harvest request may be sent to. Admins add operator feeds here;
    // the defaults are the open datasets this platform reads.
    'hosts' => array_values(array_unique(array_filter(array_map(
        'trim',
        array_merge(
            [
                'overpass-api.de',
                'api.openstreetmap.org',
                'commons.wikimedia.org',
                'en.wiktionary.org',
                'upload.wikimedia.org',
            ],
            array_map(
                'trim',
                explode(',', (string) env('ATUTU_HARVEST_HOSTS', '')),
            ),
        ),
    )))),

    // Outbound proxy for sources blocked from this region, mirroring the AI
    // egress setting. Empty means connect directly.
    'proxy' => (string) env('ATUTU_HARVEST_PROXY', ''),

    'endpoints' => [
        'overpass' => (string) env('ATUTU_HARVEST_OVERPASS_URL', 'https://overpass-api.de/api/interpreter'),
        'wiktionary' => (string) env('ATUTU_HARVEST_WIKTIONARY_URL', 'https://en.wiktionary.org/w/api.php'),
        'commons' => (string) env('ATUTU_HARVEST_COMMONS_URL', 'https://commons.wikimedia.org/w/api.php'),
    ],

    'ai' => [
        // Web grounding is a fetch; the AI only shapes what the fetch returned
        // (a gloss, an event date, a category). With the AI driver disabled the
        // row still queues, just with a lower confidence.
        'enabled' => (bool) env('ATUTU_HARVEST_AI', true),
        'max_prompt_chars' => max(2000, (int) env('ATUTU_HARVEST_AI_MAX_CHARS', 24000)),
        // Shaping is a call per row, so a run spends a fixed budget and the rest
        // of the rows queue as the feed stated them.
        'max_calls_per_run' => max(0, (int) env('ATUTU_HARVEST_AI_CALLS', 40)),
    ],

    'media' => [
        // Shorts are the one target where harvesting copies bytes, because the
        // clip has to be served by Atutu. Only files whose licence permits it
        // are queued, and the size cap is what protects the disk.
        'disk' => (string) env('ATUTU_HARVEST_MEDIA_DISK', env('ATUTU_SHORTS_MEDIA_DISK', 'local')),
        'max_bytes' => max(1048576, (int) env('ATUTU_HARVEST_MEDIA_MAX_BYTES', 26214400)),
    ],

    // The member account that owns published clips. Ownership cannot be null on
    // `shorts.user_id`, and a harvested clip is the platform's responsibility,
    // so it is filed under one named curator instead of a random member.
    'curator_user_id' => (int) env('ATUTU_HARVEST_CURATOR_USER_ID', 0),

    // Default for a source that has not been told otherwise: an admin decides.
    'review_required' => (bool) env('ATUTU_HARVEST_REVIEW_REQUIRED', true),

    /*
     * Per-target switches. A disabled target refuses new sources and hides its
     * queue tab, which is how a module can be paused without stopping the rest
     * of the harvest.
     */
    'targets' => [
        'businesses' => [
            'enabled' => (bool) env('ATUTU_HARVEST_BUSINESSES', true),
            // Rows without a phone, address or opening hour are still queued, but
            // a page nobody can contact is a support ticket. Below this share of
            // usable fields the item is flagged for a closer look.
            'min_confidence' => (int) env('ATUTU_HARVEST_BUSINESSES_CONFIDENCE', 35),
        ],
        'bus_routes' => [
            'enabled' => (bool) env('ATUTU_HARVEST_BUS_ROUTES', true),
            'min_confidence' => (int) env('ATUTU_HARVEST_BUS_ROUTES_CONFIDENCE', 40),
        ],
        'events' => [
            'enabled' => (bool) env('ATUTU_HARVEST_EVENTS', true),
            // A past-dated event is either a stale page or a typo.
            'max_days_ahead' => (int) env('ATUTU_HARVEST_EVENTS_MAX_DAYS', 240),
            'min_confidence' => (int) env('ATUTU_HARVEST_EVENTS_CONFIDENCE', 50),
        ],
        'dictionary' => [
            'enabled' => (bool) env('ATUTU_HARVEST_DICTIONARY', true),
            'min_confidence' => (int) env('ATUTU_HARVEST_DICTIONARY_CONFIDENCE', 45),
        ],
        'market_prices' => [
            'enabled' => (bool) env('ATUTU_HARVEST_MARKET_PRICES', true),
            // Prices are the fastest-moving data here, so an older quote is not
            // worth showing even if it was approved last month.
            'max_age_days' => (int) env('ATUTU_HARVEST_PRICES_MAX_AGE_DAYS', 45),
            'min_confidence' => (int) env('ATUTU_HARVEST_PRICES_CONFIDENCE', 55),
        ],
        'live' => [
            'enabled' => (bool) env('ATUTU_HARVEST_LIVE', true),
            'max_days_ahead' => (int) env('ATUTU_HARVEST_LIVE_MAX_DAYS', 21),
            'min_confidence' => (int) env('ATUTU_HARVEST_LIVE_CONFIDENCE', 50),
        ],
        'shorts' => [
            'enabled' => (bool) env('ATUTU_HARVEST_SHORTS', true),
            'min_confidence' => (int) env('ATUTU_HARVEST_SHORTS_CONFIDENCE', 60),
        ],
    ],
];
