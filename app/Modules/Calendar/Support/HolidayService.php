<?php

namespace App\Modules\Calendar\Support;

use App\Modules\Calendar\Models\DayOverride;
use App\Modules\Calendar\Models\Holiday;
use Illuminate\Support\Carbon;

/**
 * What a date means: the almanac's own reading of it, the proclaimed corrections on top,
 * and the days the country stops.
 *
 * The split between the three sources is the whole design. `BurmeseCalendar` computes and
 * cannot be told otherwise; a `DayOverride` row states what the Advisory Board proclaimed
 * and wins over the computation for the fields it fills; a `Holiday` row is data no
 * arithmetic produces. A derived festival — the full moon of Kason, the ten days after
 * Thadingyut — is offered as a suggestion the almanac can prove and an operator can move,
 * so a stored row always outranks it rather than being rebuilt on every read.
 */
final class HolidayService
{
    /** @var array<string, array<string, array<string, mixed>>> */
    private static array $overrides = [];

    /**
     * The almanac reading of one date, with any proclamation applied over it.
     *
     * @return array<string, mixed>
     */
    public function day(string $ymd): array
    {
        $parts = BurmeseCalendar::forDate($ymd);
        $override = $this->overrideFor($ymd);

        if ($override === null) {
            return MyanmarAstro::decorate($ymd, $parts);
        }

        if ($override['month_key'] !== null) {
            $month = collect(BurmeseCalendar::MONTHS)->firstWhere('key', $override['month_key']);

            if ($month) {
                $parts['month'] = $month + [
                    'key' => $month['key'],
                    'number' => array_search($month['key'], array_column(BurmeseCalendar::MONTHS, 'key'), true) + 1,
                    'intercalary' => $override['intercalary'] ?? false,
                    'label_my' => ($override['intercalary'] ?? false) ? $month['my'].'လထပ်' : $month['my'],
                    'label_en' => ($override['intercalary'] ?? false) ? 'extra '.$month['en'] : $month['en'],
                    'season' => BurmeseCalendar::season($month['key']),
                ];
            }
        }

        if ($override['lunar_day'] !== null) {
            $half = $override['half'] ?? $parts['lunar']['half'];
            $waning = $half === 'waning';

            $parts['lunar'] = array_merge($parts['lunar'], [
                'half' => $half,
                'half_my' => $waning ? 'လဆုတ်' : 'လဆန်း',
                'day' => (int) $override['lunar_day'],
                'day_my' => BurmeseCalendar::digits((int) $override['lunar_day']),
                'tithi' => $waning ? 15 + (int) $override['lunar_day'] : (int) $override['lunar_day'],
                'source' => 'proclaimed',
            ]);
        } else {
            $parts['lunar']['source'] = $override['month_key'] !== null ? $parts['lunar']['source'] : 'computed';
        }

        $parts['formatted'] = array_merge($parts['formatted'], $this->format($parts));
        $parts['proclamation'] = ['note' => $override['note'], 'source' => $override['source']];

        // The day-quality flags read the day's own numbers, so a proclamation that
        // renumbers the day must carry its flags with it.
        return MyanmarAstro::decorate($ymd, $parts);
    }

    /**
     * Holidays over a window: the stored rows plus the lunar festivals the almanac proves,
     * keyed by date so a month grid can pick a cell up without a second pass.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    public function forRange(string $from, string $to): array
    {
        // whereDate, not whereBetween: the column is a date on MySQL but a text cast on
        // SQLite, where a `Y-m-d H:i:s` stored value compares lexically past a bare
        // `Y-m-d` bound and the day's own row would fall out of a one-day window.
        $rows = Holiday::query()
            ->whereDate('date', '>=', $from)
            ->whereDate('date', '<=', $to)
            ->orderBy('date')
            ->get();
        $byDate = [];

        foreach ($rows as $row) {
            $byDate[$row->date->format('Y-m-d')][] = $row->toAlmanac();
        }

        $stored = $rows->map(fn (Holiday $row): string => $row->date->format('Y-m-d'))->all();

        foreach ($this->derived($from, $to, $stored) as $date => $items) {
            $byDate[$date] = array_merge($byDate[$date] ?? [], $items);
        }

        ksort($byDate);

        return $byDate;
    }

    /**
     * The festivals that follow from a lunar rule, for dates nobody has entered yet.
     *
     * A year is walked, not queried, because the dates move with the moon: 1379's Kason is
     * not next year's May 31. Only the day that closes a named month's waxing half is
     * offered, which is what `BurmeseCalendar::observances()` is able to prove.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    public function derived(string $from, string $to, array $skipDates = []): array
    {
        $skip = array_fill_keys($skipDates, true);
        $found = [];
        $cursor = Carbon::parse($from);
        $end = Carbon::parse($to);

        while ($cursor->lte($end)) {
            $date = $cursor->format('Y-m-d');

            if (! isset($skip[$date])) {
                $parts = BurmeseCalendar::forDate($date);

                foreach (BurmeseCalendar::observances($parts) as $observance) {
                    $found[$date][] = [
                        'key' => 'derived:'.$observance['key'],
                        'date' => $date,
                        'title' => $observance['en'],
                        'title_my' => $observance['my'],
                        'kind' => Holiday::KIND_RELIGIOUS,
                        'closed' => true,
                        'rule' => 'lunar:'.$parts['month']['key'].'/'.$parts['lunar']['half'].'/'.$parts['lunar']['day'],
                        'source' => 'computed',
                        'month_key' => $parts['month']['key'],
                    ];
                }
            }

            $cursor->addDay();
        }

        return $found;
    }

    /** Every holiday of a civil year, which is what an almanac page lists. */
    public function forYear(int $year): array
    {
        return $this->forRange(sprintf('%04d-01-01', $year), sprintf('%04d-12-31', $year));
    }

    /**
     * The Burmese year a date opens on and the day the calendar turns, for a page that
     * spans a New Year — the year number changes mid-April, so a month grid for April
     * shows two of them.
     *
     * @return array{me: int, ce_new_year: string, prefix: string}
     */
    public function yearOf(string $ymd): array
    {
        $parts = BurmeseCalendar::forDate($ymd);

        return [
            'me' => $parts['year']['me'],
            'ce_new_year' => $parts['year']['new_year'],
            'prefix' => $parts['year']['prefix'],
        ];
    }

    private function overrideFor(string $ymd): ?array
    {
        $year = (int) substr($ymd, 0, 4);

        if (! isset(self::$overrides[$year])) {
            self::$overrides[$year] = DayOverride::query()
                ->where('year', $year)
                ->get()
                ->mapWithKeys(fn (DayOverride $row): array => [$row->date->format('Y-m-d') => [
                    'month_key' => $row->month_key,
                    'intercalary' => $row->intercalary,
                    'half' => $row->half,
                    'lunar_day' => $row->lunar_day,
                    'note' => $row->note,
                    'source' => $row->source,
                ]])
                ->all();
        }

        return self::$overrides[$year][$ymd] ?? null;
    }

    /**
     * Re-render the written lines after a proclamation changes a part. Built from the
     * already-decided parts, because asking the engine again would return the computed
     * reading the override exists to replace.
     *
     * @param  array<string, mixed>  $parts
     * @return array{my: string, en: string}
     */
    private function format(array $parts): array
    {
        return [
            'my' => sprintf(
                '%s ခုနှစ်၊ %s%s%s %s ရက်',
                BurmeseCalendar::digits($parts['year']['me']),
                $parts['year']['prefix_my'],
                $parts['month']['label_my'] ?? $parts['month']['my'],
                $parts['lunar']['half_my'],
                BurmeseCalendar::digits($parts['lunar']['day']),
            ),
            'en' => sprintf(
                '%s %d, %d — %s%s %s %d',
                $parts['weekday']['en'],
                $parts['gregorian']['day'],
                $parts['gregorian']['year'],
                $parts['year']['prefix'] === 'hnaung' ? 'late ' : '',
                $parts['month']['label_en'] ?? $parts['month']['en'],
                $parts['lunar']['half'],
                $parts['lunar']['day'],
            ),
        ];
    }

    /** Reset the per-year override cache. */
    public static function forget(): void
    {
        self::$overrides = [];
    }
}
