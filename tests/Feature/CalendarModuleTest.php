<?php

namespace Tests\Feature;

use App\Modules\Calendar\Models\CalendarEvent;
use App\Modules\Calendar\Models\DayOverride;
use App\Modules\Calendar\Models\Holiday;
use App\Modules\Calendar\Support\ActivityFeed;
use App\Modules\Calendar\Support\BurmeseCalendar;
use App\Modules\Calendar\Support\CalendarService;
use App\Modules\Calendar\Support\HolidayService;
use App\Modules\Crm\Models\Activity;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\SuiteContext;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * The calendar, held where it is easiest to get wrong: the arithmetic that must reproduce
 * what the printed almanac says, the rule that a proclamation outranks the computation, the
 * gate that keeps one app's rows from a seat that cannot open it, and the boundary a UTC
 * clock hides — a Yangon morning is still the previous evening in storage.
 *
 * Every dated fact asserted here is either a published anchor or a property the engine must
 * hold by construction; nothing is pinned to data a seeder happened to write.
 */
class CalendarModuleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        HolidayService::forget();
    }

    /** The published almanac's own line for 2017-03-29, which a backward walk from the full moon reproduces. */
    public function test_the_published_2017_line_is_reproduced(): void
    {
        $parts = BurmeseCalendar::forDate('2017-03-29');

        $this->assertSame(1378, $parts['year']['me']);
        $this->assertSame('tabaung', $parts['month']['key']);
        $this->assertSame('waxing', $parts['lunar']['half']);
        $this->assertSame(2, $parts['lunar']['day']);
    }

    /**
     * The year number turns with the sun in mid-April, and the day numbers are consecutive
     * within each half. The edges are the construction's own. The full moon is always
     * waxing 15, counted backward, so a short waxing half opens at 2 — the morning after
     * a new moon may skip its first day. The waning half counts forward and is capped at
     * 15: when it runs sixteen days the conjunction day repeats waning 15 (two days, one
     * invisible moon), and when it runs thirteen or fourteen days waning 15 never comes —
     * the half ends at the conjunction without reaching it. The printed almanac places
     * these boundaries a day apart from the computation in places; that difference is
     * data's business — a proclaimed row carries the printed line — not the walk's.
     */
    public function test_the_year_turns_with_the_sun_and_the_days_never_skip(): void
    {
        $this->assertSame(1387, BurmeseCalendar::forDate('2026-04-13')['year']['me']);
        $this->assertSame(1388, BurmeseCalendar::forDate('2026-04-14')['year']['me']);

        $cursor = Carbon::parse('2026-01-01');
        $previous = null;

        while ($cursor->lte(Carbon::parse('2026-12-31'))) {
            $lunar = BurmeseCalendar::forDate($cursor->format('Y-m-d'))['lunar'];

            $this->assertContains($lunar['half'], ['waxing', 'waning'], $cursor->format('Y-m-d'));
            $this->assertGreaterThanOrEqual(1, $lunar['day'], $cursor->format('Y-m-d'));
            $this->assertLessThanOrEqual(15, $lunar['day'], $cursor->format('Y-m-d'));

            if ($previous !== null && $lunar['lunation'] === $previous['lunation']) {
                if ($previous['half'] === 'waxing' && $previous['day'] === 15) {
                    $this->assertSame('waning', $lunar['half'], $cursor->format('Y-m-d'));
                    $this->assertSame(1, $lunar['day'], $cursor->format('Y-m-d'));
                } else {
                    $this->assertSame($previous['half'], $lunar['half'], $cursor->format('Y-m-d'));
                    // The day number moves by one — except a sixteen-day waning half,
                    // whose conjunction day repeats waning 15: two days, one invisible
                    // moon, and the full moon keeps its 15.
                    $this->assertSame(
                        $previous['day'] === 15 ? 15 : $previous['day'] + 1,
                        $lunar['day'],
                        $cursor->format('Y-m-d'),
                    );
                }
            } elseif ($previous !== null) {
                // A new lunation opens on the waxing head: 1, or 2 when the waxing half
                // is short enough to have lost its first day.
                $this->assertSame('waxing', $lunar['half'], $cursor->format('Y-m-d'));
                $this->assertContains($lunar['day'], [1, 2], $cursor->format('Y-m-d'));
            }

            $previous = $lunar;
            $cursor->addDay();
        }
    }

    /** Nadaw opens January and closes December of one Gregorian year; one slot must not swallow both. */
    public function test_a_gregorian_year_holds_a_lunar_month_twice(): void
    {
        $months = app(CalendarService::class)->year(2026)['months'];

        $this->assertCount(13, $months);
        $this->assertSame(2, count(array_filter($months, fn (array $m): bool => $m['key'] === 'nadaw')));
    }

    /** A lunar festival is offered only where the almanac can prove a full moon. */
    public function test_observances_are_offered_only_on_a_full_moon(): void
    {
        $derived = app(HolidayService::class)->derived('2026-01-01', '2026-12-31');

        $this->assertNotEmpty($derived);

        foreach ($derived as $date => $items) {
            $lunar = BurmeseCalendar::forDate($date)['lunar'];

            $this->assertSame('waxing', $lunar['half'], $date);
            $this->assertSame(15, $lunar['day'], $date);
        }
    }

    /**
     * The gazetted full moons of 2026's second half, which the computation proves on its
     * own: Waso (the lent opens), Thadingyut (it closes) and Tazaungmone all fall where
     * the country's own holiday list puts them — published anchors, not seeded data.
     */
    public function test_the_gazetted_second_half_of_2026_matches_the_computation(): void
    {
        $service = app(HolidayService::class);

        foreach ([
            '2026-07-29' => 'waso',
            '2026-10-26' => 'thadingyut',
            '2026-11-24' => 'tazaungmon',
        ] as $date => $month) {
            $day = $service->day($date);

            $this->assertSame($month, $day['month']['key'], $date);
            $this->assertSame('waxing', $day['lunar']['half'], $date);
            $this->assertSame(15, $day['lunar']['day'], $date);
        }
    }

    /**
     * Where the printed almanac and the computation differ, the printed line is stated as
     * data and wins. In early 2026 the printed almanac runs a day ahead of the computation
     * and a month name ahead of it: the gazetted Tabaung full moon is Monday 2 March, and
     * a state paper dates its notice တပေါင်းလပြည့်ကျော် ၁ ရက် for 3 March 2026, while the
     * computation places that full moon on the 3rd and calls the month Tabodwe. The
     * computation stays labelled `computed`; proclamations carry the published reading —
     * which is how the same seam moves the gazetted Kason full moon (30 April) as well.
     */
    public function test_the_printed_2026_line_is_stated_by_proclamation(): void
    {
        $service = app(HolidayService::class);

        $computed = $service->day('2026-03-02');

        $this->assertSame('tabodwe', $computed['month']['key']);
        $this->assertSame('computed', $computed['lunar']['source']);

        DayOverride::query()->create([
            'date' => '2026-03-02',
            'year' => 2026,
            'month_key' => 'tabaung',
            'half' => 'waxing',
            'lunar_day' => 15,
            'note' => 'Gazetted Tabaung full moon, 2026',
        ]);

        DayOverride::query()->create([
            'date' => '2026-03-03',
            'year' => 2026,
            'month_key' => 'tabaung',
            'half' => 'waning',
            'lunar_day' => 1,
            'note' => 'State paper dateline: ၁၃၈၇ ခုနှစ်၊ တပေါင်းလပြည့်ကျော် ၁ ရက်၊ အင်္ဂါနေ့ (၃-၃-၂၀၂၆)',
        ]);

        HolidayService::forget();

        $fullMoon = $service->day('2026-03-02');

        $this->assertSame('tabaung', $fullMoon['month']['key']);
        $this->assertSame('waxing', $fullMoon['lunar']['half']);
        $this->assertSame(15, $fullMoon['lunar']['day']);
        $this->assertSame('proclaimed', $fullMoon['lunar']['source']);
        $this->assertSame('Gazetted Tabaung full moon, 2026', $fullMoon['proclamation']['note']);

        $waning = $service->day('2026-03-03');

        $this->assertSame('tabaung', $waning['month']['key']);
        $this->assertSame('waning', $waning['lunar']['half']);
        $this->assertSame(1, $waning['lunar']['day']);
        $this->assertSame('proclaimed', $waning['lunar']['source']);
    }

    /** A proclaimed correction replaces the arithmetic for the fields it fills, and says so. */
    public function test_a_proclamation_outranks_the_computation(): void
    {
        DayOverride::query()->create([
            'date' => '2026-12-20',
            'year' => 2026,
            'month_key' => 'nadaw',
            'half' => 'waxing',
            'lunar_day' => 15,
            'note' => 'Board correction',
        ]);

        $day = app(HolidayService::class)->day('2026-12-20');

        $this->assertSame(15, $day['lunar']['day']);
        $this->assertSame('proclaimed', $day['lunar']['source']);
        $this->assertSame('Board correction', $day['proclamation']['note']);

        // A day the board said nothing about keeps its computed reading untouched.
        $plain = app(HolidayService::class)->day('2026-12-21');

        $this->assertSame('computed', $plain['lunar']['source']);
        $this->assertArrayNotHasKey('proclamation', $plain);
    }

    /** A stored row outranks the derived suggestion for the day it owns. */
    public function test_a_stored_row_quiets_the_computed_suggestion(): void
    {
        // October's grid holds the gazetted Thadingyut full moon (2026-10-26), and the
        // almanac offers its festival on its own — which is what a stored row must quiet.
        $fullMoon = app(CalendarService::class)->month(2026, 10, [
            'user_id' => null,
            'workspace_id' => null,
            'member_id' => null,
            'suite_apps' => [],
        ])['full_moons'][0];

        Holiday::query()->create([
            'date' => $fullMoon,
            'name' => 'Recorded observance',
            'kind' => Holiday::KIND_RELIGIOUS,
            'closed' => true,
        ]);

        $rows = app(HolidayService::class)->forRange($fullMoon, $fullMoon)[$fullMoon];

        $this->assertCount(1, $rows, 'A stored row replaces the suggestion the almanac offered.');
        $this->assertSame('Recorded observance', $rows[0]['title']);
    }

    /** The filter row is built from what the viewer may read, never from the whole list. */
    public function test_the_filter_row_shows_only_what_the_viewer_may_read(): void
    {
        $guest = array_keys(ActivityFeed::apps(null));

        $this->assertContains('delivery', $guest);
        $this->assertNotContains('crm', $guest, 'A guest holds no seat, so no suite chip.');
        $this->assertNotContains('workflow', $guest, 'A workspace-only app is not offered without a seat.');

        $nobody = array_keys(ActivityFeed::apps(['user_id' => 1, 'workspace_id' => null, 'member_id' => null, 'suite_apps' => []]));

        $this->assertContains('delivery', $nobody);
        $this->assertNotContains('crm', $nobody);
    }

    /** A tenant row follows its app's read floor, and a seat without it sees nothing of it. */
    public function test_a_suite_row_follows_its_app_gate(): void
    {
        [$workspace, $owner, $member] = $this->workspace();

        Activity::query()->create([
            'workspace_id' => $workspace->id,
            'kind' => Activity::KIND_TASK,
            'title' => 'Follow up with the shop',
            'assigned_member_id' => $member->id,
            'due_at' => '2026-12-20 09:00:00',
            'created_by' => $owner->id,
        ]);

        $feed = app(ActivityFeed::class);
        $viewer = [
            'user_id' => $owner->id,
            'workspace_id' => $workspace->id,
            'member_id' => (string) $member->id,
        ];

        $readable = $feed->between('2026-12-19', '2026-12-21', $viewer + ['suite_apps' => ['crm']]);
        $this->assertCount(1, $readable['items']);
        $this->assertSame('2026-12-20', $readable['items'][0]['date']);
        $this->assertSame('Follow up with the shop', $readable['items'][0]['title']);

        $blind = $feed->between('2026-12-19', '2026-12-21', $viewer + ['suite_apps' => []]);
        $this->assertSame([], $blind['items'], 'A seat that cannot open CRM must not read its rows.');
        $this->assertSame([], $blind['skipped']);
    }

    /** A wall clock without an offset is Yangon's, and the day it lands on is Yangon's too. */
    public function test_a_bare_wall_clock_lands_on_the_yangon_day(): void
    {
        $token = $this->token();

        $response = $this->postJson('/api/v1/calendar/events', [
            'title' => 'Morning check',
            'starts_at' => '2026-12-21 04:00:00',
        ], $this->bearer($token));

        $response->assertCreated();
        $event = $response->json('data.event');
        $this->assertSame('2026-12-21', $event['date']);
        $this->assertStringContainsString('+06:30', $event['starts_at']);
        // 04:00 Yangon is 21:30 the previous evening on the storage clock; the day must not follow it.
        $this->assertSame('2026-12-20 21:30:00', CalendarEvent::findOrFail($event['id'])->starts_at->format('Y-m-d H:i:s'));

        $day = $this->getJson('/api/v1/calendar/day/2026-12-21', $this->bearer($token));
        $day->assertOk()->assertJsonCount(1, 'data.events');

        $eve = $this->getJson('/api/v1/calendar/day/2026-12-20', $this->bearer($token));
        $eve->assertOk()->assertJsonCount(0, 'data.events');
    }

    /** A repeating entry runs through its until day, and the until day itself still happens. */
    public function test_a_repeating_entry_runs_through_its_until_day(): void
    {
        $token = $this->token();

        $this->postJson('/api/v1/calendar/events', [
            'title' => 'Morning standup',
            'starts_at' => '2026-12-22 08:00:00',
            'recurrence' => 'daily',
            'recurrence_until' => '2026-12-25',
            'kind' => 'shift',
        ], $this->bearer($token))->assertCreated();

        $agenda = $this->getJson('/api/v1/calendar/agenda?from=2026-12-20&to=2026-12-28&include_past=1', $this->bearer($token));
        $agenda->assertOk();

        $days = collect($agenda->json('data.days'))
            ->flatMap(fn (array $items) => $items)
            ->filter(fn (array $item): bool => $item['source'] === 'calendar');

        $this->assertSame(['2026-12-22', '2026-12-23', '2026-12-24', '2026-12-25'], $days->pluck('date')->all());
    }

    /** A personal entry belongs to its author; a workspace entry to its seats, from inside it. */
    public function test_an_entry_is_private_to_its_author_and_its_seat(): void
    {
        [$workspace, $owner, $member] = $this->workspace();
        $outsider = User::factory()->create();
        $outsiderToken = $this->token($outsider);
        $ownerToken = $this->token($owner);

        $personal = $this->postJson('/api/v1/calendar/events', [
            'title' => 'Dentist',
            'starts_at' => '2026-12-22 14:00:00',
        ], $this->bearer($ownerToken))->assertCreated()->json('data.event');

        $workspaceEntry = $this->postJson('/api/v1/calendar/events', [
            'title' => 'Staff meeting',
            'starts_at' => '2026-12-22 15:00:00',
        ], $this->bearer($ownerToken, $workspace->id))->assertCreated()->json('data.event');

        // The outsider reads and writes nothing of the author's own entry.
        $this->fresh();
        $this->getJson('/api/v1/calendar/events?from=2026-12-20&to=2026-12-24', $this->bearer($outsiderToken))
            ->assertOk()
            ->assertJsonCount(0, 'data.events');

        $this->fresh();
        $this->patchJson('/api/v1/calendar/events/'.$personal['id'], ['title' => 'Mine now'], $this->bearer($outsiderToken))
            ->assertForbidden();

        // The seat holder reads both; the outsider without a seat reads neither.
        $this->fresh();
        $this->getJson('/api/v1/calendar/events?from=2026-12-20&to=2026-12-24', $this->bearer($ownerToken, $workspace->id))
            ->assertOk()
            ->assertJsonCount(2, 'data.events');

        // A workspace id in the payload is honoured only when the caller holds a seat in
        // it: without the seat, the entry stays personal no matter what the body said.
        $this->fresh();
        $this->postJson('/api/v1/calendar/events', [
            'title' => 'Trying on another tenant',
            'starts_at' => '2026-12-22 16:00:00',
            'workspace_id' => 999999,
        ], $this->bearer($ownerToken))->assertCreated();
        $this->assertSame(null, CalendarEvent::query()->where('title', 'Trying on another tenant')->first()->workspace_id);
        $this->assertSame($workspace->id, CalendarEvent::findOrFail($workspaceEntry['id'])->workspace_id);
    }

    /** Closing is stamped, deleting is quiet, and the guest wall stands. */
    public function test_closing_and_withdrawing_an_entry(): void
    {
        $token = $this->token();
        $headers = $this->bearer($token);

        $event = $this->postJson('/api/v1/calendar/events', [
            'title' => 'Return the borrowed ladder',
            'starts_at' => '2026-12-22 10:00:00',
        ], $headers)->assertCreated()->json('data.event');

        $this->postJson('/api/v1/calendar/events/'.$event['id'].'/complete', [], $headers)
            ->assertOk()
            ->assertJsonPath('data.event.status', 'done');

        $this->assertNotNull(CalendarEvent::findOrFail($event['id'])->completed_at);

        $this->deleteJson('/api/v1/calendar/events/'.$event['id'], [], $headers)->assertOk();
        $this->assertSoftDeleted('calendar_events', ['id' => $event['id']]);

        $this->fresh();
        $this->postJson('/api/v1/calendar/events', ['title' => 'x', 'starts_at' => '2026-12-22 10:00:00'])->assertUnauthorized();
        $this->getJson('/api/v1/calendar/events')->assertUnauthorized();
    }

    /** The almanac reads with no account at all, and the year bounds are the almanac's bounds. */
    public function test_a_guest_reads_the_almanac_but_nobody_s_entries(): void
    {
        $day = $this->getJson('/api/v1/calendar/day/2026-12-18');

        $day->assertOk();
        $this->assertSame('nadaw', $day->json('data.almanac.month.key'));
        $this->assertSame([], $day->json('data.events'));

        $year = $this->getJson('/api/v1/calendar/year/2026');
        $year->assertOk()->assertJsonPath('data.me_year', 1388);

        $this->getJson('/api/v1/calendar/year/1899')->assertNotFound();
        $this->getJson('/api/v1/calendar/year/2101')->assertNotFound();
        $this->getJson('/api/v1/calendar/day/2026-02-30')->assertUnprocessable();
    }

    /** The holiday register is read by anyone and written only by an operator. */
    public function test_the_holiday_register_is_public_to_read_and_operator_to_write(): void
    {
        $this->getJson('/api/v1/calendar/holidays?year=2026')->assertOk();

        $this->postJson('/api/v1/calendar/holidays', [
            'date' => '2026-12-25',
            'name' => 'Christmas Day',
        ], $this->bearer($this->token()))->assertForbidden();

        $this->fresh();
        $this->postJson('/api/v1/calendar/holidays', ['date' => '2026-13-01', 'name' => 'No such month'])
            ->assertUnauthorized();
    }

    // ---------------------------------------------------------------- helpers

    /**
     * @return array{0: SuiteWorkspace, 1: User, 2: SuiteMember}
     */
    private function workspace(): array
    {
        $owner = User::factory()->create([
            'phone' => '0977000'.random_int(10000, 99999),
            'username' => 'calendar-'.uniqid(),
        ]);

        $workspace = SuiteWorkspace::query()->create([
            'name' => 'Calendar Town',
            'slug' => 'calendar-town-'.uniqid(),
            'category' => 'retail',
            'owner_id' => $owner->id,
            'currency' => 'ATT',
        ]);

        $member = SuiteMember::query()->create([
            'workspace_id' => $workspace->id,
            'user_id' => $owner->id,
            'role' => SuiteMember::ROLE_OWNER,
            'status' => SuiteMember::STATUS_ACTIVE,
            'joined_at' => now(),
        ]);

        return [$workspace->fresh(), $owner->fresh(), $member];
    }

    private function token(?User $user = null): string
    {
        return ($user ?? User::factory()->create())->createToken('test', ['mobile'])->plainTextToken;
    }

    /**
     * A simulated request reuses the application instance, so the guards — and the seat —
     * of the previous request are still in them. Every change of identity calls this, so a
     * test cannot pass only because somebody else's authentication leaked into it.
     */
    private function fresh(): void
    {
        $this->app['auth']->forgetGuards();
        $this->app->forgetInstance(SuiteContext::class);
    }

    /**
     * @return array<string, string>
     */
    private function bearer(string $token, ?int $workspace = null): array
    {
        return array_filter([
            'Authorization' => 'Bearer '.$token,
            'X-Atutu-Workspace' => $workspace !== null ? (string) $workspace : null,
        ]);
    }
}
