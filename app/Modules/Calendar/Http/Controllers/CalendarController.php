<?php

namespace App\Modules\Calendar\Http\Controllers;

use App\Modules\Calendar\Models\CalendarEvent;
use App\Modules\Calendar\Models\Holiday;
use App\Modules\Calendar\Support\ActivityFeed;
use App\Modules\Calendar\Support\BurmeseCalendar;
use App\Modules\Calendar\Support\CalendarService;
use App\Modules\Calendar\Support\HolidayService;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Support\SuiteAccess;
use App\Modules\Suite\Support\SuiteApps;
use App\Modules\Suite\Support\SuiteAvailability;
use App\Modules\Suite\Support\SuiteContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;

/**
 * The calendar as an API: the almanac for any date in a hundred-year span, the days the
 * country stops, and the dated work the other verticals already hold, in one shape the web
 * desk, the mobile client and this endpoint all read identically.
 *
 * Nothing here decides what a date means. `CalendarService` assembles, `BurmeseCalendar`
 * computes, `HolidayService` applies what was proclaimed, and `ActivityFeed` reads the
 * verticals where their own rows live — so a screen never runs a query of its own and the
 * answer cannot differ between the app and the desk.
 *
 * Reads work without a seat: an almanac page is public. Writes are the tenant's own, taken
 * from the resolved workspace and the authenticated account, never from the payload.
 */
class CalendarController extends Controller
{
    /**
     * What a calendar opens with: today's line, whether it is a closed day, and the coming
     * fortnight.
     */
    public function summary(Request $request, CalendarService $calendar, SuiteContext $context): JsonResponse
    {
        return response()->json($calendar->summary($this->viewer($request, $context)));
    }

    /** A month grid with the almanac, the closures and the per-day counts in every cell. */
    public function month(
        Request $request,
        CalendarService $calendar,
        SuiteContext $context,
        ?int $year = null,
        ?int $month = null,
    ): JsonResponse {
        $today = Carbon::now(BurmeseCalendar::LOCAL_TIMEZONE);
        $year = $year ?: (int) $request->integer('year', $today->format('Y'));
        $month = $month ?: (int) $request->integer('month', $today->format('n'));

        abort_unless($year >= 1900 && $year <= 2100, Response::HTTP_NOT_FOUND, 'Year outside the almanac.');
        abort_unless($month >= 1 && $month <= 12, Response::HTTP_NOT_FOUND, 'No such month.');

        return response()->json($calendar->month($year, $month, $this->viewer($request, $context)));
    }

    /** One day: the written Burmese line, the festivals, the entries and the folded work. */
    public function day(
        Request $request,
        CalendarService $calendar,
        SuiteContext $context,
        ?string $date = null,
    ): JsonResponse {
        return response()->json(
            $calendar->day($this->date($request, $date), $this->viewer($request, $context)),
        );
    }

    /**
     * A Burmese year as one page — the months, where each begins and ends, and its holy
     * days. This is the hundred-year browser: one call per year, not twelve.
     */
    public function year(Request $request, CalendarService $calendar, int $year): JsonResponse
    {
        abort_unless($year >= 1900 && $year <= 2100, Response::HTTP_NOT_FOUND, 'Year outside the almanac.');

        return response()->json($calendar->year($year, $this->viewer($request, app(SuiteContext::class))));
    }

    /** A dated list between two days, which is what an agenda and a week view both want. */
    public function agenda(Request $request, CalendarService $calendar, SuiteContext $context): JsonResponse
    {
        $today = Carbon::now(BurmeseCalendar::LOCAL_TIMEZONE)->format('Y-m-d');
        $from = $this->date($request, $request->query('from') ?: $today);
        $to = $this->date($request, $request->query('to') ?: Carbon::parse($from)->addDays(13)->format('Y-m-d'));

        abort_if($to < $from, Response::HTTP_UNPROCESSABLE_ENTITY, 'The window ends before it begins.');
        abort_if(Carbon::parse($from)->diffInDays(Carbon::parse($to)) > 180,
            Response::HTTP_UNPROCESSABLE_ENTITY, 'Keep an agenda window under six months.');

        return response()->json($calendar->agenda(
            $from,
            $to,
            $this->viewer($request, $context),
            $request->boolean('include_past'),
        ));
    }

    /**
     * The almanac alone, no account and no tenant rows: what a date reads in Burmese, for a
     * strip of days. Bounded, because the point is a screen, not an export of a century.
     */
    public function almanac(Request $request): JsonResponse
    {
        $from = $this->date($request, $request->query('from'));
        $to = $this->date($request, $request->query('to') ?: $from);
        $days = Carbon::parse($from)->diffInDays(Carbon::parse($to));

        abort_if($to < $from, Response::HTTP_UNPROCESSABLE_ENTITY, 'The window ends before it begins.');
        abort_if($days > 370, Response::HTTP_UNPROCESSABLE_ENTITY, 'Ask for at most a year at a time.');

        $service = app(HolidayService::class);
        $dates = [];
        $cursor = Carbon::parse($from);

        while ($cursor->lte(Carbon::parse($to))) {
            $dates[] = $service->day($cursor->format('Y-m-d'));
            $cursor->addDay();
        }

        return response()->json([
            'from' => $from,
            'to' => $to,
            'days' => $dates,
            'vocabulary' => [
                'months' => BurmeseCalendar::MONTHS,
                'weekdays' => BurmeseCalendar::WEEKDAYS,
                'signs' => BurmeseCalendar::SIGNS,
                'year_names' => BurmeseCalendar::YEAR_NAMES,
                'seasons' => BurmeseCalendar::SEASONS,
            ],
            'note' => 'Computed from the moon and the sun; the printed almanac may differ '
                .'by a day in places, and a proclaimed correction from the Myanmar '
                .'Calendar Advisory Board overrides a day where one is recorded.',
        ]);
    }

    /**
     * The apps the feed can read from for this viewer, so a filter row is built from data,
     * not a list — and never offers a chip whose rows the caller could not see.
     */
    public function sources(Request $request, SuiteContext $context): JsonResponse
    {
        return response()->json([
            'apps' => ActivityFeed::apps($this->viewer($request, $context)),
        ]);
    }

    /**
     * Who is asking, in the three ways a dated thing can belong to somebody: the account, the
     * workspace they are acting inside, and the apps that workspace lets this seat read.
     *
     * @return array{user_id: ?int, workspace_id: ?int, member_id: ?string, suite_apps: list<string>}
     */
    private function viewer(Request $request, SuiteContext $context): array
    {
        $seat = $context->has() ? $context->member() : null;

        return [
            'user_id' => $request->user()?->id,
            'workspace_id' => $context->has() ? $context->id() : null,
            'member_id' => $seat !== null ? (string) $seat->id : null,
            'suite_apps' => $seat === null ? [] : $this->readableApps($seat),
        ];
    }

    /**
     * The suite apps whose read floor this seat clears and whose entitlement is switched on.
     * The calendar folds every app's dated rows onto one grid, so the gate is asked per app
     * rather than once for the workspace — a desk-only seat sees tickets, not the ledger.
     *
     * @return list<string>
     */
    private function readableApps(SuiteMember $member): array
    {
        $availability = app(SuiteAvailability::class);

        return array_values(array_filter(
            SuiteApps::slugs(),
            static fn (string $app): bool => $availability->isOpen($member->workspace, $app)
                && SuiteAccess::allows($member, $app, SuiteAccess::ACTION_READ),
        ));
    }

    /** A date from the path or the query, normalised and rejected loudly if it is nonsense. */
    private function date(Request $request, ?string $date): string
    {
        $value = $date ?: $request->query('date') ?: Carbon::now(BurmeseCalendar::LOCAL_TIMEZONE)->format('Y-m-d');

        // The shape first, then the calendar itself: `2026-02-30` matches the pattern and is
        // not a date, and a day that does not exist must be refused rather than rounded.
        abort_unless(
            preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1
                && checkdate((int) substr($value, 5, 2), (int) substr($value, 8, 2), (int) substr($value, 0, 4)),
            Response::HTTP_UNPROCESSABLE_ENTITY,
            'Expected a date as YYYY-MM-DD.',
        );

        return $value;
    }

    // ---------------------------------------------------------------- the viewer's own entries

    public function events(Request $request, SuiteContext $context): JsonResponse
    {
        $viewer = $this->viewer($request, $context);
        $from = $this->date($request, $request->query('from') ?: Carbon::now(BurmeseCalendar::LOCAL_TIMEZONE)->startOfMonth()->format('Y-m-d'));
        $to = $this->date($request, $request->query('to') ?: Carbon::parse($from)->addDays(30)->format('Y-m-d'));

        // The storage window is widened a day on each side — a Yangon morning is still the
        // previous evening on a UTC clock — and each row's own zone decides its day; rows
        // the widening pulled in but the window does not want are dropped here.
        $events = CalendarEvent::query()
            ->visibleTo($viewer['workspace_id'], $viewer['user_id'])
            ->between(
                Carbon::parse($from)->subDay()->startOfDay()->format('Y-m-d H:i:s'),
                Carbon::parse($to)->addDay()->endOfDay()->format('Y-m-d H:i:s'),
            )
            ->orderBy('starts_at')
            ->limit(400)
            ->get()
            ->filter(fn (CalendarEvent $e): bool => $e->day() >= $from && $e->day() <= $to);

        return response()->json([
            'from' => $from,
            'to' => $to,
            'events' => array_map(fn (CalendarEvent $e): array => $e->toAlmanac(), $events->all()),
        ]);
    }

    public function storeEvent(Request $request, SuiteContext $context): JsonResponse
    {
        $payload = $request->validate([
            'title' => ['required', 'string', 'max:200'],
            'title_myanmar' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:5000'],
            'starts_at' => ['required', 'date'],
            'ends_at' => ['nullable', 'date', 'after_or_equal:starts_at'],
            'all_day' => ['boolean'],
            'kind' => ['in:'.implode(',', CalendarEvent::KINDS)],
            'priority' => ['integer', 'min:0', 'max:4'],
            'color' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'location' => ['nullable', 'string', 'max:255'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'recurrence' => ['nullable', 'in:'.implode(',', CalendarEvent::RECURRENCES)],
            'recurrence_until' => ['nullable', 'date', 'after_or_equal:starts_at'],
            'assigned_to' => ['nullable', 'integer', 'exists:users,id'],
            'uid' => ['nullable', 'uuid'],
        ]);

        $event = CalendarEvent::create($this->moments($payload, BurmeseCalendar::LOCAL_TIMEZONE) + [
            'workspace_id' => $context->has() ? $context->id() : null,
            'user_id' => $request->user()?->id,
            'timezone' => BurmeseCalendar::LOCAL_TIMEZONE,
            'status' => CalendarEvent::STATUS_PENDING,
            'priority' => $payload['priority'] ?? 0,
            'all_day' => (bool) ($payload['all_day'] ?? false),
        ]);

        return response()->json(['event' => $event->toAlmanac()], Response::HTTP_CREATED);
    }

    public function updateEvent(
        Request $request,
        SuiteContext $context,
        CalendarEvent $event,
    ): JsonResponse {
        $this->authorizeEvent($request, $context, $event);

        $event->update($this->moments(
            $request->validate([
                'title' => ['sometimes', 'string', 'max:200'],
                'title_myanmar' => ['nullable', 'string', 'max:255'],
                'description' => ['nullable', 'string', 'max:5000'],
                'starts_at' => ['sometimes', 'date'],
                'ends_at' => ['nullable', 'date'],
                'all_day' => ['boolean'],
                'kind' => ['in:'.implode(',', CalendarEvent::KINDS)],
                'status' => ['in:'.implode(',', CalendarEvent::STATUSES)],
                'priority' => ['integer', 'min:0', 'max:4'],
                'color' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
                'location' => ['nullable', 'string', 'max:255'],
                'recurrence' => ['nullable', 'in:'.implode(',', CalendarEvent::RECURRENCES)],
                'recurrence_until' => ['nullable', 'date'],
                'assigned_to' => ['nullable', 'integer', 'exists:users,id'],
            ]),
            $event->timezone ?: BurmeseCalendar::LOCAL_TIMEZONE,
        ));

        return response()->json(['event' => $event->fresh()->toAlmanac()]);
    }

    /**
     * A wall-clock a person meant arrives in two shapes: with an offset, which is already an
     * instant and speaks for itself, or bare, which has to be read in the zone the row keeps.
     * Either way the stored moment is one unambiguous point in time — the storage zone is a
     * server's choice, never the caller's.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function moments(array $payload, string $zone): array
    {
        foreach (['starts_at', 'ends_at'] as $field) {
            if (! isset($payload[$field])) {
                continue;
            }

            $value = (string) $payload[$field];
            $stated = preg_match('/(?:Z|[+-]\d{2}:?\d{2})$/i', $value) === 1;

            $payload[$field] = Carbon::parse($value, $stated ? null : $zone)
                ->setTimezone('UTC')
                ->format('Y-m-d H:i:s');
        }

        return $payload;
    }

    /**
     * Closing an entry is the one write a phone sends most, so it is its own route rather
     * than a patch with a status field: it stamps the moment, which an agenda needs to show
     * what was finished this week rather than only what is left.
     */
    public function completeEvent(
        Request $request,
        SuiteContext $context,
        CalendarEvent $event,
    ): JsonResponse {
        $this->authorizeEvent($request, $context, $event);

        $event->update([
            'status' => CalendarEvent::STATUS_DONE,
            'completed_at' => now(),
        ]);

        return response()->json(['event' => $event->toAlmanac()]);
    }

    public function destroyEvent(
        Request $request,
        SuiteContext $context,
        CalendarEvent $event,
    ): JsonResponse {
        $this->authorizeEvent($request, $context, $event);
        $event->delete();

        return response()->json(['deleted' => true]);
    }

    private function authorizeEvent(Request $request, SuiteContext $context, CalendarEvent $event): void
    {
        $workspaceId = $context->has() ? $context->id() : null;
        $userId = $request->user()?->id;

        $mine = ($event->user_id !== null && $event->user_id === $userId)
            || ($event->assigned_to !== null && $event->assigned_to === $userId);

        // A workspace entry is editable by any seat in that workspace, but only from inside
        // it; a personal one belongs to its author whoever else can see it on a shared grid.
        abort_unless(
            ($event->workspace_id !== null && $event->workspace_id === $workspaceId) || $mine,
            Response::HTTP_FORBIDDEN,
            'Not your calendar entry.',
        );
    }

    // --------------------------------------------------------------------- the holiday register

    public function holidays(Request $request, HolidayService $holidays): JsonResponse
    {
        $year = (int) $request->integer('year', (int) Carbon::now()->format('Y'));

        return response()->json([
            'year' => $year,
            'holidays' => $holidays->forYear($year),
            'stored' => Holiday::query()->year($year)->get()->map(fn (Holiday $h): array => $h->toAlmanac())->all(),
        ]);
    }

    public function storeHoliday(Request $request): JsonResponse
    {
        $payload = $request->validate([
            'date' => ['required', 'date'],
            'name' => ['required', 'string', 'max:160'],
            'name_myanmar' => ['nullable', 'string', 'max:191'],
            'description' => ['nullable', 'string', 'max:2000'],
            'kind' => ['in:'.implode(',', Holiday::KINDS)],
            'closed' => ['boolean'],
            'rule' => ['nullable', 'string', 'max:80'],
            'regions' => ['nullable', 'array'],
            'regions.*' => ['string', 'max:60'],
        ]);

        $holiday = Holiday::updateOrCreate(
            ['date' => Carbon::parse($payload['date'])->format('Y-m-d'), 'name' => $payload['name']],
            $payload + ['created_by' => $request->user()?->id, 'source' => 'platform'],
        );

        return response()->json(['holiday' => $holiday->toAlmanac()], Response::HTTP_CREATED);
    }

    public function destroyHoliday(Holiday $holiday): JsonResponse
    {
        $holiday->delete();

        return response()->json(['deleted' => true]);
    }
}
