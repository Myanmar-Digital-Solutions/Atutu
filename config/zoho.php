<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Zoho API integration
    |--------------------------------------------------------------------------
    |
    | Bridge to the Zoho Books API. The driver is chosen explicitly so a missing
    | credential fails loudly instead of silently doing nothing: `http` calls
    | Zoho, `log` records the calls it would have made, `disabled` refuses.
    |
    | Register a client at https://api-console.zoho.com and note which data
    | centre the account lives in — a token minted in one DC is refused by
    | another. The full set of OAuth rules this file assumes is written up in
    | docs/integration/zoho-api.md.
    |
    */

    'driver' => env('ZOHO_DRIVER', 'http'),

    // One of the domains in ZohoDataCenter::DATACENTERS: com, eu, in, com.au, jp, ca, com.cn, sa.
    'dc' => env('ZOHO_DC', 'com'),

    // Leave these empty to derive the hosts from `dc`; set them to override it.
    'accounts_base_url' => env('ZOHO_ACCOUNTS_BASE_URL'),
    'api_base_url' => env('ZOHO_API_BASE_URL'),

    'client_id' => env('ZOHO_CLIENT_ID'),

    'client_secret' => env('ZOHO_CLIENT_SECRET'),

    // Recovery path for a flushed token store, so a deploy does not mean re-consenting.
    'refresh_token' => env('ZOHO_REFRESH_TOKEN'),

    // Every Books call is scoped to one organisation.
    'organization_id' => env('ZOHO_ORGANIZATION_ID'),

    'timeout' => (int) env('ZOHO_TIMEOUT', 30),

    /*
    | Access tokens live an hour and Zoho allows only ten refreshes per refresh
    | token per ten minutes, so the token pair has to outlive one request. The
    | file store keeps it without a table; point this at a shared persistent
    | store once more than one node serves requests.
    */
    'token_store' => env('ZOHO_TOKEN_STORE', 'file'),

    // Null uses the application's default log channel. Tokens themselves are never logged.
    'log_channel' => env('ZOHO_LOG_CHANNEL'),

];
