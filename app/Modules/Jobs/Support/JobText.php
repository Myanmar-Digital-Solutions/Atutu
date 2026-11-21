<?php

namespace App\Modules\Jobs\Support;

use Illuminate\Support\Str;

/**
 * Small text normalisers shared by the Jobs v3 services.
 */
class JobText
{
    /**
     * @param  array<int, mixed>  $values
     * @return list<string>
     */
    public static function list(?array $values, int $cap = 20, int $maxLength = 60): array
    {
        $clean = [];

        foreach ($values ?? [] as $value) {
            $item = Str::lower(trim((string) $value));

            if ($item === '' || mb_strlen($item) > $maxLength || in_array($item, $clean, true)) {
                continue;
            }

            $clean[] = $item;

            if (count($clean) >= $cap) {
                break;
            }
        }

        return $clean;
    }

    /**
     * @param  array<int, mixed>|null  $values
     * @return list<string>
     */
    public static function unique(?array $values, int $cap = 20, int $maxLength = 160): array
    {
        $clean = [];

        foreach ($values ?? [] as $value) {
            $item = trim((string) $value);

            if ($item === '' || mb_strlen($item) > $maxLength) {
                continue;
            }

            $item = Str::ucfirst($item);

            if (! in_array($item, $clean, true)) {
                $clean[] = $item;
            }

            if (count($clean) >= $cap) {
                break;
            }
        }

        return $clean;
    }

    public static function nullify(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }

    public static function url(mixed $value): ?string
    {
        $value = self::nullify($value);

        if ($value === null) {
            return null;
        }

        return preg_match('#^https?://#i', $value) === 1 ? $value : 'https://'.$value;
    }
}
