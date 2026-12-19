<?php

namespace App\Modules\Calendar\Support;

use App\Modules\Calendar\Models\CalendarEvent;
use Illuminate\Support\Carbon;

/**
 * Assembles what a calendar surface shows: the almanac's reading of each day, the days the
 * country stops, and the dated work the rest of the platform already holds.
 *
 * One entry point per shape a client asks for — a day, a month, a year, an agenda — and each
 * of them returns the same item structure, so the mobile grid, the web desk and the API are
 * three renderings of one payload rather than three sets of queries. Month cells carry their
 * own counts because a grid that has to ask per cell for a badge is forty-two round trips for
 * a screen the user swipes through.
 */
final class CalendarService
{
    public function __construct(
        private readonly HolidayService $holidays,
        private readonly ActivityFeed $feed,
    ) {}

    /**
     * @param  array{user_id: ?int, workspace_id: ?int, member_id: ?string}  $viewer
     * @return array<string, mixed>
     */
    public function day(string $ymd, array $viewer): array
    {
        [$from, $to] = $this->window($ymd, $ymd);
        $holidays = $this->holidays->forRange($from, $to);
        $events = $this->events($from, $to, $viewer);
        $activities = $this->activities($from, $to, $viewer);
        $almanac = $this->holidays->day($ymd);

        return [
            'date' => $ymd,
            'almanac' => $almanac,
            'closed' => $this->isClosed($almanac, $holidays[$ymd] ?? []),
            'weekend' => in_array((int) $almanac['weekday']['index'], [0], true),
            'holidays' => $holidays[$ymd] ?? [],
            'events' => $events[$ymd] ?? [],
            'activities' => $activities[$ymd] ?? [],
            'counts' => [
                'events' => count($events[$ymd] ?? []),
                'activities' => count($activities[$ymd] ?? []),
                'holidays' => count($holidays[$ymd] ?? []),
            ],
        ];
    }

    /**
     * A month grid, padded to whole weeks so a client draws rows without arithmetic.
     *
     * The week begins on Monday, which is what the country's own sheets do; the eight-day
     * astrological week is carried per cell as the weekday's planet and sign instead of
     * changing the grid.
     *
     * @param  array{user_id: ?int, workspace_id: ?int, member_id: ?string}  $viewer
     * @return array<string, mixed>
     */
    public function month(int $year, int $month, array $viewer): array
    {
        $first = sprintf('%04d-%02d-01', $year, $month);
        $last = Carbon::parse($first)->endOfMonth()->format('Y-m-d');
        $gridFrom = Carbon::parse($first)->modify('monday this week')->format('Y-m-d');
        $gridTo = Carbon::parse($last)->modify('sunday this week')->format('Y-m-d');

        if ($gridFrom > $first) {
            $gridFrom = Carbon::parse($first)->subWeek()->startOfWeek()->format('Y-m-d');
        }

        $holidays = $this->holidays->forRange($gridFrom, $gridTo);
        $events = $this->events($gridFrom, $gridTo, $viewer);
        $activities = $this->activities($gridFrom, $gridTo, $viewer);

        $cells = [];
        $cursor = Carbon::parse($gridFrom);
        $guard = 0;

        while ($cursor->lte(Carbon::parse($gridTo)) && $guard++ < 42) {
            $date = $cursor->format('Y-m-d');
            $almanac = $this->holidays->day($date);
            $dayHolidays = $holidays[$date] ?? [];

            $cells[] = [
                'date' => $date,
                'in_month' => (int) $cursor->format('n') === $month,
                'day' => (int) $cursor->format('j'),
                'weekday' => ['index' => (int) $cursor->format('w'), 'weekend' => in_array((int) $cursor->format('w'), [0], true)] + BurmeseCalendar::WEEKDAYS[(int) $cursor->format('w')],
                'lunar' => [
                    'day' => $almanac['lunar']['day'],
                    'day_my' => $almanac['lunar']['day_my'],
                    'half' => $almanac['lunar']['half'],
                    'half_my' => $almanac['lunar']['half_my'],
                    'is_full_moon' => $almanac['lunar']['is_full_moon'],
                    'is_new_moon' => $almanac['lunar']['is_new_moon'],
                    'uposatha' => $almanac['lunar']['uposatha'],
                    'yatyaza' => $almanac['astro']['yatyaza'],
                    'pyathada' => $almanac['astro']['pyathada'],
                ],
                'month' => [
                    'key' => $almanac['month']['key'],
                    'my' => $almanac['month']['my'],
                    'en' => $almanac['month']['en'],
                    'label_my' => $almanac['month']['label_my'],
                    'intercalary' => $almanac['month']['intercalary'],
                ],
                'me_year' => $almanac['year']['me'],
                'hnaung' => $almanac['year']['hnaung'],
                'new_year' => $date === $almanac['year']['new_year'],
                'formatted_my' => $almanac['formatted']['my'],
                'closed' => $this->isClosed($almanac, $dayHolidays),
                'festivals' => array_values(array_map(
                    fn (array $h): array => ['title' => $h['title'], 'title_my' => $h['title_my'] ?? null, 'source' => $h['source']],
                    $dayHolidays,
                )),
                'counts' => [
                    'events' => count($events[$date] ?? []),
                    'activities' => count($activities[$date] ?? []),
                    'holidays' => count($dayHolidays),
                ],
            ];

            $cursor->addDay();
        }

        return [
            'year' => $year,
            'month' => $month,
            'month_my' => BurmeseCalendar::GREGORIAN_MONTHS[$month],
            'first' => $first,
            'last' => $last,
            'grid_from' => $gridFrom,
            'grid_to' => $gridTo,
            'weeks' => intdiv(count($cells), 7),
            'cells' => $cells,
            'me_years' => array_values(array_unique(array_column($cells, 'me_year'))),
            'full_moons' => array_values(array_column(
                array_filter($cells, fn (array $c): bool => $c['lunar']['is_full_moon']),
                'date',
            )),
            'new_moons' => array_values(array_column(
                array_filter($cells, fn (array $c): bool => $c['lunar']['is_new_moon']),
                'date',
            )),
            'closures' => array_values(array_unique(array_column(
                array_filter($cells, fn (array $c): bool => $c['closed']),
                'date',
            ))),
        ];
    }

    /**
     * A whole Burmese year as one page: the months with their day counts, the holy days, and
     * the Gregorian span each month covers. This is what a "hundred year" browser loads one
     * year at a time, rather than a client pulling four hundred month calls.
     *
     * @return array<string, mixed>
     */
    public function year(int $ceYear, array $viewer = []): array
    {
        $start = $this->holidays->day(sprintf('%04d-04-20', $ceYear));
        $meYear = $start['year']['me'];
        $months = [];
        $cursor = Carbon::parse(sprintf('%04d-01-01', $ceYear));
        $end = Carbon::parse(sprintf('%04d-12-31', $ceYear));
        $holidays = $this->holidays->forRange($cursor->format('Y-m-d'), $end->format('Y-m-d'));
        $seen = [];

        while ($cursor->lte($end)) {
            $date = $cursor->format('Y-m-d');
            $almanac = $this->holidays->day($date);
            // Keyed on the lunation, not the month name: Nadaw appears in January and
            // again in December of the same Gregorian year, and one slot for both would
            // report a month that ran all year.
            $key = $almanac['lunar']['lunation'];

            if (! isset($seen[$key])) {
                $seen[$key] = [
                    'key' => $almanac['month']['key'],
                    'my' => $almanac['month']['my'],
                    'en' => $almanac['month']['en'],
                    'label_my' => $almanac['month']['label_my'],
                    'label_en' => $almanac['month']['label_en'],
                    'number' => $almanac['month']['number'],
                    'intercalary' => $almanac['month']['intercalary'],
                    'season' => $almanac['month']['season'],
                    'sign' => $almanac['month']['sign']['en'] ?? null,
                    'from' => $date,
                    'to' => $date,
                    'days' => 1,
                    'full_moon' => null,
                    'new_moon' => $almanac['lunar']['is_new_moon'] ? $date : null,
                    'observances' => [],
                ];
            }

            $slot = &$seen[$key];
            $slot['to'] = $date;
            $slot['days']++;

            if ($almanac['lunar']['is_full_moon']) {
                $slot['full_moon'] = $date;
                $slot['new_moon'] ??= $almanac['lunar']['new_moon'];
            }

            foreach ($holidays[$date] ?? [] as $holiday) {
                $slot['observances'][] = ['date' => $date, 'title' => $holiday['title'], 'title_my' => $holiday['title_my'] ?? null, 'source' => $holiday['source']];
            }

            unset($slot);
            $cursor->addDay();
        }

        foreach ($seen as $key => $slot) {
            $slot['observances'] = array_values(array_unique($slot['observances'], SORT_REGULAR));
            $seen[$key] = $slot;
        }

        $months = array_values($seen);

        return [
            'gregorian_year' => $ceYear,
            'me_year' => $meYear,
            'me_year_my' => BurmeseCalendar::digits($meYear),
            'year_name' => BurmeseCalendar::YEAR_NAMES[$meYear % 12],
            'new_year' => $start['year']['new_year'],
            'from' => sprintf('%04d-01-01', $ceYear),
            'to' => sprintf('%04d-12-31', $ceYear),
            'months' => $months,
            'holidays' => $holidays,
            'holiday_count' => array_sum(array_map('count', $holidays)),
        ];
    }

    /**
     * A flat, dated list of everything the viewer has on hand, with what is already past
     * called out: the answer to "what am I doing, and what is coming".
     *
     * @param  array{user_id: ?int, workspace_id: ?int, member_id: ?string}  $viewer
     * @return array<string, mixed>
     */
    public function agenda(string $from, string $to, array $viewer, bool $includePast = false): array
    {
        $today = Carbon::now(BurmeseCalendar::LOCAL_TIMEZONE)->format('Y-m-d');
        $events = $this->events($from, $to, $viewer);
        $activities = $this->activities($from, $to, $viewer);
        $holidays = $this->holidays->forRange($from, $to);
        $days = [];

        foreach ([$events, $activities, $holidays] as $bucket) {
            foreach ($bucket as $date => $items) {
                $days[$date] = array_merge($days[$date] ?? [], $items);
            }
        }

        ksort($days);

        if (! $includePast) {
            $days = array_filter($days, fn (string $date): bool => $date >= $today, ARRAY_FILTER_USE_KEY);
        }

        return [
            'from' => $from,
            'to' => $to,
            'today' => $today,
            'days' => array_map(fn (array $items): array => array_values($items), $days),
            'day_keys' => array_keys($days),
            'total' => array_sum(array_map('count', $days)),
            'apps' => ActivityFeed::apps($viewer),
        ];
    }

    /**
     * What a screen opens with: today's almanac line, whether it is a closed day, and the
     * next fortnight of dated work.
     *
     * @param  array{user_id: ?int, workspace_id: ?int, member_id: ?string}  $viewer
     * @return array<string, mixed>
     */
    public function summary(array $viewer): array
    {
        $today = Carbon::now(BurmeseCalendar::LOCAL_TIMEZONE)->format('Y-m-d');
        $ahead = Carbon::parse($today)->addDays(13)->format('Y-m-d');
        $day = $this->day($today, $viewer);
        $agenda = $this->agenda($today, $ahead, $viewer);

        return [
            'today' => $day['date'],
            'almanac' => $day['almanac'],
            'closed' => $day['closed'],
            'holidays' => $day['holidays'],
            'next_seven_days' => $this->agenda($today, Carbon::parse($today)->addDays(6)->format('Y-m-d'), $viewer),
            'next_fourteen_days' => $agenda,
            'month' => $this->month((int) substr($today, 0, 4), (int) substr($today, 5, 2), $viewer),
        ];
    }

    /**
     * Stored calendar entries, grouped by the day they fall on, occurrences expanded.
     *
     * @param  array{user_id: ?int, workspace_id: ?int, member_id: ?string}  $viewer
     * @return array<string, list<array<string, mixed>>>
     */
    private function events(string $from, string $to, array $viewer): array
    {
        // A Yangon morning begins while the storage clock still prints yesterday, so the
        // SQL window is widened a day on each side and each row's own zone decides which
        // day an occurrence belongs to; what falls outside the asked window is dropped.
        $fromDate = substr($from, 0, 10);
        $toDate = substr($to, 0, 10);
        $query = CalendarEvent::query()->between(
            Carbon::parse($fromDate)->subDay()->startOfDay()->format('Y-m-d H:i:s'),
            Carbon::parse($toDate)->addDay()->endOfDay()->format('Y-m-d H:i:s'),
        );

        if ($viewer['workspace_id'] === null && $viewer['user_id'] === null) {
            return [];
        }

        $query->visibleTo($viewer['workspace_id'], $viewer['user_id']);
        $grouped = [];

        foreach ($query->orderBy('starts_at')->get() as $event) {
            foreach ($event->occurrences($from, $to) as $timestamp) {
                $item = $event->toAlmanac();
                // The day a phone means is the day in the zone the row carries.
                $occurred = Carbon::createFromTimestamp($timestamp, $event->zone());
                $item['date'] = $occurred->format('Y-m-d');
                $item['moment'] = $occurred->toIso8601String();

                if ($item['date'] < $fromDate || $item['date'] > $toDate) {
                    continue;
                }

                $grouped[$item['date']][] = $item;
            }
        }

        ksort($grouped);

        return $grouped;
    }

    /**
     * @param  array{user_id: ?int, workspace_id: ?int, member_id: ?string}  $viewer
     * @return array<string, list<array<string, mixed>>>
     */
    private function activities(string $from, string $to, array $viewer): array
    {
        $feed = $this->feed->between($from, $to, $viewer);
        $grouped = [];

        foreach ($feed['items'] as $item) {
            $grouped[$item['date']][] = $item;
        }

        return $grouped;
    }

    /**
     * Closed only when a holiday row says so. The weekend is deliberately not folded in
     * here: the civil weekend is Saturday and Sunday, a shop may work both and close on a
     * full-moon day instead, and a calendar that quietly coloured every Sunday would be
     * wrong for half the people reading it. `weekday.weekend` carries the hint separately.
     *
     * A row of kind `workday` is the opposite proclamation — a Saturday declared open — and
     * so it closes the day rather than opening it, whichever order the rows come in.
     *
     * @param  array<string, mixed>  $almanac
     * @param  list<array<string, mixed>>  $holidays
     */
    private function isClosed(array $almanac, array $holidays): bool
    {
        $closed = false;

        foreach ($holidays as $holiday) {
            if (($holiday['kind'] ?? '') === 'workday') {
                return false;
            }

            $closed = $closed || ! empty($holiday['closed']);
        }

        return $closed;
    }

    /** @return array{0: string, 1: string} */
    private function window(string $from, string $to): array
    {
        return [$from.' 00:00:00', $to.' 23:59:59'];
    }
}
