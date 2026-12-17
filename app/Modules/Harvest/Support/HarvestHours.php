<?php

declare(strict_types=1);

namespace App\Modules\Harvest\Support;

/*
 * Turning `Mo-Fr 10:00-20:00; Sa 09:00-13:00; Su off` into the seven keys the
 * business page reads.
 *
 * OpenStreetMap writes opening hours in its own compact notation, and Atutu's hours
 * are a per-day map that the weekly table renders. Only the common shapes are
 * understood here — a day or a day range, a time range, "off", "24/7" — and
 * anything stranger returns null rather than a guess. A wrong "open until 2am"
 * sends people to a shut door, which is worse than no hours at all.
 */
final class HarvestHours
{
    private const DAYS = [
        'mo' => 0,
        'tu' => 1,
        'we' => 2,
        'th' => 3,
        'fr' => 4,
        'sa' => 5,
        'su' => 6,
    ];

    private const ORDER = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'];

    /**
     * @return null|array<string, string>
     */
    public static function fromString(?string $value): ?array
    {
        $raw = trim((string) $value);

        if ($raw === '') {
            return null;
        }

        $lower = mb_strtolower($raw);

        if (preg_match('/^(24\/7|24h|00:00-24:00|always open|open 24h)$/', $lower) === 1) {
            return array_fill_keys(self::ORDER, '24h');
        }

        $found = [];

        foreach (explode(';', $lower) as $segment) {
            $segment = trim($segment);

            // Public-holiday and seasonal qualifiers are not per-day facts.
            if ($segment === '' || preg_match('/^(ph|sh|holiday|season|easter)/', $segment) === 1) {
                continue;
            }

            $days = self::daysIn($segment);
            $time = self::timeIn($segment);

            if ($days === [] || $time === null) {
                continue;
            }

            foreach ($days as $index) {
                $found[self::ORDER[$index]] = $time;
            }
        }

        if ($found === []) {
            return null;
        }

        // A day the source never mentioned is closed, not blank: the weekly table
        // reads a missing key as "Closed", which is the honest answer.
        $hours = [];

        foreach (self::ORDER as $index => $key) {
            $hours[$key] = $found[$key] ?? 'closed';
        }

        return $hours;
    }

    /**
     * @return list<int>
     */
    private static function daysIn(string $segment): array
    {
        // The day part is everything before the first digit: "mo-fr", "mo,we,fr".
        $head = trim((string) preg_split('/\d/', $segment, 2)[0]);

        if ($head === '') {
            return [];
        }

        $days = [];

        foreach (explode(',', $head) as $part) {
            $part = trim((string) preg_replace('/\s+/', '', $part));

            if (preg_match('/^([a-z]{2})(?:-([a-z]{2}))?$/', $part, $matches) !== 1) {
                continue;
            }

            $from = self::DAYS[$matches[1]] ?? null;

            if ($from === null) {
                continue;
            }

            $to = isset($matches[2]) && $matches[2] !== '' ? (self::DAYS[$matches[2]] ?? null) : null;

            if ($to === null) {
                $days[] = $from;

                continue;
            }

            // "fr-mo" wraps the weekend, so the span is read in both halves.
            foreach ($to >= $from ? range($from, $to) : [...range($from, 6), ...range(0, $to)] as $index) {
                $days[] = $index;
            }
        }

        return array_values(array_unique($days));
    }

    private static function timeIn(string $segment): ?string
    {
        if (preg_match('/\b(\d{1,2})[:.](\d{2})\s*-\s*(\d{1,2})[:.](\d{2})\b/', $segment, $range) === 1) {
            $open = self::clock($range[1], $range[2]);
            $close = self::clock($range[3], $range[4]);

            if ($open !== null && $close !== null) {
                return $open.'-'.$close;
            }

            return null;
        }

        if (preg_match('/\b24\/7\b|\b24h\b/', $segment) === 1) {
            return '24h';
        }

        return preg_match('/\boff\b|\bclosed\b/', $segment) === 1 ? 'closed' : null;
    }

    private static function clock(string $hour, string $minute): ?string
    {
        $h = (int) $hour;
        $m = (int) $minute;

        // "24:00" is how a source writes closing at midnight.
        if ($h === 24 && $m === 0) {
            return '24:00';
        }

        if ($h > 23 || $m > 59) {
            return null;
        }

        return sprintf('%02d:%02d', $h, $m);
    }
}
