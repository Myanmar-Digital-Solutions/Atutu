<?php

namespace App\Modules\Shared\Support;

final class Phone
{
    /**
     * Normalize a user-entered number to E.164. Local numbers that start with
     * 0 are expanded using the configured country code (Myanmar by default).
     */
    public static function normalize(string $value): string
    {
        return ContactPhone::toE164(
            $value,
            (string) config('atutu.default_country_code', '95'),
        ) ?? '';
    }

    public static function isValid(string $value): bool
    {
        return (bool) preg_match('/^\+[1-9]\d{7,14}$/', self::normalize($value));
    }
}
