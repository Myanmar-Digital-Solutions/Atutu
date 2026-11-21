<?php

namespace App\Modules\Wallet\Services;

use App\Modules\Users\Models\User;
use Illuminate\Validation\ValidationException;

class WalletPayCodeService
{
    /**
     * @return array{token: string, payload: string, expires_at: string}
     */
    public function issue(User $user): array
    {
        $seconds = max(60, (int) config('atutu.wallet.pay_code_ttl', 3600));
        $expiresAt = now()->addSeconds($seconds);
        $body = 'v1:'.$user->id.':'.$expiresAt->getTimestamp();
        $encoded = $this->encode($body);
        $token = $encoded.'.'.$this->encode(
            hash_hmac('sha256', $encoded, $this->key(), true),
        );

        return [
            'token' => $token,
            'payload' => 'atutu://pay/'.$token,
            'expires_at' => $expiresAt->toIso8601String(),
        ];
    }

    public function resolve(string $token): User
    {
        $token = trim($token);

        if (str_starts_with($token, 'atutu://pay/')) {
            $token = substr($token, strlen('atutu://pay/'));
        } elseif (str_contains($token, 't=')) {
            parse_str((string) parse_url($token, PHP_URL_QUERY), $query);
            $token = trim((string) ($query['t'] ?? ''));
        }

        $parts = explode('.', $token);

        if (count($parts) !== 2) {
            $this->invalid();
        }

        $expected = $this->encode(
            hash_hmac('sha256', $parts[0], $this->key(), true),
        );

        if (! hash_equals($expected, $parts[1])) {
            $this->invalid();
        }

        $decoded = $this->decode($parts[0]);
        $segments = $decoded === false ? [] : explode(':', $decoded);

        if (count($segments) !== 3 || $segments[0] !== 'v1') {
            $this->invalid();
        }

        [$version, $userId, $expiresAt] = $segments;

        if ((int) $expiresAt < now()->getTimestamp()) {
            throw ValidationException::withMessages([
                'token' => ['This pay code has expired. Ask for a fresh one.'],
            ]);
        }

        $user = User::query()->find((int) $userId);

        if ($user === null || $user->isBanned() || $user->isDeactivated()) {
            $this->invalid();
        }

        return $user;
    }

    private function invalid(): never
    {
        throw ValidationException::withMessages([
            'token' => ['This is not a valid AtutuPay code.'],
        ]);
    }

    private function key(): string
    {
        return (string) config('app.key');
    }

    private function encode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private function decode(string $value): string|false
    {
        $padded = str_pad(strtr($value, '-_', '+/'), (int) ceil(strlen($value) / 4) * 4, '=');

        return base64_decode($padded, true);
    }
}
