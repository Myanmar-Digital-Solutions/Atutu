<?php

namespace App\Modules\Settings\Http\Controllers;

use App\Modules\MiniApps\Support\MiniAppPalette;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Users\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ClientConfigController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        return response()->json([
            'auth' => $this->auth(),
            'realtime' => $this->realtime($request),
            'mini_apps' => [
                'accents' => MiniAppPalette::map(),
            ],
            'calls' => [
                'enabled' => (bool) config('atutu.calls.enabled', true),
                'video_enabled' => (bool) config('atutu.calls.video_enabled', true),
                'recording_enabled' => (bool) config('atutu.calls.recording_enabled', false),
                'ringing_timeout' => max(10, (int) config('atutu.calls.ringing_timeout', 90)),
                'max_duration_minutes' => max(0, (int) config('atutu.calls.max_duration_minutes', 0)),
                'ice_transport_policy' => config('atutu.calls.force_relay', false) ? 'relay' : 'all',
                'ice_servers' => $this->iceServers(),
            ],
            'messaging' => [
                'message_max_length' => (int) config('atutu.conversations.message_max_length', 4096),
                'media_max_kb' => (int) config('atutu.conversations.media_max_kb', 25600),
            ],
            'analytics' => $this->analytics(),
        ]);
    }

    /**
     * Public pre-login auth configuration (OTP provider + Firebase web config).
     */
    public function authConfig(): JsonResponse
    {
        return response()->json($this->auth() + ['analytics' => $this->analytics()]);
    }

    /**
     * @return array<string, mixed>
     */
    private function auth(): array
    {
        $projectId = trim((string) config('services.firebase.project_id', ''));
        $apiKey = trim((string) config('services.firebase.api_key', ''));
        $enabled = config('services.sms.driver') === 'firebase' && $projectId !== '' && $apiKey !== '';

        $authDomain = trim((string) config('services.firebase.auth_domain', ''));
        $appId = trim((string) config('services.firebase.app_id', ''));

        $firebase = [
            'apiKey' => $apiKey,
            'authDomain' => $authDomain !== '' ? $authDomain : $projectId.'.firebaseapp.com',
            'projectId' => $projectId,
            'messagingSenderId' => trim((string) config('services.firebase.messaging_sender_id', '')),
        ];

        // The JS SDK only accepts a registered Web app ID; an Android/iOS ID
        // makes the SDK look up a config that does not exist for this client.
        if (preg_match('/^1:\d+:web:/', $appId) === 1) {
            $firebase['appId'] = $appId;
        }

        return [
            'otp_provider' => $enabled ? 'firebase' : 'sms',
            'fallback_otp_enabled' => trim((string) config('atutu.otp.fallback_code', '')) !== '',
            'email_otp_enabled' => (bool) config('atutu.otp.email_login', true),
            'email_registration' => (bool) config('atutu.security.registration_enabled', true),
            'default_country_code' => (string) config('atutu.default_country_code', '95'),
            'account_types' => User::accountTypeOptions(),
            'token_refresh_enabled' => true,
            'access_token_ttl_seconds' => $this->ttlSeconds('atutu.auth.access_token_ttl', 720),
            'refresh_token_ttl_seconds' => $this->ttlSeconds('atutu.auth.refresh_token_ttl', 43200),
            'firebase' => $enabled ? $firebase : null,
        ];
    }

    private function ttlSeconds(string $key, int $fallbackMinutes): ?int
    {
        $minutes = (int) config($key, $fallbackMinutes);

        return $minutes > 0 ? $minutes * 60 : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function analytics(): array
    {
        $id = trim((string) config('atutu.analytics.google_analytics_id', ''));
        $enabled = (bool) config('atutu.analytics.enabled', false) && $id !== '';

        return [
            'enabled' => $enabled,
            'google_analytics_id' => $id,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function realtime(Request $request): array
    {
        $key = trim((string) config('atutu.realtime.key', ''));
        $enabled = (bool) config('atutu.realtime.enabled', false) && $key !== '';

        if (! $enabled) {
            return ['enabled' => false, 'key' => null, 'url' => null];
        }

        $url = trim((string) config('atutu.realtime.url', ''));

        return [
            'enabled' => true,
            'key' => $key,
            'url' => $url !== '' ? $url : $this->derivedRealtimeUrl($request),
        ];
    }

    /**
     * HTTPS pages are assumed to reach Reverb through a same-origin proxy
     * (Apache/Nginx forwarding /app/ to Reverb), so they keep the default
     * port. Plain HTTP pages connect straight to the Reverb listener, which
     * usually runs on its own port (8080) next to Apache on :80.
     */
    private function derivedRealtimeUrl(Request $request): string
    {
        $scheme = $request->isSecure() ? 'wss' : 'ws';
        $socketPort = (int) config('reverb.servers.reverb.port', 8080);

        if ($request->isSecure() || $socketPort <= 0 || $socketPort === 443) {
            return $scheme.'://'.$request->getHost();
        }

        return $scheme.'://'.$request->getHost().':'.$socketPort;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function iceServers(): array
    {
        $stun = config('atutu.calls.stun_urls', []);
        $stun = is_array($stun) ? $stun : preg_split('/[\r\n,]+/', (string) $stun);
        $stun = array_values(array_filter(array_map(
            static fn ($url) => trim((string) $url),
            $stun ?: [],
        ), static fn (string $url) => $url !== ''));

        $servers = [];

        if ($stun !== []) {
            $servers[] = ['urls' => $stun];
        }

        $turnUrl = trim((string) config('atutu.calls.turn_url', ''));
        $turnUsername = trim((string) config('atutu.calls.turn_username', ''));
        $turnPassword = (string) config('atutu.calls.turn_password', '');

        if ($turnUrl !== '') {
            $servers[] = array_filter([
                'urls' => [$turnUrl],
                'username' => $turnUsername !== '' ? $turnUsername : null,
                'credential' => $turnPassword !== '' ? $turnPassword : null,
            ], static fn ($value) => $value !== null);
        }

        return $servers;
    }
}
