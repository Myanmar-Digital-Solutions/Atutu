<?php

declare(strict_types=1);

namespace App\Modules\Harvest\Support;

/**
 * Whether a proposal is the same content the platform already saw.
 *
 * Key order is framework noise — a feed that reorders its JSON is not a change to
 * a bus fare — so the payload is canonicalized before it is hashed. Field names are
 * kept because a rename that drops the phone number is exactly the kind of change
 * an admin should be told about.
 */
final class HarvestFingerprint
{
    /**
     * @param  array<string, mixed>  $fields
     */
    public static function of(array $fields): string
    {
        return substr(hash('sha256', self::encode(self::normalize($fields))), 0, 64);
    }

    /**
     * @param  array<array-key, mixed>  $value
     * @return array<array-key, mixed>
     */
    private static function normalize(array $value): array
    {
        $normalized = [];

        foreach ($value as $key => $item) {
            $item = self::scalar($item instanceof \DateTimeInterface ? $item->format('Y-m-d H:i:s') : $item);

            if (is_array($item)) {
                $item = self::normalize($item);
            }

            $normalized[(string) $key] = $item;
        }

        ksort($normalized);

        return $normalized;
    }

    private static function scalar(mixed $value): mixed
    {
        if (is_bool($value)) {
            return $value ? 1 : 0;
        }

        if (is_float($value)) {
            // 16.840900 and 16.8409 are one coordinate, not a moved bus stop.
            return round($value, 6);
        }

        if (is_string($value)) {
            $trimmed = trim(preg_replace('/\s+/u', ' ', $value) ?? $value);

            return $trimmed === '' ? null : $trimmed;
        }

        return $value;
    }

    /**
     * @param  array<array-key, mixed>  $value
     */
    private static function encode(array $value): string
    {
        return (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
