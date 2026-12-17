<?php

declare(strict_types=1);

namespace App\Modules\Harvest\Support;

use Illuminate\Support\Str;

/*
 * Reading a field from data somebody else shaped.
 *
 * Open data uses whatever key its author liked best — `name`, `shop`, `operator`,
 * `addr:street` — and the same feed changes them between releases. These readers
 * take a list of aliases and return a normalized value, so a normalizer states
 * what it wants rather than hand-poking at arrays, and a new key is one more alias
 * instead of a rewrite.
 */
final class HarvestReader
{
    /**
     * @param  array<string, mixed>  $row
     * @param  list<string>  $keys
     */
    public static function text(array $row, array $keys, int $limit = 500, ?string $default = null): ?string
    {
        foreach ($keys as $key) {
            $value = self::valueOf($row, $key);

            if (! is_string($value) && ! is_numeric($value)) {
                continue;
            }

            $text = trim(preg_replace('/\s+/u', ' ', (string) $value) ?? (string) $value);

            if ($text !== '') {
                return Str::limit($text, $limit, '');
            }
        }

        return $default;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    public static function number(array $row, array $keys, ?int $min = null, ?int $max = null): ?int
    {
        foreach ($keys as $key) {
            $value = self::valueOf($row, $key);

            if ($value === null || $value === '' || is_array($value)) {
                continue;
            }

            // "1,200 kyat", "Ks 800" and "450" all mean the same number.
            $digits = (string) preg_replace('/[^\d.-]/u', '', str_replace(',', '', (string) $value));
            $parsed = is_numeric($digits) ? (int) round((float) $digits) : null;

            if ($parsed === null) {
                continue;
            }

            if ($min !== null && $parsed < $min) {
                continue;
            }

            if ($max !== null && $parsed > $max) {
                continue;
            }

            return $parsed;
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    public static function decimal(array $row, array $keys, ?float $min = null, ?float $max = null): ?float
    {
        foreach ($keys as $key) {
            $value = self::valueOf($row, $key);

            if (! is_numeric($value)) {
                continue;
            }

            $parsed = (float) $value;

            if ($min !== null && $parsed < $min) {
                continue;
            }

            if ($max !== null && $parsed > $max) {
                continue;
            }

            return $parsed;
        }

        return null;
    }

    /**
     * A phone the platform can dial: digits, a leading + and nothing else.
     *
     * @param  array<string, mixed>  $row
     */
    public static function phone(array $row, array $keys): ?string
    {
        $raw = self::text($row, $keys, 60);

        if ($raw === null) {
            return null;
        }

        // Several numbers in one tag are alternatives; the first is what to try.
        $first = trim((string) preg_split('/[;,\/]| or /iu', $raw)[0]);
        $clean = (string) preg_replace('/[^\d+]/u', '', $first);

        if ($clean === '' || $clean === '+') {
            return null;
        }

        return Str::limit($clean, 40, '');
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<string>  $keys
     * @return list<string>
     */
    public static function list(array $row, array $keys, int $limit = 20): array
    {
        foreach ($keys as $key) {
            $value = self::valueOf($row, $key);

            if (is_array($value)) {
                $items = $value;
            } elseif (is_string($value)) {
                $items = preg_split('/[,;|\n]/u', $value) ?: [];
            } else {
                continue;
            }

            $clean = array_values(array_unique(array_filter(array_map(
                static fn (mixed $item): ?string => is_scalar($item)
                    ? (trim((string) $item) !== '' ? trim((string) $item) : null)
                    : null,
                $items,
            ))));

            if ($clean !== []) {
                return array_slice($clean, 0, $limit);
            }
        }

        return [];
    }

    /**
     * @param  array<string, mixed>  $row
     */
    public static function url(array $row, array $keys): ?string
    {
        foreach ($keys as $key) {
            $value = self::valueOf($row, $key);

            if (! is_string($value)) {
                continue;
            }

            $url = trim($value);

            if ($url === '') {
                continue;
            }

            if (Str::startsWith($url, '//')) {
                $url = 'https:'.$url;
            } elseif (! Str::startsWith($url, ['http://', 'https://'])) {
                $url = 'https://'.ltrim($url, '/');
            }

            if (filter_var($url, FILTER_VALIDATE_URL) === false) {
                continue;
            }

            // A harvested page is only ever a link out, never an embed.
            return Str::startsWith($url, 'https://') ? $url : 'https://'.substr($url, 7);
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    public static function any(array $row, array $keys, int $limit = 300): ?string
    {
        return self::text($row, $keys, $limit);
    }

    /**
     * How many of the wanted fields are present, as the queue's confidence bar.
     *
     * @param  array<string, mixed>  $fields
     */
    public static function completeness(array $fields, int $min = 0, int $max = 100): int
    {
        $total = count($fields);

        if ($total === 0) {
            return $min;
        }

        $filled = count(array_filter(
            $fields,
            static fn (mixed $value): bool => $value !== null && $value !== '' && $value !== [],
        ));

        return (int) round($min + (($max - $min) * ($filled / $total)));
    }

    /**
     * A dot path into a raw row, with the flat key as a fallback so that
     * `tags.name` and a row that simply has `name` both work.
     *
     * @param  array<string, mixed>  $row
     */
    private static function valueOf(array $row, string $key): mixed
    {
        if (array_key_exists($key, $row)) {
            return $row[$key];
        }

        $value = data_get($row, $key);

        if ($value !== null) {
            return $value;
        }

        // `addr:street` is often flattened to `addr_street` by exporters.
        return $row[str_replace(['.', ':'], '_', $key)] ?? null;
    }
}
