<?php

namespace App\Modules\Mingalarpar\Services;

use App\Modules\Mingalarpar\Models\MingalarparCard;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class MingalarparTokenService
{
    /**
     * @return array{token: string, expires_at: string, ttl: int}
     */
    public function issue(MingalarparCard $card): array
    {
        $ttl = max(30, (int) config('mingalarpar.qr_ttl', 300));
        $expiresAt = now()->addSeconds($ttl);

        $token = Crypt::encryptString(json_encode([
            'card_id' => $card->id,
            'user_id' => $card->user_id,
            'exp' => $expiresAt->getTimestamp(),
            'nonce' => Str::random(16),
        ], JSON_THROW_ON_ERROR));

        return [
            'token' => $token,
            'expires_at' => $expiresAt->toIso8601String(),
            'ttl' => $ttl,
        ];
    }

    /**
     * @return array{card_id: int, user_id: int, exp: int, nonce: string}
     */
    public function parse(string $token): array
    {
        try {
            $payload = json_decode(Crypt::decryptString($token), true, 512, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            throw ValidationException::withMessages([
                'token' => ['This Mingalarpar card code is invalid.'],
            ]);
        }

        if (! is_array($payload)
            || ! isset($payload['card_id'], $payload['user_id'], $payload['exp'])
            || ! is_numeric($payload['card_id'])
            || ! is_numeric($payload['user_id'])
            || ! is_numeric($payload['exp'])) {
            throw ValidationException::withMessages([
                'token' => ['This Mingalarpar card code is invalid.'],
            ]);
        }

        if ((int) $payload['exp'] < now()->getTimestamp()) {
            throw ValidationException::withMessages([
                'token' => ['This card code has expired. Ask the cardholder to show a fresh QR code.'],
            ]);
        }

        return [
            'card_id' => (int) $payload['card_id'],
            'user_id' => (int) $payload['user_id'],
            'exp' => (int) $payload['exp'],
            'nonce' => (string) ($payload['nonce'] ?? ''),
        ];
    }
}
