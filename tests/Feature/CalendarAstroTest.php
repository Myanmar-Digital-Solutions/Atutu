<?php

namespace Tests\Feature;

use App\Modules\Calendar\Models\DayOverride;
use App\Modules\Calendar\Support\BurmeseCalendar;
use App\Modules\Calendar\Support\HolidayService;
use App\Modules\Calendar\Support\MyanmarAstro;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The day-qualities of the almanac, pinned against the reference they were copied from:
 * Yan Naing Aye's published Myanmar astrological calendar tables (MIT), the same tables
 * yan9a/mmcal ships. The reference counts the week from Saturday and speaks in the waxing
 * or waning day 1-15 and the tithi 1-30; `MyanmarAstro` takes those numbers and converts
 * the weekday once, so every row below is a row of the printed tables read in that
 * convention.
 *
 * The sabbath pins are the other half: the sabbath is a fact about the moon, and seam
 * months are where a day-number rule would contradict itself — repeated waning 15s, a
 * conjunction that never reaches 15, a morning after the conjunction still counted to the
 * old month. All three shapes occur in 2026 and all three are asserted here.
 */
class CalendarAstroTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        HolidayService::forget();
    }

    /** Yatyaza: two weekdays per third of the year — Tagu/Wagaung/Nadaw, Kason/Tawthalin/Pyatho, and so on. */
    public function test_the_yatyaza_table_is_reproduced(): void
    {
        // Tagu (and Wagaung, and Nadaw): Wednesday and Friday.
        $this->assertTrue(MyanmarAstro::day(1, 3, 3, 3, 1387)['yatyaza']);
        $this->assertTrue(MyanmarAstro::day(5, 3, 3, 3, 1387)['yatyaza']);
        $this->assertTrue(MyanmarAstro::day(1, 5, 5, 5, 1387)['yatyaza']);
        $this->assertFalse(MyanmarAstro::day(1, 4, 4, 4, 1387)['yatyaza']);

        // Kason: Thursday and Saturday.
        $this->assertTrue(MyanmarAstro::day(2, 1, 1, 4, 1387)['yatyaza']);
        $this->assertTrue(MyanmarAstro::day(2, 1, 1, 6, 1387)['yatyaza']);
        $this->assertFalse(MyanmarAstro::day(2, 1, 1, 3, 1387)['yatyaza']);

        // Nayon: Tuesday and Thursday.
        $this->assertTrue(MyanmarAstro::day(3, 1, 1, 2, 1387)['yatyaza']);
        $this->assertTrue(MyanmarAstro::day(3, 1, 1, 4, 1387)['yatyaza']);

        // Waso (and Tazaungmone, and Tabaung): Sunday and Wednesday.
        $this->assertTrue(MyanmarAstro::day(4, 1, 1, 0, 1387)['yatyaza']);
        $this->assertTrue(MyanmarAstro::day(12, 1, 1, 3, 1387)['yatyaza']);
    }

    /** Pyathada carries the reference's own third state: an afternoon-only pyathada. */
    public function test_the_pyathada_table_carries_the_afternoon_third_state(): void
    {
        // Tagu: Thursday and Saturday all day, and nothing on a Sunday.
        $this->assertSame(1, MyanmarAstro::day(1, 1, 1, 4, 1387)['pyathada']);
        $this->assertSame(1, MyanmarAstro::day(1, 1, 1, 6, 1387)['pyathada']);
        $this->assertSame(0, MyanmarAstro::day(1, 1, 1, 0, 1387)['pyathada']);

        // Waso: Tuesday all day, Wednesday only after noon — the state a naive
        // true/false flag would have to lie about.
        $this->assertSame(1, MyanmarAstro::day(4, 1, 1, 2, 1387)['pyathada']);
        $this->assertSame(2, MyanmarAstro::day(4, 1, 1, 3, 1387)['pyathada']);
    }

    /** Thamanyo walks two weekdays along the months: Tagu opens at Saturday. */
    public function test_the_thamanyo_table_is_reproduced(): void
    {
        $this->assertTrue(MyanmarAstro::day(1, 1, 1, 6, 1387)['thamanyo']);
        $this->assertTrue(MyanmarAstro::day(1, 1, 1, 0, 1387)['thamanyo']);
        $this->assertTrue(MyanmarAstro::day(2, 1, 1, 1, 1387)['thamanyo']);
        $this->assertTrue(MyanmarAstro::day(2, 1, 1, 2, 1387)['thamanyo']);
        $this->assertTrue(MyanmarAstro::day(12, 1, 1, 4, 1387)['thamanyo']);
        $this->assertTrue(MyanmarAstro::day(12, 1, 1, 5, 1387)['thamanyo']);
        $this->assertFalse(MyanmarAstro::day(1, 1, 1, 3, 1387)['thamanyo']);
    }

    /** The day-number qualities key off the waxing or waning day and the weekday, row by row. */
    public function test_the_day_number_qualities_key_off_the_lunar_day(): void
    {
        // Amyeittasote: the 1st is Friday's, the 5th is Saturday's.
        $this->assertTrue(MyanmarAstro::day(7, 1, 1, 5, 1388)['amyeittasote']);
        $this->assertTrue(MyanmarAstro::day(7, 5, 5, 6, 1388)['amyeittasote']);
        $this->assertFalse(MyanmarAstro::day(7, 1, 1, 6, 1388)['amyeittasote']);

        // Warameittugyi: the 7th is Saturday's.
        $this->assertTrue(MyanmarAstro::day(7, 7, 7, 6, 1388)['warameittugyi']);
        $this->assertFalse(MyanmarAstro::day(7, 7, 7, 1, 1388)['warameittugyi']);

        // Warameittunge: the 6th is Saturday's.
        $this->assertTrue(MyanmarAstro::day(7, 6, 6, 6, 1388)['warameittunge']);
        $this->assertFalse(MyanmarAstro::day(7, 6, 6, 0, 1388)['warameittunge']);

        // Yatpote: the 4th is Monday's.
        $this->assertTrue(MyanmarAstro::day(7, 4, 4, 1, 1388)['yatpote']);
        $this->assertFalse(MyanmarAstro::day(7, 4, 4, 2, 1388)['yatpote']);

        // Thamaphyu: the 2nd is Sunday's, and a 4th on a Thursday as well.
        $this->assertTrue(MyanmarAstro::day(7, 2, 2, 0, 1388)['thamaphyu']);
        $this->assertTrue(MyanmarAstro::day(7, 4, 4, 4, 1388)['thamaphyu']);
        $this->assertFalse(MyanmarAstro::day(7, 4, 4, 0, 1388)['thamaphyu']);

        // Nagapor speaks in tithis, not in half-days: the 26th on a Saturday, the 2nd on a Sunday.
        $this->assertTrue(MyanmarAstro::day(7, 11, 26, 6, 1388)['nagapor']);
        $this->assertTrue(MyanmarAstro::day(7, 2, 2, 0, 1388)['nagapor']);
        $this->assertFalse(MyanmarAstro::day(7, 11, 26, 0, 1388)['nagapor']);

        // Yatyotema and Mahayatkyan walk the month: Tagu's are the 6th and the 5th.
        $this->assertTrue(MyanmarAstro::day(1, 6, 6, 0, 1387)['yatyotema']);
        $this->assertTrue(MyanmarAstro::day(1, 5, 5, 0, 1387)['mahayatkyan']);
        $this->assertFalse(MyanmarAstro::day(1, 5, 5, 0, 1387)['yatyotema']);

        // Shanyat: Tagu's 8th, Tabaung's 4th.
        $this->assertTrue(MyanmarAstro::day(1, 8, 8, 0, 1387)['shanyat']);
        $this->assertTrue(MyanmarAstro::day(12, 4, 4, 0, 1387)['shanyat']);
        $this->assertFalse(MyanmarAstro::day(1, 4, 4, 0, 1387)['shanyat']);
    }

    /** The month's naga direction, the year's mahabote lord and its nakhat. */
    public function test_the_month_and_year_lords_are_reproduced(): void
    {
        // Tabaung-Tagu-Kason west, Nayon-Waso-Wagaung north, then east, then south.
        $this->assertSame('west', MyanmarAstro::day(12, 1, 1, 0, 1387)['nagahle']['key']);
        $this->assertSame('west', MyanmarAstro::day(1, 1, 1, 0, 1387)['nagahle']['key']);
        $this->assertSame('west', MyanmarAstro::day(2, 1, 1, 0, 1387)['nagahle']['key']);
        $this->assertSame('north', MyanmarAstro::day(3, 1, 1, 0, 1387)['nagahle']['key']);
        $this->assertSame('north', MyanmarAstro::day(5, 1, 1, 0, 1387)['nagahle']['key']);
        $this->assertSame('east', MyanmarAstro::day(7, 1, 1, 0, 1388)['nagahle']['key']);
        $this->assertSame('south', MyanmarAstro::day(11, 1, 1, 0, 1388)['nagahle']['key']);

        // 1387 on a Monday sits under Puti; 1388's lord is Binga — (year - weekday) % 7.
        $this->assertSame('puti', MyanmarAstro::day(1, 1, 1, 1, 1387)['mahabote']['key']);
        $this->assertSame('binga', MyanmarAstro::day(7, 15, 15, 1, 1388)['mahabote']['key']);

        $this->assertSame('ogre', MyanmarAstro::day(1, 1, 1, 0, 1386)['nakhat']['key']);
        $this->assertSame('elf', MyanmarAstro::day(1, 1, 1, 0, 1387)['nakhat']['key']);
        $this->assertSame('human', MyanmarAstro::day(1, 1, 1, 0, 1388)['nakhat']['key']);

        // The names ride along in both scripts — the almanac's own words.
        $this->assertSame('ဘင်္ဂ', MyanmarAstro::MAHABOTE[0]['my']);
        $this->assertSame('အနောက်', MyanmarAstro::NAGAHLE[0]['my']);
        $this->assertSame('နတ်', MyanmarAstro::NAKHAT[1]['my']);
    }

    /**
     * The sabbath follows the moon, not the printed day number — and 2026 is a year
     * where every seam shape shows itself: a waning half that repeats the 15th, a month
     * whose conjunction never reaches 15, and a morning after the conjunction that the
     * count still hands to the old month.
     */
    public function test_the_sabbath_follows_the_moon_across_the_seam_months(): void
    {
        // Thadingyut's full moon (Monday 26 October 2026) is a sabbath; its eve is the day before.
        $full = BurmeseCalendar::forDate('2026-10-26');
        $this->assertTrue($full['lunar']['is_full_moon']);
        $this->assertTrue($full['lunar']['uposatha']);
        $this->assertFalse($full['lunar']['uposatha_eve']);
        $this->assertTrue(BurmeseCalendar::forDate('2026-10-25')['lunar']['uposatha_eve']);

        // March 2026's waning half runs sixteen days: the 18th repeats waning 15 and is
        // the eve, while the conjunction on the 19th is the sabbath itself.
        $repeat = BurmeseCalendar::forDate('2026-03-18');
        $this->assertSame(15, $repeat['lunar']['day']);
        $this->assertFalse($repeat['lunar']['uposatha']);
        $this->assertTrue($repeat['lunar']['uposatha_eve']);

        $conjunction = BurmeseCalendar::forDate('2026-03-19');
        $this->assertSame(15, $conjunction['lunar']['day']);
        $this->assertTrue($conjunction['lunar']['is_new_moon']);
        $this->assertTrue($conjunction['lunar']['uposatha']);

        // October 2026's waning half ends at 14: the conjunction day carries the
        // sabbath even though the printed count never reaches 15.
        $short = BurmeseCalendar::forDate('2026-10-10');
        $this->assertSame(14, $short['lunar']['day']);
        $this->assertTrue($short['lunar']['is_new_moon']);
        $this->assertTrue($short['lunar']['uposatha']);
        $this->assertTrue(BurmeseCalendar::forDate('2026-10-09')['lunar']['uposatha_eve']);

        // And the morning after that conjunction is still counted to the old month:
        // waning 15 past its own new moon — neither sabbath nor eve of one.
        $overflow = BurmeseCalendar::forDate('2026-10-11');
        $this->assertSame(15, $overflow['lunar']['day']);
        $this->assertFalse($overflow['lunar']['uposatha']);
        $this->assertFalse($overflow['lunar']['uposatha_eve']);

        // The quarters: the eighth of each half is a sabbath, the seventh its eve.
        $this->assertTrue(BurmeseCalendar::forDate('2026-01-11')['lunar']['uposatha']);
        $this->assertTrue(BurmeseCalendar::forDate('2026-01-10')['lunar']['uposatha_eve']);
    }

    /** The almanac reads a day's astrology straight through the date service. */
    public function test_the_day_reads_its_astrology_from_the_almanac(): void
    {
        $day = BurmeseCalendar::forDate('2026-10-26');

        $this->assertSame('binga', $day['astro']['mahabote']['key']);
        $this->assertSame('east', $day['astro']['nagahle']['key']);
        $this->assertSame('human', $day['astro']['nakhat']['key']);
        $this->assertSame(1, $day['astro']['pyathada']);
        $this->assertSame('ဘင်္ဂ', $day['astro']['mahabote']['my']);
    }

    /**
     * A proclamation renumbers the day, and the day's qualities must follow the new
     * numbers: the gazetted waxing 15 is a full moon and a sabbath even where the
     * computation counted a 14th.
     */
    public function test_a_proclamation_redecorates_the_days_qualities(): void
    {
        $computed = app(HolidayService::class)->day('2026-12-20');
        $this->assertFalse($computed['lunar']['is_full_moon']);

        DayOverride::query()->create([
            'date' => '2026-12-20',
            'year' => 2026,
            'month_key' => 'nadaw',
            'half' => 'waxing',
            'lunar_day' => 15,
            'note' => 'Board correction',
        ]);

        HolidayService::forget();
        $day = app(HolidayService::class)->day('2026-12-20');

        $this->assertTrue($day['lunar']['is_full_moon']);
        $this->assertTrue($day['lunar']['uposatha']);
        $this->assertSame('south', $day['astro']['nagahle']['key']);
        $this->assertSame('human', $day['astro']['nakhat']['key']);
    }
}
