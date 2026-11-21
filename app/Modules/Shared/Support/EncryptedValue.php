<?php

namespace App\Modules\Shared\Support;

use Illuminate\Support\Facades\Crypt;
use Throwable;

/**
 * Application-level encryption for user PII stored in the database.
 *
 * Values carry an explicit version prefix so plaintext rows written before
 * encryption was introduced can still be read and migrated safely.
 */
final class EncryptedValue
{
    public const PREFIX = 'enc:v1:';

    public static function encrypt(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return self::PREFIX.Crypt::encryptString($value);
    }

    public static function decrypt(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (! str_starts_with($value, self::PREFIX)) {
            return $value;
        }

        try {
            return Crypt::decryptString(substr($value, strlen(self::PREFIX)));
        } catch (Throwable) {
            return null;
        }
    }
}
