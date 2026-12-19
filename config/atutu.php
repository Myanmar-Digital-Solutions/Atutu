<?php

return [
    /*
     * Country code applied to local address-book numbers that start with 0
     * (for example 09 123 456 789 -> +959123456789).
     */
    'default_country_code' => env('ATUTU_DEFAULT_COUNTRY_CODE', '95'),

    /*
     * Two currencies run through the platform. The wallet rails — balances,
     * top-ups, bill payments, fees charged from a wallet, the system ledger,
     * loyalty points and award votes — are always ATT, because that is money
     * the system itself holds. Prices a customer browses (a shop product, a
     * job salary, a bus fare) are quoted in the market price currency, the
     * Myanmar Kyat at home.
     *
     * The split is a labelling one: one ATT equals one Kyat, so no stored
     * amount is ever revalued and a Ks price settles against an ATT wallet at
     * face value.
     */
    'money' => [
        'wallet_currency' => env('ATUTU_CURRENCY', 'ATT'),
        'price_currency' => env('ATUTU_PRICE_CURRENCY', 'MMK'),
        /*
         * Codes the money formatters print with their symbol in front
         * (Ks 5,000). ATT is deliberately absent so wallet money keeps naming
         * the platform currency in full (5,000 ATT).
         */
        'symbols' => [
            'MMK' => 'Ks',
        ],
    ],

    'otp' => [
        'ttl' => (int) env('ATUTU_OTP_TTL', 300),
        'resend_cooldown' => (int) env('ATUTU_OTP_RESEND_COOLDOWN', 60),
        'max_attempts' => (int) env('ATUTU_OTP_MAX_ATTEMPTS', 5),
        /*
         * Login shortcut: when set, this code is always accepted for any phone
         * and no SMS is sent. Development only — production boot refuses to
         * start while it is set unless allow_fixed_code is explicitly enabled
         * for a controlled demo.
         */
        'fixed_code' => env('ATUTU_OTP_FIXED_CODE', '123456'),
        'allow_fixed_code' => (bool) env('ATUTU_ALLOW_FIXED_OTP', false),
        /*
         * Accepted in addition to the delivered code, for when the SMS/email
         * never arrives. Unlike fixed_code the real code is still generated
         * and sent. Development only — production boot refuses to start
         * while it is set.
         */
        'fallback_code' => env('ATUTU_OTP_FALLBACK_CODE', ''),
        'message' => env(
            'ATUTU_OTP_MESSAGE',
            'Your {app} verification code is {code}. It expires in {minutes} minutes.',
        ),
        /*
         * Email OTP login for existing accounts. Delivery uses the mail
         * driver configured for the app (MAIL_MAILER).
         */
        'email_login' => (bool) env('ATUTU_EMAIL_OTP_LOGIN', true),
    ],

    'security' => [
        /*
         * Reject plain HTTP requests in production. Leave disabled for local
         * development and only enable behind TLS termination with trusted
         * proxies configured through TRUSTED_PROXIES.
         */
        'force_https' => (bool) env('ATUTU_FORCE_HTTPS', env('APP_ENV') === 'production'),
        'registration_enabled' => (bool) env('ATUTU_REGISTRATION_ENABLED', true),
        'admin_login_attempts' => (int) env('ATUTU_ADMIN_LOGIN_ATTEMPTS', 5),

        /*
         * Password reset links for the admin and merchant portals. Tokens are
         * single-use, stored hashed, and rate limited per email address.
         */
        'password_reset_ttl' => (int) env('ATUTU_PASSWORD_RESET_TTL', 60),
        'password_reset_cooldown' => (int) env('ATUTU_PASSWORD_RESET_COOLDOWN', 60),
        'password_reset_attempts' => (int) env('ATUTU_PASSWORD_RESET_ATTEMPTS', 5),
    ],

    /*
     * Mobile session token lifetimes in minutes. Access tokens are short-lived
     * and exchanged through POST /auth/refresh using the refresh token issued
     * at login. Set the access TTL to 0 only for a controlled demo.
     */
    'auth' => [
        'access_token_ttl' => (int) env('ATUTU_ACCESS_TOKEN_TTL', env('SANCTUM_TOKEN_EXPIRATION', 720)),
        'refresh_token_ttl' => (int) env('ATUTU_REFRESH_TOKEN_TTL', 43200),
    ],

    'privacy' => [
        'default_message_privacy' => env('ATUTU_DEFAULT_MESSAGE_PRIVACY', 'everyone'),
        'default_call_privacy' => env('ATUTU_DEFAULT_CALL_PRIVACY', 'everyone'),
        'default_last_seen_visibility' => env('ATUTU_DEFAULT_LAST_SEEN', 'everyone'),
    ],

    /*
     * Key used to build deterministic blind indexes for encrypted user
     * fields. Falls back to APP_KEY. Never change this after encrypting
     * data, or existing phone/username/email lookups will stop matching.
     */
    'blind_index_key' => env('ATUTU_BLIND_INDEX_KEY', env('APP_KEY')),

    'calls' => [
        'enabled' => (bool) env('ATUTU_CALLS_ENABLED', true),
        'video_enabled' => (bool) env('ATUTU_CALL_VIDEO_ENABLED', true),
        'ringing_timeout' => (int) env('ATUTU_CALL_RINGING_TIMEOUT', 90),
        'max_duration_minutes' => (int) env('ATUTU_CALL_MAX_DURATION', 0),
        /*
         * Comma- or newline-separated so a TURN provider's UDP and TCP/TLS
         * listeners can be offered together; the browser picks whichever
         * transport survives the caller's firewall. Without TURN, peers behind
         * symmetric NAT (most mobile networks) never connect.
         */
        'stun_urls' => env('ATUTU_CALL_STUN_URLS', 'stun:stun.l.google.com:19302,stun:stun1.l.google.com:19302'),
        'turn_url' => env('ATUTU_CALL_TURN_URL'),
        'turn_username' => env('ATUTU_CALL_TURN_USERNAME'),
        'turn_password' => env('ATUTU_CALL_TURN_PASSWORD'),
        /*
         * The coturn `static-auth-secret` of the realm. When set, credentials are minted
         * per member with a short lifetime instead of this secret reaching a phone, so
         * `turn_username` / `turn_password` are only needed for a relay that cannot rotate.
         */
        'turn_secret' => env('ATUTU_CALL_TURN_SECRET'),
        'turn_ttl' => (int) env('ATUTU_CALL_TURN_TTL', 3600),
        'force_relay' => (bool) env('ATUTU_CALL_FORCE_RELAY', false),
        /*
         * Recording is somebody's voice, so it ships off and an operator has to say yes. The
         * numbers are bounds a capturing device must respect rather than limits this server can
         * enforce: the call is peer-to-peer, so no stream ever passes through here. `retention_days`
         * is the promise that outlives the switch — `calls:prune-recordings` deletes the audio when
         * it lapses and keeps the row, because erasing it would erase that anyone was recorded.
         * Admin > Calls writes this same key, and the client bootstrap reports it as
         * `recording_enabled`, so a panel cannot read as enabled while the API refuses it.
         */
        'recording' => [
            'enabled' => (bool) env('ATUTU_CALL_RECORDING', false),
            'retention_days' => (int) env('ATUTU_CALL_RECORDING_RETENTION_DAYS', 30),
            // The upload races a hang-up and a phone network, so the window is wider than the call.
            'upload_grace_minutes' => (int) env('ATUTU_CALL_RECORDING_UPLOAD_GRACE', 60),
            'max_mb' => (int) env('ATUTU_CALL_RECORDING_MAX_MB', 200),
            'disk' => env('ATUTU_CALL_RECORDING_DISK', 'local'),
        ],
    ],

    'realtime' => [
        /*
         * Public websocket origin (scheme + host + optional port) that clients
         * should connect to. When empty the API derives it from the request so
         * local development works without extra configuration.
         */
        'url' => env('REVERB_PUBLIC_URL', env('REALTIME_URL')),
        'key' => env('REVERB_APP_KEY'),
        'enabled' => env('BROADCAST_CONNECTION', 'null') === 'reverb',
    ],

    'avatars' => [
        'disk' => env('ATUTU_AVATAR_DISK', 'local'),
        'url_ttl' => (int) env('ATUTU_AVATAR_URL_TTL', 21600),
    ],

    'conversations' => [
        'message_max_length' => (int) env('ATUTU_MESSAGE_MAX_LENGTH', 4096),
        'media_max_kb' => (int) env('ATUTU_MEDIA_MAX_KB', 25600),
        'media_disk' => env('ATUTU_MEDIA_DISK', 'local'),
        'media_url_ttl' => (int) env('ATUTU_MEDIA_URL_TTL', 21600),
    ],

    'locations' => [
        'default_duration_minutes' => (int) env('ATUTU_LOCATION_DEFAULT_DURATION_MINUTES', 60),
        'max_duration_minutes' => (int) env('ATUTU_LOCATION_MAX_DURATION_MINUTES', 1440),
        'max_accuracy_m' => (int) env('ATUTU_LOCATION_MAX_ACCURACY_M', 10000),
        'max_audience' => (int) env('ATUTU_LOCATION_MAX_AUDIENCE', 50),
        'trail_limit' => (int) env('ATUTU_LOCATION_TRAIL_LIMIT', 50),
    ],

    'theme' => [
        'primary_color' => '#4f46e5',
        'accent_color' => '#7c3aed',
        'surface_color' => '#f4f5f8',
        'dark_mode' => 'system',
        'font_family' => 'Instrument Sans',
        'border_radius' => 14,
        'logo_url' => null,
        'favicon_url' => null,
        'sidebar_style' => 'dark',
        'login_background_url' => null,
    ],

    'website' => [
        'url' => env('APP_URL', 'http://localhost'),
    ],

    'api' => [
        'url' => rtrim((string) env('APP_URL', 'http://localhost'), '/').'/api',
    ],

    'devices' => [
        'event_batch_limit' => (int) env('ATUTU_DEVICE_EVENT_BATCH', 100),
        'location_batch_limit' => (int) env('ATUTU_DEVICE_LOCATION_BATCH', 50),
        'location_retention_days' => (int) env('ATUTU_DEVICE_LOCATION_RETENTION_DAYS', 90),
    ],

    /*
     * Destination alerts: a member asks to be reminded as they approach and
     * reach a stop. Taxi alerts are judged from the driver's trip pings; bus
     * and other alerts from the member's own device locations.
     */
    'trip_alerts' => [
        'enabled' => (bool) env('ATUTU_TRIP_ALERTS_ENABLED', true),
        'default_radius_m' => (int) env('ATUTU_TRIP_ALERT_RADIUS_M', 500),
        'default_lead_m' => (int) env('ATUTU_TRIP_ALERT_LEAD_M', 1500),
        'default_ttl_minutes' => (int) env('ATUTU_TRIP_ALERT_TTL_MINUTES', 240),
        'max_active' => (int) env('ATUTU_TRIP_ALERT_MAX_ACTIVE', 10),
        'auto_track' => (bool) env('ATUTU_TRIP_ALERT_AUTO_TRACK', true),
        'booking_grace_minutes' => (int) env('ATUTU_TRIP_ALERT_BOOKING_GRACE_MINUTES', 180),
    ],

    'payments' => [
        'driver' => env('ATUTU_PAYMENT_DRIVER', 'mock'),
        /*
         * The mock gateway settles payments locally. It must never be used in
         * production unless this flag is explicitly enabled for a controlled
         * demo environment.
         */
        'allow_mock' => (bool) env('ATUTU_ALLOW_MOCK_PAYMENTS', false),
        'currency' => env('ATUTU_CURRENCY', 'ATT'),
        'min_topup' => (int) env('ATUTU_WALLET_MIN_TOPUP', 1000),
        'max_topup' => (int) env('ATUTU_WALLET_MAX_TOPUP', 5000000),
        /*
         * Bank and mobile wallet top-ups are settled manually: the user sends
         * the money to one of these accounts, uploads the receipt and waits
         * for an administrator to approve it.
         */
        'receipt_disk' => env('ATUTU_RECEIPT_DISK', 'local'),
        'receive_accounts' => [
            [
                'type' => 'mobile_wallet',
                'provider' => env('ATUTU_RECEIVE_WALLET_PROVIDER', 'KBZPay'),
                'account_name' => env('ATUTU_RECEIVE_WALLET_NAME', 'Atutu Co., Ltd'),
                'account_number' => env('ATUTU_RECEIVE_WALLET_NUMBER', '09 000 000 000'),
                'note' => 'Transfer the exact amount, then upload the payment slip.',
            ],
            [
                'type' => 'bank',
                'provider' => env('ATUTU_RECEIVE_BANK_PROVIDER', 'KBZ Bank'),
                'account_name' => env('ATUTU_RECEIVE_BANK_NAME', 'Atutu Co., Ltd'),
                'account_number' => env('ATUTU_RECEIVE_BANK_NUMBER', '0000 0000 0000 0000'),
                'note' => 'Bank transfers may take a few minutes to appear.',
            ],
        ],
        /*
         * Hosted checkout providers redirect the buyer to the provider's page
         * and only settle after a signed server-to-server callback. Credentials
         * are supplied per environment; the driver refuses to start when any
         * required value is missing. Callback URLs must be public HTTPS on
         * port 443 with a CA-issued certificate.
         */
        'hosted' => [
            // Active hosted provider. Defaults to Wave; override per environment.
            'driver' => env('ATUTU_HOSTED_PAYMENT_DRIVER', 'wave'),
            'wave' => [
                'enabled' => (bool) env('ATUTU_WAVE_ENABLED', false),
                'base_url' => env('ATUTU_WAVE_BASE_URL', 'https://testpayments.wavemoney.io:8107'),
                // sandbox|live. When unset it is derived from base_url (a test
                // host means sandbox) so the API and UI can warn about test money.
                'mode' => env('ATUTU_WAVE_MODE'),
                'auth_url' => env('ATUTU_WAVE_AUTH_URL'),
                'merchant_id' => env('ATUTU_WAVE_MERCHANT_ID'),
                'secret' => env('ATUTU_WAVE_SECRET'),
                'merchant_name' => env('ATUTU_WAVE_MERCHANT_NAME', 'Atutu'),
                'frontend_result_url' => env('ATUTU_WAVE_FRONTEND_RESULT_URL'),
                'backend_result_url' => env('ATUTU_WAVE_BACKEND_RESULT_URL'),
                'time_to_live' => (int) env('ATUTU_WAVE_TTL', 600),
            ],
        ],
    ],

    'bills' => [
        'driver' => env('ATUTU_BILLER_DRIVER', 'mock'),
        'allow_mock' => (bool) env('ATUTU_BILLS_ALLOW_MOCK', false),
        'currency' => env('ATUTU_CURRENCY', 'ATT'),
        'min_amount' => (int) env('ATUTU_BILLS_MIN_AMOUNT', 500),
        'max_amount' => (int) env('ATUTU_BILLS_MAX_AMOUNT', 500000),
        'history_limit' => (int) env('ATUTU_BILLS_HISTORY_LIMIT', 20),
    ],

    'mini_apps' => [
        /*
         * Local timezone used to evaluate business opening hours for the
         * "open now" filter. Keep this aligned with the seeded areas.
         */
        'timezone' => env('ATUTU_BUSINESS_TIMEZONE', 'Asia/Yangon'),
    ],

    /*
     * The mini app platform: manifests describe each app, the capability broker
     * lets one app ask another to act, and the event bus lets apps publish facts.
     * Everything here is in-process Laravel — there are no side services.
     */
    'platform' => [
        // POST /mini-apps/{app}/intents budget per member and capability.
        'intent_per_minute' => (int) env('ATUTU_PLATFORM_INTENT_PER_MINUTE', 60),

        // How long a duplicate idempotency key is held while it executes.
        'lock_seconds' => (int) env('ATUTU_PLATFORM_LOCK_SECONDS', 30),

        // Store the duplicate-call lock lives in. `file` cannot lock a key whose
        // hashed subdirectory has not been written yet, so money calls default to
        // the database cache tables instead of the app's general cache store.
        'lock_store' => env('ATUTU_PLATFORM_LOCK_STORE', 'database'),

        // Rows kept per catalogue when one term fans out across mini apps.
        'search_per_app' => (int) env('ATUTU_PLATFORM_SEARCH_PER_APP', 5),

        // Write a mini_app_event_logs row for every cross-app delivery.
        'log_events' => (bool) env('ATUTU_PLATFORM_LOG_EVENTS', true),

        // Cross-app calls that move money, checked against the manifest's
        // `financial` flag before the broker will run them.
        'financial_capabilities' => [
            'wallet.charge',
            'wallet.refund',
            'wallet.pay_code',
            'rewards.award',
            'rewards.redeem',
        ],

        /*
         * Bundle delivery: the pieces that let a mini app arrive after the app
         * was installed. A release is signed with Ed25519 and the verifying half
         * ships inside the app, so a mirrored or rewritten artifact is refused.
         */

        // Private disk holding the zips, served only through expiring links.
        'bundle_disk' => env('ATUTU_BUNDLE_DISK', 'miniapps'),

        // 32-byte seed, as hex, or `@/full/path/to/file` to keep it out of env.
        'release_signing_seed' => env('ATUTU_BUNDLE_SIGNING_SEED', ''),

        // key_id => base64 public key. Additive so old releases verify after a rotation.
        'release_verify_keys' => array_filter([
            'default' => env('ATUTU_BUNDLE_VERIFY_KEY', ''),
        ]),

        // Lifetime of the signed download link handed to a phone.
        'bundle_url_ttl' => (int) env('ATUTU_BUNDLE_URL_TTL', 600),

        // Caps a bundle may not exceed, checked before anything is packed.
        'bundle_max_bytes' => (int) env('ATUTU_BUNDLE_MAX_BYTES', 8_000_000),
        'bundle_max_file_bytes' => (int) env('ATUTU_BUNDLE_MAX_FILE_BYTES', 2_000_000),
        'bundle_max_files' => (int) env('ATUTU_BUNDLE_MAX_FILES', 400),

        // Development only: publishing without a key means a phone cannot verify
        // the bytes, so nothing but a local build should ever see such a release.
        'allow_unsigned_bundles' => (bool) env('ATUTU_BUNDLE_ALLOW_UNSIGNED', false),

        // Offer releases for apps that are not launcher tiles, such as a bundle
        // another app opens as a screen. Off means a hidden app cannot be shipped.
        'release_hidden_apps' => (bool) env('ATUTU_PLATFORM_RELEASE_HIDDEN', false),
    ],

    'shop' => [
        'currency' => env('ATUTU_SHOP_CURRENCY', env('ATUTU_PRICE_CURRENCY', 'MMK')),
        'store_name' => env('ATUTU_SHOP_NAME', 'ATUTU'),
        'shipping_fee' => (int) env('ATUTU_SHOP_SHIPPING_FEE', 0),
        /*
         * Checkout delivery fees are clamped into this range after seller
         * rates and the platform default are resolved. 0 disables a bound.
         * Admins can change these from Settings > Shop.
         */
        'delivery_fee_min' => (int) env('ATUTU_SHOP_DELIVERY_FEE_MIN', 0),
        'delivery_fee_max' => (int) env('ATUTU_SHOP_DELIVERY_FEE_MAX', 0),
        'max_quantity' => (int) env('ATUTU_SHOP_MAX_QUANTITY', 99),
        /*
         * Percentage of each seller sale kept by the platform. Admins can
         * override this at runtime from Settings > Shop. Individual shops may
         * still carry an explicit commission override.
         */
        'platform_fee_percent' => (int) env(
            'ATUTU_PLATFORM_FEE_PERCENT',
            env('ATUTU_VENDOR_COMMISSION_RATE', 10),
        ),
        /*
         * One-time seller registration fee, charged from the Atutu wallet when
         * an application is submitted. A paid application never expires.
         */
        'registration_fee' => (int) env('ATUTU_SELLER_REGISTRATION_FEE', 30000),
        /*
         * Seller NRC images are identity documents, so they are stored on the
         * private disk and only served to the owner and admins.
         */
        'nrc_disk' => env('ATUTU_SELLER_NRC_DISK', 'local'),
        'nrc_url_ttl' => (int) env('ATUTU_SELLER_NRC_URL_TTL', 900),
        /*
         * Shop logos are public branding, unlike avatars, so they live on the
         * public disk by default.
         */
        'logo_disk' => env('ATUTU_SHOP_LOGO_DISK', 'public'),
        /*
         * Product cover images are public like shop logos.
         */
        'image_disk' => env('ATUTU_SHOP_IMAGE_DISK', 'public'),
        /*
         * Paid digital goods (MP3 tracks, PDF/EPUB books) are private files.
         * Buyers receive short-lived signed URLs after an entitlement check.
         */
        'digital_disk' => env('ATUTU_SHOP_DIGITAL_DISK', 'local'),
        'digital_url_ttl' => (int) env('ATUTU_SHOP_DIGITAL_URL_TTL', 3600),
        'digital_max_kb' => (int) env('ATUTU_SHOP_DIGITAL_MAX_KB', 102400),
        /*
         * Unpaid orders reserve stock until this window closes. A scheduled
         * command cancels expired orders so abandoned checkouts cannot hold
         * inventory forever.
         */
        'payment_window_minutes' => (int) env('ATUTU_SHOP_PAYMENT_WINDOW_MINUTES', 60),
        /*
         * When enabled, new reviews wait for admin approval before they count
         * toward a product's rating. Existing reviews stay approved.
         */
        'review_moderation' => (bool) env('ATUTU_SHOP_REVIEW_MODERATION', false),
        /*
         * Buyers may request a return this many days after payment. Set to 0
         * to allow returns for any paid order.
         */
        'return_window_days' => (int) env('ATUTU_SHOP_RETURN_WINDOW_DAYS', 7),
        /*
         * Products at or below this quantity are flagged as low stock in the
         * seller inventory screen.
         */
        'low_stock_threshold' => (int) env('ATUTU_SHOP_LOW_STOCK_THRESHOLD', 5),
        /*
         * Resellers are members who sell a shop's product for a cut. The cut is
         * taken from the vendor's own share, never from the platform fee or the
         * buyer's total, so `max_bps` plus the shop's commission must stay under
         * 10000 for the shop to earn anything. A held commission (past the
         * monthly cap) waits in the admin queue instead of being paid.
         */
        'reseller' => [
            'enabled' => (bool) env('ATUTU_RESELLER_ENABLED', true),
            'default_bps' => (int) env('ATUTU_RESELLER_COMMISSION_BPS', 1000),
            'min_bps' => (int) env('ATUTU_RESELLER_MIN_BPS', 200),
            'max_bps' => (int) env('ATUTU_RESELLER_MAX_BPS', 4000),
            'monthly_cap' => (int) env('ATUTU_RESELLER_MONTHLY_CAP', 250000),
            'require_approval' => (bool) env('ATUTU_RESELLER_REQUIRE_APPROVAL', true),
            'share_url' => env('ATUTU_RESELLER_SHARE_URL', '{app_url}/web/?resell={token}'),
        ],
    ],

    /*
     * Atutu Music: creator onboarding, previews, fan tips and play royalties.
     * Royalty accruals are paid from the platform revenue ledger account, so
     * they stay balanced and stop paying once that account is exhausted.
     */
    'music' => [
        'artist_registration_fee' => (int) env('ATUTU_ARTIST_REGISTRATION_FEE', 0),
        'artist_auto_approve' => (bool) env('ATUTU_ARTIST_AUTO_APPROVE', true),
        'artist_nrc_required' => (bool) env('ATUTU_ARTIST_NRC_REQUIRED', false),
        'artist_track_limit' => (int) env('ATUTU_MUSIC_ARTIST_TRACK_LIMIT', 100),
        'preview_max_kb' => (int) env('ATUTU_MUSIC_PREVIEW_MAX_KB', 10240),
        'tip_min_amount' => (int) env('ATUTU_MUSIC_TIP_MIN', 500),
        'tip_max_amount' => (int) env('ATUTU_MUSIC_TIP_MAX', 500000),
        'tip_fee_percent' => (int) env('ATUTU_MUSIC_TIP_FEE_PERCENT', 5),
        'royalty_per_play' => (int) env('ATUTU_MUSIC_ROYALTY_PER_PLAY', 5),
        'royalty_daily_cap' => (int) env('ATUTU_MUSIC_ROYALTY_DAILY_CAP', 10000),
    ],

    'loyalty' => [
        /*
         * 1 point is worth this many ATT when redeemed. Points are earned at
         * one point per `earn_amount` spent, multiplied by the member tier.
         */
        'point_value' => (int) env('ATUTU_LOYALTY_POINT_VALUE', 1),
        'earn_amount' => (int) env('ATUTU_LOYALTY_EARN_AMOUNT', 1000),
        'points_per_amount' => (int) env('ATUTU_LOYALTY_POINTS_PER_AMOUNT', 1),
        'max_redeem_percent' => (int) env('ATUTU_LOYALTY_MAX_REDEEM_PERCENT', 50),
        'history_limit' => 30,
        /*
         * Reward tiers are based on lifetime in-app spend in the shop currency.
         * The multiplier applies to points earned from every supported source.
         */
        'tiers' => [
            ['key' => 'bronze', 'name' => 'Bronze', 'min_spend' => 0, 'multiplier' => 1.0],
            ['key' => 'silver', 'name' => 'Silver', 'min_spend' => 100000, 'multiplier' => 1.1],
            ['key' => 'gold', 'name' => 'Gold', 'min_spend' => 500000, 'multiplier' => 1.25],
            ['key' => 'platinum', 'name' => 'Platinum', 'min_spend' => 2000000, 'multiplier' => 1.5],
        ],
        /*
         * Every completed service pays points through the same ledger. Rates
         * inherit `earn_amount` / `points_per_amount` above; override them per
         * source to reward a service differently, or set `enabled` to false to
         * stop points for that source without touching code.
         */
        'sources' => [
            'order' => ['label' => 'Shop, restaurants, music & books'],
            'donation' => ['label' => 'Donations'],
            'membership' => ['label' => 'Membership purchases'],
            'membership_renewal' => ['label' => 'Membership renewals'],
            'wallet_transfer' => ['label' => 'Wallet transfers'],
            'wallet_payment' => ['label' => 'QR payments'],
            'taxi_ride' => ['label' => 'Taxi rides'],
            'bill_payment' => ['label' => 'Mobile & bill payments'],
            'delivery' => ['label' => 'Delivery & logistics'],
            'trade_order' => ['label' => 'Trade orders'],
            'marketplace_sale' => ['label' => 'Marketplace purchases'],
            'ad_campaign' => ['label' => 'Advertising'],
            'course_enrollment' => ['label' => 'Learning courses'],
            'hire_invoice' => ['label' => 'HireMe bookings'],
            'found_lost_return' => [
                'label' => 'Returning lost items',
                'points_per_amount' => 0,
            ],
            'cinema_tickets' => ['label' => 'Cinema tickets'],
            'mindfulness_contribution' => [
                'label' => 'Mindfulness contributions',
                'points_per_amount' => 0,
            ],
            'games_score' => [
                'label' => 'Verified game scores',
                'points_per_amount' => 0,
            ],
            'reward_earn' => ['label' => 'City Rewards stores'],
            'reward_offset' => ['label' => 'Points offset as City Cash', 'points_per_amount' => 0],
            'reward_gift' => ['label' => 'City Gift', 'points_per_amount' => 0],
            'reward_topup' => ['label' => 'Mobile top-up', 'points_per_amount' => 0],
        ],
    ],

    /*
     * City Rewards: the shopping loyalty programme. City Points are the primary
     * balance and expire at the end of the equivalent month one year after they
     * were earned. City Cash is the MMK balance points become when they are
     * redeemed as a cash equivalent, and it is what buys City Gift, mobile
     * top-ups and one-time vouchers at the listed merchants.
     */
    'rewards' => [
        'currency' => env('ATUTU_REWARDS_CURRENCY', 'MMK'),
        /*
         * Kyat of City Cash one point is worth when points are redeemed as a cash
         * equivalent. Deliberately separate from `loyalty.point_value`, which is
         * denominated in ATT and belongs to the wallet.
         */
        'city_cash_per_point' => (int) env('ATUTU_REWARDS_CITY_CASH_PER_POINT', 1),
        'min_convert_points' => (int) env('ATUTU_REWARDS_MIN_CONVERT_POINTS', 100),
        'telco_max_amount' => (int) env('ATUTU_REWARDS_TELCO_MAX_AMOUNT', 100000),
        'expiry_warn_days' => (int) env('ATUTU_REWARDS_EXPIRY_WARN_DAYS', 30),
        'card_digits' => (int) env('ATUTU_REWARDS_CARD_DIGITS', 12),
        'outlet_page_size' => (int) env('ATUTU_REWARDS_OUTLET_PAGE_SIZE', 50),
        'voucher_ttl_days' => (int) env('ATUTU_REWARDS_VOUCHER_TTL_DAYS', 90),
    ],

    /*
     * Lost & found board. A reward is escrowed from the payer's wallet at
     * posting (lost item) or at claim acceptance (found item), and is only
     * released after the payer confirms the handover with the one-time code.
     * Unused funds are refunded automatically on cancel or expiry.
     */
    'lost_found' => [
        'enabled' => (bool) env('ATUTU_LOST_FOUND_ENABLED', true),
        'currency' => env('ATUTU_PRICE_CURRENCY', 'MMK'),
        'reward_min' => (int) env('ATUTU_LOST_FOUND_REWARD_MIN', 100),
        'reward_max' => (int) env('ATUTU_LOST_FOUND_REWARD_MAX', 5000000),
        'max_open_posts' => (int) env('ATUTU_LOST_FOUND_MAX_OPEN_POSTS', 20),
        'post_ttl_days' => (int) env('ATUTU_LOST_FOUND_POST_TTL_DAYS', 30),
        'handover_days' => (int) env('ATUTU_LOST_FOUND_HANDOVER_DAYS', 3),
        'photo_disk' => env('ATUTU_LOST_FOUND_PHOTO_DISK', 'public'),
        'photo_max_kb' => (int) env('ATUTU_LOST_FOUND_PHOTO_MAX_KB', 4096),
        'points' => [
            /*
             * The finder earns a fixed bonus plus a small amount per 1,000
             * of the transferred reward. Set both to 0 to disable points.
             */
            'finder_return' => (int) env('ATUTU_LOST_FOUND_POINTS_FINDER', 50),
            'per_1000_reward' => (int) env('ATUTU_LOST_FOUND_POINTS_PER_1000', 1),
        ],
    ],

    /*
     * Legal practice. A client opens a matter with a lawyer and the retainer is
     * escrowed from the client's wallet at opening. It is released to the lawyer
     * when the matter reaches a final status, and refunded if it is withdrawn.
     */
    'legal' => [
        'enabled' => (bool) env('ATUTU_LEGAL_ENABLED', true),
        'currency' => env('ATUTU_PRICE_CURRENCY', 'MMK'),
        'fee_min' => (int) env('ATUTU_LEGAL_FEE_MIN', 1000),
        'fee_max' => (int) env('ATUTU_LEGAL_FEE_MAX', 10000000),
        'max_open_matters' => (int) env('ATUTU_LEGAL_MAX_OPEN_MATTERS', 40),
    ],

    /*
     * Document scanner. Scans are identity documents and contracts, so the disk is
     * private and every link is signed and short-lived; the numbers below are the
     * ceilings a free member lives inside, and premium_rank is the standing that lifts
     * them. Nothing here prices anything — a deployment that wants to charge for OCR
     * should do it through a membership plan, not a per-call amount invented here.
     */
    'docscan' => [
        'enabled' => (bool) env('ATUTU_DOCSCAN_ENABLED', true),
        'disk' => env('ATUTU_DOCSCAN_DISK', 'local'),
        'max_pages' => (int) env('ATUTU_DOCSCAN_MAX_PAGES', 20),
        'max_upload_bytes' => (int) env('ATUTU_DOCSCAN_MAX_UPLOAD', 12 * 1024 * 1024),
        'max_edge' => (int) env('ATUTU_DOCSCAN_MAX_EDGE', 1600),
        'binarise_max_edge' => (int) env('ATUTU_DOCSCAN_BINARISE_EDGE', 1200),
        // Marks kept per page. Ink paths are point lists, so a cap is the only thing between
        // a scribble and a megabyte of JSON in a row the library list reads.
        'max_annotations_per_page' => (int) env('ATUTU_DOCSCAN_MAX_ANNOTATIONS', 60),
        'jpeg_quality' => (int) env('ATUTU_DOCSCAN_JPEG_QUALITY', 82),

        'ocr_enabled' => (bool) env('ATUTU_DOCSCAN_OCR', true),
        'ocr_lang' => env('ATUTU_DOCSCAN_OCR_LANG', 'my+en'),
        // Long-edge the AI is shown. Vision providers bill and degrade by area, and a
        // 12-megapixel page buys no accuracy over this for printed text.
        'ocr_max_edge' => (int) env('ATUTU_DOCSCAN_OCR_MAX_EDGE', 1400),
        'ocr_minutes' => (int) env('ATUTU_DOCSCAN_OCR_MINUTES', 10),

        // Membership rank that unlocks the premium half of the feature set. 0 disables
        // the gate entirely, which is what a deployment without plans should see.
        'premium_rank' => (int) env('ATUTU_DOCSCAN_PREMIUM_RANK', 1),
        'free' => [
            'documents' => (int) env('ATUTU_DOCSCAN_FREE_DOCUMENTS', 50),
            'storage_mb' => (int) env('ATUTU_DOCSCAN_FREE_STORAGE_MB', 200),
            'pages_per_document' => (int) env('ATUTU_DOCSCAN_FREE_PAGES', 20),
            'collaborators_per_document' => (int) env('ATUTU_DOCSCAN_FREE_COLLABORATORS', 3),
            'share_links_per_document' => (int) env('ATUTU_DOCSCAN_FREE_SHARES', 2),
            'ocr_pages_per_day' => (int) env('ATUTU_DOCSCAN_FREE_OCR_PAGES', 3),
            'passcode' => false,
            'watermark_free' => false,
            'batch_export' => false,
        ],
        'premium' => [
            'documents' => 0,
            'storage_mb' => (int) env('ATUTU_DOCSCAN_PREMIUM_STORAGE_MB', 5120),
            'pages_per_document' => 60,
            'collaborators_per_document' => 40,
            'share_links_per_document' => 10,
            'ocr_pages_per_day' => 200,
            'passcode' => true,
            'watermark_free' => true,
            'batch_export' => true,
        ],

        'share' => [
            'default_days' => (int) env('ATUTU_DOCSCAN_SHARE_DAYS', 14),
            'max_days' => (int) env('ATUTU_DOCSCAN_SHARE_MAX_DAYS', 180),
            'token_bytes' => 18,
            'max_password_attempts' => 5,
            'lockout_minutes' => 15,
            // An operator's own viewer page, e.g. https://atutu.example/scan. Left empty the
            // link is the API door itself, which a browser renders and the app opens.
            'link_base' => env('ATUTU_DOCSCAN_LINK_BASE', ''),
        ],

        'export' => [
            'ttl_minutes' => (int) env('ATUTU_DOCSCAN_EXPORT_TTL', 24 * 60),
            'keep_days' => (int) env('ATUTU_DOCSCAN_EXPORT_KEEP_DAYS', 7),
            'page_timeout_seconds' => (int) env('ATUTU_DOCSCAN_EXPORT_TIMEOUT', 20),
            // How many scans one bulk download may gather, so one request cannot ask the
            // server to assemble a member's whole library.
            'batch_max' => (int) env('ATUTU_DOCSCAN_BATCH_MAX', 25),
        ],

        'passcode' => [
            'length' => 6,
            'max_attempts' => 5,
            'lockout_minutes' => 10,
            // How long one typing of the code keeps the pages readable for that member on
            // that session, so reading a ten-page contract does not ask ten times.
            'unlock_minutes' => (int) env('ATUTU_DOCSCAN_UNLOCK_MINUTES', 10),
        ],
    ],

    /*
     * The paid cloud locker. A member keeps 1 GB free and buys the rest by the
     * gigabyte, per month, from the wallet — the same rails every other paid
     * platform product uses.
     *
     * Nothing here decides where the bytes physically live: `disk` is a
     * filesystems.php name, so the local private disk and an object bucket are one
     * environment change apart. What the numbers below do decide is what a member
     * is charged, how much they may hold, and what happens when they hold more
     * than they are paying for.
     *
     * `yearly_discount_pct` defaults to zero on purpose. A discount is a commercial
     * decision, not a constant to guess at; twelve monthly rates is the honest
     * yearly price until an operator says otherwise.
     */
    'cloud' => [
        'enabled' => (bool) env('ATUTU_CLOUD_ENABLED', true),
        'disk' => env('ATUTU_CLOUD_DISK', config('atutu.uploads.disk', 'local')),
        'prefix' => env('ATUTU_CLOUD_PREFIX', 'cloud'),
        'currency' => env('ATUTU_CLOUD_CURRENCY', env('ATUTU_CURRENCY', 'ATT')),
        'url_minutes' => (int) env('ATUTU_CLOUD_URL_MINUTES', 20),

        'free_gb' => (int) env('ATUTU_CLOUD_FREE_GB', 1),
        'price_per_gb_monthly' => (int) env('ATUTU_CLOUD_GB_MONTHLY', 6000),
        'yearly_discount_pct' => max(0, min(90, (int) env('ATUTU_CLOUD_YEARLY_DISCOUNT_PCT', 0))),
        'min_gb' => max(1, (int) env('ATUTU_CLOUD_MIN_GB', 1)),
        'max_gb' => max(1, (int) env('ATUTU_CLOUD_MAX_GB', 100)),

        // One upload, one file. The allowance is the real ceiling; these bound a
        // single request so a large save cannot outlive the web server's own limits.
        'max_file_bytes' => (int) env('ATUTU_CLOUD_MAX_FILE_BYTES', 256 * 1024 * 1024),
        'max_files' => (int) env('ATUTU_CLOUD_MAX_FILES', 20000),
        'page_limit' => max(1, min(100, (int) env('ATUTU_CLOUD_PAGE_LIMIT', 30))),

        'billing' => [
            'auto_renew_default' => (bool) env('ATUTU_CLOUD_AUTO_RENEW', true),
            'period_days' => (int) env('ATUTU_CLOUD_PERIOD_DAYS', 30),
            'yearly_period_days' => (int) env('ATUTU_CLOUD_YEARLY_PERIOD_DAYS', 365),
            'renewal_ahead_days' => (int) env('ATUTU_CLOUD_RENEWAL_AHEAD_DAYS', 3),
            'grace_days' => (int) env('ATUTU_CLOUD_RENEWAL_GRACE_DAYS', 3),
            'max_renewal_failures' => (int) env('ATUTU_CLOUD_MAX_RENEWAL_FAILURES', 3),
            'expiry_reminder_days' => [7, 3, 1],
        ],

        /*
         * What happens when a member is holding more than their allowance, which
         * arrives either by an expired window or by an admin lowering the free tier:
         *
         *   lock  — writes are blocked, every byte stays readable. Nothing is lost,
         *           and the disk bill keeps growing.
         *   grace — lock now, and after grace_days apply the trim policy. The member
         *           gets told before anything is taken.
         *   trim  — bytes above the allowance are purged on the next pass.
         *
         * Favourites are never trim candidates while protect_favorites is on, which
         * is the difference between a policy and a data-loss incident.
         */
        'over_quota' => [
            'policy' => env('ATUTU_CLOUD_OVER_QUOTA', 'grace'),
            'grace_days' => (int) env('ATUTU_CLOUD_OVER_QUOTA_GRACE_DAYS', 30),
            'trim_order' => env('ATUTU_CLOUD_TRIM_ORDER', 'oldest'),
            'protect_favorites' => (bool) env('ATUTU_CLOUD_PROTECT_FAVORITES', true),
            'batch' => (int) env('ATUTU_CLOUD_ENFORCE_BATCH', 200),
        ],

        // A trashed file still occupies rent until this window closes, the same way
        // a phone's recently-deleted folder does.
        'trash_days' => (int) env('ATUTU_CLOUD_TRASH_DAYS', 30),

        /*
         * Which of the app's own byte stores are counted against the allowance.
         * The locker is always counted. Every other source is a switch, and they
         * start off: members who have been chatting since launch would otherwise be
         * told on their first visit that they are already out of space, and their
         * message history is not something they chose to buy a locker for.
         *
         * Switching one on is a disclosure, not a silent re-reading — the storage
         * screen labels every source it counts and every source it excludes, so a
         * member can see what a figure is made of before they pay against it.
         */
        'meter' => [
            'docscan' => (bool) env('ATUTU_CLOUD_METER_DOCSCAN', false),
            'grabit' => (bool) env('ATUTU_CLOUD_METER_GRABIT', false),
            'chat' => (bool) env('ATUTU_CLOUD_METER_CHAT', false),
            'moments' => (bool) env('ATUTU_CLOUD_METER_MOMENTS', false),
            'voice' => (bool) env('ATUTU_CLOUD_METER_VOICE', false),
            'cache_ttl' => (int) env('ATUTU_CLOUD_METER_TTL', 300),
        ],
    ],

    'donations' => [
        'min_amount' => (int) env('ATUTU_DONATION_MIN', 500),
        'max_amount' => (int) env('ATUTU_DONATION_MAX', 5000000),
        'currency' => env('ATUTU_PRICE_CURRENCY', 'MMK'),
        'list_limit' => (int) env('ATUTU_DONATION_LIST_LIMIT', 100),
        'updates_limit' => 20,
        'leaderboard_limit' => 10,
        'receipt_prefix' => env('ATUTU_DONATION_RECEIPT_PREFIX', 'DON'),
        'thank_you_notifications' => (bool) env('ATUTU_DONATION_THANKS', true),
        'milestone_notifications' => (bool) env('ATUTU_DONATION_MILESTONES', true),
        'milestones' => [50, 100],
        'recurring' => [
            'enabled' => (bool) env('ATUTU_DONATION_RECURRING', true),
            'frequencies' => ['weekly', 'monthly'],
            'min_amount' => (int) env('ATUTU_DONATION_RECURRING_MIN', 500),
            'max_amount' => (int) env('ATUTU_DONATION_RECURRING_MAX', 5000000),
            'max_active_plans' => (int) env('ATUTU_DONATION_RECURRING_MAX_PLANS', 5),
            'max_failures' => (int) env('ATUTU_DONATION_RECURRING_MAX_FAILURES', 3),
            'batch' => (int) env('ATUTU_DONATION_RECURRING_BATCH', 200),
        ],
    ],

    'memberships' => [
        'currency' => env('ATUTU_MEMBERSHIPS_CURRENCY', env('ATUTU_PRICE_CURRENCY', 'MMK')),
        'auto_renew_default' => (bool) env('ATUTU_MEMBERSHIP_AUTO_RENEW', true),
        'proration_enabled' => (bool) env('ATUTU_MEMBERSHIP_PRORATION', true),
        'renewal_ahead_days' => (int) env('ATUTU_MEMBERSHIP_RENEWAL_AHEAD_DAYS', 3),
        'grace_days' => (int) env('ATUTU_MEMBERSHIP_GRACE_DAYS', 3),
        'max_renewal_failures' => (int) env('ATUTU_MEMBERSHIP_MAX_RENEWAL_FAILURES', 3),
        'expiry_reminder_days' => [7, 3, 1],
    ],

    'jobs' => [
        'currency' => env('ATUTU_PRICE_CURRENCY', 'MMK'),
        /*
         * Employers pay this fee from their Atutu wallet for every job
         * posting. The fee is charged once per post and is not refundable.
         */
        'posting_fee' => (int) env('ATUTU_JOB_POSTING_FEE', 10000),
        'posting_days' => (int) env('ATUTU_JOB_POSTING_DAYS', 30),
        'max_posting_days' => (int) env('ATUTU_JOB_MAX_POSTING_DAYS', 90),
        'list_limit' => (int) env('ATUTU_JOB_LIST_LIMIT', 100),
        /*
         * Owners may renew an (expired) posting, repost a copy, or buy a
         * featured boost. Each is charged from the employer wallet.
         */
        'renew_fee' => (int) env('ATUTU_JOB_RENEW_FEE', 5000),
        'featured_fee' => (int) env('ATUTU_JOB_FEATURED_FEE', 15000),
        'featured_days' => (int) env('ATUTU_JOB_FEATURED_DAYS', 14),
        'expiry_reminder_days' => (int) env('ATUTU_JOB_EXPIRY_REMINDER_DAYS', 3),
        'alert_limit' => (int) env('ATUTU_JOB_ALERT_LIMIT', 200),
        /*
         * Sharing a posting can pay a referral reward once the applicant is
         * hired. Rewards are platform-funded and capped per user per month;
         * team shares split the reward between the sharer and the hired
         * member so a crew earns together.
         */
        'referral' => [
            'enabled' => (bool) env('ATUTU_JOB_REFERRAL_ENABLED', true),
            'reward_amount' => (int) env('ATUTU_JOB_REFERRAL_REWARD', 5000),
            'monthly_cap' => (int) env('ATUTU_JOB_REFERRAL_MONTHLY_CAP', 50000),
            'team_applicant_bps' => (int) env('ATUTU_JOB_REFERRAL_TEAM_BPS', 4000),
            'share_url' => env('ATUTU_JOB_SHARE_URL', '{app_url}/j/{token}'),
        ],
        /*
         * Crews are the "work together" layer: a public crew profile, crew
         * applications and HireMe! bids, and a settlement split into member
         * wallets. payout_enabled is the kill switch for the money leg; when
         * it is off a crew can still apply but settlement stays with the lead.
         */
        'teams' => [
            'max_members' => (int) env('ATUTU_JOB_TEAM_MAX_MEMBERS', 50),
            'max_payout_members' => (int) env('ATUTU_JOB_TEAM_MAX_PAYOUT_MEMBERS', 25),
            'list_limit' => (int) env('ATUTU_JOB_TEAM_LIST_LIMIT', 24),
            'invite_ttl_days' => (int) env('ATUTU_JOB_TEAM_INVITE_TTL_DAYS', 0),
            'payout_enabled' => (bool) env('ATUTU_JOB_TEAM_PAYOUT_ENABLED', true),
            'currency' => env('ATUTU_JOB_TEAM_CURRENCY', env('ATUTU_PRICE_CURRENCY', 'MMK')),
        ],
        /*
         * The micro-gig board is day labour, not recruitment: a stated wage, a
         * date, whoever turns up. Wages are paid from the Atutu wallet, so the
         * limits are in wallet units. The poster funds the whole wage bill into
         * escrow up front, which is why a job can only run up to max_days_ahead
         * and pay up to max_wage per slot.
         *
         * auto_release_days is the worker's protection: if the poster goes quiet
         * after the work is marked done, the hold pays out on its own.
         */
        'gigs' => [
            'enabled' => (bool) env('ATUTU_GIGS_ENABLED', true),
            'require_approval' => (bool) env('ATUTU_GIGS_REQUIRE_APPROVAL', false),
            'max_slots' => (int) env('ATUTU_GIGS_MAX_SLOTS', 5),
            'min_wage' => (int) env('ATUTU_GIGS_MIN_WAGE', 500),
            'max_wage' => (int) env('ATUTU_GIGS_MAX_WAGE', 250000),
            'max_days_ahead' => (int) env('ATUTU_GIGS_MAX_DAYS_AHEAD', 30),
            'list_limit' => (int) env('ATUTU_GIGS_LIST_LIMIT', 25),
            'auto_release_days' => (int) env('ATUTU_GIGS_AUTO_RELEASE_DAYS', 3),
            'expire_after_days' => (int) env('ATUTU_GIGS_EXPIRE_AFTER_DAYS', 7),
        ],
        /*
         * Company pages mirror LinkedIn: an employer entity with branding that
         * members can follow, so a posting shows a real company instead of a
         * typed-in name. Logos are public marketing images; follows can opt out
         * of the "new job at a company you follow" notification.
         */
        'companies' => [
            'media_disk' => env('ATUTU_JOB_COMPANY_DISK', 'public'),
            'media_url_ttl' => (int) env('ATUTU_JOB_COMPANY_URL_TTL', 21600),
            'max_specialties' => (int) env('ATUTU_JOB_COMPANY_MAX_SPECIALTIES', 8),
            'notify_followers' => (bool) env('ATUTU_JOB_COMPANY_NOTIFY_FOLLOWERS', true),
            'list_limit' => (int) env('ATUTU_JOB_COMPANY_LIST_LIMIT', 100),
        ],
        /*
         * Easy apply sends the member's Atutu profile (and resume) instead of a
         * cover letter. Employers may attach up to max_questions screening
         * questions to a posting; answers are stored with the application.
         */
        'easy_apply' => [
            'enabled' => (bool) env('ATUTU_JOB_EASY_APPLY', true),
            'resume_disk' => env('ATUTU_JOB_RESUME_DISK', 'local'),
            'resume_max_kb' => (int) env('ATUTU_JOB_RESUME_MAX_KB', 5120),
            'resume_url_ttl' => (int) env('ATUTU_JOB_RESUME_URL_TTL', 900),
            'max_questions' => (int) env('ATUTU_JOB_MAX_SCREENING_QUESTIONS', 8),
        ],
        /*
         * Discovery is the LinkedIn search experience: faceted filters, a
         * personalised "recommended for you" feed and saved searches that can
         * notify the member when a matching posting appears.
         */
        'discovery' => [
            'recommend_limit' => (int) env('ATUTU_JOB_RECOMMEND_LIMIT', 12),
            'candidate_pool' => (int) env('ATUTU_JOB_RECOMMEND_POOL', 120),
            'window_days' => (int) env('ATUTU_JOB_RECOMMEND_WINDOW_DAYS', 30),
            'saved_search_limit' => (int) env('ATUTU_JOB_SAVED_SEARCH_LIMIT', 20),
            'search_notify_limit' => (int) env('ATUTU_JOB_SEARCH_NOTIFY_LIMIT', 5),
            'proof_limit' => (int) env('ATUTU_JOB_SOCIAL_PROOF_LIMIT', 3),
        ],
        'pipeline' => [
            'max_tags' => (int) env('ATUTU_JOB_MAX_TAGS', 10),
            'message_note_max' => (int) env('ATUTU_JOB_MESSAGE_NOTE_MAX', 1000),
        ],
    ],

    'hire_me' => [
        'currency' => env('ATUTU_HIRE_ME_CURRENCY', env('ATUTU_PRICE_CURRENCY', 'MMK')),

        /*
         * Legacy bid jobs fund the agreed bid into escrow when the customer
         * accepts it. Postpaid offer jobs settle per session instead. The
         * platform keeps commission_bps of every settled amount.
         */
        'commission_percent' => (int) env('ATUTU_HIRE_ME_COMMISSION', 10),
        'commission_bps' => (int) env('ATUTU_HIRE_ME_COMMISSION_BPS', 1000),
        'commission_credit_limit' => (int) env('ATUTU_HIRE_ME_COMMISSION_CREDIT', 50000),

        /*
         * Customers pay this fee from their wallet when a post is published.
         * It defaults to 0 so legacy clients that never funded a posting can
         * keep posting; production installs should set a real fee.
         */
        'posting_fee' => (int) env('ATUTU_HIRE_ME_POSTING_FEE', 0),
        'posting_fee_refund_window_minutes' => (int) env(
            'ATUTU_HIRE_ME_POSTING_REFUND_MINUTES',
            0,
        ),

        'min_budget' => (int) env('ATUTU_HIRE_ME_MIN_BUDGET', 1000),
        'max_budget' => (int) env('ATUTU_HIRE_ME_MAX_BUDGET', 5000000),

        /*
         * A request accepts applications until this window closes. Offers can
         * still be exchanged in chat while the request stays open.
         */
        'bidding_window_minutes' => (int) env('ATUTU_HIRE_ME_BIDDING_WINDOW', 120),
        'max_open_requests' => (int) env('ATUTU_HIRE_ME_MAX_OPEN_REQUESTS', 3),
        'list_limit' => (int) env('ATUTU_HIRE_ME_LIST_LIMIT', 100),
        'max_radius_km' => (int) env('ATUTU_HIRE_ME_MAX_RADIUS_KM', 50),
        'max_service_radius_km' => (int) env('ATUTU_HIRE_ME_MAX_SERVICE_RADIUS_KM', 100),
        'review_window_days' => (int) env('ATUTU_HIRE_ME_REVIEW_WINDOW_DAYS', 30),

        /*
         * Chat offers expire so a stale card cannot lock a request days later.
         */
        'offer_ttl_minutes' => (int) env('ATUTU_HIRE_ME_OFFER_TTL', 1440),
        'offer_min_lead_minutes' => (int) env('ATUTU_HIRE_ME_OFFER_LEAD', 30),
        'offer_rate_limit_per_hour' => (int) env('ATUTU_HIRE_ME_OFFER_RATE', 10),
        'max_sessions_per_offer' => (int) env('ATUTU_HIRE_ME_MAX_SESSIONS', 52),
        'max_hours_per_session' => (int) env('ATUTU_HIRE_ME_MAX_HOURS_SESSION', 12),
        'max_evidence_items' => (int) env('ATUTU_HIRE_ME_MAX_EVIDENCE', 6),
        'max_schedule_changes' => (int) env('ATUTU_HIRE_ME_MAX_RESCHEDULES', 3),
        'invoice_due_days' => (int) env('ATUTU_HIRE_ME_INVOICE_DUE_DAYS', 7),
        'late_cancel_hours' => (int) env('ATUTU_HIRE_ME_LATE_CANCEL_HOURS', 24),

        /*
         * Work is invoiced as soon as the professional marks it complete.
         * auto_approve_hours is a legacy fallback for work_completed sessions
         * that never received an invoice; 0 disables that fallback.
         */
        'auto_approve_hours' => (int) env('ATUTU_HIRE_ME_AUTO_APPROVE_HOURS', 0),
        'payment_confirmation_hours' => (int) env('ATUTU_HIRE_ME_PAYMENT_CONFIRM_HOURS', 48),

        /*
         * When enabled, a customer with an outstanding review on a completed
         * job cannot post a new request until the rating is submitted.
         */
        'rating_required' => (bool) env('ATUTU_HIRE_ME_RATING_REQUIRED', true),

        'payment_channels' => ['cash', 'kpay', 'wave_money', 'wallet'],

        'review_tags' => [
            'service' => ['punctual', 'expert', 'fair_price', 'friendly', 'clean_work'],
            'quality' => ['on_time', 'thorough', 'would_rehire'],
        ],

        /*
         * Local/demo installs approve professional profiles immediately. Set
         * this to false in production so an administrator reviews credentials.
         */
        'auto_approve_profiles' => (bool) env(
            'ATUTU_HIRE_ME_AUTO_APPROVE',
            env('APP_ENV', 'production') !== 'production',
        ),
    ],

    'learning' => [
        'currency' => env('ATUTU_LEARNING_CURRENCY', env('ATUTU_PRICE_CURRENCY', 'MMK')),
        /*
         * Share of every paid course kept by the platform. The rest is
         * credited to the instructor's Atutu wallet immediately on enrolment.
         */
        'platform_fee_percent' => (int) env('ATUTU_LEARNING_FEE_PERCENT', 30),
        'max_price' => (int) env('ATUTU_LEARNING_MAX_PRICE', 10000000),
        'list_limit' => (int) env('ATUTU_LEARNING_LIST_LIMIT', 100),
    ],

    'dictionary' => [
        /*
         * Full-dictionary imports (EngMyanDictionary + Ornagai V2) run from
         * the CLI. Source archives are cached here so a re-run is offline and
         * fast; illustrations are decoded into the configured disk.
         */
        'source_dir' => env('ATUTU_DICTIONARY_SOURCE_DIR', storage_path('app/dictionary-source')),
        'image_disk' => env('ATUTU_DICTIONARY_IMAGE_DISK', 'local'),
        'image_url_ttl' => (int) env('ATUTU_DICTIONARY_IMAGE_URL_TTL', 21600),
        'image_max_bytes' => (int) env('ATUTU_DICTIONARY_IMAGE_MAX_BYTES', 4194304),
    ],

    'trades' => [
        'currency' => env('ATUTU_PRICE_CURRENCY', 'MMK'),
        /*
         * Trade listings are free to publish. Buyers browse the B2B, B2C and
         * marketplace boards and contact sellers through inquiries.
         */
        'list_limit' => (int) env('ATUTU_TRADE_LIST_LIMIT', 100),
        'default_expiry_days' => (int) env('ATUTU_TRADE_DEFAULT_EXPIRY_DAYS', 30),
        'max_expiry_days' => (int) env('ATUTU_TRADE_MAX_EXPIRY_DAYS', 180),
        'max_images' => (int) env('ATUTU_TRADE_MAX_IMAGES', 8),
        'image_max_kb' => (int) env('ATUTU_TRADE_IMAGE_MAX_KB', 5120),
        'image_disk' => env('ATUTU_TRADE_IMAGE_DISK', 'local'),
        'image_url_ttl' => (int) env('ATUTU_TRADE_IMAGE_URL_TTL', 21600),

        /*
         * Trade v2 (organizations, RFQ, quotations, negotiations). Mode flags
         * gate discovery and publishing so B2B/B2C can launch before the
         * government modes are certified.
         */
        'enabled' => filter_var(env('ATUTU_TRADE_ENABLED', true), FILTER_VALIDATE_BOOL),
        'enabled_modes' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('ATUTU_TRADE_MODES', 'b2b,b2c')),
        ))),
        'commission_bps' => (int) env('ATUTU_TRADE_COMMISSION_BPS', 300),
        'b2c_commission_bps' => (int) env('ATUTU_TRADE_B2C_COMMISSION_BPS', 500),
        'listing_fee' => (int) env('ATUTU_TRADE_LISTING_FEE', 0),
        'verification' => [
            'auto_approve' => filter_var(env('ATUTU_TRADE_AUTO_APPROVE', false), FILTER_VALIDATE_BOOL),
            'valid_months' => (int) env('ATUTU_TRADE_VERIFICATION_MONTHS', 12),
            'document_max_kb' => (int) env('ATUTU_TRADE_DOCUMENT_MAX_KB', 10240),
            'reminder_days' => (int) env('ATUTU_TRADE_VERIFICATION_REMINDER_DAYS', 30),
            'reminder_cooldown_days' => (int) env('ATUTU_TRADE_VERIFICATION_REMINDER_COOLDOWN_DAYS', 7),
        ],
        'rfq' => [
            'max_items' => (int) env('ATUTU_TRADE_RFQ_MAX_ITEMS', 20),
            'max_invites' => (int) env('ATUTU_TRADE_RFQ_MAX_INVITES', 20),
            'quote_validity_days' => (int) env('ATUTU_TRADE_QUOTE_VALIDITY_DAYS', 14),
            'ttl_days' => (int) env('ATUTU_TRADE_RFQ_TTL_DAYS', 30),
        ],
        'catalog' => [
            'max_tiers' => (int) env('ATUTU_TRADE_MAX_TIERS', 10),
            'max_images' => (int) env('ATUTU_TRADE_PRODUCT_MAX_IMAGES', 10),
        ],
        'favorites' => [
            'limit' => (int) env('ATUTU_TRADE_FAVORITES_LIMIT', 200),
        ],
        /*
         * Discovery. The database driver ranks by title match, verification
         * and recency. Swap in an external index later without changing the
         * response contract.
         */
        'search' => [
            'driver' => env('ATUTU_TRADE_SEARCH_DRIVER', 'database'),
            'limit' => (int) env('ATUTU_TRADE_SEARCH_LIMIT', 20),
            'suggestions' => (int) env('ATUTU_TRADE_SEARCH_SUGGESTIONS', 8),
        ],
        'recommendations' => [
            'limit' => (int) env('ATUTU_TRADE_RECOMMENDATIONS_LIMIT', 8),
            'category_window' => (int) env('ATUTU_TRADE_RECOMMENDATION_CATEGORIES', 5),
        ],
        /*
         * Orders and escrow. Thresholds are minor units; 0 disables the rule.
         * Commission is snapshotted on the order, so changing these values
         * never rewrites an existing deal.
         */
        'orders' => [
            'approval_threshold' => (int) env('ATUTU_TRADE_ORDER_APPROVAL_THRESHOLD', 0),
            'contract_threshold' => (int) env('ATUTU_TRADE_CONTRACT_THRESHOLD', 0),
            'dispute_sla_hours' => (int) env('ATUTU_TRADE_DISPUTE_SLA_HOURS', 72),
            'auto_accept_days' => (int) env('ATUTU_TRADE_AUTO_ACCEPT_DAYS', 0),
            'auto_release_days' => (int) env('ATUTU_TRADE_AUTO_RELEASE_DAYS', 0),
        ],
        /*
         * G2B tenders. Sealed bids stay hidden until the opening time; the
         * evaluation grace window keeps the committee able to finish scoring
         * after the deadline without silently extending submissions.
         */
        'tenders' => [
            'max_lots' => (int) env('ATUTU_TRADE_TENDER_MAX_LOTS', 50),
            'evaluation_grace_hours' => (int) env('ATUTU_TRADE_TENDER_EVALUATION_GRACE_HOURS', 0),
        ],
        'g2g' => [
            'max_drawdown_items' => (int) env('ATUTU_TRADE_G2G_MAX_DRAWDOWN_ITEMS', 100),
        ],
        /*
         * Screening and risk. Thresholds are minor units; matching is
         * name-and-alias based, so a hit is only ever a potential match until
         * a compliance reviewer confirms it.
         */
        'risk' => [
            'high_value_threshold' => (int) env('ATUTU_TRADE_RISK_HIGH_VALUE', 50000000),
            'new_counterparty_orders' => (int) env('ATUTU_TRADE_RISK_NEW_COUNTERPARTY_ORDERS', 1),
            'rapid_repeat_orders' => (int) env('ATUTU_TRADE_RISK_RAPID_REPEAT_ORDERS', 5),
            'rapid_repeat_hours' => (int) env('ATUTU_TRADE_RISK_RAPID_REPEAT_HOURS', 24),
            'match_threshold' => (int) env('ATUTU_TRADE_RISK_MATCH_THRESHOLD', 80),
        ],
        'samples' => [
            'max_quantity' => (int) env('ATUTU_TRADE_SAMPLE_MAX_QTY', 1000),
        ],
        'inspections' => [
            'max_schedule_days' => (int) env('ATUTU_TRADE_INSPECTION_SCHEDULE_DAYS', 60),
        ],
        'fx' => [
            'max_spread_bps' => (int) env('ATUTU_TRADE_FX_MAX_SPREAD_BPS', 500),
        ],
        /*
         * Windowed analytics are computed live from the trade tables. The
         * window counts rows created inside it, so a cohort never drifts as
         * later statuses change.
         */
        'analytics' => [
            'default_window_days' => (int) env('ATUTU_TRADE_ANALYTICS_DAYS', 30),
            'max_window_days' => (int) env('ATUTU_TRADE_ANALYTICS_MAX_DAYS', 365),
            'top_limit' => (int) env('ATUTU_TRADE_ANALYTICS_TOP', 5),
        ],
        /*
         * External e-signature hook. Internal two-party signing remains the
         * source of truth; providers only push a signed or declined event.
         * The callback requires a configured shared secret.
         */
        'esign' => [
            'webhook_secret' => env('ATUTU_TRADE_ESIGN_SECRET'),
            'providers' => ['internal', 'docusign', 'adobe_sign'],
        ],
    ],

    'marketplace' => [
        'currency' => env('ATUTU_PRICE_CURRENCY', 'MMK'),
        /*
         * Consumer classifieds: anyone can list new or used goods for free.
         * Listings expire so stale ads leave the board automatically.
         */
        'list_limit' => (int) env('ATUTU_MARKETPLACE_LIST_LIMIT', 100),
        'default_expiry_days' => (int) env('ATUTU_MARKETPLACE_DEFAULT_EXPIRY_DAYS', 30),
        'max_expiry_days' => (int) env('ATUTU_MARKETPLACE_MAX_EXPIRY_DAYS', 90),
        'max_active_listings' => (int) env('ATUTU_MARKETPLACE_MAX_ACTIVE', 50),
        'max_images' => (int) env('ATUTU_MARKETPLACE_MAX_IMAGES', 8),
        'image_max_kb' => (int) env('ATUTU_MARKETPLACE_IMAGE_MAX_KB', 5120),
        /*
         * Classified photos are only shown to signed-in users, so they live
         * on the private disk and resolve to short-lived signed URLs.
         */
        'image_disk' => env('ATUTU_MARKETPLACE_IMAGE_DISK', 'local'),
        'image_url_ttl' => (int) env('ATUTU_MARKETPLACE_IMAGE_URL_TTL', 21600),
    ],

    /*
     * PointBid private marketplace mode. Exact final prices live only in the
     * encrypted private-transaction ledger; prediction pools are settled in
     * loyalty points, with the seller and confirmed buyer weighted at 50%.
     */
    'pointbid' => [
        'currency' => env('ATUTU_PRICE_CURRENCY', 'MMK'),
        /*
         * Zero disables the privacy premium at launch. Set to 500-2000 ATT
         * to charge the seller from their Atutu wallet for each private listing.
         */
        'private_listing_fee' => (int) env('ATUTU_POINTBID_PRIVATE_LISTING_FEE', 0),
        'sale_commission_bps' => (int) env('ATUTU_POINTBID_SALE_COMMISSION_BPS', 500),
        'prediction_fee_bps' => (int) env('ATUTU_POINTBID_PREDICTION_FEE_BPS', 500),
        'participant_weight_bps' => (int) env('ATUTU_POINTBID_PARTICIPANT_WEIGHT_BPS', 5000),
        'confirmation_window_hours' => (int) env('ATUTU_POINTBID_CONFIRMATION_HOURS', 72),
        'prediction_default_close_hours' => (int) env('ATUTU_POINTBID_PREDICTION_CLOSE_HOURS', 168),
        'prediction_unsettled_refund_hours' => (int) env('ATUTU_POINTBID_UNSETTLED_REFUND_HOURS', 168),
        'min_stake_points' => (int) env('ATUTU_POINTBID_MIN_STAKE_POINTS', 1),
        'max_stake_points' => (int) env('ATUTU_POINTBID_MAX_STAKE_POINTS', 1000000),
        'max_range_options' => 6,
        'prediction_types' => ['range', 'binary', 'sold_not_sold'],
        'offer_message_limit' => 500,
        'auction_min_increment' => (int) env('ATUTU_POINTBID_AUCTION_MIN_INCREMENT', 1000),
        'auction_min_duration_minutes' => (int) env('ATUTU_POINTBID_AUCTION_MIN_MINUTES', 10),
        'auction_max_duration_days' => (int) env('ATUTU_POINTBID_AUCTION_MAX_DAYS', 30),
        'auction_anti_snipe_seconds' => (int) env('ATUTU_POINTBID_AUCTION_ANTI_SNIPE_SECONDS', 120),
        'auction_max_extensions' => (int) env('ATUTU_POINTBID_AUCTION_MAX_EXTENSIONS', 10),
        /*
         * PriceBid runs auctions on ordinary public lots. Atutu keeps private
         * mode as the default surface, so turning this on widens auctions to
         * every sell listing instead of replacing the private flow.
         */
        'auctions_allow_public_listings' => (bool) env('ATUTU_POINTBID_AUCTIONS_ALLOW_PUBLIC', true),
        'buy_now_enabled' => (bool) env('ATUTU_POINTBID_BUY_NOW', true),
        'ending_notice_seconds' => (int) env('ATUTU_POINTBID_ENDING_NOTICE_SECONDS', 900),
        'review_window_days' => (int) env('ATUTU_POINTBID_REVIEW_WINDOW_DAYS', 30),
        'dispute_window_days' => (int) env('ATUTU_POINTBID_DISPUTE_WINDOW_DAYS', 30),
        'dispute_message_limit' => (int) env('ATUTU_POINTBID_DISPUTE_MESSAGE_LIMIT', 5000),
        'review_comment_min' => (int) env('ATUTU_POINTBID_REVIEW_COMMENT_MIN', 10),
        'review_comment_max' => (int) env('ATUTU_POINTBID_REVIEW_COMMENT_MAX', 2000),
        'insights_windows_days' => [7, 30, 90, 365],
        'insights_default_window_days' => (int) env('ATUTU_POINTBID_INSIGHTS_WINDOW_DAYS', 30),
        'insights_top_limit' => (int) env('ATUTU_POINTBID_INSIGHTS_TOP_LIMIT', 5),
        'export_batch_size' => (int) env('ATUTU_POINTBID_EXPORT_BATCH_SIZE', 500),
        'bulk_moderation_limit' => (int) env('ATUTU_POINTBID_BULK_LIMIT', 100),
        'gamification' => [
            'prediction_win_points' => (int) env('ATUTU_POINTBID_PREDICTION_WIN_POINTS', 50),
            'prediction_loss_points' => (int) env('ATUTU_POINTBID_PREDICTION_LOSS_POINTS', 5),
            'auction_win_points' => (int) env('ATUTU_POINTBID_AUCTION_WIN_POINTS', 100),
            'auction_loss_points' => (int) env('ATUTU_POINTBID_AUCTION_LOSS_POINTS', 5),
            'streak_bonus_points' => (int) env('ATUTU_POINTBID_STREAK_BONUS_POINTS', 10),
            'max_streak_bonus' => (int) env('ATUTU_POINTBID_MAX_STREAK_BONUS', 50),
            'leaderboard_limit' => (int) env('ATUTU_POINTBID_LEADERBOARD_LIMIT', 20),
        ],
    ],

    'business_accounts' => [
        'currency' => env('ATUTU_PRICE_CURRENCY', 'MMK'),
        /*
         * Defaults apply while a seller has no paid plan. Keep the free tier
         * usable but limited so upgrading has a visible effect.
         */
        'free_max_products' => (int) env('ATUTU_BUSINESS_FREE_MAX_PRODUCTS', 25),
        'free_broadcast_monthly_limit' => (int) env('ATUTU_BUSINESS_FREE_BROADCAST_LIMIT', 0),
        'free_channel_slots' => (int) env('ATUTU_BUSINESS_FREE_CHANNEL_SLOTS', 0),
        'broadcast_recipient_limit' => (int) env('ATUTU_BUSINESS_BROADCAST_RECIPIENTS', 1000),
        'broadcast_history_limit' => 20,
        'broadcast_recent_days' => (int) env('ATUTU_BUSINESS_BROADCAST_RECENT_DAYS', 30),
        'broadcast_top_buyers' => (int) env('ATUTU_BUSINESS_BROADCAST_TOP_BUYERS', 100),
        'broadcast_schedule_ahead_days' => (int) env('ATUTU_BUSINESS_BROADCAST_SCHEDULE_DAYS', 60),
        'broadcast_dispatch_batch' => (int) env('ATUTU_BUSINESS_BROADCAST_DISPATCH_BATCH', 25),

        /*
         * Renewals debit the wallet automatically shortly before expiry. A
         * failed debit is retried daily until the plan lapses; after
         * max_renewal_failures the auto-renew flag is switched off.
         */
        'auto_renew_default' => (bool) env('ATUTU_BUSINESS_AUTO_RENEW', true),
        'renewal_ahead_days' => (int) env('ATUTU_BUSINESS_RENEW_AHEAD_DAYS', 3),
        'max_renewal_failures' => (int) env('ATUTU_BUSINESS_MAX_RENEWAL_FAILURES', 3),
        'expiry_reminder_days' => [7, 3, 1],
        'proration_enabled' => (bool) env('ATUTU_BUSINESS_PRORATION', true),

        'analytics_default_days' => 30,
        'analytics_allowed_days' => [7, 30, 90],
        'analytics_max_days' => 365,
    ],

    /*
     * The Business Suite: a workspace per company, and the seats a plan pays for.
     * A workspace with no paid business plan is limited to free_seats so a sole
     * trader can use the suite immediately and adding the team is the upgrade
     * moment. Prices a workspace bills are quoted in the market price currency;
     * only the wallet the money lands in is ATT.
     */
    'suite' => [
        'currency' => env('ATUTU_SUITE_CURRENCY', env('ATUTU_PRICE_CURRENCY', 'MMK')),
        'free_seats' => (int) env('ATUTU_SUITE_FREE_SEATS', 3),
        'paid_seats' => (int) env('ATUTU_SUITE_PAID_SEATS', 15),
        'list_per_page' => (int) env('ATUTU_SUITE_PER_PAGE', 25),
        'list_max_per_page' => 100,

        /*
         * Licensing. The suite is a paid product: a workspace opens an app only
         * while it holds a subscription that pays for it. Turning this off leaves
         * the pre-licensing rule in place — a workspace with no subscription at all
         * keeps every app open — which is what fixtures and a staged rollout need.
         *
         * A trial is a promise to pay, not money received, so it opens nothing until
         * the platform decides to offer one.
         */
        'require_paid_plan' => (bool) env('ATUTU_SUITE_REQUIRE_PAID_PLAN', true),
        'trials_open_apps' => (bool) env('ATUTU_SUITE_TRIALS_OPEN_APPS', false),

        /*
         * The platform layer the suite apps share. A file, a tag, an added column
         * or a saved list is addressed by the subject it hangs off, so the limits
         * live here once rather than in each app.
         */
        'attachments' => [
            'disk' => env('ATUTU_SUITE_UPLOAD_DISK', config('atutu.uploads.disk', 'local')),
            'max_per_subject' => (int) env('ATUTU_SUITE_ATTACHMENTS_PER_SUBJECT', 20),
            'max_kb' => [
                'image' => (int) env('ATUTU_SUITE_ATTACHMENT_IMAGE_KB', 10_240),
                'audio' => (int) env('ATUTU_SUITE_ATTACHMENT_AUDIO_KB', 25_600),
                'media' => (int) env('ATUTU_SUITE_ATTACHMENT_MEDIA_KB', 25_600),
                'document' => (int) env('ATUTU_SUITE_ATTACHMENT_DOCUMENT_KB', 25_600),
            ],
        ],

        'custom_fields' => (int) env('ATUTU_SUITE_CUSTOM_FIELDS_MAX', 40),
        'tags' => (int) env('ATUTU_SUITE_TAGS_MAX', 300),

        /*
         * Books documents leaving the building. A template is only wording, so it
         * is worth having a ceiling; mail is the part with a cost and a reputation
         * attached, so it can be switched off without stopping the books themselves.
         *
         * Reminders are the one thing that reaches a customer unprompted, so they
         * are off unless the operator says otherwise.
         */
        'documents' => [
            'templates_max' => (int) env('ATUTU_SUITE_DOC_TEMPLATES_MAX', 20),
            'mail_enabled' => (bool) env('ATUTU_SUITE_DOCUMENT_MAIL', true),
            'reminders_enabled' => (bool) env('ATUTU_SUITE_DOCUMENT_REMINDERS', false),
        ],
        'reports' => [
            'rows_ceiling' => (int) env('ATUTU_SUITE_REPORT_ROWS', 5_000),
            'export_ceiling' => (int) env('ATUTU_SUITE_REPORT_EXPORT_ROWS', 20_000),
        ],

        /*
         * Gold POS: the counter's ceilings and the terms a new shop starts on.
         * Weights are stored in whole micrograms and money in whole kyat, so a
         * figure never reaches the ledger needing a rounding step. The pawn rate
         * is a starting point only — every workspace sets its own per pledge.
         */
        'gold' => [
            'branches_max' => (int) env('ATUTU_GOLD_BRANCHES_MAX', 50),
            'lines_max' => (int) env('ATUTU_GOLD_LINES_MAX', 60),
            'pawn_term_days' => (int) env('ATUTU_GOLD_PAWN_TERM_DAYS', 30),
            'pawn_interest_bps' => (int) env('ATUTU_GOLD_PAWN_INTEREST_BPS', 300),
            'pawn_advance_pct' => (int) env('ATUTU_GOLD_PAWN_ADVANCE_PCT', 75),
            'rate_history_days' => (int) env('ATUTU_GOLD_RATE_HISTORY_DAYS', 90),
        ],
    ],

    'taxi' => [
        'enabled' => (bool) env('ATUTU_TAXI_ENABLED', true),
        'currency' => env('ATUTU_TAXI_CURRENCY', env('ATUTU_PRICE_CURRENCY', 'MMK')),

        /*
         * The price is a distance estimate, not a routed road distance, so a
         * factor converts straight-line kilometres into an approximate road
         * distance. Tune it per city once real trip data is available.
         */
        'road_factor' => (float) env('ATUTU_TAXI_ROAD_FACTOR', 1.3),
        'average_speed_kmh' => (float) env('ATUTU_TAXI_AVERAGE_SPEED', 24),
        /*
         * Fares are rounded up to this step so riders never see odd amounts.
         */
        'rounding_step' => (int) env('ATUTU_TAXI_ROUNDING', 50),
        'quote_ttl_seconds' => (int) env('ATUTU_TAXI_QUOTE_TTL', 180),

        /*
         * Dispatch: an open request is offered to the closest available
         * drivers. Every offer expires so a driver cannot sit on a request.
         */
        'search_ttl_seconds' => (int) env('ATUTU_TAXI_SEARCH_TTL', 120),
        'offer_ttl_seconds' => (int) env('ATUTU_TAXI_OFFER_TTL', 25),
        'offer_radius_km' => (float) env('ATUTU_TAXI_OFFER_RADIUS_KM', 8),
        'max_offers' => (int) env('ATUTU_TAXI_MAX_OFFERS', 6),
        'driver_location_ttl_minutes' => (int) env('ATUTU_TAXI_DRIVER_LOCATION_TTL', 10),

        /*
         * Surge is demand (open requests) divided by supply (available
         * drivers) in the pickup area, clamped for rider protection.
         */
        'surge_enabled' => (bool) env('ATUTU_TAXI_SURGE_ENABLED', true),
        'surge_radius_km' => (float) env('ATUTU_TAXI_SURGE_RADIUS_KM', 5),
        'surge_min_multiplier' => (float) env('ATUTU_TAXI_SURGE_MIN', 1.0),
        'surge_max_multiplier' => (float) env('ATUTU_TAXI_SURGE_MAX', 2.0),

        /*
         * Platform commission, stored in basis points (1500 = 15%). Vehicle
         * types may override it.
         */
        'platform_fee_bps' => (int) env('ATUTU_TAXI_PLATFORM_FEE_BPS', 1500),

        /*
         * Waiting after arrival is free for the grace period, then billed per
         * minute using the vehicle type's waiting fee.
         */
        'waiting_grace_minutes' => (int) env('ATUTU_TAXI_WAITING_GRACE', 3),
        'cancellation_grace_seconds' => (int) env('ATUTU_TAXI_CANCELLATION_GRACE', 120),
        'cancellation_driver_share_bps' => (int) env('ATUTU_TAXI_CANCELLATION_DRIVER_SHARE_BPS', 7000),

        /*
         * Trip meter: the driver app reports GPS breadcrumbs from pickup to
         * dropoff. The final fare is billed on measured kilometres instead of
         * the straight-line quote whenever enough points were received.
         */
        'meter' => [
            'enabled' => (bool) env('ATUTU_TAXI_METER_ENABLED', true),
            'ping_interval_seconds' => (int) env('ATUTU_TAXI_METER_PING_SECONDS', 10),
            'min_segment_meters' => (float) env('ATUTU_TAXI_METER_MIN_SEGMENT_M', 15),
            'max_accuracy_meters' => (float) env('ATUTU_TAXI_METER_MAX_ACCURACY_M', 100),
            'max_speed_kmh' => (float) env('ATUTU_TAXI_METER_MAX_SPEED_KMH', 160),
            'min_points' => (int) env('ATUTU_TAXI_METER_MIN_POINTS', 5),
            'min_distance_km' => (float) env('ATUTU_TAXI_METER_MIN_DISTANCE_KM', 0.1),
            'max_track_points' => (int) env('ATUTU_TAXI_TRACK_MAX_POINTS', 500),
        ],

        /*
         * Fare modes. Vehicles advertise the modes they accept; `route` fares
         * are always available for an active fixed route. `kilometre` is the
         * Myanmar "per-mile" style flat rate with no base or time component.
         */
        'fare_modes' => [
            'metered' => 'Meter (base + km + time)',
            'fixed' => 'Fixed price (locked at quote)',
            'kilometre' => 'Kilometre rate (flat per km)',
            'negotiated' => 'Negotiate (rider offers, driver counters)',
        ],
        'negotiation' => [
            'min_ratio' => (float) env('ATUTU_TAXI_NEGOTIATION_MIN_RATIO', 0.6),
            'max_multiplier' => (float) env('ATUTU_TAXI_NEGOTIATION_MAX_MULTIPLIER', 2.0),
            'counter_multiplier' => (float) env('ATUTU_TAXI_COUNTER_MAX_MULTIPLIER', 1.5),
            'counter_ttl_seconds' => (int) env('ATUTU_TAXI_COUNTER_TTL', 60),
        ],
        'fare_range_bps' => (int) env('ATUTU_TAXI_FARE_RANGE_BPS', 1200),

        /*
         * Night and weather surcharges are percentages of the fare portion and
         * are shown as separate lines on the quote. Weather is an operations
         * switch for monsoon season (0 disables it).
         */
        'night' => [
            'enabled' => (bool) env('ATUTU_TAXI_NIGHT_SURCHARGE_ENABLED', true),
            'starts_at' => env('ATUTU_TAXI_NIGHT_START', '22:00'),
            'ends_at' => env('ATUTU_TAXI_NIGHT_END', '05:00'),
            'surcharge_bps' => (int) env('ATUTU_TAXI_NIGHT_SURCHARGE_BPS', 1000),
        ],
        /*
         * Peak-hour surcharge for the evening commute and school-run window.
         * Vehicle types may override the rate; the window is platform-wide.
         */
        'peak' => [
            'enabled' => (bool) env('ATUTU_TAXI_PEAK_SURCHARGE_ENABLED', false),
            'starts_at' => env('ATUTU_TAXI_PEAK_START', '17:00'),
            'ends_at' => env('ATUTU_TAXI_PEAK_END', '20:00'),
            'surcharge_bps' => (int) env('ATUTU_TAXI_PEAK_SURCHARGE_BPS', 0),
        ],
        'weather_surcharge_bps' => (int) env('ATUTU_TAXI_WEATHER_SURCHARGE_BPS', 0),

        'stops' => [
            'max' => (int) env('ATUTU_TAXI_MAX_STOPS', 3),
        ],

        /*
         * Map picker configuration shared with web and mobile clients. The
         * tile URL is rendered by the client; geocoding is proxied through
         * this API so keys and vendor terms never reach the browser.
         *
         * Every map surface draws OpenStreetMap tiles. tile.openstreetmap.org
         * is the source; the CDN mirror of the same OSM data stays only as the
         * client's fallback, because the volunteer server asks apps to stay
         * under one request per second and blocks those that do not. Keep
         * ATUTU_TAXI_GEOCODE_USER_AGENT set so the traffic is identifiable.
         *
         * Admin > Maps overwrites these three at runtime, so an operator can
         * move the whole product onto a licensed tile host without a deploy.
         */
        'map' => [
            'tile_url' => env(
                'ATUTU_TAXI_MAP_TILE_URL',
                'https://tile.openstreetmap.org/{z}/{x}/{y}.png',
            ),
            'tile_attribution' => env(
                'ATUTU_TAXI_MAP_ATTRIBUTION',
                '© OpenStreetMap contributors',
            ),
            'tile_fallback_url' => env(
                'ATUTU_TAXI_MAP_FALLBACK_URL',
                'https://basemaps.cartocdn.com/rastertiles/voyager/{z}/{x}/{y}.png',
            ),
            'tile_fallback_attribution' => env(
                'ATUTU_TAXI_MAP_FALLBACK_ATTRIBUTION',
                '© OpenStreetMap contributors © CARTO',
            ),
            'max_zoom' => (int) env('ATUTU_TAXI_MAP_MAX_ZOOM', 19),
            'default_lat' => (float) env('ATUTU_TAXI_MAP_DEFAULT_LAT', 16.8409),
            'default_lng' => (float) env('ATUTU_TAXI_MAP_DEFAULT_LNG', 96.1735),
            'default_zoom' => (int) env('ATUTU_TAXI_MAP_DEFAULT_ZOOM', 13),
            'max_search_results' => (int) env('ATUTU_TAXI_MAP_MAX_RESULTS', 8),

            /*
             * The rider map is only as live as the last driver heartbeat, so
             * poll often and hide cars whose location is older than the
             * nearby freshness window instead of showing them as "now".
             */
            'nearby_refresh_seconds' => max(5, (int) env('ATUTU_TAXI_NEARBY_REFRESH', 10)),
            'nearby_freshness_minutes' => max(1, (int) env('ATUTU_TAXI_NEARBY_FRESHNESS', 2)),

            /*
             * Nominatim is the default provider. Keep requests cached and
             * throttled; OSM asks every client to identify itself and stay
             * under one request per second.
             */
            'geocoding' => [
                'enabled' => (bool) env('ATUTU_TAXI_GEOCODING_ENABLED', true),
                'search_url' => env(
                    'ATUTU_TAXI_GEOCODE_SEARCH_URL',
                    'https://nominatim.openstreetmap.org/search',
                ),
                'reverse_url' => env(
                    'ATUTU_TAXI_GEOCODE_REVERSE_URL',
                    'https://nominatim.openstreetmap.org/reverse',
                ),
                'country_codes' => env('ATUTU_TAXI_GEOCODE_COUNTRY', 'mm'),
                'timeout_seconds' => (int) env('ATUTU_TAXI_GEOCODE_TIMEOUT', 6),
                'cache_seconds' => (int) env('ATUTU_TAXI_GEOCODE_CACHE_TTL', 604800),
                'user_agent' => env('ATUTU_TAXI_GEOCODE_USER_AGENT'),
            ],

            /*
             * Road geometry for the booking and live-tracking map. Any
             * OSRM-compatible /route/v1 server works; the public demo router
             * is only suitable for light development traffic. The client is
             * never given the router URL — /taxi/route proxies and caches it.
             */
            'routing' => [
                'enabled' => (bool) env('ATUTU_TAXI_ROUTING_ENABLED', true),
                'base_url' => env('ATUTU_TAXI_ROUTING_URL', 'https://router.project-osrm.org'),
                // Comma-separated OSRM-compatible routers tried in order when
                // the primary host is slow or down.
                'fallback_urls' => array_values(array_filter(array_map(
                    fn ($url) => trim((string) $url),
                    explode(',', (string) env(
                        'ATUTU_TAXI_ROUTING_FALLBACK_URLS',
                        'https://routing.openstreetmap.de/routed-car',
                    )),
                ))),
                'profile' => env('ATUTU_TAXI_ROUTING_PROFILE', 'driving'),
                'connect_timeout_seconds' => (int) env('ATUTU_TAXI_ROUTING_CONNECT_TIMEOUT', 4),
                'timeout_seconds' => (int) env('ATUTU_TAXI_ROUTING_TIMEOUT', 6),
                'cache_seconds' => (int) env('ATUTU_TAXI_ROUTING_CACHE_TTL', 86400),
                'max_geometry_points' => (int) env('ATUTU_TAXI_ROUTING_MAX_POINTS', 600),

                /*
                 * Traffic is a time-of-day model layered on top of the routed
                 * ETA: weekday rush windows slow the estimate down and weekend
                 * trips flow better. It is deterministic so the map, quote
                 * preview and tests all agree within the same minute.
                 */
                'traffic' => [
                    'enabled' => (bool) env('ATUTU_TAXI_TRAFFIC_ENABLED', true),
                    'timezone' => env('ATUTU_TAXI_TRAFFIC_TIMEZONE', 'Asia/Yangon'),
                    'weekend_multiplier' => (float) env('ATUTU_TAXI_TRAFFIC_WEEKEND', 0.95),
                    'moderate_threshold' => 1.1,
                    'heavy_threshold' => 1.3,
                    'windows' => [
                        [
                            'key' => 'morning_peak',
                            'label' => 'Morning rush',
                            'starts_at' => '07:30',
                            'ends_at' => '09:30',
                            'multiplier' => 1.35,
                        ],
                        [
                            'key' => 'evening_peak',
                            'label' => 'Evening rush',
                            'starts_at' => '16:30',
                            'ends_at' => '19:30',
                            'multiplier' => 1.45,
                        ],
                    ],
                ],
            ],

            /*
             * Offline-first fallback: these points are searchable and show on
             * the map even when the geocoding provider is unreachable.
             */
            'landmarks' => [
                ['key' => 'sule', 'label' => 'Sule Pagoda', 'address' => 'Sule Pagoda, Yangon', 'latitude' => 16.7746, 'longitude' => 96.1594],
                ['key' => 'shwedagon', 'label' => 'Shwedagon Pagoda', 'address' => 'Shwedagon Pagoda, Yangon', 'latitude' => 16.7983, 'longitude' => 96.1497],
                ['key' => 'yangon-airport', 'label' => 'Yangon Airport', 'address' => 'Yangon International Airport', 'latitude' => 16.9073, 'longitude' => 96.1332],
                ['key' => 'ygn-central', 'label' => 'Yangon Central Railway', 'address' => 'Yangon Central Railway Station', 'latitude' => 16.7818, 'longitude' => 96.1618],
                ['key' => 'junction-city', 'label' => 'Junction City', 'address' => 'Junction City, Yangon', 'latitude' => 16.7785, 'longitude' => 96.1553],
                ['key' => 'hledan', 'label' => 'Hledan Centre', 'address' => 'Hledan Centre, Yangon', 'latitude' => 16.8250, 'longitude' => 96.1280],
                ['key' => 'inya-lake', 'label' => 'Inya Lake', 'address' => 'Inya Lake, Yangon', 'latitude' => 16.8360, 'longitude' => 96.1340],
                ['key' => 'mandalay-central', 'label' => 'Mandalay Central', 'address' => 'Mandalay Central', 'latitude' => 21.9750, 'longitude' => 96.0836],
                ['key' => 'naypyidaw', 'label' => 'Naypyidaw', 'address' => 'Naypyidaw', 'latitude' => 19.7633, 'longitude' => 96.0785],
            ],
        ],

        /*
         * Scheduled rides are held as `scheduled` and released to dispatch a
         * few minutes before pickup so drivers do not see them too early.
         */
        'scheduled' => [
            'min_lead_minutes' => (int) env('ATUTU_TAXI_SCHEDULE_MIN_LEAD_MINUTES', 30),
            'max_days' => (int) env('ATUTU_TAXI_SCHEDULE_MAX_DAYS', 7),
            'dispatch_lead_minutes' => (int) env('ATUTU_TAXI_SCHEDULE_DISPATCH_LEAD_MINUTES', 15),
        ],

        'extras' => [
            'max_toll_fee' => (int) env('ATUTU_TAXI_MAX_TOLL_FEE', 50000),
            'max_parking_fee' => (int) env('ATUTU_TAXI_MAX_PARKING_FEE', 50000),
            'max_tip' => (int) env('ATUTU_TAXI_MAX_TIP', 100000),
        ],
        'no_show_grace_minutes' => (int) env('ATUTU_TAXI_NO_SHOW_GRACE_MINUTES', 5),
        'destination_filter_radius_km' => (float) env('ATUTU_TAXI_DESTINATION_RADIUS_KM', 3),
        'destination_filter_ttl_minutes' => (int) env('ATUTU_TAXI_DESTINATION_TTL_MINUTES', 120),
        'require_payment_reference' => (bool) env('ATUTU_TAXI_REQUIRE_PAYMENT_REFERENCE', false),

        'max_active_rides_per_rider' => 1,
        'max_active_rides_per_driver' => 1,
        'history_limit' => 50,

        /*
         * A new driver application normally needs an administrator decision.
         * Enable auto-approval only for demos and local development.
         */
        'auto_approve_drivers' => (bool) env('ATUTU_TAXI_AUTO_APPROVE_DRIVERS', false),

        /*
         * Rider safety: a four-digit pickup PIN proves the right passenger
         * entered the right car. Emergency contacts receive an SMS when the
         * rider raises an SOS, and live trip sharing links expire on their own.
         */
        'pickup_pin' => [
            'enabled' => (bool) env('ATUTU_TAXI_PICKUP_PIN_ENABLED', true),
            'length' => 4,
        ],
        'safety' => [
            'max_contacts' => (int) env('ATUTU_TAXI_MAX_SAFETY_CONTACTS', 5),
            'share_ttl_minutes' => (int) env('ATUTU_TAXI_SHARE_TTL_MINUTES', 120),
            'share_max_hours' => (int) env('ATUTU_TAXI_SHARE_MAX_HOURS', 24),
            'sos_notify_admins' => (bool) env('ATUTU_TAXI_SOS_NOTIFY_ADMINS', true),
        ],

        /*
         * Riders and drivers can publish a completed trip invoice behind an
         * unguessable link. Links expire after the configured number of days;
         * set the TTL to zero to keep them valid until revoked.
         */
        'invoice_share' => [
            'ttl_days' => max(0, (int) env('ATUTU_TAXI_INVOICE_SHARE_DAYS', 30)),
            'max_days' => 365,
        ],

        /*
         * Rider preferences are optional service flags shown to the driver on
         * the pickup card. Add a key here to expose a new toggle in clients.
         */
        'preferences' => [
            'quiet_ride' => 'Quiet ride',
            'air_conditioning' => 'Air conditioning',
            'pets' => 'Travelling with a pet',
            'luggage_help' => 'Luggage help',
            'wheelchair' => 'Wheelchair accessible',
            'child_seat' => 'Child seat',
        ],

        /*
         * Promotion codes discount the final fare. The platform fee is taken
         * from the discounted fare so the wallet settlement always balances.
         */
        'promotions' => [
            'enabled' => (bool) env('ATUTU_TAXI_PROMOTIONS_ENABLED', true),
        ],
        'issues' => [
            'max_open_per_ride' => (int) env('ATUTU_TAXI_MAX_OPEN_ISSUES', 3),
        ],

        /*
         * Demand heatmap buckets recent pickup requests into ~1.1 km cells so
         * drivers can move towards busy areas without exposing rider identity.
         */
        'insights' => [
            'radius_km' => (float) env('ATUTU_TAXI_DEMAND_RADIUS_KM', 8),
            'window_hours' => (int) env('ATUTU_TAXI_DEMAND_WINDOW_HOURS', 6),
            'cell_precision' => (int) env('ATUTU_TAXI_DEMAND_CELL_PRECISION', 2),
        ],
    ],

    'moments' => [
        'body_max' => (int) env('ATUTU_MOMENT_BODY_MAX', 2000),
        'comment_max' => (int) env('ATUTU_MOMENT_COMMENT_MAX', 1000),
        'max_images' => (int) env('ATUTU_MOMENT_MAX_IMAGES', 9),
        'max_audience' => (int) env('ATUTU_MOMENT_MAX_AUDIENCE', 500),
        'max_reminders' => (int) env('ATUTU_MOMENT_MAX_REMINDERS', 20),
        'max_mentions' => (int) env('ATUTU_MOMENT_MAX_MENTIONS', 20),
        'media_max_kb' => (int) env('ATUTU_MOMENT_MEDIA_MAX_KB', 25600),
        'media_disk' => env('ATUTU_MOMENT_MEDIA_DISK', 'local'),
        'media_url_ttl' => (int) env('ATUTU_MOMENT_MEDIA_URL_TTL', 21600),
        'feed_limit' => 20,
        'feed_comments' => (int) env('ATUTU_MOMENT_FEED_COMMENTS', 3),
    ],

    /*
     * Vertical creator clips. The clip rides the shared upload allowlist, but a short
     * is watched in a swipe list, so its cap is a size a phone camera produces for a
     * three-minute vertical recording rather than a Moments gallery's 25 MB.
     */
    'shorts' => [
        'enabled' => (bool) env('ATUTU_SHORTS_ENABLED', true),
        'caption_max' => (int) env('ATUTU_SHORTS_CAPTION_MAX', 500),
        'comment_max' => (int) env('ATUTU_SHORTS_COMMENT_MAX', 1000),
        'video_max_kb' => (int) env('ATUTU_SHORTS_VIDEO_MAX_KB', 51200),
        'max_duration_seconds' => (int) env('ATUTU_SHORTS_MAX_DURATION', 180),
        'media_disk' => env('ATUTU_SHORTS_MEDIA_DISK', 'local'),
        'media_url_ttl' => (int) env('ATUTU_SHORTS_MEDIA_URL_TTL', 21600),
        'feed_limit' => 20,
        'feed_comments' => (int) env('ATUTU_SHORTS_FEED_COMMENTS', 3),
        'view_window_minutes' => (int) env('ATUTU_SHORTS_VIEW_WINDOW', 30),
        /*
         * A creator is only a creator if the clip can pay. Tips move viewer money
         * straight to the creator and are the whole budget; the play bonus is a
         * share of what the clip earned the platform, so it is funded from platform
         * revenue and can never mint ATT. Both are rates, not fixed bundles, so an
         * operator reprices the creator economy without a deploy.
         */
        'tips_enabled' => (bool) env('ATUTU_SHORTS_TIPS_ENABLED', true),
        'tip_min' => (int) env('ATUTU_SHORTS_TIP_MIN', 100),
        'tip_max' => (int) env('ATUTU_SHORTS_TIP_MAX', 500000),
        'tip_fee_bps' => max(0, min(5000, (int) env('ATUTU_SHORTS_TIP_FEE_BPS', 500))),
        'play_bonus_enabled' => (bool) env('ATUTU_SHORTS_PLAY_BONUS_ENABLED', true),
        'play_bonus_per_view' => max(0, (int) env('ATUTU_SHORTS_PLAY_BONUS_PER_VIEW', 2)),
        'play_bonus_daily_cap' => max(0, (int) env('ATUTU_SHORTS_PLAY_BONUS_DAILY_CAP', 20000)),
    ],

    /*
     * GrabIT. The switch is the module kill cord; every number that decides how
     * much a member may grab lives in config/grabit.php, where the admin
     * settings group points at it.
     */
    'grabit' => [
        'enabled' => (bool) env('ATUTU_GRABIT_ENABLED', true),
    ],

    'wallet' => [
        'currency' => env('ATUTU_CURRENCY', 'ATT'),
        'transfer_min' => (int) env('ATUTU_WALLET_TRANSFER_MIN', 100),
        'transfer_max' => (int) env('ATUTU_WALLET_TRANSFER_MAX', 5000000),
        'transfer_expiry_hours' => (int) env('ATUTU_WALLET_TRANSFER_EXPIRY_HOURS', 24),
        'withdraw_min' => (int) env('ATUTU_WALLET_WITHDRAW_MIN', 1000),
        'withdraw_max' => (int) env('ATUTU_WALLET_WITHDRAW_MAX', 5000000),
        /*
         * Fees are charged in the wallet currency. Flat fees are added to the
         * basis-point fee (1% = 100 bps) and never exceed the transaction.
         */
        'withdraw_fee_flat' => (int) env('ATUTU_WALLET_WITHDRAW_FEE_FLAT', 0),
        'withdraw_fee_bps' => (int) env('ATUTU_WALLET_WITHDRAW_FEE_BPS', 0),
        'transfer_fee_flat' => (int) env('ATUTU_WALLET_TRANSFER_FEE_FLAT', 0),
        'transfer_fee_bps' => (int) env('ATUTU_WALLET_TRANSFER_FEE_BPS', 0),
        /*
         * Every user wallet must keep at least this much. The reserve is
         * locked: only the balance above it can be paid out.
         */
        'min_balance' => (int) env('ATUTU_WALLET_MIN_BALANCE', 10000),
        'pay_code_ttl' => (int) env('ATUTU_WALLET_PAY_CODE_TTL', 3600),
        'red_packet_min' => (int) env('ATUTU_WALLET_RED_PACKET_MIN', 100),
        'red_packet_max' => (int) env('ATUTU_WALLET_RED_PACKET_MAX', 5000000),
        'red_packet_max_count' => (int) env('ATUTU_WALLET_RED_PACKET_MAX_COUNT', 100),
        'red_packet_expiry_hours' => (int) env('ATUTU_WALLET_RED_PACKET_EXPIRY_HOURS', 24),
    ],

    'ads' => [
        'slot' => 'mini_apps',
        'size' => '300x30',
        /*
         * Budget is prepaid from the wallet. Cost per 1,000 impressions is the
         * base rate scaled by the selected location and audience multipliers.
         */
        'base_cpm' => (int) env('ATUTU_ADS_BASE_CPM', 5000),
        'min_budget' => (int) env('ATUTU_ADS_MIN_BUDGET', 5000),
        'max_budget' => (int) env('ATUTU_ADS_MAX_BUDGET', 10000000),
        'min_days' => 1,
        'max_days' => 90,
        'frequency_cap_minutes' => 30,
        'estimated_frequency' => 2.5,
        /*
         * When enabled, new campaigns wait in "pending" until an admin
         * approves them. The budget is still reserved from the wallet so the
         * advertiser's funds cannot be spent elsewhere while they wait.
         */
        'require_review' => (bool) env('ATUTU_ADS_REQUIRE_REVIEW', false),
        'max_active_campaigns' => (int) env('ATUTU_ADS_MAX_ACTIVE', 3),
        'image_max_kb' => (int) env('ATUTU_ADS_IMAGE_MAX_KB', 1024),
        'image_disk' => env('ATUTU_ADS_IMAGE_DISK', 'public'),
        'locations' => [
            'Yangon' => 1.4,
            'Mandalay' => 1.2,
            'Naypyidaw' => 1.1,
        ],
        'audiences' => [
            'everyone' => 1.0,
            'active' => 1.15,
            'engaged' => 1.4,
        ],
    ],

    'notifications' => [
        'feed_limit' => 30,

        /*
         * Optional delivery channels layered on top of the in-app inbox.
         * Mail is opt-in (default off) so existing behaviour is unchanged
         * until an operator turns it on. An empty `types` allowlist means
         * every notification type is eligible; populate it to restrict mail
         * to specific types (e.g. security or payment alerts).
         */
        'channels' => [
            'mail' => [
                'enabled' => (bool) env('ATUTU_NOTIFY_MAIL', false),
                'types' => [],
            ],
        ],
    ],

    /*
     * Transactional outbox for outbound integration events (TD-20). When
     * enabled, webhook dispatch records a durable row atomically with the
     * business write and a relay drains it, so no event is lost if the queue
     * or process dies before delivery. Disabled by default to preserve the
     * existing best-effort behaviour until an operator opts in.
     *
     * `inline` drains immediately after recording (synchronous semantics);
     * set it false to rely solely on the scheduled `outbox:relay` worker.
     */
    'outbox' => [
        'enabled' => (bool) env('ATUTU_OUTBOX', false),
        'inline' => (bool) env('ATUTU_OUTBOX_INLINE', true),
        'relay_batch' => (int) env('ATUTU_OUTBOX_BATCH', 100),
        'max_attempts' => (int) env('ATUTU_OUTBOX_MAX_ATTEMPTS', 5),
        'backoff' => (int) env('ATUTU_OUTBOX_BACKOFF', 30),
    ],

    /*
     * Upload hardening (TD-31). Malware scanning is opt-in (default off) and
     * uses a no-op scanner until an operator selects a real engine. When
     * enabled, each stored upload records a pending scan that a queued job (or
     * the media:scan-pending relay) runs; infected files are quarantined and
     * admins are notified. `clamav` talks to a running clamd daemon.
     */
    'uploads' => [
        'scan' => [
            'enabled' => (bool) env('ATUTU_UPLOAD_SCAN', false),
            'driver' => env('ATUTU_UPLOAD_SCAN_DRIVER', 'null'),
            'quarantine' => (bool) env('ATUTU_UPLOAD_QUARANTINE', true),
        ],
        'clamav' => [
            'host' => env('CLAMAV_HOST', '127.0.0.1'),
            'port' => (int) env('CLAMAV_PORT', 3310),
            'socket' => env('CLAMAV_SOCKET'),
            'timeout' => (int) env('CLAMAV_TIMEOUT', 10),
        ],

        /*
         * Branding assets uploaded on the Theme settings screen: public because
         * the logo, favicon and login background render for every visitor.
         */
        'theme' => [
            'disk' => env('ATUTU_THEME_IMAGE_DISK', 'public'),
            'max_kb' => (int) env('ATUTU_THEME_IMAGE_MAX_KB', 5120),
        ],
    ],

    'health' => [
        /*
         * When enabled, /api/health degrades when the scheduler heartbeat is
         * older than two minutes. Enabled by default only in production so the
         * test suite does not need a running scheduler.
         */
        'scheduler_check' => (bool) env(
            'ATUTU_HEALTH_SCHEDULER',
            env('APP_ENV') === 'production',
        ),
    ],

    'bookings' => [
        'enabled' => (bool) env('ATUTU_BOOKINGS_ENABLED', true),
        'currency' => env('ATUTU_BOOKINGS_CURRENCY', env('ATUTU_PRICE_CURRENCY', 'MMK')),
        'search_limit' => (int) env('ATUTU_BOOKINGS_SEARCH_LIMIT', 20),
        'reviews_limit' => 20,
        'max_nights' => (int) env('ATUTU_BOOKINGS_MAX_NIGHTS', 30),
        'max_rooms' => (int) env('ATUTU_BOOKINGS_MAX_ROOMS', 5),
        'max_guests' => (int) env('ATUTU_BOOKINGS_MAX_GUESTS', 20),
        'advance_days' => (int) env('ATUTU_BOOKINGS_ADVANCE_DAYS', 365),

        /*
         * Stays are paid from the member wallet into booking clearing. The
         * platform keeps platform_fee_bps of the total when the stay is
         * completed; the rest is paid to the property's provider account.
         * Platform-operated properties keep the full amount.
         */
        'platform_fee_bps' => (int) env('ATUTU_BOOKINGS_PLATFORM_FEE_BPS', 1200),
        'service_fee_bps' => (int) env('ATUTU_BOOKINGS_SERVICE_FEE_BPS', 0),
        'tax_bps' => (int) env('ATUTU_BOOKINGS_TAX_BPS', 0),

        /*
         * Cancellation policy applied per property: a booking refunds
         * refund_bps of its total when cancelled at least free_hours before
         * check-in. Later cancellations are not refunded automatically;
         * admins can still issue a manual refund.
         */
        'cancellation' => [
            'flexible' => ['free_hours' => 24, 'refund_bps' => 10000],
            'moderate' => ['free_hours' => 72, 'refund_bps' => 5000],
            'strict' => ['free_hours' => 168, 'refund_bps' => 0],
            'non_refundable' => ['free_hours' => 0, 'refund_bps' => 0],
        ],
    ],

    'tickets' => [
        'enabled' => (bool) env('ATUTU_TICKETS_ENABLED', true),
        'currency' => env('ATUTU_TICKETS_CURRENCY', env('ATUTU_PRICE_CURRENCY', 'MMK')),
        'search_limit' => (int) env('ATUTU_TICKETS_SEARCH_LIMIT', 20),
        'max_per_order' => (int) env('ATUTU_TICKETS_MAX_PER_ORDER', 10),
        'platform_fee_bps' => (int) env('ATUTU_TICKETS_PLATFORM_FEE_BPS', 800),
        'service_fee_bps' => (int) env('ATUTU_TICKETS_SERVICE_FEE_BPS', 0),

        /*
         * Ticket refunds: full before full_hours, partial before
         * partial_hours, then no automatic refund. Organizers and admins can
         * still cancel an event and trigger a full refund.
         */
        'refund' => [
            'full_hours' => (int) env('ATUTU_TICKETS_REFUND_FULL_HOURS', 72),
            'partial_hours' => (int) env('ATUTU_TICKETS_REFUND_PARTIAL_HOURS', 24),
            'partial_bps' => (int) env('ATUTU_TICKETS_REFUND_PARTIAL_BPS', 5000),
        ],
    ],

    /*
     * Trade-expo support. A fair runs for days, not seasons, so the switch exists to
     * close the floor-plan traffic beacon and the organiser desk once it is over
     * without taking the whole event catalogue down with it.
     */
    'expo' => [
        'enabled' => (bool) env('ATUTU_EXPO_ENABLED', true),
        'search_limit' => (int) env('ATUTU_EXPO_SEARCH_LIMIT', 20),

        // A fair's doors hours are wall-clock times, and this application runs on UTC, so
        // the clock a visitor's day is measured against has to be named. Each event row
        // carries its own zone; this is the fallback for a row written without one.
        'timezone' => env('ATUTU_EXPO_TIMEZONE', 'Asia/Yangon'),
    ],

    /*
     * Meetup. Groups and their gatherings are member-run; these are the guardrails an
     * operator owns — whether the vertical exists at all, how big a wall photo may be, and
     * whether an ordinary member may put an event on the calendar or only organisers can.
     */
    'meetup' => [
        'enabled' => (bool) env('ATUTU_MEETUP_ENABLED', true),
        'photo_disk' => env('ATUTU_MEETUP_PHOTO_DISK', 'public'),
        'max_photo_kb' => (int) env('ATUTU_MEETUP_MAX_PHOTO_KB', 8192),
        'max_post_length' => (int) env('ATUTU_MEETUP_MAX_POST_LENGTH', 4000),

        // A running club wants every member able to propose a Thursday run; a ticketed
        // conference does not want the public calendar edited by whoever joined last week.
        'members_may_schedule' => (bool) env('ATUTU_MEETUP_MEMBERS_MAY_SCHEDULE', true),

        // A gathering may be backdated this far so a group can record what already happened
        // instead of losing it; beyond that the past is not editable.
        'schedule_backfill_hours' => (int) env('ATUTU_MEETUP_BACKFILL_HOURS', 24),

        'discover_radius_km' => (float) env('ATUTU_MEETUP_DISCOVER_RADIUS_KM', 30),
        'feed_limit' => (int) env('ATUTU_MEETUP_FEED_LIMIT', 12),
    ],

    /*
     * Mate. A stranger-facing vertical needs its numbers owned by the operator rather than
     * buried in a service: how hard someone may swipe through a day, how long a first call
     * lasts, how many rooms one member may open, and what a gift costs. Turning `enabled` off
     * answers 404 on every Mate door and hides the tile.
     *
     * Diamonds are a closed loop — ATT in, never out — so nothing here is a withdrawal
     * setting, and the receiver's share is a code constant (MateGifts::RECEIVER_SHARE) rather
     * than a knob, because a change mid-ledger would make old rows lie.
     */
    'mate' => [
        'enabled' => (bool) env('ATUTU_MATE_ENABLED', true),
        'disk' => env('ATUTU_MATE_DISK', 'local'),

        // Intros, voice notes and room covers are private-by-default, so every link the API
        // hands out is signed and short-lived. Long enough to stream a clip, short enough that
        // a forwarded URL is dead before it travels.
        'url_ttl' => (int) env('ATUTU_MATE_URL_TTL', 900),

        'daily_swipes' => (int) env('ATUTU_MATE_DAILY_SWIPES', 100),
        'voice_calls_per_hour' => (int) env('ATUTU_MATE_VOICE_PER_HOUR', 12),
        'rooms_per_day' => (int) env('ATUTU_MATE_ROOMS_PER_DAY', 5),
        'posts_per_hour' => (int) env('ATUTU_MATE_POSTS_PER_HOUR', 10),
        'room_messages_per_minute' => (int) env('ATUTU_MATE_ROOM_MESSAGES_PER_MINUTE', 12),

        // The whole date: two people hear each other's recorded intro, then get this budget to talk.
        // Long enough to say something real, short enough that a bad match costs two minutes.
        'voice_seconds' => (int) env('ATUTU_MATE_VOICE_SECONDS', 120),
        'voice_intro_seconds_max' => (int) env('ATUTU_MATE_VOICE_INTRO_SECONDS', 15),
        'voice_note_seconds_max' => (int) env('ATUTU_MATE_VOICE_NOTE_SECONDS', 60),

        // A seat nobody claimed is a phantom until this passes; the sweep command closes it so
        // the next person in line stops matching against an app that was killed minutes ago.
        'queue_ttl_minutes' => (int) env('ATUTU_MATE_QUEUE_TTL_MINUTES', 5),
        'room_capacity_max' => (int) env('ATUTU_MATE_ROOM_CAPACITY_MAX', 12),

        'daily_diamonds' => (int) env('ATUTU_MATE_DAILY_DIAMONDS', 5),
        'vip_diamonds_per_day' => (int) env('ATUTU_MATE_VIP_DIAMONDS_PER_DAY', 30),

        /*
         * Bundles, keyed by the code a client sends. `bonus` is what makes the middle tier the
         * one people pick, so it is stated as its own number rather than folded into the price.
         */
        'diamond_packs' => [
            'starter' => ['att' => 100, 'diamonds' => 100, 'bonus' => 0],
            'small' => ['att' => 550, 'diamonds' => 600, 'bonus' => 0],
            'popular' => ['att' => 1100, 'diamonds' => 1100, 'bonus' => 200],
            'large' => ['att' => 2800, 'diamonds' => 2800, 'bonus' => 700],
            'max' => ['att' => 5600, 'diamonds' => 5600, 'bonus' => 1900],
        ],

        // Phrases that end a write rather than passing through it. Empty disables the filter;
        // a stranger room is where this earns its keep, not a friends-only one.
        'blocked_words' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('ATUTU_MATE_BLOCKED_WORDS', '')),
        ), static fn (string $word): bool => $word !== '')),
    ],

    /*
     * Second-screen live viewing. Atutu never re-hosts the video: the broadcaster
     * keeps their own feed and this only governs the countdown, the wall and who the
     * door opens for. Turn it off in an environment with no stream wired up.
     */
    'live' => [
        'enabled' => (bool) env('ATUTU_LIVE_ENABLED', true),
        'wall_limit' => (int) env('ATUTU_LIVE_WALL_LIMIT', 20),
        // Cues reach every connected viewer as though they came from the stage.
        'cue_per_minute' => (int) env('ATUTU_LIVE_CUE_PER_MINUTE', 10),
    ],

    /*
     * The sports hub: fixtures whose camera belongs to a broadcaster Atutu only
     * points at. The view window is how often one viewer may be counted again, and
     * the watching window is how long a touch keeps a head "in the room".
     */
    'live_hub' => [
        'enabled' => (bool) env('ATUTU_LIVE_HUB_ENABLED', true),
        'list_limit' => (int) env('ATUTU_LIVE_HUB_LIST_LIMIT', 20),
        'view_window_minutes' => (int) env('ATUTU_LIVE_HUB_VIEW_WINDOW', 30),
        'watching_window_minutes' => (int) env('ATUTU_LIVE_HUB_WATCHING_WINDOW', 5),

        /*
         * Fixture import. Atutu films no match, so the hub is a shelf of somebody
         * else's schedule: point it at a feed a broadcaster partner publishes, or at a
         * file the operator edits, and the night's card fills itself. A remote feed is
         * only fetched when its host is named here, and no money rides on these rows,
         * so the worst a hostile feed can do is list a wrong kickoff time.
         */
        'import' => [
            'enabled' => (bool) env('ATUTU_LIVE_IMPORT_ENABLED', true),
            // file | url
            'source' => env('ATUTU_LIVE_IMPORT_SOURCE', 'file'),
            'path' => env('ATUTU_LIVE_IMPORT_PATH', 'resources/live/fixtures.json'),
            'url' => env('ATUTU_LIVE_IMPORT_URL'),
            'hosts' => array_values(array_filter(array_map(
                'trim',
                explode(',', (string) env('ATUTU_LIVE_IMPORT_HOSTS', '')),
            ))),
            'timeout_seconds' => max(1, (int) env('ATUTU_LIVE_IMPORT_TIMEOUT', 10)),
            // Anything outside this window is a stale row or a typo in the feed.
            'max_days' => max(1, (int) env('ATUTU_LIVE_IMPORT_MAX_DAYS', 21)),
            // A new fixture with a feed goes on the schedule immediately; without one
            // it stays a draft, because a listing nobody can watch is not a launch.
            'auto_publish' => (bool) env('ATUTU_LIVE_IMPORT_AUTO_PUBLISH', true),
        ],
    ],

    /*
     * The games shelf. Atutu hosts none of the games it lists: OpenTaxi's terms forbid
     * putting the game up on another site and Mingalar Town forbids reusing its art, so
     * a Play button here is a door to the maker's own page and nothing more.
     *
     * What this block does govern is the reward end, because that is where Atutu spends
     * money on somebody else's gameplay: a claim only counts once a person has read it,
     * so the windows below are anti-farming limits, and `reward_points` is the size of
     * the cheque. Set `reward_points` to 0 and the board still ranks, but pays nothing.
     */
    'games' => [
        'enabled' => (bool) env('ATUTU_GAMES_ENABLED', true),
        'list_limit' => max(1, (int) env('ATUTU_GAMES_LIST_LIMIT', 20)),

        // "In game right now" is a window over the play ledger, not a live connection,
        // so it is deliberately wider than the sports hub's watching count.
        'playing_window_minutes' => max(1, (int) env('ATUTU_GAMES_PLAYING_WINDOW', 15)),
        'session_window_minutes' => max(1, (int) env('ATUTU_GAMES_SESSION_WINDOW', 30)),

        // A score claim has to point at a play session inside these hours, and a member
        // may only file this many claims a day. Both exist because Atutu cannot see
        // inside the game and is paying real ATT on somebody's word.
        'claim_window_hours' => max(1, (int) env('ATUTU_GAMES_CLAIM_WINDOW', 24)),
        'claims_per_day' => max(0, (int) env('ATUTU_GAMES_CLAIMS_PER_DAY', 5)),
        'reward_points' => max(0, (int) env('ATUTU_GAMES_REWARD_POINTS', 25)),
        'leaderboard_limit' => max(1, (int) env('ATUTU_GAMES_BOARD_LIMIT', 20)),
    ],

    /*
     * Fan voting for award shows. The free allowance is what makes the night a shared
     * event; boosted votes are what pay for it, so both are configured rather than
     * hard-coded, and every number here is a business decision the operator can move
     * without a deploy.
     */
    'awards' => [
        'enabled' => (bool) env('ATUTU_AWARDS_ENABLED', true),
        'currency' => env('ATUTU_CURRENCY', 'ATT'),
        'list_limit' => (int) env('ATUTU_AWARDS_LIST_LIMIT', 20),
        'ballot_limit' => (int) env('ATUTU_AWARDS_BALLOT_LIMIT', 100),
        'default_free_votes' => max(0, (int) env('ATUTU_AWARDS_FREE_VOTES', 1)),

        'boost' => [
            'enabled' => (bool) env('ATUTU_AWARDS_BOOST_ENABLED', true),
            // Votes bought per ATT, so a price is a rate rather than a fixed bundle.
            'votes_per_att' => max(0, (int) env('ATUTU_AWARDS_VOTES_PER_ATT', 1)),
            'min_amount' => max(1, (int) env('ATUTU_AWARDS_BOOST_MIN', 100)),
            'max_amount' => max(1, (int) env('ATUTU_AWARDS_BOOST_MAX', 100000)),
        ],

        /*
         * An awards result is only worth anything if nobody can credibly claim it was
         * bought. These are the blunt instruments; the per-day allowance lives on the
         * round and the database unique index is the last line of defence.
         */
        'fraud' => [
            'votes_per_minute' => max(1, (int) env('ATUTU_AWARDS_VOTES_PER_MINUTE', 6)),
            'nominees_per_hour' => max(1, (int) env('ATUTU_AWARDS_NOMINEES_PER_HOUR', 60)),
            'min_account_age_minutes' => max(0, (int) env('ATUTU_AWARDS_MIN_ACCOUNT_AGE', 0)),
            'ip_members_per_window' => max(1, (int) env('ATUTU_AWARDS_IP_MEMBERS', 8)),
            'ip_window_minutes' => max(1, (int) env('ATUTU_AWARDS_IP_WINDOW', 60)),
        ],

        'tally' => [
            // A live tally is theatre, not a record: it is recomputed on a short clock
            // and throttled per nominee so a million votes cannot flood the socket.
            'live_counts' => (bool) env('ATUTU_AWARDS_LIVE_COUNTS', true),
            'cache_seconds' => max(0, (int) env('ATUTU_AWARDS_TALLY_CACHE', 10)),
            'broadcast_throttle_seconds' => max(1, (int) env('ATUTU_AWARDS_TALLY_THROTTLE', 10)),
        ],

        // What the organizer keeps of the boost take; the rest is platform revenue.
        'organizer_share_bps' => min(10_000, max(0, (int) env('ATUTU_AWARDS_ORGANIZER_SHARE_BPS', 7000))),

        /*
         * The reading side of a show: the archive of past ceremonies, the crowd's own
         * nomination feed and the supporters board. The board is the one awards screen
         * that names a member to strangers, so it is the one that can be switched off.
         */
        'hall_limit' => max(1, (int) env('ATUTU_AWARDS_HALL_LIMIT', 24)),
        'nomination_feed_limit' => max(5, (int) env('ATUTU_AWARDS_FEED_LIMIT', 60)),
        'supporters' => [
            'enabled' => (bool) env('ATUTU_AWARDS_SUPPORTERS_ENABLED', true),
            'limit' => max(5, min(50, (int) env('ATUTU_AWARDS_SUPPORTERS_LIMIT', 20))),
        ],

        /*
         * Entries members file themselves, as opposed to the crowd's free-text suggestions.
         *
         * These limits exist so that every member meets the same door. `per_category` caps
         * how many entries one member may hold against a single award, which stops the
         * person with sixteen artists from filling a ten-slot shortlist before anybody else
         * has been read. `per_day` caps filings, not decisions, so a reviewer's queue cannot
         * be flooded by one afternoon of enthusiasm.
         */
        'applications' => [
            'enabled' => (bool) env('ATUTU_AWARDS_APPLICATIONS_ENABLED', true),
            'per_category' => max(1, (int) env('ATUTU_AWARDS_APP_LIMIT_PER_CATEGORY', 3)),
            'per_edition' => max(1, (int) env('ATUTU_AWARDS_APP_LIMIT_PER_EDITION', 10)),
            'per_day' => max(1, (int) env('ATUTU_AWARDS_APP_LIMIT_PER_DAY', 3)),
            'supports_per_day' => max(1, (int) env('ATUTU_AWARDS_SUPPORTS_PER_DAY', 20)),
            'list_limit' => max(5, (int) env('ATUTU_AWARDS_APP_LIST_LIMIT', 20)),
            // Empty means "every mini-app on the launcher", which is what keeps a newly
            // shipped app award-eligible without a deploy.
            'verticals' => [],
            'evidence_disk' => env('ATUTU_AWARDS_EVIDENCE_DISK', 'local'),
            'evidence_max_kb' => max(1, (int) env('ATUTU_AWARDS_EVIDENCE_MAX_KB', 8192)),
            'evidence_max_count' => max(1, min(20, (int) env('ATUTU_AWARDS_EVIDENCE_MAX_COUNT', 8))),
        ],

        /*
         * The review desk. `sla_days` is a published promise to the member, not a hint: the
         * queue screen sorts by it and the console refuses to hide a breach. Corrections get
         * their own window, because a member who never answers should lapse rather than hold
         * an entry open through the next season.
         */
        'review' => [
            'sla_days' => max(1, (int) env('ATUTU_AWARDS_REVIEW_SLA_DAYS', 14)),
            'corrections_days' => max(1, (int) env('ATUTU_AWARDS_REVIEW_CORRECTIONS_DAYS', 14)),
            'queue_limit' => max(10, (int) env('ATUTU_AWARDS_REVIEW_QUEUE_LIMIT', 25)),
            'auto_approve_eligible' => (bool) env('ATUTU_AWARDS_REVIEW_AUTO_APPROVE', false),
        ],

        // The minimum account age a filer must clear, in days, for any award at all.
        'min_account_age_days' => max(0, (int) env('ATUTU_AWARDS_MIN_ACCOUNT_AGE_DAYS', 0)),

        /*
         * What an approved entry actually gets. Recognition is issued once per kind per
         * entry by a database unique index, so re-running processing after a failure can
         * never print a second certificate or pay a second bonus.
         */
        'recognition' => [
            'certificates' => (bool) env('ATUTU_AWARDS_CERTIFICATES', true),
            'participation_points' => max(0, (int) env('ATUTU_AWARDS_PARTICIPATION_POINTS', 0)),
            'winner_points' => max(0, (int) env('ATUTU_AWARDS_WINNER_POINTS', 500)),
            'badge' => (bool) env('ATUTU_AWARDS_BADGE', true),
        ],
    ],

    'dining' => [
        'enabled' => (bool) env('ATUTU_DINING_ENABLED', true),
        'currency' => env('ATUTU_DINING_CURRENCY', env('ATUTU_PRICE_CURRENCY', 'MMK')),
        'search_limit' => (int) env('ATUTU_DINING_SEARCH_LIMIT', 20),
        'open_time' => env('ATUTU_DINING_OPEN_TIME', '10:00'),
        'close_time' => env('ATUTU_DINING_CLOSE_TIME', '22:00'),
        'slot_minutes' => (int) env('ATUTU_DINING_SLOT_MINUTES', 30),
        'max_party' => (int) env('ATUTU_DINING_MAX_PARTY', 12),
        'advance_days' => (int) env('ATUTU_DINING_ADVANCE_DAYS', 60),
        'platform_fee_bps' => (int) env('ATUTU_DINING_PLATFORM_FEE_BPS', 800),

        /*
         * Reservations hold a table and may take a deposit. Cancellations at
         * least free_hours before the seating refund refund_bps of the deposit.
         */
        'refund' => [
            'free_hours' => (int) env('ATUTU_DINING_REFUND_FREE_HOURS', 4),
            'refund_bps' => (int) env('ATUTU_DINING_REFUND_BPS', 10000),
        ],
    ],

    'cinema' => [
        'enabled' => (bool) env('ATUTU_CINEMA_ENABLED', true),
        'currency' => env('ATUTU_CINEMA_CURRENCY', env('ATUTU_PRICE_CURRENCY', 'MMK')),
        'search_limit' => (int) env('ATUTU_CINEMA_SEARCH_LIMIT', 20),
        'max_per_order' => (int) env('ATUTU_CINEMA_MAX_PER_ORDER', 8),
        'platform_fee_bps' => (int) env('ATUTU_CINEMA_PLATFORM_FEE_BPS', 1000),
        'service_fee_bps' => (int) env('ATUTU_CINEMA_SERVICE_FEE_BPS', 0),
        'refund' => [
            'full_hours' => (int) env('ATUTU_CINEMA_REFUND_FULL_HOURS', 24),
            'partial_hours' => (int) env('ATUTU_CINEMA_REFUND_PARTIAL_HOURS', 2),
            'partial_bps' => (int) env('ATUTU_CINEMA_REFUND_PARTIAL_BPS', 5000),
        ],
    ],

    'tours' => [
        'enabled' => (bool) env('ATUTU_TOURS_ENABLED', true),
        'currency' => env('ATUTU_TOURS_CURRENCY', env('ATUTU_PRICE_CURRENCY', 'MMK')),
        'search_limit' => (int) env('ATUTU_TOURS_SEARCH_LIMIT', 20),
        'max_per_order' => (int) env('ATUTU_TOURS_MAX_PER_ORDER', 10),
        'platform_fee_bps' => (int) env('ATUTU_TOURS_PLATFORM_FEE_BPS', 1200),
        'service_fee_bps' => (int) env('ATUTU_TOURS_SERVICE_FEE_BPS', 0),
        'refund' => [
            'free_hours' => (int) env('ATUTU_TOURS_REFUND_FREE_HOURS', 72),
            'refund_bps' => (int) env('ATUTU_TOURS_REFUND_BPS', 10000),
            'partial_hours' => (int) env('ATUTU_TOURS_REFUND_PARTIAL_HOURS', 24),
            'partial_bps' => (int) env('ATUTU_TOURS_REFUND_PARTIAL_BPS', 5000),
        ],
    ],

    'wellness' => [
        'enabled' => (bool) env('ATUTU_WELLNESS_ENABLED', true),
        'currency' => env('ATUTU_WELLNESS_CURRENCY', env('ATUTU_PRICE_CURRENCY', 'MMK')),
        'search_limit' => (int) env('ATUTU_WELLNESS_SEARCH_LIMIT', 20),
        'slot_minutes' => (int) env('ATUTU_WELLNESS_SLOT_MINUTES', 30),
        'advance_days' => (int) env('ATUTU_WELLNESS_ADVANCE_DAYS', 90),
        'max_per_order' => (int) env('ATUTU_WELLNESS_MAX_PER_ORDER', 4),
        'platform_fee_bps' => (int) env('ATUTU_WELLNESS_PLATFORM_FEE_BPS', 1500),
        'service_fee_bps' => (int) env('ATUTU_WELLNESS_SERVICE_FEE_BPS', 0),
        'refund' => [
            'free_hours' => (int) env('ATUTU_WELLNESS_REFUND_FREE_HOURS', 12),
            'refund_bps' => (int) env('ATUTU_WELLNESS_REFUND_BPS', 10000),
        ],
    ],

    /*
     * The reading half of the book business. Prices here are the published ones, and
     * rental.daily_rate is the only place the half-kyat survives: a wallet moves whole
     * kyats, so the fraction is carried as a rate and disappears when a cycle is billed
     * (37.50 x 14 days = 525 exactly). Everything else rounds toward the reader.
     */
    'ebooks' => [
        'enabled' => (bool) env('ATUTU_EBOOKS_ENABLED', true),
        'currency' => env('ATUTU_EBOOKS_CURRENCY', env('ATUTU_PRICE_CURRENCY', 'MMK')),

        // Files live on Shop's private digital disk; this is how long a signed reading
        // link stays valid, which is a session, not a library.
        'file_ttl' => (int) env('ATUTU_EBOOKS_FILE_TTL', 3600),

        'rental' => [
            'daily_rate' => (float) env('ATUTU_EBOOKS_RENTAL_RATE', 37.5),
            'period_days' => (int) env('ATUTU_EBOOKS_RENTAL_PERIOD_DAYS', 14),
            'club_titles' => (int) env('ATUTU_EBOOKS_RENTAL_CLUB_TITLES', 4),
            // The shortest span a rental is billed for, so borrowing and returning inside
            // an hour computes to zero and silently becomes a free copy.
            'min_days' => (int) env('ATUTU_EBOOKS_RENTAL_MIN_DAYS', 1),
            'max_active' => (int) env('ATUTU_EBOOKS_RENTAL_MAX_ACTIVE', 12),
            // Reminded this far before a cycle is charged, so auto-renew is never a surprise.
            'remind_hours' => (int) env('ATUTU_EBOOKS_RENTAL_REMIND_HOURS', 48),
            // An unpaid cycle lapses after this much grace rather than blocking the reader.
            'grace_days' => (int) env('ATUTU_EBOOKS_RENTAL_GRACE_DAYS', 3),
            'refund_partial' => (bool) env('ATUTU_EBOOKS_RENTAL_REFUND_PARTIAL', true),
            // Share of every collected rental credited to the title's creators
            // (royalty recipients, then the seller or contributor for the rest).
            // The remainder is recognized as platform revenue. 7000 = 70% to the book.
            'author_share_bps' => max(0, min(10000, (int) env('ATUTU_EBOOKS_RENTAL_AUTHOR_SHARE_BPS', 7000))),
        ],

        /*
         * Offline saving. Audio is capped because narration files are the ones a phone
         * cannot hold many of, and the published collection limit is ten.
         */
        'offline' => [
            'audio_quota' => (int) env('ATUTU_EBOOKS_AUDIO_QUOTA', 10),
            'text_quota' => (int) env('ATUTU_EBOOKS_TEXT_QUOTA', 50),
        ],

        // Free Books every Friday: the weekday is 0=Sunday, so 5 is Friday.
        'free_day' => [
            'enabled' => (bool) env('ATUTU_EBOOKS_FREE_DAY_ENABLED', true),
            'weekday' => (int) env('ATUTU_EBOOKS_FREE_DAY_WEEKDAY', 5),
        ],

        'series' => [
            'episodes_per_page' => (int) env('ATUTU_EBOOKS_EPISODES_PER_PAGE', 30),
        ],

        // A paper copy ordered from the reading page is delivered free by default.
        'print' => [
            'enabled' => (bool) env('ATUTU_EBOOKS_PRINT_ENABLED', true),
            'free_delivery' => (bool) env('ATUTU_EBOOKS_PRINT_FREE_DELIVERY', true),
        ],

        'search_limit' => (int) env('ATUTU_EBOOKS_SEARCH_LIMIT', 20),
    ],

    'analytics' => [
        'default_days' => 7,

        /*
         * Google Analytics 4 tag loaded by the public web client. Admins can
         * override both values from Settings → Analytics & conversions.
         */
        'enabled' => (bool) env('ATUTU_ANALYTICS_ENABLED', false),
        'google_analytics_id' => trim((string) env('ATUTU_GA_MEASUREMENT_ID', '')),
    ],

    'limits' => [
        'api' => 120,
        'user_api' => 240,
        'messages' => 60,
        'typing' => 120,
        'media' => 30,
        'locations' => 20,
        'location_updates' => 120,
        'otp_request' => (int) env('ATUTU_OTP_REQUEST_PER_MINUTE', 5),
        'otp_request_identity' => (int) env('ATUTU_OTP_REQUEST_PER_IDENTITY', 3),
        'otp_request_window' => (int) env('ATUTU_OTP_REQUEST_WINDOW_MINUTES', 15),
        'otp_verify' => (int) env('ATUTU_OTP_VERIFY_PER_WINDOW', 10),
        'otp_verify_window' => (int) env('ATUTU_OTP_VERIFY_WINDOW_MINUTES', 10),
        // Offline sign-in has no carrier to lean on, so the throttles that
        // would otherwise be spread across OTP delivery are set here instead.
        'pin_login' => (int) env('ATUTU_PIN_LOGIN_PER_WINDOW', 5),
        'pin_login_window' => (int) env('ATUTU_PIN_LOGIN_WINDOW_MINUTES', 15),
        'pin_login_ip' => (int) env('ATUTU_PIN_LOGIN_PER_IP', 5),
        'pin_login_ip_window' => (int) env('ATUTU_PIN_LOGIN_IP_WINDOW_MINUTES', 1),
        'auth_refresh' => (int) env('ATUTU_AUTH_REFRESH_PER_MINUTE', 10),
        'device_events' => 120,
        'payments' => 10,
        'pay_code' => 5,
        'wallet_pin' => 6,
        'orders' => 10,
        'moments' => 30,
        // Tapping a heart, a pin or a view beacon is cheap on the server but a
        // feed scroll emits dozens per minute, so it gets its own bucket rather
        // than spending the 30/min a member needs for publishing and commenting.
        'moment_taps' => 120,
        'reviews' => 15,
        'reports' => 10,
        'job_applications' => 10,
        'job_shares' => 30,
        'job_writes' => 30,
        'economy_writes' => 30,
        'hire_posts' => 5,
        'hire_offers' => 10,
        'enrollments' => 20,
        'marketplace_offers' => 15,
        'pointbid_writes' => 30,
        'mingalarpar_redeem' => 10,
        'mingalarpar_validate' => 60,
        'taxi_quotes' => 30,
        'taxi_bookings' => 10,
        'taxi_location' => 180,
        'taxi_places' => 40,
        'delivery_location' => 180,
        'bills_lookup' => 30,
        'price_reports' => 10,
        'price_scan' => (int) env('ATUTU_PRICE_SCAN_PER_MINUTE', 20),
        'trade_writes' => 60,
        'invoices_email' => 5,
        'booking_writes' => (int) env('ATUTU_BOOKING_WRITES_PER_MINUTE', 15),
        'booking_search' => (int) env('ATUTU_BOOKING_SEARCH_PER_MINUTE', 60),
        'expo_beacon' => (int) env('ATUTU_EXPO_BEACON_PER_MINUTE', 240),
        'catalog_read' => (int) env('ATUTU_CATALOG_READ_PER_MINUTE', 240),
        'ticket_writes' => (int) env('ATUTU_TICKET_WRITES_PER_MINUTE', 10),
        'dining_writes' => (int) env('ATUTU_DINING_WRITES_PER_MINUTE', 12),
        'cinema_writes' => (int) env('ATUTU_CINEMA_WRITES_PER_MINUTE', 12),
        'tour_writes' => (int) env('ATUTU_TOUR_WRITES_PER_MINUTE', 10),
        'wellness_writes' => (int) env('ATUTU_WELLNESS_WRITES_PER_MINUTE', 10),
        'trip_alert_writes' => (int) env('ATUTU_TRIP_ALERT_WRITES_PER_MINUTE', 20),
        'trip_alert_pings' => (int) env('ATUTU_TRIP_ALERT_PINGS_PER_MINUTE', 120),
        'awards_votes' => (int) env('ATUTU_AWARDS_VOTES_PER_MINUTE', 30),
        'awards_nominations' => (int) env('ATUTU_AWARDS_NOMINATIONS_PER_MINUTE', 10),
        'awards_applications' => (int) env('ATUTU_AWARDS_APPLICATIONS_PER_MINUTE', 12),
        'shorts_writes' => (int) env('ATUTU_SHORTS_WRITES_PER_MINUTE', 10),
        'shorts_comments' => (int) env('ATUTU_SHORTS_COMMENTS_PER_MINUTE', 20),
        'shorts_views' => (int) env('ATUTU_SHORTS_VIEWS_PER_MINUTE', 120),
        'shorts_tips' => (int) env('ATUTU_SHORTS_TIPS_PER_MINUTE', 10),
        'live_watch' => (int) env('ATUTU_LIVE_WATCH_PER_MINUTE', 60),
        'games_play' => (int) env('ATUTU_GAMES_PLAY_PER_MINUTE', 40),
        'games_claims' => (int) env('ATUTU_GAMES_CLAIMS_PER_MINUTE', 10),
        // A workspace's own public pages — its help centre, its ticket form, its
        // lead form — are read by strangers and written to by even fewer of them.
        'suite_portal' => (int) env('ATUTU_SUITE_PORTAL_PER_MINUTE', 60),
        'suite_portal_writes' => (int) env('ATUTU_SUITE_PORTAL_WRITES_PER_HOUR', 15),
        // Spending a hand-off ticket is a sign-in, and a sign-in is what a
        // guesser is after — so it is counted per address, not per member.
        'suite_entry' => (int) env('ATUTU_SUITE_ENTRY_PER_MINUTE', 20),
        // Reading a stranger's page is the expensive thing GrabIT does: one paste
        // is a fetch of a real web page, so the paste box is metered far tighter
        // than the queue reads that only touch the database.
        'grabit_reads' => (int) env('ATUTU_GRABIT_READS_PER_MINUTE', 20),
        'grabit_search' => (int) env('ATUTU_GRABIT_SEARCH_PER_MINUTE', 20),
        // Frames are the one GrabIT door a stranger's browser hits, and a results
        // list asks for a dozen of them at once.
        'grabit_thumbs' => (int) env('ATUTU_GRABIT_THUMBS_PER_MINUTE', 240),
    ],

    /*
     * The income universe reads the wallet ledger and groups every earning
     * reason into a small set of streams. Tiers are driven by trailing
     * 12-month income so a member's standing rises and falls with real work.
     * `discover_limit` caps results per type in the universal search.
     */
    'economy' => [
        'currency' => env('ATUTU_ECONOMY_CURRENCY', env('ATUTU_CURRENCY', 'ATT')),
        'leaderboard_limit' => (int) env('ATUTU_INCOME_LEADERBOARD_LIMIT', 20),
        'discover_limit' => (int) env('ATUTU_DISCOVER_LIMIT', 5),
        'tiers' => [
            ['key' => 'starter', 'label' => 'Starter', 'min' => 0],
            ['key' => 'earner', 'label' => 'Earner', 'min' => 100000],
            ['key' => 'professional', 'label' => 'Professional', 'min' => 500000],
            ['key' => 'high', 'label' => 'High earner', 'min' => 2000000],
            ['key' => 'elite', 'label' => 'Elite earner', 'min' => 10000000],
        ],
    ],

    /*
     * Unified receipts aggregate paid records from every service module.
     * Each adapter reads at most this many of the user's newest rows.
     */
    'invoices' => [
        'adapter_limit' => (int) env('ATUTU_INVOICE_ADAPTER_LIMIT', 200),
    ],

    /*
     * Mindfulness: Padee counting, Dhamma books, talks, videos and practice.
     * Media is admin-uploaded; local disks stream through the API so range
     * requests (seeking audio/video) work without a public storage link.
     */
    'mindfulness' => [
        'media_disk' => env('ATUTU_MINDFULNESS_MEDIA_DISK', 'local'),
        'cover_max_kb' => (int) env('ATUTU_MINDFULNESS_COVER_MAX_KB', 5120),
        'media_max_kb' => (int) env('ATUTU_MINDFULNESS_MEDIA_MAX_KB', 512000),
        'paded_sync_limit' => (int) env('ATUTU_MINDFULNESS_PADED_SYNC_LIMIT', 25),
        'meditation_sync_limit' => (int) env('ATUTU_MINDFULNESS_MEDITATION_SYNC_LIMIT', 25),
        'ai_history_window' => (int) env('ATUTU_MINDFULNESS_AI_HISTORY_WINDOW', 10),

        /*
         * Free Dhamma belongs to everyone, so any user may offer a book, talk,
         * video or practice guide. Offers stay out of the reading surfaces until
         * an editor approves them; switch `require_approval` off only for a
         * trusted pilot, and cap how much one person can push into the queue.
         * Approved offers credit loyalty points once per item through the
         * `mindfulness_contribution` earn source.
         */
        'contributions_enabled' => (bool) env('ATUTU_MINDFULNESS_CONTRIBUTIONS', true),
        'require_approval' => (bool) env('ATUTU_MINDFULNESS_REQUIRE_APPROVAL', true),
        'daily_contribution_limit' => (int) env('ATUTU_MINDFULNESS_DAILY_CONTRIBUTIONS', 5),
        'contribution_reward_points' => (int) env('ATUTU_MINDFULNESS_CONTRIBUTION_POINTS', 25),
    ],

    /*
     * Voice Recorder: a member's private library of captures, marks and tags.
     *
     * The disk stays private. A recording is streamed through a short-lived signed
     * route rather than a storage symlink, because an <audio> element cannot carry an
     * API token and a public path would outlive the member's intention to share it.
     *
     * Two ceilings, not one: `max_kb` bounds a single upload (a browser sends the
     * whole take in one request), `library_mb` bounds what one member keeps. The
     * library cap is what stops an unbounded recording habit from quietly becoming
     * the host's problem, and it is the number the app reports as remaining space.
     */
    'voice' => [
        'enabled' => (bool) env('ATUTU_VOICE_ENABLED', true),
        'disk' => env('ATUTU_VOICE_DISK', 'local'),
        'prefix' => env('ATUTU_VOICE_PREFIX', 'voice'),
        'max_kb' => (int) env('ATUTU_VOICE_MAX_KB', 204800),
        'library_mb' => (int) env('ATUTU_VOICE_LIBRARY_MB', 2048),
        'url_ttl' => (int) env('ATUTU_VOICE_URL_TTL', 900),
        'peaks' => (int) env('ATUTU_VOICE_PEAKS', 160),
        'page_size' => (int) env('ATUTU_VOICE_PAGE_SIZE', 50),
        'mark_limit' => (int) env('ATUTU_VOICE_MARK_LIMIT', 64),
        'tag_limit' => (int) env('ATUTU_VOICE_TAG_LIMIT', 40),
    ],

    // Bring-your-own Shadowsocks. Atutu stores the links its members export and never runs
    // a hop of its own, so these are library limits rather than capacity settings — and the
    // reason `reveal` is throttled separately in routes/api.php.
    'vpn' => [
        'enabled' => (bool) env('ATUTU_VPN_ENABLED', true),
        'max_servers' => (int) env('ATUTU_VPN_MAX_SERVERS', 24),
        'max_bypass_apps' => (int) env('ATUTU_VPN_MAX_BYPASS_APPS', 128),
        'max_bypass_subnets' => (int) env('ATUTU_VPN_MAX_BYPASS_SUBNETS', 64),
    ],

    // Idempotency-Key replay window for money-moving endpoints.
    'idempotency' => [
        'retention_days' => 7,
        'pending_timeout' => 300,
    ],

    // Slow-request logging threshold in milliseconds.
    'observability' => [
        'slow_request_ms' => 1000,
    ],

    // TTL (seconds) for cached catalog/membership reads.
    'cache' => [
        'catalog_categories_ttl' => 300,
        'membership_plans_ttl' => 300,
        'areas_ttl' => 300,

        /*
         * Conditional GET support for public catalogue endpoints. Responses
         * carry an ETag and a max-age; authenticated callers get a private
         * policy because catalogues may personalise saved/alerts data.
         */
        'http_enabled' => (bool) env('ATUTU_HTTP_CACHE', true),
        'http_ttl' => (int) env('ATUTU_HTTP_CACHE_TTL', 300),
        'http_stale_while_revalidate' => (int) env('ATUTU_HTTP_CACHE_SWR', 600),
    ],

    // Legacy /api is kept for older app builds; advertise the v1 successor.
    'api' => [
        'legacy_deprecated' => (bool) env('ATUTU_LEGACY_API_DEPRECATED', true),
        'legacy_sunset' => env('ATUTU_LEGACY_API_SUNSET', 'Sat, 31 Dec 2027 23:59:59 GMT'),
    ],

    /*
     * The life simulation. Synthetic citizens live inside the real platform: they
     * hold jobs, bid on gigs, buy groceries, rent rooms, queue for cinema seats and
     * post moments, by calling the same module services a member does.
     *
     * Every figure here is a safety rail rather than a tuning toy. The engine is
     * off by default, cannot spend the locked wallet reserve, and bounds how much
     * one citizen may move in a tick and in a simulated day.
     */
    'simulation' => [
        'enabled' => filter_var(env('ATUTU_SIM_ENABLED', false), FILTER_VALIDATE_BOOL),

        // The engine only ever runs for these markets, so a multi-country
        // deployment cannot accidentally simulate citizens in a live one.
        'countries' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('ATUTU_SIM_COUNTRIES', 'MM')),
        ))),

        // Refuse to seed or tick unless the app is not in production. Explicitly
        // lifting this also requires the payment driver to be mock.
        'allow_in_production' => filter_var(env('ATUTU_SIM_ALLOW_PRODUCTION', false), FILTER_VALIDATE_BOOL),

        'tick' => [
            // Simulated minutes advanced per scheduler tick. 5 keeps a day at
            // 288 ticks so `sim:day` finishes quickly while the clock still
            // crosses mealtimes and closing hours.
            'minutes' => max(1, (int) env('ATUTU_SIM_TICK_MINUTES', 5)),
            'citizens' => max(1, (int) env('ATUTU_SIM_CITIZENS_PER_TICK', 40)),
            'actions_per_citizen' => max(1, (int) env('ATUTU_SIM_ACTIONS_PER_CITIZEN', 1)),
            // A citizen idles when nothing scores above this, so urgency must be
            // real before money or a body clock gets spent. 0.10 because the
            // catalogue is work-led: supply-side actions (posting a vacancy,
            // requesting help) score low until growth rises, and a stricter
            // floor left the whole town idle for days.
            'min_score' => (float) env('ATUTU_SIM_MIN_SCORE', 0.10),
            'jitter' => min(1, max(0, (float) env('ATUTU_SIM_JITTER', 0.3))),
            // Wall-clock budget for one tick; the run stops early and reports it.
            'max_seconds' => max(1, (int) env('ATUTU_SIM_MAX_SECONDS', 50)),
        ],

        'day' => [
            // 288 five-minute ticks make one simulated day. A replay is allowed
            // far more wall-clock time than a scheduled tick because nobody is
            // waiting on it — it is how you watch a town live in one command.
            'ticks' => max(1, (int) env('ATUTU_SIM_DAY_TICKS', 288)),
            'max_seconds' => max(1, (int) env('ATUTU_SIM_DAY_MAX_SECONDS', 900)),
        ],

        'needs' => [
            // Points recovered per simulated hour while asleep, and the score
            // bands that make a need shout. 0 = satisfied, 100 = desperate.
            'sleep_recovery_per_hour' => (float) env('ATUTU_SIM_SLEEP_RECOVERY', 9),
            'critical_at' => 78,
            'rising_at' => 55,
        ],

        'money' => [
            'start_balance_min' => (int) env('ATUTU_SIM_START_MIN', 120000),
            'start_balance_max' => (int) env('ATUTU_SIM_START_MAX', 900000),
            'salary_min' => (int) env('ATUTU_SIM_SALARY_MIN', 180000),
            'salary_max' => (int) env('ATUTU_SIM_SALARY_MAX', 1200000),
            // Never spend into the locked reserve config('atutu.wallet.min_balance')
            // holds back, and keep this much extra cushion above it.
            'personal_cushion' => (int) env('ATUTU_SIM_CUSHION', 5000),
            'max_spend_per_tick' => (int) env('ATUTU_SIM_MAX_SPEND_TICK', 150000),
            'max_spend_per_day' => (int) env('ATUTU_SIM_MAX_SPEND_DAY', 400000),
            // Share of a wallet an employer keeps as payroll float; below this it
            // stops paying salaries and the citizen goes job-hunting.
            'employer_floor_bps' => (int) env('ATUTU_SIM_EMPLOYER_FLOOR_BPS', 2500),
        ],

        'citizens' => [
            'count' => max(1, (int) env('ATUTU_SIM_COUNT', 48)),
            // Reserved range: 0970-0000-NNNN. No real subscriber reaches it and
            // the factory refuses to overwrite a non-simulated account.
            'phone_block' => env('ATUTU_SIM_PHONE_BLOCK', '959700000'),
            'friend_edges' => max(1, (int) env('ATUTU_SIM_FRIENDS', 4)),
        ],

        'narration' => [
            // Template prose is always available; the AI pass only rewrites the
            // journal lines the member actually reads, under a call budget.
            'ai' => filter_var(env('ATUTU_SIM_AI_NARRATION', false), FILTER_VALIDATE_BOOL),
            'language' => env('ATUTU_SIM_AI_LANGUAGE', 'my'),
            'max_calls_per_run' => max(0, (int) env('ATUTU_SIM_AI_MAX_CALLS', 12)),
            'timeout_seconds' => max(1, (int) env('ATUTU_SIM_AI_TIMEOUT', 12)),
        ],

        'actions' => [
            // Per-category multipliers on the utility score, plus a disable list
            // so an activity can be switched off without deleting its class.
            'weights' => [
                'work' => (float) env('ATUTU_SIM_W_WORK', 1.0),
                'food' => (float) env('ATUTU_SIM_W_FOOD', 1.0),
                'housing' => (float) env('ATUTU_SIM_W_HOUSING', 1.0),
                'leisure' => (float) env('ATUTU_SIM_W_LEISURE', 1.0),
                'social' => (float) env('ATUTU_SIM_W_SOCIAL', 1.0),
                'errand' => (float) env('ATUTU_SIM_W_ERRAND', 1.0),
            ],
            'disabled' => array_values(array_filter(array_map(
                'trim',
                explode(',', (string) env('ATUTU_SIM_DISABLED', '')),
            ))),
        ],

        // Platform metrics describe real people; member surfaces show everyone so a
        // demo still looks alive. Toggling this never rewrites history.
        'exclude_from_analytics' => filter_var(env('ATUTU_SIM_EXCLUDE_FROM_ANALYTICS', true), FILTER_VALIDATE_BOOL),

        'journal_retention_days' => max(7, (int) env('ATUTU_SIM_JOURNAL_DAYS', 120)),
    ],

    'ai_layout' => [
        // Suggestions are stored either way; applying one rewrites a live record,
        // so it stays opt-in per environment.
        'enabled' => filter_var(env('ATUTU_AI_LAYOUT_ENABLED', false), FILTER_VALIDATE_BOOL),
        'apply' => filter_var(env('ATUTU_AI_LAYOUT_APPLY', false), FILTER_VALIDATE_BOOL),
        'auto_queue' => filter_var(env('ATUTU_AI_LAYOUT_AUTO_QUEUE', false), FILTER_VALIDATE_BOOL),
        'max_per_run' => max(0, (int) env('ATUTU_AI_LAYOUT_MAX_PER_RUN', 6)),
        'queue_per_target' => max(1, (int) env('ATUTU_AI_LAYOUT_QUEUE_PER_TARGET', 10)),
    ],
];
