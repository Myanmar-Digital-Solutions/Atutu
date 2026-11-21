<?php

return [
    'currency' => env('ATUTU_DELIVERY_CURRENCY', env('ATUTU_PRICE_CURRENCY', 'MMK')),
    'default_distance_km' => (float) env('ATUTU_DELIVERY_DEFAULT_KM', 8),
    'free_weight_kg' => (float) env('ATUTU_DELIVERY_FREE_KG', 1),
    'max_weight_kg' => (float) env('ATUTU_DELIVERY_MAX_KG', 50),
    'rounding_step' => (int) env('ATUTU_DELIVERY_ROUNDING', 100),
    'tracking_prefix' => env('ATUTU_DELIVERY_PREFIX', 'ATD'),

    // Courier partners are user-owned business profiles. These defaults
    // seed the pricing form; each approved partner stores its own rates.
    'courier_defaults' => [
        'color' => env('ATUTU_DELIVERY_PARTNER_COLOR', '#0d9488'),
        'base_fee' => (int) env('ATUTU_DELIVERY_PARTNER_BASE_FEE', 2500),
        'per_kg' => (int) env('ATUTU_DELIVERY_PARTNER_PER_KG', 600),
        'per_km' => (int) env('ATUTU_DELIVERY_PARTNER_PER_KM', 220),
    ],

    'policy' => [
        'cancellation_window_minutes' => (int) env('ATUTU_DELIVERY_CANCEL_WINDOW', 0),
        'rating_min' => 1,
        'rating_max' => 5,
        'reschedule_max_days' => 30,
        'delay_max_minutes' => 2880,
    ],

    // Proof-of-delivery photos are private objects served through short-lived
    // signed URLs; eight photos per delivery mirrors the operations flow.
    'pod' => [
        'disk' => env('ATUTU_DELIVERY_POD_DISK', 'local'),
        'prefix' => 'delivery-proofs',
        'url_ttl_seconds' => (int) env('ATUTU_DELIVERY_POD_URL_TTL', 900),
        'max_photos' => 8,
        'max_kb' => (int) env('ATUTU_DELIVERY_POD_MAX_KB', 5120),
        'mimes' => ['jpg', 'jpeg', 'png', 'webp', 'heic', 'heif'],
    ],

    'tracking' => [
        'points_limit' => 200,
        'ping_seconds' => (int) env('ATUTU_DELIVERY_PING_SECONDS', 15),
        'stale_after_seconds' => (int) env('ATUTU_DELIVERY_LOCATION_STALE', 300),
    ],

    // A driver ping that crosses into this radius of pickup, a stop or the
    // dropoff records a one-off geofence event for the sender.
    'geofence' => [
        'radius_m' => (int) env('ATUTU_DELIVERY_GEOFENCE_M', 300),
    ],

    // Pickup appointments are generated per active partner for the next week.
    'warehouse' => [
        'slot_capacity' => (int) env('ATUTU_DELIVERY_SLOT_CAPACITY', 10),
        'days_ahead' => (int) env('ATUTU_DELIVERY_SLOT_DAYS', 7),
        'windows' => [
            ['09:00', '12:00'],
            ['13:00', '16:00'],
            ['16:00', '19:00'],
        ],
    ],

    'limits' => [
        'max_stops' => (int) env('ATUTU_DELIVERY_MAX_STOPS', 5),
        'offline_actions' => 50,
        'offline_pings' => 100,
    ],

    /*
     * min_fee / max_fee are charged bounds applied after the courier rates
     * are combined. A value of 0 disables that side of the bound. Admins can
     * change these from Settings > Delivery.
     */
    'services' => [
        'same_day' => [
            'label' => 'Same day',
            'eta_hours' => 8,
            'multiplier' => 1.35,
            'min_fee' => (int) env('ATUTU_DELIVERY_SAME_DAY_MIN_FEE', 0),
            'max_fee' => (int) env('ATUTU_DELIVERY_SAME_DAY_MAX_FEE', 0),
        ],
        'standard' => [
            'label' => 'Standard',
            'eta_hours' => 36,
            'multiplier' => 1.0,
            'min_fee' => (int) env('ATUTU_DELIVERY_STANDARD_MIN_FEE', 5000),
            'max_fee' => (int) env('ATUTU_DELIVERY_STANDARD_MAX_FEE', 10000),
        ],
        'express' => [
            'label' => 'Express',
            'eta_hours' => 3,
            'multiplier' => 1.8,
            'min_fee' => (int) env('ATUTU_DELIVERY_EXPRESS_MIN_FEE', 0),
            'max_fee' => (int) env('ATUTU_DELIVERY_EXPRESS_MAX_FEE', 0),
        ],
    ],

    'parcel_types' => [
        ['key' => 'document', 'label' => 'Documents', 'icon' => 'receipt'],
        ['key' => 'parcel', 'label' => 'Parcel', 'icon' => 'bag'],
        ['key' => 'food', 'label' => 'Food & drinks', 'icon' => 'restaurant'],
        ['key' => 'fragile', 'label' => 'Fragile', 'icon' => 'shield'],
        ['key' => 'electronics', 'label' => 'Electronics', 'icon' => 'smartphone'],
    ],

    'sizes' => [
        'small' => ['label' => 'Small · under 30 cm', 'surcharge' => 0],
        'medium' => ['label' => 'Medium · 30–60 cm', 'surcharge' => 1500],
        'large' => ['label' => 'Large · over 60 cm', 'surcharge' => 3500],
    ],

    'payment_methods' => [
        ['key' => 'cash', 'label' => 'Cash on pickup'],
        ['key' => 'cod', 'label' => 'Cash on delivery'],
    ],
];
