<?php

return [
    'currency' => env('ATUTU_MINGALARPAR_CURRENCY', env('ATUTU_PRICE_CURRENCY', 'MMK')),

    /*
     * Signed QR codes are short lived so a screenshot cannot be reused for
     * the whole card year.
     */
    'qr_ttl' => (int) env('ATUTU_MINGALARPAR_QR_TTL', 300),

    'min_bill' => (int) env('ATUTU_MINGALARPAR_MIN_BILL', 1),

    'max_bill' => (int) env('ATUTU_MINGALARPAR_MAX_BILL', 100000000),

    /*
     * Usage windows are evaluated in the same local timezone used for
     * business opening hours so "today" and "this month" match store staff.
     */
    'timezone' => env('ATUTU_MINGALARPAR_TIMEZONE', env('ATUTU_BUSINESS_TIMEZONE', 'Asia/Yangon')),

    /*
     * Marketplace layer: merchants, offers, coupons and server-side savings.
     */
    'market' => [
        'enabled' => (bool) env('ATUTU_MINGALARPAR_MARKET_ENABLED', true),

        /*
         * Member-only offers normally need an active Mingalarpar card. When
         * enabled, an active Atutu membership subscription satisfies the same
         * gate so "Join membership" works across the marketplace.
         */
        'accept_atutu_membership' => (bool) env('ATUTU_MINGALARPAR_ACCEPT_ATUTU_MEMBERSHIP', true),

        // A coupon stays valid until this many days pass or the offer expires.
        'coupon_ttl_days' => (int) env('ATUTU_MINGALARPAR_COUPON_TTL_DAYS', 30),

        'max_offer_media' => (int) env('ATUTU_MINGALARPAR_MAX_OFFER_MEDIA', 8),

        'max_locations' => (int) env('ATUTU_MINGALARPAR_MAX_LOCATIONS', 20),

        'image_disk' => env('ATUTU_MINGALARPAR_IMAGE_DISK', 'local'),

        'image_url_ttl' => (int) env('ATUTU_MINGALARPAR_IMAGE_URL_TTL', 21600),
    ],
];
