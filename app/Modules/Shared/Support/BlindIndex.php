<?php

namespace App\Modules\Shared\Support;

/**
 * Deterministic HMAC tokens that allow equality lookups on encrypted
 * columns (login by phone, unique usernames, admin search) without
 * storing the plaintext value.
 */
final class BlindIndex
{
    public static function phone(?string $value): ?string
    {
        $value = trim((string) $value);

        if ($value === '') {
            return null;
        }

        $normalized = Phone::normalize($value);

        return self::hash($normalized !== '' ? $normalized : $value);
    }

    public static function username(?string $value): ?string
    {
        $value = strtolower(ltrim(trim((string) $value), '@'));

        return $value === '' ? null : self::hash($value);
    }

    public static function email(?string $value): ?string
    {
        $value = strtolower(trim((string) $value));

        return $value === '' ? null : self::hash($value);
    }

    public static function name(?string $value): ?string
    {
        $collapsed = preg_replace('/\s+/', ' ', trim((string) $value)) ?? '';
        $value = strtolower($collapsed);

        return $value === '' ? null : self::hash($value);
    }

    public static function hash(string $value): string
    {
        return hash_hmac('sha256', $value, self::key());
    }

    /**
     * The blind index key must stay stable for the lifetime of the data;
     * changing it makes every existing index unusable.
     */
    private static function key(): string
    {
        $configured = (string) config('atutu.blind_index_key', '');
        $base = $configured !== '' ? $configured : (string) config('app.key', '');

        return hash_hmac('sha256', 'atutu:user-pii:blind-index:v1', $base);
    }
}
