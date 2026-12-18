<?php

namespace App\Modules\Calendar\Support;

/**
 * The astronomical primitives the Burmese almanac is built on: the instant of a
 * new or full moon, and the sun's position against the fixed stars.
 *
 * Everything here is computed, never looked up, because a hundred-year calendar
 * cannot be shipped as a table of hand-typed values. The methods are the standard
 * truncated series from Meeus, "Astronomical Algorithms" (Ch. 25 for the sun,
 * Ch. 49 for syzygies), which give the moon's phase to a couple of minutes and
 * the sun's longitude to about a hundredth of a degree — far inside the day-level
 * resolution an almanac needs.
 *
 * Two honest limits belong in the same breath as the numbers:
 *
 * - The *civil* Burmese month boundaries and the proclaimed Thingyan dates are set
 *   each year by the Myanmar Calendar Advisory Board, which adjusts its intercalation
 *   schedule rather than publishing a formula. A computation can therefore agree with
 *   the printed almanac on the great majority of days and differ by one at a boundary.
 *   Callers get `computed` on every value, and `BurmeseCalendar` reads an override
 *   table so a proclaimed date always wins over the arithmetic.
 * - Syzygy instants are ephemeris times (TT). ΔT is under two minutes in the twentieth
 *   century and grows about a second a year after that, which is ignored: it cannot
 *   move a date except for a moon that is new within minutes of local midnight.
 */
final class SolarLunar
{
    /** Myanmar Standard Time is UTC+6:30 the whole year; the country has no summer time. */
    public const MMT_OFFSET_HOURS = 6.5;

    /** Julian Ephemeris Day of the mean new moon of 2000 January 6.14 (Meeus, Ch. 49). */
    public const NEW_MOON_EPOCH = 2451550.09766;

    /** Mean synodic month in days — the same figure the Thandeikta system itself defines. */
    public const SYNODIC_MONTH = 29.530588861;

    private const J2000 = 2451545.0;

    /** Lahiri (Chitrapaksha) ayanamsa at J2000.0 in degrees. */
    private const AYANAMSA_J2000 = 23.8539;

    /** General precession in longitude, degrees per Julian century. */
    private const PRECESSION_PER_CENTURY = 1.396971;

    /**
     * Julian Day Number of a proleptic-Gregorian calendar date (noon, so the integer
     * is the same one the astronomer's day count uses).
     */
    public static function jdNumber(int $year, int $month, int $day): float
    {
        $a = intdiv(14 - $month, 12);
        $y = $year + 4800 - $a;
        $m = $month + 12 * $a - 3;

        return $day
            + intdiv(153 * $m + 2, 5)
            + 365 * $y
            + intdiv($y, 4)
            - intdiv($y, 100)
            + intdiv($y, 400)
            - 32045;
    }

    /**
     * Julian Day for a wall-clock time in Myanmar, which is how a lunar day is
     * actually counted: by what the sky looks like at the local morning.
     */
    public static function jdAtMyanmarTime(int $year, int $month, int $day, float $hour = 6.0): float
    {
        $ut = $hour - self::MMT_OFFSET_HOURS;
        $jd = self::jdNumber($year, $month, $day);

        // A negative wall offset crosses into the previous civil day.
        if ($ut < 0) {
            $jd -= 1.0;
            $ut += 24.0;
        }

        return $jd + ($ut - 12.0) / 24.0;
    }

    /** The Myanmar calendar date a Julian Day falls on, as `Y-m-d`. */
    public static function dateAtMyanmarTime(float $jd): string
    {
        $local = $jd + self::MMT_OFFSET_HOURS / 24.0 + 0.5;
        $z = (int) floor($local);
        $f = $local - $z;
        $alpha = (int) floor((float) ($z - 1867216) / 36524.25);
        $a = $z + 1 + $alpha - intdiv($alpha, 4);
        $b = $a + 1524;
        $c = (int) floor((float) ($b - 122.1) / 365.25);
        $d = (int) floor(365.25 * $c);
        $e = (int) floor((float) ($b - $d) / 30.6001);

        $day = $b - $d - (int) floor(30.6001 * $e) + (int) $f;
        $month = $e < 14 ? $e - 1 : $e - 13;
        $year = $month > 2 ? $c - 4716 : $c - 4715;

        return sprintf('%04d-%02d-%02d', $year, $month, $day);
    }

    /**
     * Apparent geocentric longitude of the sun in degrees, measured from the
     * tropical equinox (Meeus Ch. 25, low precision).
     */
    public static function sunLongitude(float $jd): float
    {
        $t = ($jd - self::J2000) / 36525.0;
        $t2 = $t * $t;

        $l0 = fmod(280.4664567 + 36000.76983 * $t + 0.0003032 * $t2, 360.0);
        $mean = fmod(357.52911 + 35999.05029 * $t - 0.0001537 * $t2, 360.0);
        $node = fmod(125.04 - 1934.136 * $t, 360.0);

        $centre = (1.914602 - 0.004817 * $t - 0.000014 * $t2) * sin(deg2rad($mean))
            + (0.019993 - 0.000101 * $t) * sin(deg2rad(2 * $mean))
            + 0.000289 * sin(deg2rad(3 * $mean));

        return self::degrees($l0 + $centre - 0.00569 - 0.00478 * sin(deg2rad($node)));
    }

    /** Lahiri ayanamsa: the tropical-to-sidereal offset for the given moment. */
    public static function ayanamsa(float $jd): float
    {
        $t = ($jd - self::J2000) / 36525.0;

        return self::degrees(self::AYANAMSA_J2000 + self::PRECESSION_PER_CENTURY * $t);
    }

    /** The sun's longitude against the fixed stars, which is what names a month. */
    public static function siderealSunLongitude(float $jd): float
    {
        return self::degrees(self::sunLongitude($jd) - self::ayanamsa($jd));
    }

    /**
     * Julian Ephemeris Day of the new moon of lunation `k`, where k = 0 is the
     * new moon of 2000 January and k counts lunations forwards and backwards.
     *
     * @param  int|float  $k
     */
    public static function syzygy(int|float $k): float
    {
        $t = $k / 1236.85;
        $t2 = $t * $t;
        $t3 = $t2 * $t;
        $t4 = $t2 * $t2;

        $jde = 2451550.09766 + self::SYNODIC_MONTH * $k + 0.00015437 * $t2 - 0.000000150 * $t3 + 0.00000000073 * $t4;
        $e = 1 - 0.002516 * $t - 0.0000074 * $t2;

        $m = self::degrees(2.5534 + 29.10535670 * $k - 0.0000014 * $t2 - 0.00000011 * $t3);
        $mp = self::degrees(201.5643 + 385.81693528 * $k + 0.0107582 * $t2 + 0.00001238 * $t3 - 0.000000058 * $t4);
        $f = self::degrees(160.7108 + 390.67050284 * $k - 0.0016118 * $t2 - 0.00000227 * $t3 + 0.000000011 * $t4);
        $node = self::degrees(124.7746 - 1.51312520 * $k);

        $s = static fn (float $d): float => sin(deg2rad($d));

        return $jde
            - 0.40720 * $s($mp)
            + 0.17241 * $e * $s($m)
            + 0.01608 * $s(2 * $mp)
            + 0.01039 * $s(2 * $f)
            + 0.00739 * $e * $s($mp - $m)
            - 0.00514 * $e * $s($mp + $m)
            + 0.00208 * $e * $e * $s(2 * $m)
            - 0.00111 * $s($mp - 2 * $f)
            - 0.00057 * $s($mp + 2 * $f)
            + 0.00056 * $e * $s(2 * $mp + $m)
            - 0.00042 * $s(3 * $mp)
            + 0.00042 * $e * $s($m + 2 * $f)
            + 0.00038 * $e * $s($m - 2 * $f)
            - 0.00024 * $e * $s(2 * $mp - $m)
            - 0.00017 * $s($node);
    }

    /** The new moon that begins the lunation containing the given instant. */
    public static function lunationIndex(float $jd): int
    {
        $k = (int) floor(($jd - self::NEW_MOON_EPOCH) / self::SYNODIC_MONTH);

        while (self::syzygy($k) > $jd) {
            $k--;
        }

        while (self::syzygy($k + 1) <= $jd) {
            $k++;
        }

        return $k;
    }

    /**
     * Sidereal signs (0 = Aries … 11 = Pisces) the sun enters between two instants,
     * with the instant of each entry.
     *
     * A lunar month is named for the sign entered while it runs, so one entry makes
     * an ordinary month, none makes the intercalary one, and two — which happens
     * when a New Year lands right after a new moon — makes the pair of months that
     * share a name. The Aries entry is also the astronomical New Year itself.
     *
     * @return list<array{sign: int, jd: float}>
     */
    public static function signEntries(float $from, float $to): array
    {
        $base = self::siderealSunLongitude($from);
        $travel = self::degrees(self::siderealSunLongitude($to) - $base);
        $entries = [];

        for ($deg = 30.0 * ceil($base / 30.0); $deg <= $base + $travel && count($entries) < 3; $deg += 30.0) {
            $lo = $from;
            $hi = $to;

            for ($i = 0; $i < 32; $i++) {
                $mid = ($lo + $hi) / 2;

                if (self::degrees(self::siderealSunLongitude($mid) - $base) >= $deg - $base) {
                    $hi = $mid;
                } else {
                    $lo = $mid;
                }
            }

            $entries[] = ['sign' => (int) (fmod($deg, 360.0) / 30.0), 'jd' => $hi];
        }

        return $entries;
    }

    /** Wrap any angle into [0, 360). */
    public static function degrees(float $value): float
    {
        $value = fmod($value, 360.0);

        return $value < 0 ? $value + 360.0 : $value;
    }
}
