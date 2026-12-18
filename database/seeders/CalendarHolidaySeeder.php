<?php

namespace Database\Seeders;

use App\Modules\Calendar\Models\DayOverride;
use App\Modules\Calendar\Models\Holiday;
use Illuminate\Database\Seeder;

/**
 * The gazetted public holidays of 2026, as data.
 *
 * Every row is transcribed from the year's official holiday list — the notice the
 * Canada Visa Application Centre in Yangon publishes for its own closures reproduces
 * the national ရုံးပိတ်ရက် with weekdays, and each lunar full moon in it is
 * cross-checked against a state paper's dateline (Tabaung waning 1 falls on Tuesday
 * 3 March 2026, so the gazetted full moon is Monday 2 March). Nothing here is
 * derived: `BurmeseCalendar::observances()` offers the lunar festivals it can prove,
 * and a stored row outranks a suggestion — which is also why these rows are seeded
 * rather than computed, because the printed almanac and the computation disagree by
 * a day across the early-2026 lunations (see `BurmeseCalendar`).
 *
 * Two deliberate absences. Diwali is proclaimed each year by separate government
 * notification and was not in this list, so no row is guessed for it. And no year
 * before 2026 is seeded: a gazette not read is a date invented, and the honest
 * register starts where the reading stopped.
 *
 * The two `calendar_overrides` rows carry the printed almanac's own reading of the
 * Tabaung seam, where the computation runs a day late and a month name behind; both
 * lines are published facts, and the notes keep their provenance.
 */
class CalendarHolidaySeeder extends Seeder
{
    public function run(): void
    {
        $holidays = [
            // Fixed dates the calendar carries every year.
            ['2026-01-01', 'public', 'International New Year Day', 'နိုင်ငံတကာနှစ်သစ်ကူးနေ့', 'gregorian:01-01'],
            ['2026-02-12', 'public', 'Union Day', 'ပြည်ထောင်စုနေ့', 'gregorian:02-12'],
            ['2026-03-02', 'public', "Peasants' Day", 'တောင်သူလယ်သမားနေ့', 'gregorian:03-02'],
            ['2026-03-27', 'public', 'Armed Forces Day', 'တပ်မတော်နေ့', 'gregorian:03-27'],
            ['2026-05-01', 'public', 'May Day', 'အလုပ်သမားနေ့', 'gregorian:05-01'],
            ['2026-12-04', 'public', 'National Day', 'အမျိုးသားနေ့', 'gregorian:12-04'],
            ['2026-12-25', 'public', 'Christmas Day', 'ခရစ္စမတ်အားလပ်ရက်', 'gregorian:12-25'],

            // Full moons the gazette names on the day the printed almanac puts them.
            ['2026-03-02', 'religious', 'Full Moon Day of Tabaung', 'တပေါင်းလပြည့်နေ့', 'lunar:tabaung/waxing/15'],
            ['2026-04-30', 'religious', 'Full Moon Day of Kason', 'ကဆုန်လပြည့်နေ့', 'lunar:kason/waxing/15'],
            ['2026-07-29', 'religious', 'Full Moon Day of Waso', 'ဝါဆိုလပြည့်နေ့', 'lunar:waso/waxing/15'],

            // Proclaimed ranges: the notice names one holiday across several days.
            ['2026-04-13', 'public', 'Myanmar New Year Holidays', 'မြန်မာနှစ်သစ်ကူးရုံးပိတ်ရက်', 'proclaimed'],
            ['2026-04-14', 'public', 'Myanmar New Year Holidays', 'မြန်မာနှစ်သစ်ကူးရုံးပိတ်ရက်', 'proclaimed'],
            ['2026-04-15', 'public', 'Myanmar New Year Holidays', 'မြန်မာနှစ်သစ်ကူးရုံးပိတ်ရက်', 'proclaimed'],
            ['2026-04-16', 'public', 'Myanmar New Year Holidays', 'မြန်မာနှစ်သစ်ကူးရုံးပိတ်ရက်', 'proclaimed'],
            ['2026-04-17', 'public', 'Myanmar New Year Holidays', 'မြန်မာနှစ်သစ်ကူးရုံးပိတ်ရက်', 'proclaimed'],
            ['2026-10-26', 'religious', 'Thadingyut Holidays', 'သီတင်းကျွတ်ရုံးပိတ်ရက်', 'lunar:thadingyut/waxing/15'],
            ['2026-10-27', 'religious', 'Thadingyut Holidays', 'သီတင်းကျွတ်ရုံးပိတ်ရက်', 'proclaimed'],
            ['2026-11-23', 'religious', 'Tazaungdaing Holidays', 'တန်ဆောင်တိုင်ရုံးပိတ်ရက်', 'proclaimed'],
            ['2026-11-24', 'religious', 'Tazaungdaing Holidays', 'တန်ဆောင်တိုင်ရုံးပိတ်ရက်', 'lunar:tazaungmon/waxing/15'],
        ];

        foreach ($holidays as [$date, $kind, $name, $nameMyanmar, $rule]) {
            Holiday::query()->updateOrCreate(
                ['date' => $date, 'name' => $name],
                [
                    'name_myanmar' => $nameMyanmar,
                    'kind' => $kind,
                    'closed' => true,
                    'rule' => $rule,
                    'source' => 'gazette',
                ],
            );
        }

        $overrides = [
            ['2026-03-02', 'tabaung', 'waxing', 15,
                'Gazetted Tabaung full moon (Monday 2 March 2026); the computation places it on the 3rd as Tabodwe.'],
            ['2026-03-03', 'tabaung', 'waning', 1,
                'State paper dateline: ၁၃၈၇ ခုနှစ်၊ တပေါင်းလပြည့်ကျော် ၁ ရက်၊ အင်္ဂါနေ့ (၃-၃-၂၀၂၆)။'],
        ];

        foreach ($overrides as [$date, $monthKey, $half, $lunarDay, $note]) {
            DayOverride::query()->updateOrCreate(
                ['date' => $date],
                [
                    'year' => 2026,
                    'month_key' => $monthKey,
                    'half' => $half,
                    'lunar_day' => $lunarDay,
                    'note' => $note,
                    'source' => 'printed_almanac',
                ],
            );
        }
    }
}
