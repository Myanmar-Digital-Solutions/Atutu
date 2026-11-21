<?php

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

    'ai' => [
        'driver' => env('AI_DRIVER', 'gemini'),
        'gemini' => [
            'api_key' => env('GEMINI_API_KEY'),
            'model' => env('GEMINI_MODEL', 'gemini-3.8-flash'),
            'base_url' => env('GEMINI_BASE_URL', 'https://generativelanguage.googleapis.com/v1beta'),
            'timeout' => (int) env('GEMINI_TIMEOUT', 30),
        ],
    ],

    'push' => [
        'driver' => env('PUSH_DRIVER', 'log'),
        'fcm' => [
            'credentials_path' => env('FCM_CREDENTIALS_PATH'),
            'credentials_json' => env('FCM_CREDENTIALS_JSON'),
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
