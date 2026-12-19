<?php

namespace Tests\Feature\Expo;

use App\Modules\Expo\Models\ExpoAnnouncement;
use App\Modules\Expo\Models\ExpoBooth;
use App\Modules\Expo\Models\ExpoEvent;
use App\Modules\Expo\Models\ExpoExhibitor;
use App\Modules\Expo\Models\ExpoHall;
use App\Modules\Expo\Models\ExpoStaff;
use App\Modules\Expo\Models\ExpoVisit;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The organiser's desk, tested as the floor uses it.
 *
 * Every one of these routes moves something a fair is run on — a stand from free to taken, a
 * notice onto every visitor screen, a scan onto the live board — and the desk is reachable by
 * whoever the organiser named, not by whoever happens to be signed in. So the assertions here
 * are about who may write and about the venue clock: the application runs on UTC, and a board
 * that counts a Yangon evening against a UTC hour tells the hall crew a lie about their own day.
 */
class ExpoDeskTest extends TestCase
{
    use RefreshDatabase;

    private ExpoEvent $event;

    private ExpoHall $hall;

    private ExpoBooth $booth;

    protected function setUp(): void
    {
        parent::setUp();

        $this->event = ExpoEvent::create([
            'slug' => 'desk-fair',
            'name' => 'Desk Fair',
            'venue_name' => 'People’s Square',
            'city' => 'Naypyidaw',
            'starts_at' => '2026-12-16 09:00:00',
            'ends_at' => '2026-12-20 18:00:00',
            'daily_open_time' => '09:00',
            'daily_close_time' => '18:00',
            'timezone' => 'Asia/Yangon',
            'theme_color' => '#C8102E',
            'status' => ExpoEvent::STATUS_PUBLISHED,
            'published_at' => '2026-12-01 09:00:00',
        ]);

        $this->hall = ExpoHall::create([
            'expo_event_id' => $this->event->id,
            'code' => 'CG',
            'name' => 'Consumer goods',
            'position' => 1,
            'color' => '#C8102E',
            'is_active' => true,
        ]);

        $this->booth = ExpoBooth::create([
            'expo_event_id' => $this->event->id,
            'expo_hall_id' => $this->hall->id,
            'code' => 'CG-05',
            'kind' => 'standard',
            'status' => ExpoBooth::STATUS_AVAILABLE,
            'pos_x' => 10,
            'pos_y' => 20,
            'pos_w' => 140,
            'pos_h' => 90,
            'is_active' => true,
        ]);
    }

    public function test_an_outsider_cannot_reach_the_desk(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/expo/desk')->assertOk()->assertJsonPath('data', []);
        $this->getJson('/api/v1/expo/desk/desk-fair/pulse')->assertForbidden();
        $this->getJson('/api/v1/expo/desk/desk-fair/floor')->assertForbidden();
        $this->postJson('/api/v1/expo/desk/desk-fair/announcements', [
            'title' => 'Anything', 'body' => 'Anything at all',
        ])->assertForbidden();
    }

    public function test_a_scanner_counts_a_stand_but_cannot_publish_or_move_one(): void
    {
        $scanner = User::factory()->create();
        $this->staff($scanner, ExpoStaff::ROLE_SCANNER);
        Sanctum::actingAs($scanner);

        $this->postJson('/api/v1/expo/desk/desk-fair/gate', ['booth_code' => 'CG-05'])
            ->assertAccepted()
            ->assertJsonPath('data.booth', 'CG-05');

        $this->patchJson('/api/v1/expo/desk/desk-fair/booths/'.$this->booth->id, ['status' => 'occupied'])
            ->assertForbidden();

        $this->postJson('/api/v1/expo/desk/desk-fair/announcements', [
            'title' => 'Not theirs to post', 'body' => 'Blocked by role.',
        ])->assertForbidden();
    }

    public function test_the_organiser_sees_their_fair_as_an_owner(): void
    {
        $organiser = User::factory()->create();
        $this->event->forceFill(['organizer_user_id' => $organiser->id])->save();
        Sanctum::actingAs($organiser);

        $this->getJson('/api/v1/expo/desk')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.slug', 'desk-fair')
            ->assertJsonPath('data.0.role', ExpoStaff::ROLE_OWNER);
    }

    /**
     * `manageable()` lets a platform admin act on any fair, so the list has to show it too —
     * otherwise the desk opens on an empty screen the admin can legitimately work on.
     */
    public function test_an_admin_sees_a_fair_they_were_never_added_to(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->getJson('/api/v1/expo/desk')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.role', ExpoStaff::ROLE_OWNER);
    }

    public function test_a_inactive_staff_row_no_longer_opens_the_desk(): void
    {
        $left = User::factory()->create();
        ExpoStaff::create([
            'expo_event_id' => $this->event->id,
            'user_id' => $left->id,
            'role' => ExpoStaff::ROLE_MANAGER,
            'is_active' => false,
        ]);
        Sanctum::actingAs($left);

        $this->getJson('/api/v1/expo/desk/desk-fair/floor')->assertForbidden();
    }

    public function test_the_staff_note_never_reaches_the_visitor_payload(): void
    {
        $this->booth->forceFill(['staff_note' => 'Only 3 kW available at this stand.'])->save();
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->getJson('/api/v1/expo/desk/desk-fair/floor')
            ->assertOk()
            ->assertJsonPath('data.halls.0.booths.0.staff_note', 'Only 3 kW available at this stand.');

        $public = $this->getJson('/api/v1/expo/desk-fair')->assertOk()->json('data');

        $this->assertArrayNotHasKey('staff_note', $public['halls'][0]['booths'][0]);
        $this->assertStringNotContainsString('3 kW', json_encode($public));
    }

    public function test_a_stand_moves_and_rejects_a_status_that_does_not_exist(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->patchJson('/api/v1/expo/desk/desk-fair/booths/'.$this->booth->id, ['status' => 'sold'])
            ->assertStatus(422);

        $this->patchJson('/api/v1/expo/desk/desk-fair/booths/'.$this->booth->id, [
            'status' => ExpoBooth::STATUS_OCCUPIED,
            'staff_note' => 'Crew on site since 08:40.',
        ])->assertOk()->assertJsonPath('data.status', ExpoBooth::STATUS_OCCUPIED);

        $this->booth->refresh();
        $this->assertSame(ExpoBooth::STATUS_OCCUPIED, $this->booth->status);
        $this->assertSame('Crew on site since 08:40.', $this->booth->staff_note);
    }

    /** A booth from another fair must not be movable through this fair's URL. */
    public function test_a_booth_outside_the_fair_is_not_reachable(): void
    {
        $other = ExpoEvent::create([
            'slug' => 'other-fair',
            'name' => 'Other Fair',
            'venue_name' => 'Another Square',
            'starts_at' => '2026-12-16 09:00:00',
            'ends_at' => '2026-12-16 18:00:00',
            'timezone' => 'Asia/Yangon',
            'status' => ExpoEvent::STATUS_PUBLISHED,
            'published_at' => '2026-12-01 09:00:00',
        ]);

        $foreignHall = ExpoHall::create([
            'expo_event_id' => $other->id,
            'code' => 'OF',
            'name' => 'Other hall',
            'position' => 1,
            'is_active' => true,
        ]);

        $foreign = ExpoBooth::create([
            'expo_event_id' => $other->id,
            'expo_hall_id' => $foreignHall->id,
            'code' => 'OF-01',
            'status' => ExpoBooth::STATUS_AVAILABLE,
            'is_active' => true,
        ]);

        Sanctum::actingAs(User::factory()->admin()->create());

        $this->patchJson('/api/v1/expo/desk/desk-fair/booths/'.$foreign->id, ['status' => 'occupied'])
            ->assertNotFound();
    }

    public function test_a_notice_lands_on_the_venues_own_clock(): void
    {
        // 03:00 UTC is 09:30 in Yangon. Stored as UTC it would sit ahead of the visibility
        // check, which compares against venue wall time, and the notice would not appear.
        $this->travelTo('2026-12-18 03:00:00');
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->postJson('/api/v1/expo/desk/desk-fair/announcements', [
            'title' => 'Gate C opens at 08:30',
            'title_myanmar' => 'တံခါး C ကို ၀၈:၃၀ နာရီတွင် ဖွင့်မည်',
            'body' => 'Please have your stands ready half an hour before doors.',
            'kind' => ExpoAnnouncement::KIND_SCHEDULE,
            'is_pinned' => true,
        ])->assertCreated();

        $note = ExpoAnnouncement::query()->latest('id')->firstOrFail();
        $this->assertSame('2026-12-18 09:30:00', $note->published_at->format('Y-m-d H:i:s'));
        $this->assertTrue($note->is_pinned);

        $this->getJson('/api/v1/expo/desk-fair')
            ->assertOk()
            ->assertJsonPath('data.announcements.0.title', 'Gate C opens at 08:30');
    }

    public function test_a_draft_notice_stays_off_the_visitor_page(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->postJson('/api/v1/expo/desk/desk-fair/announcements', [
            'title' => 'Not yet',
            'body' => 'Held back until the committee signs it off.',
            'publish' => false,
        ])->assertCreated();

        $this->assertNull(ExpoAnnouncement::query()->latest('id')->firstOrFail()->published_at);
        $this->assertSame([], $this->getJson('/api/v1/expo/desk-fair')->assertOk()->json('data.announcements'));
    }

    public function test_a_gate_scan_is_counted_in_the_venue_hour(): void
    {
        $this->travelTo('2026-12-18 04:15:00'); // 10:45 in Yangon.
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->postJson('/api/v1/expo/desk/desk-fair/gate', ['booth_code' => 'CG-05'])
            ->assertAccepted();

        $visit = ExpoVisit::query()->firstOrFail();
        $this->assertSame('2026-12-18', $visit->visit_date->format('Y-m-d'));
        $this->assertSame(10, $visit->visit_hour);
        $this->assertSame($this->booth->id, $visit->expo_booth_id);
        $this->assertSame(ExpoVisit::TARGET_BOOTH, $visit->target_kind);

        $this->getJson('/api/v1/expo/desk/desk-fair/pulse')
            ->assertOk()
            ->assertJsonPath('data.date', '2026-12-18')
            ->assertJsonPath('data.visitors', 1)
            ->assertJsonPath('data.entries.qr', 1)
            ->assertJsonPath('data.hours.1.hour', 10);
    }

    public function test_an_unknown_booth_code_is_refused_without_counting_a_visit(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->postJson('/api/v1/expo/desk/desk-fair/gate', ['booth_code' => 'ZZ-99'])
            ->assertNotFound();

        $this->assertSame(0, ExpoVisit::query()->count());
    }

    /**
     * Before the doors open there is no "so far today" to cut the board at, and an empty chart
     * reads as a broken desk. The crew arriving at seven wants to see the day they are setting up.
     */
    public function test_the_board_shows_the_whole_doors_window_before_opening(): void
    {
        $this->travelTo('2026-12-18 00:30:00'); // 07:00 in Yangon.

        $pulse = $this->withActingAdmin()
            ->getJson('/api/v1/expo/desk/desk-fair/pulse')
            ->assertOk()
            ->json('data');

        $hours = array_column($pulse['hours'], 'hour');
        $this->assertSame(range(9, 18), $hours);
        $this->assertSame('2026-12-18', $pulse['date']);
    }

    public function test_a_load_in_scan_before_doors_still_reaches_the_board(): void
    {
        $this->travelTo('2026-12-17 23:40:00'); // 06:10 in Yangon, before the doors.
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->postJson('/api/v1/expo/desk/desk-fair/gate', ['booth_code' => 'CG-05'])->assertAccepted();

        $pulse = $this->getJson('/api/v1/expo/desk/desk-fair/pulse')->assertOk()->json('data');
        $hours = array_column($pulse['hours'], 'hour');

        $this->assertContains(6, $hours);
        $this->assertSame($pulse['visitors'], 1);
    }

    public function test_the_floor_is_reported_by_status_so_a_manager_sees_what_is_left(): void
    {
        $this->booth->forceFill(['status' => ExpoBooth::STATUS_RESERVED])->save();
        ExpoBooth::create([
            'expo_event_id' => $this->event->id,
            'expo_hall_id' => $this->hall->id,
            'code' => 'CG-06',
            'status' => ExpoBooth::STATUS_OCCUPIED,
            'is_active' => true,
        ]);
        ExpoBooth::create([
            'expo_event_id' => $this->event->id,
            'expo_hall_id' => $this->hall->id,
            'code' => 'CG-07',
            'status' => ExpoBooth::STATUS_CLOSED,
            'is_active' => false,
        ]);

        $floor = $this->withActingAdmin()
            ->getJson('/api/v1/expo/desk/desk-fair/pulse')
            ->assertOk()
            ->json('data.floor');

        $this->assertSame(2, $floor['total']);

        $byStatus = $floor['by_status'];
        ksort($byStatus);
        $this->assertSame(
            [ExpoBooth::STATUS_OCCUPIED => 1, ExpoBooth::STATUS_RESERVED => 1],
            $byStatus,
        );
        $this->assertSame(50, $floor['filled_pct']);
    }

    public function test_an_exhibitor_list_shows_who_holds_which_stand(): void
    {
        $exhibitor = ExpoExhibitor::create([
            'expo_event_id' => $this->event->id,
            'name' => 'Shan Tea House',
            'sector' => 'food',
            'status' => ExpoExhibitor::STATUS_PUBLISHED,
            'published_at' => '2026-12-01 09:00:00',
        ]);

        $this->booth->forceFill(['expo_exhibitor_id' => $exhibitor->id])->save();

        $this->withActingAdmin()
            ->getJson('/api/v1/expo/desk/desk-fair/floor')
            ->assertOk()
            ->assertJsonPath('data.halls.0.booths.0.label', 'Shan Tea House')
            ->assertJsonPath('data.halls.0.booths.0.code', 'CG-05');
    }

    public function test_a_draft_fair_and_a_bad_beacon_stay_off_the_public_floor(): void
    {
        $this->event->forceFill(['status' => ExpoEvent::STATUS_DRAFT, 'published_at' => null])->save();

        $this->getJson('/api/v1/expo/desk-fair')->assertNotFound();
        $this->getJson('/api/v1/expo')->assertOk()->assertJsonCount(0, 'data');
        $this->postJson('/api/v1/expo/desk-fair/visit', ['visitor_token' => 'abcdefgh1234'])->assertNotFound();
        $this->assertSame(0, ExpoVisit::query()->count());

        $this->event->forceFill(['status' => ExpoEvent::STATUS_PUBLISHED, 'published_at' => '2026-12-01 09:00:00'])->save();

        $this->postJson('/api/v1/expo/desk-fair/visit', [
            'target_kind' => 'teleport',
            'visitor_token' => 'BAD TOKEN!',
        ])->assertUnprocessable();
        $this->getJson('/api/v1/expo/desk-fair/search?q=')->assertUnprocessable();
        $this->assertSame(0, ExpoVisit::query()->count());

        $this->postJson('/api/v1/expo/desk-fair/visit', [
            'target_kind' => ExpoVisit::TARGET_BOOTH,
            'booth_id' => $this->booth->id,
            'visitor_token' => 'abcdefgh1234',
        ])->assertAccepted()->assertJsonPath('data.counted', true);

        $visit = ExpoVisit::query()->sole();
        $this->assertSame($this->booth->id, $visit->expo_booth_id);
        $this->assertSame($this->hall->id, $visit->expo_hall_id);
    }

    private function staff(User $user, string $role): ExpoStaff
    {
        return ExpoStaff::create([
            'expo_event_id' => $this->event->id,
            'user_id' => $user->id,
            'role' => $role,
            'is_active' => true,
        ]);
    }

    private function withActingAdmin(): static
    {
        Sanctum::actingAs(User::factory()->admin()->create());

        return $this;
    }
}
