<?php

namespace Tests\Feature;

use App\Modules\Attendance\Models\AttendanceRecord;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AttendanceTest extends TestCase
{
    use RefreshDatabase;

    public function test_check_in_and_check_out_complete_a_work_day(): void
    {
        $staff = User::factory()->create();
        Sanctum::actingAs($staff);

        $this->getJson('/api/attendance/today')
            ->assertOk()
            ->assertJsonPath('record', null);

        $checkedIn = $this->postJson('/api/attendance/check-in', ['note' => 'Morning shift'])
            ->assertStatus(201)
            ->assertJsonPath('record.check_in_at', fn ($value) => $value !== null)
            ->assertJsonPath('record.check_out_at', null)
            ->assertJsonPath('record.note', 'Morning shift')
            ->assertJsonPath('record.work_date', now()->toDateString());

        $this->postJson('/api/attendance/check-in')
            ->assertStatus(409)
            ->assertJsonPath('message', 'Already checked in today.');

        $this->postJson('/api/attendance/check-out')
            ->assertOk()
            ->assertJsonPath('record.check_out_at', fn ($value) => $value !== null)
            ->assertJsonPath('record.minutes', fn ($value) => is_int($value));

        $this->postJson('/api/attendance/check-out')
            ->assertStatus(409)
            ->assertJsonPath('message', 'Already checked out today.');

        $this->getJson('/api/attendance/today')
            ->assertOk()
            ->assertJsonPath('record.id', $checkedIn->json('record.id'));
    }

    public function test_checkout_without_check_in_is_refused(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/attendance/check-out')
            ->assertStatus(409)
            ->assertJsonPath('message', 'Check in first.');
    }

    public function test_history_returns_records_with_a_summary(): void
    {
        $staff = User::factory()->create();
        Sanctum::actingAs($staff);

        $this->postJson('/api/attendance/check-in')->assertStatus(201);
        $this->postJson('/api/attendance/check-out')->assertOk();

        $today = now()->toDateString();
        $this->getJson("/api/attendance/history?from={$today}&to={$today}")
            ->assertOk()
            ->assertJsonCount(1, 'records')
            ->assertJsonPath('records.0.work_date', $today)
            ->assertJsonPath('summary.days_present', 1)
            ->assertJsonPath('summary.days_checked_out', 1);

        $this->getJson('/api/attendance/history?from=2030-01-02&to=2030-01-01')
            ->assertStatus(422);
    }

    public function test_team_day_sheet_is_admin_only(): void
    {
        $staff = User::factory()->create();
        Sanctum::actingAs($staff);
        $this->postJson('/api/attendance/check-in')->assertStatus(201);

        $this->getJson('/api/attendance/team')->assertStatus(403);

        Sanctum::actingAs(User::factory()->admin()->create());
        $this->getJson('/api/attendance/team')
            ->assertOk()
            ->assertJsonPath('date', now()->toDateString())
            ->assertJsonCount(1, 'records')
            ->assertJsonPath('records.0.user.id', $staff->id);
    }

    public function test_notes_are_bounded_and_history_ranges_are_capped(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/attendance/check-in', [
            'note' => str_repeat('a', 201),
        ])->assertStatus(422);

        $this->postJson('/api/attendance/check-in')->assertStatus(201);

        $from = now()->subDays(367)->toDateString();
        $to = now()->toDateString();

        $this->getJson("/api/attendance/history?from={$from}&to={$to}")
            ->assertStatus(422)
            ->assertJsonPath('message', 'Range too long.');
    }

    public function test_history_keeps_to_the_member_and_sums_only_their_days(): void
    {
        Carbon::setTestNow('2026-12-02 08:00:00');

        try {
            $member = User::factory()->create();
            $other = User::factory()->create();

            AttendanceRecord::query()->create([
                'user_id' => $member->id,
                'work_date' => '2026-12-01',
                'check_in_at' => '2026-12-01 08:00:00',
                'check_out_at' => '2026-12-01 16:30:00',
                'note' => 'Long day',
            ]);

            AttendanceRecord::query()->create([
                'user_id' => $member->id,
                'work_date' => '2026-12-02',
                'check_in_at' => '2026-12-02 08:00:00',
                'check_out_at' => null,
            ]);

            AttendanceRecord::query()->create([
                'user_id' => $other->id,
                'work_date' => '2026-12-01',
                'check_in_at' => '2026-12-01 09:00:00',
                'check_out_at' => '2026-12-01 17:00:00',
            ]);

            Sanctum::actingAs($member);

            $this->getJson('/api/attendance/history?from=2026-12-01&to=2026-12-02')
                ->assertOk()
                ->assertJsonCount(2, 'records')
                ->assertJsonPath('records.0.work_date', '2026-12-02')
                ->assertJsonPath('records.1.work_date', '2026-12-01')
                ->assertJsonPath('summary.days_present', 2)
                ->assertJsonPath('summary.days_checked_out', 1)
                ->assertJsonPath('summary.total_minutes', 510)
                ->assertJsonPath('records.1.minutes', 510);

            $this->getJson('/api/attendance/today')
                ->assertOk()
                ->assertJsonPath('record.work_date', '2026-12-02')
                ->assertJsonPath('record.check_in_at', fn ($value) => $value !== null)
                ->assertJsonPath('record.check_out_at', null);

            Sanctum::actingAs(User::factory()->admin()->create());
            $this->getJson('/api/attendance/team?date=2026-12-01')
                ->assertOk()
                ->assertJsonPath('date', '2026-12-01')
                ->assertJsonCount(2, 'records')
                ->assertJsonPath('records.0.user.id', $member->id)
                ->assertJsonPath('records.1.user.id', $other->id);
        } finally {
            Carbon::setTestNow();
        }
    }
}
