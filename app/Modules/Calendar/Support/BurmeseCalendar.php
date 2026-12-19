<?php

namespace App\Modules\Calendar\Support;

/**
 * The Burmese almanac: what a Gregorian date is called in Myanmar's own calendar.
 *
 * The vocabulary here is fixed and quotable — the twelve lunar months with their
 * traditional lengths, the eight weekday signs with their animals and directions,
 * the zodiac signs as Burmese astrology names them, the twelve-year constellation
 * names still used for a year of birth. The arithmetic is `SolarLunar`: a lunar day
 * comes from the true new moons around it, a month's name from the sidereal sign the
 * sun enters while it runs, and the year number from the era Kawza Thekkarit began in
 * 638 CE, which rolls over when the sun enters sidereal Aries rather than on 1 January.
 *
 * So a date answers the questions a Myanmar calendar page is read for: which day of
 * the waxing or waning half is it, is it an Uposatha, which lunar month, is that month
 * the extra one of a leap year, which Burmese year, and what is the auspicious or
 * inauspicious weekday sign. `forDate()` returns all of it together with the official
 * written form, because government notices are dated in both calendars, Burmese first.
 *
 * Two things are deliberately *not* invented here. The proclaimed Thingyan and festival
 * dates of a given year come from `calendar_holidays` (see `HolidayService`), since the
 * Advisory Board sets them annually and publishes no formula; and a computed lunar day
 * is labelled `computed` so a caller can tell it apart from a proclaimed one, and a
 * `calendar_overrides` row can replace it.
 *
 * One limit is stated rather than hidden. The printed almanac is produced by the
 * traditional Thandeikta arithmetic, and against it this computation can set a phase a
 * day apart in places — Tabaung 1387's full moon is 2 March 2026 in print and 3 March
 * here, with the month name running one lunation behind through the same seam — while
 * matching it exactly elsewhere in the same year. Where the printed line matters, a
 * `calendar_overrides` row states it; the gazetted holiday dates in `calendar_holidays`
 * carry the days the country actually observes.
 */
final class BurmeseCalendar
{
    /**
     * The lunar months, indexed by the sidereal sign whose entry they are named for:
     * the sun entering Aries opens Tagu, and the list runs in order after it.
     *
     * `days` is the civil length of that month in an ordinary year, from the calendar's
     * own definition — the alternation of 29 and 30 is what makes a plain year 354 days.
     *
     * @var array<int, array{key: string, my: string, en: string, days: int}>
     */
    public const MONTHS = [
        ['key' => 'tagu', 'my' => 'တန်ခူး', 'en' => 'Tagu', 'days' => 29],
        ['key' => 'kason', 'my' => 'ကဆုန်', 'en' => 'Kason', 'days' => 30],
        ['key' => 'nayon', 'my' => 'နယုန်', 'en' => 'Nayon', 'days' => 29],
        ['key' => 'waso', 'my' => 'ဝါဆို', 'en' => 'Waso', 'days' => 30],
        ['key' => 'wagaung', 'my' => 'ဝါခေါင်', 'en' => 'Wagaung', 'days' => 29],
        ['key' => 'tawthalin', 'my' => 'တော်သလင်း', 'en' => 'Tawthalin', 'days' => 30],
        ['key' => 'thadingyut', 'my' => 'သီတင်းကျွတ်', 'en' => 'Thadingyut', 'days' => 29],
        ['key' => 'tazaungmon', 'my' => 'တန်ဆောင်မုန်း', 'en' => 'Tazaungmon', 'days' => 30],
        ['key' => 'nadaw', 'my' => 'နတ်တော်', 'en' => 'Nadaw', 'days' => 29],
        ['key' => 'pyatho', 'my' => 'ပြာသို', 'en' => 'Pyatho', 'days' => 30],
        ['key' => 'tabodwe', 'my' => 'တပို့တွဲ', 'en' => 'Tabodwe', 'days' => 29],
        ['key' => 'tabaung', 'my' => 'တပေါင်း', 'en' => 'Tabaung', 'days' => 30],
    ];

    /**
     * The seven days and the eighth sign that shares one of them: Wednesday is split,
     * the morning belonging to Mercury and the afternoon to Rahu, which is why a
     * Burmese week is drawn as eight and a Wednesday-born person is asked which half.
     *
     * @var array<int, array{my: string, en: string, planet: string, direction: string, sign: string, sign_en: string}>
     */
    public const WEEKDAYS = [
        0 => ['my' => 'တနင်္ဂနွေ', 'en' => 'Sunday', 'planet' => 'Sun', 'direction' => 'Northeast', 'sign' => 'ဂဠုန်', 'sign_en' => 'Garuda'],
        1 => ['my' => 'တနင်္လာ', 'en' => 'Monday', 'planet' => 'Moon', 'direction' => 'East', 'sign' => 'ကျား', 'sign_en' => 'Tiger'],
        2 => ['my' => 'အင်္ဂါ', 'en' => 'Tuesday', 'planet' => 'Mars', 'direction' => 'Southeast', 'sign' => 'ခြင်္သေ့', 'sign_en' => 'Lion'],
        3 => ['my' => 'ဗုဒ္ဓဟူး', 'en' => 'Wednesday', 'planet' => 'Mercury', 'direction' => 'South', 'sign' => 'ဆင်', 'sign_en' => 'Tusked elephant'],
        4 => ['my' => 'ကြာသပတေး', 'en' => 'Thursday', 'planet' => 'Jupiter', 'direction' => 'West', 'sign' => 'ကြွက်', 'sign_en' => 'Rat'],
        5 => ['my' => 'သောကြာ', 'en' => 'Friday', 'planet' => 'Venus', 'direction' => 'North', 'sign' => 'ပူး', 'sign_en' => 'Guinea pig'],
        6 => ['my' => 'စနေ', 'en' => 'Saturday', 'planet' => 'Saturn', 'direction' => 'Southwest', 'sign' => 'နဂါး', 'sign_en' => 'Naga'],
    ];

    /** The afternoon half of Wednesday, which carries its own name and its own animal. */
    public const RAHU = ['my' => 'ရာဟု', 'en' => 'Rahu', 'planet' => 'Lunar node', 'direction' => 'Northwest', 'sign' => 'ဟိုင်း', 'sign_en' => 'Tuskless elephant'];

    /**
     * The twelve sidereal signs as Burmese astrology names them, with their lords.
     *
     * @var array<int, array{my: string, en: string, lord: string}>
     */
    public const SIGNS = [
        ['my' => 'မိဿ', 'en' => 'Aries', 'lord' => 'Mars'],
        ['my' => 'ပြိဿ', 'en' => 'Taurus', 'lord' => 'Venus'],
        ['my' => 'မေထုန်', 'en' => 'Gemini', 'lord' => 'Mercury'],
        ['my' => 'ကရကဋ်', 'en' => 'Cancer', 'lord' => 'Moon'],
        ['my' => 'သိဟ်', 'en' => 'Leo', 'lord' => 'Sun'],
        ['my' => 'ကန်', 'en' => 'Virgo', 'lord' => 'Mercury'],
        ['my' => 'တူ', 'en' => 'Libra', 'lord' => 'Venus'],
        ['my' => 'ဗြိစ္ဆာ', 'en' => 'Scorpio', 'lord' => 'Mars'],
        ['my' => 'ဓနု', 'en' => 'Sagittarius', 'lord' => 'Jupiter'],
        ['my' => 'မကာရ', 'en' => 'Capricorn', 'lord' => 'Saturn'],
        ['my' => 'ကုံ', 'en' => 'Aquarius', 'lord' => 'Saturn'],
        ['my' => 'မိန်', 'en' => 'Pisces', 'lord' => 'Jupiter'],
    ];

    /**
     * The year is named by a twelve-year cycle of lunar mansions; the remainder is of
     * the Burmese year itself, so 1387 ME and 1375 ME share a name.
     *
     * @var array<int, array{my: string, en: string}>
     */
    public const YEAR_NAMES = [
        0 => ['my' => 'ပုဿနှစ်', 'en' => 'Pushya'],
        1 => ['my' => 'မာခနှစ်', 'en' => 'Magha'],
        2 => ['my' => 'ဖ္လကိုန်နှစ်', 'en' => 'Phalguni'],
        3 => ['my' => 'စယ်နှစ်', 'en' => 'Chitra'],
        4 => ['my' => 'ပိသျက်နှစ်', 'en' => 'Vishakha'],
        5 => ['my' => 'စိဿနှစ်', 'en' => 'Jyeshtha'],
        6 => ['my' => 'အာသတ်နှစ်', 'en' => 'Ashadha'],
        7 => ['my' => 'သရဝန်နှစ်', 'en' => 'Sravana'],
        8 => ['my' => 'ဘဒ္ဒြသံဝစ္ဆိုရ်နှစ်', 'en' => 'Bhadrapada'],
        9 => ['my' => 'အာသိန်နှစ်', 'en' => 'Asvini'],
        10 => ['my' => 'ကြတိုက်နှစ်', 'en' => 'Krittika'],
        11 => ['my' => 'မြိက္ကသိုဝ်နှစ်', 'en' => 'Mrigasiras'],
    ];

    /** The Gregorian months as they are written in Burmese. */
    public const GREGORIAN_MONTHS = [
        1 => 'ဇန်နဝါရီ', 2 => 'ဖေဖော်ဝါရီ', 3 => 'မတ်', 4 => 'ဧပြီ', 5 => 'မေ', 6 => 'ဇွန်',
        7 => 'ဇူလိုင်', 8 => 'ဩဂုတ်', 9 => 'စက်တင်ဘာ', 10 => 'အောက်တိုဘာ', 11 => 'နိုဝင်ဘာ', 12 => 'ဒီဇင်ဘာ',
    ];

    /**
     * The three seasons, four lunar months each. The hot season opens with Tabodwe,
     * which is why the year's coldest month begins the year's heat.
     *
     * @var array<string, array{my: string, en: string, months: list<string>}>
     */
    public const SEASONS = [
        'hot' => ['my' => 'နွေရာသီ', 'en' => 'Hot season', 'months' => ['tabodwe', 'tabaung', 'tagu', 'kason']],
        'rainy' => ['my' => 'မိုးရာသီ', 'en' => 'Rainy season', 'months' => ['nayon', 'waso', 'wagaung', 'tawthalin']],
        'cold' => ['my' => 'ဆောင်းရာသီ', 'en' => 'Cold season', 'months' => ['thadingyut', 'tazaungmon', 'nadaw', 'pyatho']],
    ];

    /** The Burmese year begins with the sun entering sidereal Aries, in mid-April. */
    public const ME_OFFSET = 638;

    /** The clock the country keeps. Storage zones come and go; this one is the almanac's. */
    public const LOCAL_TIMEZONE = 'Asia/Yangon';

    /** @var array<int, array{start: float, end: float, signs: list<array{sign: int, jd: float}>}> */
    private static array $lunations = [];

    /** @var array<int, string> */
    private static array $newYears = [];

    /**
     * Everything the almanac says about one Gregorian date.
     *
     * @return array<string, mixed>
     */
    public static function forDate(string $ymd, ?int $hour = null): array
    {
        [$y, $m, $d] = array_map('intval', explode('-', $ymd));

        $morning = SolarLunar::jdAtMyanmarTime($y, $m, $d, 6.0);
        [$lunation, $cycle] = self::governing($ymd, SolarLunar::lunationIndex($morning));
        $phase = self::phase($ymd, $cycle);

        $month = self::monthOf($lunation, $cycle);
        $year = self::yearOf($ymd);

        $weekday = (int) date('w', (int) strtotime($ymd));
        $weekdayInfo = self::WEEKDAYS[$weekday];

        // A Wednesday is two days in Burmese astrology, so the hour decides the sign.
        if ($weekday === 3 && $hour !== null && $hour >= 12) {
            $weekdayInfo = self::RAHU + ['my' => 'ရာဟု', 'en' => 'Wednesday p.m.'];
        }

        $parts = [
            'gregorian' => [
                'date' => $ymd,
                'year' => $y,
                'month' => $m,
                'day' => $d,
                'month_my' => self::GREGORIAN_MONTHS[$m],
            ],
            'weekday' => ['index' => $weekday] + $weekdayInfo,
            'year' => $year + ['name' => self::YEAR_NAMES[$year['me'] % 12]],
            'month' => $month + ['season' => self::season($month['key'])],
            'lunar' => [
                'tithi' => $phase['tithi'],
                'half' => $phase['half'],
                'half_my' => $phase['half'] === 'waning' ? 'လဆုတ်' : 'လဆန်း',
                'day' => $phase['day'],
                'day_my' => self::digits($phase['day']),
                'is_full_moon' => $phase['is_full_moon'],
                'is_new_moon' => $phase['is_new_moon'],
                'lunation' => $lunation,
                'new_moon' => $cycle['start_date'],
                'new_moon_next' => $cycle['end_date'],
                'full_moon' => $cycle['full_date'],
                'source' => 'computed',
            ],
            'sun' => [
                'sidereal_longitude' => round(SolarLunar::siderealSunLongitude($morning), 3),
                'sign' => self::SIGNS[(int) floor(SolarLunar::siderealSunLongitude($morning) / 30.0)],
            ],
            'formatted' => [
                // Built from the parts above rather than by re-entering forDate():
                // the official line is the reason those parts were computed.
                'my' => sprintf(
                    '%s ခုနှစ်၊ %s%s%s %s ရက်',
                    self::digits($year['me']),
                    $year['prefix_my'],
                    $month['my'],
                    $phase['half_my'],
                    self::digits($phase['day']),
                ),
                'en' => sprintf(
                    '%s %d, %d — %s%s %s %d',
                    $weekdayInfo['en'],
                    $d,
                    $y,
                    $year['prefix'] === 'hnaung' ? 'late ' : '',
                    $month['en'],
                    $phase['half'],
                    $phase['day'],
                ),
            ],
        ];

        return MyanmarAstro::decorate($ymd, $parts);
    }

    /**
     * The official written form: Burmese year, month and lunar day first, with the
     * Gregorian equivalent after it, both in year-month-day order.
     *
     * A date before the New Year's Day belongs to the old year and its month carries
     * the "late" prefix, which is how 29 March 2017 reads as 1378, late, waxing the 2nd,
     * rather than as a day of 1379.

     * The one place a computed month can differ from the printed almanac is a New Year
     * that lands inside the month rather than at its start: the board retitles the days
     * before the New Year as the coming month with the late prefix, which no formula
     * decides. That is what `calendar_overrides` is for, and HolidayService applies it.
     */
    public static function formatBurmese(string $ymd): string
    {
        $parts = self::forDate($ymd);

        return sprintf(
            '%s ခုနှစ်၊ %s%s%s %s ရက်',
            self::digits($parts['year']['me']),
            $parts['year']['prefix_my'],
            $parts['month']['my'],
            $parts['lunar']['half_my'],
            self::digits($parts['lunar']['day']),
        );
    }

    public static function formatGregorianBurmese(string $ymd): string
    {
        [$y, $m, $d] = array_map('intval', explode('-', $ymd));

        return sprintf(
            '%s ခုနှစ်၊ %sလ %s ရက်',
            self::digits($y),
            self::GREGORIAN_MONTHS[$m],
            self::digits($d),
        );
    }

    /** Western digits as the almanac writes them. */
    public static function digits(int|string $value): string
    {
        return str_replace(
            ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9'],
            ['၀', '၁', '၂', '၃', '၄', '၅', '၆', '၇', '၈', '၉'],
            (string) $value,
        );
    }

    /**
     * The Burmese year a date falls in, and whether it sits before the New Year's Day.
     *
     * @return array{me: int, ce: int, new_year: string, hnaung: bool, prefix: string, prefix_my: string}
     */
    private static function yearOf(string $ymd): array
    {
        $ce = (int) substr($ymd, 0, 4);
        $newYear = self::newYearDate($ce);
        $before = strcmp($ymd, $newYear) < 0;

        return [
            'me' => $ce - self::ME_OFFSET - ($before ? 1 : 0),
            'ce' => $ce,
            'new_year' => $newYear,
            'hnaung' => $before,
            'prefix' => $before ? 'hnaung' : '',
            'prefix_my' => $before ? 'နှောင်း' : '',
        ];
    }

    /**
     * The day the sun enters sidereal Aries in a Gregorian year, which is the
     * calendar's own New Year and the anchor of its year number.
     */
    public static function newYearDate(int $ceYear): string
    {
        if (isset(self::$newYears[$ceYear])) {
            return self::$newYears[$ceYear];
        }

        $jd = SolarLunar::jdAtMyanmarTime($ceYear, 4, 1, 6.0);

        for ($day = 0; $day < 30; $day++) {
            $entries = SolarLunar::signEntries($jd + $day, $jd + $day + 1.0);

            foreach ($entries as $entry) {
                if ($entry['sign'] === 0) {
                    return self::$newYears[$ceYear] = SolarLunar::dateAtMyanmarTime($entry['jd']);
                }
            }
        }

        // Should be unreachable; a year that shows no Aries entry has drifted a month.
        return self::$newYears[$ceYear] = sprintf('%04d-04-15', $ceYear);
    }

    /**
     * The lunation holding a moment: its bounding syzygies as instants and as the
     * Myanmar dates they fall on, plus the sidereal sign the sun occupies at the full
     * moon. Computed once per lunation and kept for the length of a request.
     *
     * @return array<string, mixed>
     */
    private static function lunation(int $k): array
    {
        if (isset(self::$lunations[$k])) {
            return self::$lunations[$k];
        }

        $start = SolarLunar::syzygy($k);
        $full = SolarLunar::syzygy($k + 0.5);
        $end = SolarLunar::syzygy($k + 1);

        return self::$lunations[$k] = [
            'start' => $start,
            'full' => $full,
            'end' => $end,
            'start_date' => SolarLunar::dateAtMyanmarTime($start),
            'full_date' => SolarLunar::dateAtMyanmarTime($full),
            'end_date' => SolarLunar::dateAtMyanmarTime($end),
            'sign' => (int) floor(SolarLunar::siderealSunLongitude($full) / 30.0),
            'signs' => SolarLunar::signEntries($start, $end),
        ];
    }

    /**
     * The lunation a date belongs to.
     *
     * The full moon day is the fifteenth waxing and the count runs backwards from it, which
     * is what the printed almanac does and why the arithmetic lands on the proclaimed holy
     * days instead of one day beside them: 29 March 2017 is thirteen days before the full
     * moon of 11 April, so it reads as waxing the 2nd exactly as the official example writes
     * it, and the civil new moon day comes out as the last waning day, which is how the
     * system describes it. A lunation whose waxing half runs longer than fifteen days — the
     * moon can be full more than fifteen days after it was new — hands its first day or two
     * to the previous lunation's waning count, and the month name goes with them, so a date
     * never shows a day number from one month and a name from the next.
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    private static function governing(string $ymd, int $lunation): array
    {
        $cycle = self::lunation($lunation);

        if (strcmp($ymd, $cycle['full_date']) <= 0 && self::dayCount($ymd, $cycle['full_date']) >= 15) {
            $previous = $lunation - 1;

            return [$previous, self::lunation($previous)];
        }

        return [$lunation, $cycle];
    }

    /**
     * Which lunar day a date is, counted off the full moon that closes its waxing half.
     *
     * @param  array<string, mixed>  $cycle
     * @return array{half: string, half_my: string, day: int, tithi: int, is_full_moon: bool, is_new_moon: bool}
     */
    private static function phase(string $ymd, array $cycle): array
    {
        $full = $cycle['full_date'];

        if (strcmp($ymd, $full) <= 0) {
            return self::half('waxing', max(1, 15 - self::dayCount($ymd, $full)), $ymd === $full,
                $ymd === $cycle['start_date']);
        }

        return self::half('waning', min(15, self::dayCount($full, $ymd)), false,
            $ymd === $cycle['end_date']);
    }

    /** The shared shape of a half-month day. */
    private static function half(string $half, int $day, bool $full, bool $new): array
    {
        return [
            'half' => $half,
            'half_my' => $half === 'waning' ? 'လဆုတ်' : 'လဆန်း',
            'day' => $day,
            'tithi' => $half === 'waning' ? 15 + $day : $day,
            'is_full_moon' => $full,
            'is_new_moon' => $new,
        ];
    }

    /** Whole calendar days from one `Y-m-d` to a later one. */
    private static function dayCount(string $from, string $to): int
    {
        $a = array_map('intval', explode('-', $from));
        $b = array_map('intval', explode('-', $to));

        return (int) (SolarLunar::jdNumber($b[0], $b[1], $b[2]) - SolarLunar::jdNumber($a[0], $a[1], $a[2]));
    }

    /**
     * The month a lunation is called: the sidereal sign the sun stands in at its full
     * moon, which is the sign entered since the previous full moon, and therefore the
     * month that full moon closes. Tagu is Aries and the list runs from there, so the
     * sun's position alone names the month without a table.
     *
     * Two lunations in a row on the same sign is the extra month of a leap year: the
     * calendar repeats the name rather than let the year slip, and proclaims the repeat
     * beside Waso. One lunation crossing two signs is the other half of the same
     * compensation and is reported so a reader can see it.
     *
     * @param  array<string, mixed>  $cycle
     * @return array<string, mixed>
     */
    private static function monthOf(int $k, array $cycle): array
    {
        $previous = self::lunation($k - 1);
        $month = self::MONTHS[$cycle['sign']];
        $repeat = $previous['sign'] === $cycle['sign'];
        $number = array_search($month['key'], array_column(self::MONTHS, 'key'), true) + 1;

        return [
            'key' => $month['key'],
            'my' => $month['my'],
            'en' => $month['en'],
            'days' => $month['days'],
            'number' => $number,
            'length' => self::dayCount($cycle['start_date'], $cycle['end_date']),
            'intercalary' => $repeat,
            'label_my' => $repeat ? $month['my'].'လထပ်' : $month['my'],
            'label_en' => $repeat ? 'extra '.$month['en'] : $month['en'],
            'sign' => self::SIGNS[$cycle['sign']],
            'entries' => count($cycle['signs']),
        ];
    }

    /**
     * @return array{key: string, my: string, en: string}
     */
    public static function season(string $monthKey): array
    {
        foreach (self::SEASONS as $key => $season) {
            if (in_array($monthKey, $season['months'], true)) {
                return ['key' => $key] + $season;
            }
        }

        return ['key' => 'hot'] + self::SEASONS['hot'];
    }

    /**
     * The movable observances that follow from a lunar day rather than from a
     * proclamation: a full moon of a named month is the festival the people of
     * that month keep. Fixed-date national holidays are data, not arithmetic, and
     * live in `calendar_holidays`, and a proclaimed correction to the lunar day or
     * month name lives in `calendar_overrides`.
     *
     * @return list<array{key: string, my: string, en: string}>
     */
    public static function observances(array $parts): array
    {
        $lunar = $parts['lunar'];
        $month = $parts['month']['key'];

        if ($lunar['half'] !== 'waxing' || $lunar['day'] !== 15) {
            return [];
        }

        return match ($month) {
            'tabaung' => [['key' => 'magha_puja', 'my' => 'ဆန်းဇတ်ပွဲ', 'en' => 'Magha Puja, full moon of Tabaung']],
            'kason' => [['key' => 'buddha_day', 'my' => 'ဗုဒ္ဓါပူဇွာ', 'en' => 'Buddha Day, full moon of Kason']],
            'waso' => [['key' => 'vassa_begins', 'my' => 'ဝါဆို', 'en' => 'Start of the Buddhist Lent']],
            'thadingyut' => [['key' => 'vassa_ends', 'my' => 'သီတင်းကျွတ်', 'en' => 'End of the Buddhist Lent']],
            'tazaungmon' => [['key' => 'tazaungdaing', 'my' => 'တော်သလင်း', 'en' => 'Tazaungdaing festival']],
            default => [],
        };
    }

    /** Reset the per-lunation cache; the test suite pins dates across many years. */
    public static function forget(): void
    {
        self::$lunations = [];
        self::$newYears = [];
    }
}
