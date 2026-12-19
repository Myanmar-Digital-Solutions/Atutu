<?php

namespace App\Modules\Calendar\Support;

/**
 * The traditional day-qualities of the Burmese almanac: the auspicious and ill-fated days,
 * the sabbath, the week's mahabote lord and the direction the naga turns.
 *
 * These are not inventions of this codebase — the arithmetic is the published reference of
 * Yan Naing Aye's Myanmar calendar work (MIT, 2018; the "Myanmar Astrological Calendar Days"
 * tables and the `astro()` reference, also mirrored in yan9a/mmcal), copied faithfully and
 * pinned by `CalendarAstroTest` against those same tables. The tables speak in their own
 * weekday convention (Saturday = 0) and their own day numbers (the waxing or waning day
 * 1-15, and the tithi 1-30), which this class takes as inputs and converts once.
 *
 * What the almanac itself calls a sabbath is the four days a lunar month turns on — the new
 * moon, the two quarter moons and the full moon — and their eves. That is decided from the
 * moon facts rather than from the day numbers, because this engine's numbering repeats or
 * skips the waning 15 in seam months and the printed count would disagree with itself there.
 */
final class MyanmarAstro
{
    /**
     * The seven mahabote lords of the weekday, in the reference's own order: the lord of a
     * day is (year - weekday) % 7 with the weekday counted from Saturday.
     *
     * @var list<array{key: string, en: string, my: string}>
     */
    public const MAHABOTE = [
        ['key' => 'binga', 'en' => 'Binga', 'my' => 'ဘင်္ဂ'],
        ['key' => 'atun', 'en' => 'Atun', 'my' => 'အထွန်း'],
        ['key' => 'yaza', 'en' => 'Yaza', 'my' => 'ရာဇ'],
        ['key' => 'adipati', 'en' => 'Adipati', 'my' => 'အဓိပတိ'],
        ['key' => 'marana', 'en' => 'Marana', 'my' => 'မရဏ'],
        ['key' => 'thike', 'en' => 'Thike', 'my' => 'သိုက်'],
        ['key' => 'puti', 'en' => 'Puti', 'my' => 'ပုတိ'],
    ];

    /**
     * Where the naga turns, by lunar month: Tabaung-Tagu-Kason west, then north, east, south.
     *
     * @var list<array{key: string, en: string, my: string}>
     */
    public const NAGAHLE = [
        ['key' => 'west', 'en' => 'West', 'my' => 'အနောက်'],
        ['key' => 'north', 'en' => 'North', 'my' => 'မြောက်'],
        ['key' => 'east', 'en' => 'East', 'my' => 'အရှေ့'],
        ['key' => 'south', 'en' => 'South', 'my' => 'တောင်'],
    ];

    /**
     * The nakhat of a Burmese year: ogre, elf or human.
     *
     * @var list<array{key: string, en: string, my: string}>
     */
    public const NAKHAT = [
        ['key' => 'ogre', 'en' => 'Ogre', 'my' => 'ဘီလူး'],
        ['key' => 'elf', 'en' => 'Elf', 'my' => 'နတ်'],
        ['key' => 'human', 'en' => 'Human', 'my' => 'လူ'],
    ];

    /**
     * The astrological reading of a day, given the almanac's own numbers.
     *
     * `pyathada` is 0 for none, 1 for the day and 2 for an afternoon-only pyathada, which is
     * the reference's own third state; the rest are plain flags.
     *
     * @return array<string, mixed>
     */
    public static function day(int $monthNumber, int $lunarDay, int $tithi, int $weekday, int $meYear): array
    {
        $mm = $monthNumber;          // Tagu = 1 .. Tabaung = 12; both Wasos share Waso's row
        $d = $lunarDay;              // the waxing or waning day, 1-15
        $md = $tithi;                // waxing 1-15, waning 16-30
        $wd = ($weekday + 1) % 7;    // the tables count the week from Saturday

        $m1 = $mm % 4;
        $wd1 = intdiv($m1, 2) + 4;
        $wd2 = ((1 - intdiv($m1, 2)) + $m1 % 2) * (1 + 2 * ($m1 % 2));
        $yatyaza = $wd === $wd1 || $wd === $wd2;

        $pyathada = 0;
        $wda = [1, 3, 3, 0, 2, 1, 2];

        if ($m1 === 0 && $wd === 4) {
            $pyathada = 2;
        }

        if ($m1 === $wda[$wd]) {
            $pyathada = 1;
        }

        $m2 = $mm - 1 - intdiv($mm, 9);
        $thamanyo = (($wd + 7 - (($m2 * 2 - intdiv($m2, 8)) % 7)) % 7) <= 1;

        $amyeittasote = $d === [5, 8, 3, 7, 2, 4, 1][$wd];
        $warameittugyi = $d === [7, 1, 4, 8, 9, 6, 3][$wd];
        $warameittunge = (12 - $d) === (($wd + 6) % 7);
        $yatpote = $d === [8, 1, 4, 6, 9, 8, 7][$wd];
        $thamaphyu = $d === [1, 2, 6, 6, 5, 6, 7][$wd]
            || $d === [0, 1, 0, 0, 0, 3, 3][$wd]
            || ($d === 4 && $wd === 5);
        $nagapor = $md === [26, 21, 2, 10, 18, 2, 21][$wd]
            || $md === [17, 19, 1, 0, 9, 0, 0][$wd]
            || ($md === 2 && $wd === 1)
            || (in_array($md, [4, 12, 18], true) && $wd === 2);

        $m3 = ($mm % 2) !== 0 ? $mm : (($mm + 9) % 12);
        $yatyotema = $d === (($m3 + 4) % 12) + 1;
        $mahayatkyan = $d === (intdiv($mm % 12, 2) + 4) % 6 + 1;
        $shanyat = $d === [8, 8, 2, 2, 9, 3, 3, 5, 1, 4, 7, 4][$mm - 1];

        return [
            'yatyaza' => $yatyaza,
            'pyathada' => $pyathada,
            'thamanyo' => $thamanyo,
            'amyeittasote' => $amyeittasote,
            'warameittugyi' => $warameittugyi,
            'warameittunge' => $warameittunge,
            'yatpote' => $yatpote,
            'thamaphyu' => $thamaphyu,
            'nagapor' => $nagapor,
            'yatyotema' => $yatyotema,
            'mahayatkyan' => $mahayatkyan,
            'shanyat' => $shanyat,
            'nagahle' => self::NAGAHLE[(int) floor(($mm % 12) / 3)],
            'mahabote' => self::MAHABOTE[(($meYear - $wd) % 7 + 7) % 7],
            'nakhat' => self::NAKHAT[$meYear % 3],
        ];
    }

    /**
     * Whether the day is a sabbath and whether it is the eve of one.
     *
     * The sabbath is the new moon, the full moon and the two quarter moons — the eighth of
     * each half — whatever numbers the counting of a seam month hands those days. The eve
     * rules follow the same days one day back: the seventh of a half, the day before the
     * full moon, and the day before the next conjunction.
     *
     * @return array{uposatha: bool, uposatha_eve: bool}
     */
    public static function sabbath(string $half, int $day, bool $fullMoon, bool $newMoon, bool $eveOfNewMoon): array
    {
        $uposatha = $day === 8 || $fullMoon || $newMoon;
        $uposathaEve = $day === 7
            || ($half === 'waxing' && $day === 14)
            || $eveOfNewMoon;

        return ['uposatha' => $uposatha, 'uposatha_eve' => $uposathaEve];
    }

    /**
     * The complete day-quality layer over one date's almanac parts: the full-moon flag
     * derived from the day itself (so a proclaimed waxing 15 reads as a full moon), the
     * sabbath pair, and the astrological section. Idempotent — `HolidayService` runs it
     * again after a proclamation so the flags follow the proclaimed numbers.
     *
     * @param  array<string, mixed>  $parts
     * @return array<string, mixed>
     */
    public static function decorate(string $ymd, array $parts): array
    {
        $lunar = $parts['lunar'];
        $lunar['is_full_moon'] = $lunar['half'] === 'waxing' && $lunar['day'] === 15;

        $eveOfNewMoon = (new \DateTimeImmutable($ymd))->modify('+1 day')->format('Y-m-d')
            === $lunar['new_moon_next'];

        $parts['lunar'] = array_merge($lunar, self::sabbath(
            $lunar['half'],
            $lunar['day'],
            $lunar['is_full_moon'],
            $lunar['is_new_moon'],
            $eveOfNewMoon,
        ));

        $parts['astro'] = self::day(
            $parts['month']['number'],
            $lunar['day'],
            $lunar['tithi'],
            $parts['weekday']['index'],
            $parts['year']['me'],
        );

        return $parts;
    }
}
