<?php

return [
    /*
     * ISO-3166 alpha-2 country used when neither the request headers nor the
     * signed-in profile choose a market.
     */
    'default_country' => strtoupper((string) env('ATUTU_DEFAULT_COUNTRY', 'MM')),

    /*
     * Currency used until a market resolves (CLI commands, queue workers,
     * un-migrated databases). This is the wallet rail currency — ATT — and
     * stays ATT whatever market resolves; it is kept in sync with
     * atutu.wallet.currency at boot.
     */
    'base_currency' => strtoupper((string) env('ATUTU_CURRENCY', 'ATT')),

    'default_locale' => strtolower((string) env('ATUTU_DEFAULT_LOCALE', 'en')),

    'header_country' => 'X-Atutu-Country',

    'header_city' => 'X-Atutu-City',

    /*
     * City used when a request carries a country but no city.
     */
    'default_cities' => [
        'MM' => 'yangon',
        'TH' => 'bangkok',
        'SG' => 'singapore',
        'MY' => 'kuala-lumpur',
    ],

    /*
     * Every module price key. Once a market resolves, these are all set to the
     * market currency so a single deployment cannot mix currencies by accident.
     * Per-module env overrides remain the fallback for CLI work.
     *
     * The wallet rails (atutu.wallet, atutu.payments, atutu.bills) are
     * deliberately absent: the money the system holds stays ATT in every
     * market, while the prices a customer browses follow the market.
     */
    'currency_config_keys' => [
        'atutu.shop.currency',
        'atutu.lost_found.currency',
        'atutu.donations.currency',
        'atutu.memberships.currency',
        'atutu.jobs.currency',
        'atutu.jobs.teams.currency',
        'atutu.hire_me.currency',
        'atutu.learning.currency',
        'atutu.trades.currency',
        'atutu.marketplace.currency',
        'atutu.pointbid.currency',
        'atutu.business_accounts.currency',
        'atutu.suite.currency',
        'atutu.taxi.currency',
        'atutu.bookings.currency',
        'atutu.tickets.currency',
        'atutu.dining.currency',
        'atutu.cinema.currency',
        'atutu.tours.currency',
        'atutu.wellness.currency',
        'mingalarpar.currency',
        'delivery.currency',
        'market_prices.currency',
    ],

    'fx' => [
        // Fall back to the inverse stored pair when only one direction exists.
        'allow_inverse' => (bool) env('ATUTU_FX_ALLOW_INVERSE', true),
    ],
];
