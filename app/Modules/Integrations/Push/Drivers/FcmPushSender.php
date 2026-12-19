<?php

namespace App\Modules\Integrations\Push\Drivers;

use App\Modules\Integrations\Push\Contracts\PushSender;
use App\Modules\Integrations\Push\Models\DeviceToken;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class FcmPushSender implements PushSender
{
    private ?string $accessToken = null;

    private ?Carbon $accessTokenExpiresAt = null;

    public function send(array $tokens, string $title, string $body, array $data = [], array $options = []): void
    {
        if ($tokens === []) {
            return;
        }

        $credentials = $this->credentials();

        if ($credentials === null) {
            throw new RuntimeException('Firebase credentials are not configured.');
        }

        $accessToken = $this->accessToken($credentials);
        $projectId = $credentials['project_id'] ?? null;

        if (! is_string($projectId) || $projectId === '') {
            throw new RuntimeException('Firebase project_id is missing from the service account.');
        }

        foreach ($tokens as $token) {
            $response = $this->deliver($accessToken, $projectId, $token, $title, $body, $data, $options);

            if ($response->status() === 401) {
                $this->accessToken = null;
                $this->accessTokenExpiresAt = null;
                $accessToken = $this->accessToken($credentials);
                $response = $this->deliver($accessToken, $projectId, $token, $title, $body, $data, $options);
            }

            if ($response->successful()) {
                DeviceToken::query()
                    ->where('token', $token)
                    ->update([
                        'last_sent_at' => now(),
                        'last_error' => null,
                        'last_error_at' => null,
                    ]);

                continue;
            }

            $errorCode = (string) (
                $response->json('error.details.0.errorCode')
                ?? $response->json('error.status')
                ?? 'push_failed'
            );

            if ($response->status() === 404 || in_array($errorCode, ['UNREGISTERED', 'SENDER_ID_MISMATCH'], true)) {
                DeviceToken::query()->where('token', $token)->delete();

                Log::warning('FCM token removed after a permanent delivery failure.', [
                    'status' => $response->status(),
                    'error' => $errorCode,
                ]);

                continue;
            }

            DeviceToken::query()
                ->where('token', $token)
                ->update([
                    'last_error' => mb_substr($errorCode, 0, 255),
                    'last_error_at' => now(),
                ]);

            Log::warning('FCM push failed.', [
                'status' => $response->status(),
                'body' => $errorCode,
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $options
     */
    private function deliver(
        string $accessToken,
        string $projectId,
        string $token,
        string $title,
        string $body,
        array $data,
        array $options = [],
    ): Response {
        return Http::withToken($accessToken)
            ->timeout(10)
            ->post("https://fcm.googleapis.com/v1/projects/{$projectId}/messages:send", [
                'message' => array_filter([
                    'token' => $token,
                    'notification' => ['title' => $title, 'body' => $body],
                    'data' => array_map(
                        static fn ($value) => (string) $value,
                        $data,
                    ),
                    'android' => $this->android($options),
                    'apns' => $this->apns($options),
                ], static fn ($value) => $value !== null),
            ]);
    }

    /**
     * A call ring is the one push that has to arrive on a locked, asleep phone, so it
     * names the channel the app raises above the rest and dies when the ringing does.
     *
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    private function android(array $options): array
    {
        $payload = [
            'priority' => ($options['priority'] ?? 'high') === 'normal' ? 'normal' : 'high',
        ];

        $notification = array_filter([
            'channel_id' => $options['channel_id'] ?? null,
            'tag' => $options['tag'] ?? null,
            'click_action' => $options['click_action'] ?? null,
            'notification_priority' => $options['notification_priority'] ?? null,
            'visibility' => $options['visibility'] ?? null,
            'sound' => $options['sound'] ?? null,
        ], static fn ($value) => $value !== null);

        if ($notification !== []) {
            $payload['notification'] = $notification;
        }

        if (isset($options['collapse_key'])) {
            $payload['collapse_key'] = (string) $options['collapse_key'];
        }

        if (isset($options['ttl'])) {
            $payload['ttl'] = max(1, (int) $options['ttl']).'s';
        }

        return $payload;
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    private function apns(array $options): array
    {
        $headers = [
            'apns-priority' => ($options['priority'] ?? 'high') === 'normal' ? '5' : '10',
            'apns-push-type' => 'alert',
        ];

        if (isset($options['collapse_key'])) {
            $headers['apns-collapse-id'] = (string) $options['collapse_key'];
        }

        return [
            'headers' => $headers,
            'payload' => ['aps' => ['sound' => 'default']],
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function credentials(): ?array
    {
        $json = config('services.push.fcm.credentials_json');

        if (is_string($json) && $json !== '') {
            $decoded = json_decode($json, true);

            return is_array($decoded) ? $decoded : null;
        }

        $path = config('services.push.fcm.credentials_path');

        if (! is_string($path) || $path === '' || ! is_file($path)) {
            return null;
        }

        $decoded = json_decode((string) file_get_contents($path), true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @param  array<string, mixed>  $credentials
     */
    private function accessToken(array $credentials): string
    {
        if ($this->accessToken !== null && $this->accessTokenExpiresAt?->isFuture()) {
            return $this->accessToken;
        }

        $header = $this->base64Url(json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
        $now = time();
        $claims = $this->base64Url(json_encode([
            'iss' => $credentials['client_email'] ?? '',
            'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
            'aud' => 'https://oauth2.googleapis.com/token',
            'iat' => $now,
            'exp' => $now + 3600,
        ]));

        openssl_sign(
            $header.'.'.$claims,
            $signature,
            (string) ($credentials['private_key'] ?? ''),
            OPENSSL_ALGO_SHA256,
        );

        $assertion = $header.'.'.$claims.'.'.$this->base64Url($signature);

        $response = Http::asForm()
            ->timeout(10)
            ->post('https://oauth2.googleapis.com/token', [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $assertion,
            ]);

        $response->throw();

        $this->accessToken = (string) $response->json('access_token');
        $this->accessTokenExpiresAt = now()->addSeconds(
            max(60, (int) $response->json('expires_in', 3600) - 60),
        );

        return $this->accessToken;
    }

    private function base64Url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
