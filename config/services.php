<?php

use App\Modules\Integrations\Ai\AiProviders;

/*
 * One block per AI provider, built from the platform registry so a provider
 * cannot exist in the admin console but be missing here. {PREFIX}_API_KEY,
 * _MODEL, _BASE_URL and _TIMEOUT configure each one; a key saved in
 * Settings > Integrations overrides the environment value at runtime.
 */
$ai = [
    'driver' => env('AI_DRIVER', 'gemini'),
    // Bounded retry for a provider that rate-limits or fails outright (408/409/425/429/5xx).
    // A refused prompt or bad key is permanent and is never retried.
    'retry_attempts' => (int) env('AI_RETRY_ATTEMPTS', 3),
    'retry_backoff_ms' => (int) env('AI_RETRY_BACKOFF_MS', 400),
];

foreach (AiProviders::all() as $name => $provider) {
    $ai[$name] = [
        'api_key' => (string) env($provider['env'].'_API_KEY', ''),
        'model' => (string) env($provider['env'].'_MODEL', $provider['model']),
        'base_url' => (string) env($provider['env'].'_BASE_URL', $provider['base_url']),
        'timeout' => (int) env($provider['env'].'_TIMEOUT', 30),
    ];
}

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'sms' => [
        'driver' => env('SMS_DRIVER', 'log'),
        // Bounded delivery retry for failing providers (log/fake never fail).
        'retry_attempts' => (int) env('SMS_RETRY_ATTEMPTS', 3),
        'retry_backoff_ms' => (int) env('SMS_RETRY_BACKOFF_MS', 100),
        'twilio' => [
            'sid' => env('TWILIO_ACCOUNT_SID'),
            'token' => env('TWILIO_AUTH_TOKEN'),
            'from' => env('TWILIO_FROM_NUMBER'),
        ],
    ],

    // Firebase Phone Authentication web config. These values are public by
    // design (they ship in the client SDK); ID tokens are verified server-side
    // against Google's JWKS using the project id, no service account needed.
    'firebase' => [
        'api_key' => env('FIREBASE_API_KEY', ''),
        'auth_domain' => env('FIREBASE_AUTH_DOMAIN', ''),
        'project_id' => env('FIREBASE_PROJECT_ID', ''),
        'app_id' => env('FIREBASE_APP_ID', ''),
        'messaging_sender_id' => env('FIREBASE_MESSAGING_SENDER_ID', ''),
    ],

    'ai' => $ai,

    'push' => [
        'driver' => env('PUSH_DRIVER', 'log'),
        'fcm' => [
            'credentials_path' => env('FCM_CREDENTIALS_PATH'),
            'credentials_json' => env('FCM_CREDENTIALS_JSON'),
        ],
        /*
         * Browser push (the web app's service worker). VAPID keys are generated on
         * the server with "php artisan web-push:keys" and kept out of .env, because
         * a private key does not belong in a versioned environment file.
         */
        'web' => [
            'keys_path' => env('WEB_PUSH_KEYS_PATH', storage_path('app/web-push')),
        ],
    ],

    'webhooks' => [
        /*
         * JSON array: [{"url":"https://example.com/hook","secret":"...",
         * "events":["message.created","call.started","user.registered"]}]
         * An endpoint without "events" receives every event.
         */
        'endpoints' => json_decode((string) env('WEBHOOK_ENDPOINTS', '[]'), true) ?: [],
    ],

];
