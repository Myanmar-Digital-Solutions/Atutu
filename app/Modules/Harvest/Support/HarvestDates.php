<?php

declare(strict_types=1);

namespace App\Modules\Harvest\Support;

use Illuminate\Support\Carbon;

/*
 * Dates as the internet writes them.
 *
 * A season page says "Sat 20 Dec, 7pm", a feed says "2026-12-20T13:00:00Z" and a
 * fare board says "19/11/2026". All three have to land in a `starts_at` that a
 * member reads as their own evening, so anything without an explicit zone is
 * taken in the market timezone rather than UTC — a 7pm show parsed as UTC is a
 * show that appears to start at 1am, and that is the kind of wrong the queue
 * would approve without noticing.
 */
final class HarvestDates
{
    public static function parse(?string $value, ?string $timezone = null): ?Carbon
    {
        $raw = trim((string) $value);

        if ($raw === '' || mb_strlen($raw) < 6) {
            return null;
        }

        // "7pm" alone is never a date; refuse rather than default to today.
        if (preg_match('/^\d{1,2}(:\d{2})?\s*(am|pm)$/i', $raw) === 1) {
            return null;
        }

        $raw = (string) preg_replace('/\s*(on|at)\s+/i', ' ', $raw);
        $raw = str_replace(['–', '—'], '-', $raw);

        $timezone ??= (string) config('atutu.mini_apps.timezone', 'Asia/Yangon');

        foreach (self::formats($raw) as $candidate) {
            foreach (['Y-m-d H:i:s', 'Y-m-d\TH:i:s', 'Y-m-d H:i', 'Y-m-d', 'd/m/Y', 'd.m.Y', 'm/d/Y'] as $mask) {
                try {
                    $parsed = Carbon::createFromFormat($mask, $candidate, $timezone);
                } catch (\Throwable) {
                    continue;
                }

                return $parsed->setTime((int) $parsed->format('H'), (int) $parsed->format('i'), 0);
            }

            if (preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}/', $candidate) === 1) {
                try {
                    return Carbon::parse($candidate, $timezone)->setSeconds(0);
                } catch (\Throwable) {
                    continue;
                }
            }
        }

        try {
            return Carbon::parse($raw, $timezone)->setSeconds(0);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * A clock time a source wrote beside a date, e.g. "10:00-22:00" or "from 6pm".
     */
    public static function clock(?string $value, ?string $default = null): ?string
    {
        $raw = trim((string) $value);

        if ($raw === '') {
            return $default;
        }

        if (preg_match('/(\d{1,2}):(\d{2})/', $raw, $matches) === 1) {
            $hour = (int) $matches[1];
            $minute = (int) $matches[2];

            if ($hour <= 23 && $minute <= 59) {
                return sprintf('%02d:%02d', $hour, $minute);
            }
        }

        if (preg_match('/(\d{1,2})\s*(am|pm)/i', $raw, $matches) === 1) {
            $hour = (int) $matches[1] % 12;

            if (strtolower($matches[2]) === 'pm') {
                $hour += 12;
            }

            return sprintf('%02d:00', $hour);
        }

        return $default;
    }

    public static function date(?string $value): ?string
    {
        return self::parse($value)?->toDateString();
    }

    /**
     * @return list<string>
     */
    private static function formats(string $raw): array
    {
        $candidates = [$raw];

        // "7pm" and "7.30pm" are written where a clock would use a colon.
        $candidates[] = (string) preg_replace('/(\d{1,2})\.(\d{2})\s*(am|pm)/i', '$1:$2$3', $raw);
        $candidates[] = (string) preg_replace('/,?\s*(\d{1,2})(?::(\d{2}))?\s*(am|pm)/i', ' $1:$2$3', $raw);

        return array_values(array_unique(array_filter($candidates)));
    }
}
