<?php

namespace Tests\Feature;

use App\Modules\Authorization\Services\PermissionService;
use App\Modules\Organization\Models\EmployeeProfile;
use App\Modules\People\Models\LeaveRequest;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SuitePeopleTest extends TestCase
{
    use RefreshDatabase;

    public function test_employee_attendance_and_leave_workflows_are_private_and_audited(): void
    {
        [$workspace, $owner, $ownerSeat] = $this->workspace('one');
        $worker = User::factory()->create();
        $seat = $this->seat($workspace, $worker, 'viewer');
        $other = User::factory()->create();
        $otherSeat = $this->seat($workspace, $other, 'viewer');
        Sanctum::actingAs($owner);

        $this->postJson('/api/v1/suite/people/employees', ['member_id' => $seat->id, 'employee_code' => 'E1', 'employment_type' => 'full_time'])
            ->assertCreated()->assertJsonPath('data.employee.user_id', $worker->id);
        $this->postJson('/api/v1/suite/people/employees', ['member_id' => $otherSeat->id, 'employment_type' => 'contract'])->assertCreated();
        $this->postJson('/api/v1/suite/people/employees', ['member_id' => $ownerSeat->id, 'employment_type' => 'full_time'])->assertCreated();
        $type = $this->postJson('/api/v1/suite/people/leave-types', ['name' => 'Annual', 'paid' => true])->assertCreated()->json('data.type.id');

        Sanctum::actingAs($worker);
        $this->getJson('/api/v1/suite/people/employees')->assertForbidden();
        $this->postJson('/api/v1/suite/people/leave-types', ['name' => 'Secret', 'paid' => true])->assertForbidden();
        $this->postJson('/api/v1/suite/people/attendance/check-in')->assertCreated();
        $this->postJson('/api/v1/suite/people/attendance/check-in')->assertUnprocessable();
        $this->postJson('/api/v1/suite/people/attendance/check-out')->assertOk();
        $this->postJson('/api/v1/suite/people/attendance/check-out')->assertUnprocessable();
        $leave = $this->postJson('/api/v1/suite/people/leave', [
            'leave_type_id' => $type, 'from_date' => '2027-02-01', 'to_date' => '2027-02-02', 'reason' => 'private reason',
        ])->assertCreated()->json('data.request.id');
        $this->assertNotSame('private reason', DB::connection('business')->table('hr_leave_requests')->where('id', $leave)->value('reason'));
        $this->postJson('/api/v1/suite/people/leave', [
            'leave_type_id' => $type, 'from_date' => '2027-02-02', 'to_date' => '2027-02-03',
        ])->assertUnprocessable();
        $this->postJson('/api/v1/suite/people/leave/'.$leave.'/review', ['status' => 'approved'])->assertForbidden();
        $response = $this->getJson('/api/v1/suite/people/leave')->assertOk()->assertJsonCount(1, 'data.requests');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));

        Sanctum::actingAs($other);
        $this->getJson('/api/v1/suite/people/leave')->assertOk()->assertJsonCount(0, 'data.requests');
        $this->getJson('/api/v1/suite/people/attendance')->assertOk()->assertJsonCount(0, 'data.records');

        Sanctum::actingAs($owner);
        $this->postJson('/api/v1/suite/people/leave/'.$leave.'/review', ['status' => 'approved'])->assertOk()->assertJsonPath('data.request.status', 'approved');
        $this->postJson('/api/v1/suite/people/leave/'.$leave.'/review', ['status' => 'rejected'])->assertUnprocessable();
        $own = $this->postJson('/api/v1/suite/people/leave', [
            'leave_type_id' => $type, 'from_date' => '2027-03-01', 'to_date' => '2027-03-01',
        ])->assertCreated()->json('data.request.id');
        $this->postJson('/api/v1/suite/people/leave/'.$own.'/review', ['status' => 'approved'])->assertForbidden();
        $this->assertDatabaseHas('audit_logs', ['action' => 'people.leave.reviewed', 'subject_id' => $leave]);
    }

    public function test_workspace_boundaries_and_people_role_floor_are_enforced(): void
    {
        [$a, $ownerA] = $this->workspace('a');
        [$b, $ownerB, $seatB] = $this->workspace('b');
        $viewer = User::factory()->create();
        $seatA = $this->seat($a, $viewer, 'viewer');
        $profileB = EmployeeProfile::query()->create(['workspace_id' => $b->id, 'user_id' => $ownerB->id, 'employment_type' => 'full_time', 'status' => 'active']);
        Sanctum::actingAs($ownerB);
        $foreignType = $this->withHeader('X-Atutu-Workspace', (string) $b->id)->postJson('/api/v1/suite/people/leave-types', ['name' => 'Foreign', 'paid' => false])->assertCreated()->json('data.type.id');

        Sanctum::actingAs($ownerA);
        $this->withHeader('X-Atutu-Workspace', (string) $a->id)->postJson('/api/v1/suite/people/employees', [
            'member_id' => $seatB->id, 'employment_type' => 'full_time', 'workspace_id' => $b->id,
        ])->assertUnprocessable();
        $this->patchJson('/api/v1/suite/people/employees/'.$profileB->id, ['status' => 'offboarded'])->assertNotFound();
        $this->postJson('/api/v1/suite/people/employees', ['member_id' => $seatA->id, 'employment_type' => 'full_time', 'workspace_id' => $b->id])->assertCreated();
        $this->assertDatabaseHas('employee_profiles', ['workspace_id' => $a->id, 'user_id' => $viewer->id], 'business');

        Sanctum::actingAs($viewer);
        $this->postJson('/api/v1/suite/people/leave', ['leave_type_id' => $foreignType, 'from_date' => '2027-01-01', 'to_date' => '2027-01-01'])->assertUnprocessable();
        $this->withHeader('X-Atutu-Workspace', (string) $b->id)->getJson('/api/v1/suite/people')->assertForbidden();
    }

    public function test_granular_denials_and_app_role_overrides_limit_hr_access(): void
    {
        Cache::flush();
        [$workspace] = $this->workspace('roles');
        $manager = User::factory()->create();
        $seat = $this->seat($workspace, $manager, 'manager');
        $permissions = app(PermissionService::class);
        $permissions->syncCatalogue();
        $permissions->override($workspace, $seat, 'people', 'employees.view', 'deny');
        Sanctum::actingAs($manager);
        $this->getJson('/api/v1/suite/people/employees')->assertForbidden();
        $this->getJson('/api/v1/suite/people')->assertOk()->assertJsonPath('data.can_view_employees', false);
        $seat->update(['app_roles' => ['people' => 'viewer']]);
        $this->postJson('/api/v1/suite/people/leave-types', ['name' => 'Annual', 'paid' => true])->assertForbidden();
    }

    public function test_employee_directory_searches_filters_and_reads_a_profile(): void
    {
        [$workspace, $owner] = $this->workspace('directory');
        [$otherWorkspace] = $this->workspace('directory-other');
        $department = DB::connection('business')->table('organization_departments')->insertGetId([
            'workspace_id' => $workspace->id,
            'name' => 'Operations',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $foreignDepartment = DB::connection('business')->table('organization_departments')->insertGetId([
            'workspace_id' => $otherWorkspace->id,
            'name' => 'Elsewhere',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $alice = User::factory()->create(['name' => 'Alice Aung']);
        $bob = User::factory()->create(['name' => 'Bob Ba']);
        $aliceSeat = $this->seat($workspace, $alice, 'viewer');
        $bobSeat = $this->seat($workspace, $bob, 'viewer');
        Sanctum::actingAs($owner);
        $aliceId = $this->postJson('/api/v1/suite/people/employees', [
            'member_id' => $aliceSeat->id, 'employee_code' => 'OPS-1', 'job_title' => 'Coordinator', 'employment_type' => 'full_time',
        ])->assertCreated()->json('data.employee.id');
        $bobId = $this->postJson('/api/v1/suite/people/employees', [
            'member_id' => $bobSeat->id, 'employee_code' => 'ENG-1', 'job_title' => 'Engineer', 'employment_type' => 'contract',
        ])->assertCreated()->json('data.employee.id');

        $this->patchJson('/api/v1/suite/people/employees/'.$aliceId, [
            'department_id' => $department,
            'job_grade' => 'G4',
            'phone' => '+959111222333',
            'gender' => 'female',
            'date_of_birth' => '1992-04-10',
            'nationality' => 'Myanmar',
            'known_as' => 'Ally',
            'hired_at' => '2021-03-01',
            'probation_end_on' => '2021-06-01',
        ])->assertOk()
            ->assertJsonPath('data.employee.department.name', 'Operations')
            ->assertJsonPath('data.employee.job_grade', 'G4')
            ->assertJsonPath('data.employee.gender', 'female');

        $this->patchJson('/api/v1/suite/people/employees/'.$aliceId, ['department_id' => $foreignDepartment])->assertUnprocessable();
        $this->patchJson('/api/v1/suite/people/employees/'.$aliceId, ['probation_end_on' => '2020-01-01'])->assertUnprocessable();

        $this->getJson('/api/v1/suite/people/employees?q=Alice')
            ->assertOk()->assertJsonCount(1, 'data.employees')->assertJsonPath('data.employees.0.id', $aliceId);
        $this->getJson('/api/v1/suite/people/employees?q=ENG-1')
            ->assertOk()->assertJsonCount(1, 'data.employees')->assertJsonPath('data.employees.0.id', $bobId);
        $this->getJson('/api/v1/suite/people/employees?department_id='.$department)
            ->assertOk()->assertJsonCount(1, 'data.employees')->assertJsonPath('data.employees.0.id', $aliceId);
        $this->getJson('/api/v1/suite/people/employees?employment_type=contract')
            ->assertOk()->assertJsonCount(1, 'data.employees')->assertJsonPath('data.employees.0.id', $bobId);

        $detail = $this->getJson('/api/v1/suite/people/employees/'.$aliceId)->assertOk();
        $detail->assertJsonPath('data.employee.known_as', 'Ally')
            ->assertJsonPath('data.employee.nationality', 'Myanmar')
            ->assertJsonPath('data.employee.service_years', 5);
        $this->assertNotNull($detail->json('data.employee.age'));
        $this->assertSame($workspace->refresh()->timezone ?: 'UTC', $detail->json('data.timezone'));

        $this->getJson('/api/v1/suite/people/options')->assertOk()
            ->assertJsonPath('data.departments.0.name', 'Operations')
            ->assertJsonCount(3, 'data.members');

        Sanctum::actingAs($alice);
        $this->getJson('/api/v1/suite/people/employees/'.$aliceId)->assertOk()->assertJsonPath('data.employee.id', $aliceId);
        $this->getJson('/api/v1/suite/people/employees/'.$bobId)->assertForbidden();
        $this->getJson('/api/v1/suite/people/options')->assertForbidden();
    }

    public function test_attendance_day_register_reports_late_leave_and_manual_marks(): void
    {
        [$workspace, $owner, $ownerSeat] = $this->workspace('attendance');
        $workspace->update(['timezone' => 'UTC']);
        $worker = User::factory()->create(['name' => 'Worker One']);
        $workerSeat = $this->seat($workspace, $worker, 'viewer');
        $away = User::factory()->create(['name' => 'Away Two']);
        $awaySeat = $this->seat($workspace, $away, 'viewer');
        $watcher = User::factory()->create();
        $watcherSeat = $this->seat($workspace, $watcher, 'viewer');

        Sanctum::actingAs($owner);
        $this->postJson('/api/v1/suite/people/employees', ['member_id' => $ownerSeat->id, 'employment_type' => 'full_time'])->assertCreated();
        $workerId = $this->postJson('/api/v1/suite/people/employees', ['member_id' => $workerSeat->id, 'employment_type' => 'full_time', 'hired_at' => now()->subYear()->toDateString()])
            ->assertCreated()->json('data.employee.id');
        $awayId = $this->postJson('/api/v1/suite/people/employees', ['member_id' => $awaySeat->id, 'employment_type' => 'full_time'])
            ->assertCreated()->json('data.employee.id');
        $this->postJson('/api/v1/suite/people/employees', ['member_id' => $watcherSeat->id, 'employment_type' => 'part_time'])->assertCreated();
        $type = $this->postJson('/api/v1/suite/people/leave-types', ['name' => 'Medical', 'paid' => true])->assertCreated()->json('data.type.id');

        $this->patchJson('/api/v1/suite/people/attendance/settings', [
            'workday_start' => '09:00', 'workday_hours' => 8, 'late_grace_minutes' => 5,
        ])->assertOk()->assertJsonPath('data.settings.late_grace_minutes', 5);

        $yesterday = now()->subDay()->toDateString();
        $this->postJson('/api/v1/suite/people/attendance/mark', [
            'employee_profile_id' => $workerId,
            'date' => $yesterday,
            'checked_in' => '09:20',
            'checked_out' => '17:50',
            'note' => 'Badge reader down',
        ])->assertCreated()
            ->assertJsonPath('data.record.source', 'manual')
            ->assertJsonPath('data.record.worked_minutes', 510)
            ->assertJsonPath('data.record.employee.id', $workerId);

        Sanctum::actingAs($away);
        $this->postJson('/api/v1/suite/people/leave', [
            'leave_type_id' => $type, 'from_date' => now()->toDateString(), 'to_date' => now()->toDateString(),
        ])->assertCreated()->assertJsonPath('data.request.days', 1);

        Sanctum::actingAs($owner);
        $this->postJson('/api/v1/suite/people/leave/'.LeaveRequest::query()->where('employee_profile_id', $awayId)->value('id').'/review', ['status' => 'approved'])->assertOk();

        $yesterdayRegister = $this->getJson('/api/v1/suite/people/attendance?date='.$yesterday)->assertOk();
        $yesterdayRegister->assertJsonPath('data.mode', 'team')
            ->assertJsonPath('data.timezone', 'UTC')
            ->assertJsonPath('data.counts.late', 1);
        $workerRow = collect($yesterdayRegister->json('data.rows'))->firstWhere('employee.id', $workerId);
        $this->assertSame('late', $workerRow['status']);
        $this->assertSame(15, $workerRow['late_minutes']);

        $todayRegister = $this->getJson('/api/v1/suite/people/attendance?date='.now()->toDateString())->assertOk();
        $todayRegister->assertJsonPath('data.counts.on_leave', 1);
        $this->assertSame('on_leave', collect($todayRegister->json('data.rows'))->firstWhere('employee.id', $awayId)['status']);
        $this->assertSame('not_in', collect($todayRegister->json('data.rows'))->firstWhere('employee.id', $workerId)['status']);

        $this->postJson('/api/v1/suite/people/attendance/mark', [
            'employee_profile_id' => $workerId, 'date' => now()->addDay()->toDateString(), 'checked_in' => '09:00',
        ])->assertUnprocessable();
        $this->postJson('/api/v1/suite/people/attendance/mark', [
            'employee_profile_id' => $workerId, 'date' => $yesterday, 'checked_in' => '17:00', 'checked_out' => '09:00',
        ])->assertUnprocessable();

        Sanctum::actingAs($worker);
        $this->getJson('/api/v1/suite/people/attendance')->assertOk()
            ->assertJsonPath('data.mode', 'self')
            ->assertJsonPath('data.timezone', 'UTC')
            ->assertJsonCount(1, 'data.records')
            ->assertJsonPath('data.records.0.worked_minutes', 510);
        $this->postJson('/api/v1/suite/people/attendance/mark', [
            'employee_profile_id' => $workerId, 'date' => $yesterday, 'checked_in' => '09:00',
        ])->assertForbidden();
        $this->patchJson('/api/v1/suite/people/attendance/settings', [
            'workday_start' => '08:00', 'workday_hours' => 8, 'late_grace_minutes' => 0,
        ])->assertForbidden();
    }

    public function test_leave_allowances_drive_balances_and_refuse_overdraw(): void
    {
        [$workspace, $owner, $ownerSeat] = $this->workspace('allowance');
        $worker = User::factory()->create();
        $workerSeat = $this->seat($workspace, $worker, 'viewer');
        Sanctum::actingAs($owner);
        $this->postJson('/api/v1/suite/people/employees', ['member_id' => $ownerSeat->id, 'employment_type' => 'full_time'])->assertCreated();
        $this->postJson('/api/v1/suite/people/employees', ['member_id' => $workerSeat->id, 'employment_type' => 'full_time'])->assertCreated();
        $type = $this->postJson('/api/v1/suite/people/leave-types', ['name' => 'Annual', 'paid' => true, 'annual_allowance' => 2])
            ->assertCreated()->assertJsonPath('data.type.annual_allowance', 2)->json('data.type.id');
        $uncapped = $this->postJson('/api/v1/suite/people/leave-types', ['name' => 'Unpaid', 'paid' => false])->assertCreated()->json('data.type.id');

        Sanctum::actingAs($worker);
        $first = $this->postJson('/api/v1/suite/people/leave', [
            'leave_type_id' => $type, 'from_date' => '2027-02-01', 'to_date' => '2027-02-02',
        ])->assertCreated()->assertJsonPath('data.request.days', 2)->json('data.request.id');
        $this->postJson('/api/v1/suite/people/leave', [
            'leave_type_id' => $type, 'from_date' => '2027-03-01', 'to_date' => '2027-03-01',
        ])->assertUnprocessable();
        $this->postJson('/api/v1/suite/people/leave', [
            'leave_type_id' => $uncapped, 'from_date' => '2027-03-01', 'to_date' => '2027-03-05',
        ])->assertCreated();

        $own = $this->getJson('/api/v1/suite/people/leave/balances?year=2027')->assertOk()
            ->assertJsonPath('data.can_view_team', false);
        $annual = collect($own->json('data.balances.rows.0.types'))->firstWhere('name', 'Annual');
        $this->assertSame(2, $annual['pending']);
        $this->assertSame(2, $annual['remaining']);

        Sanctum::actingAs($owner);
        $team = $this->getJson('/api/v1/suite/people/leave/balances?year=2027')->assertOk()
            ->assertJsonPath('data.can_view_team', true);
        $this->assertCount(2, $team->json('data.balances.rows'));
        $this->postJson('/api/v1/suite/people/leave/'.$first.'/review', ['status' => 'approved'])->assertOk();

        Sanctum::actingAs($worker);
        $own = $this->getJson('/api/v1/suite/people/leave/balances?year=2027')->assertOk();
        $annual = collect($own->json('data.balances.rows.0.types'))->firstWhere('name', 'Annual');
        $this->assertSame(2, $annual['taken']);
        $this->assertSame(0, $annual['remaining']);

        Sanctum::actingAs($owner);
        $this->getJson('/api/v1/suite/people/leave-types?include_inactive=1')->assertOk();
        $this->patchJson('/api/v1/suite/people/leave-types/'.$type, ['annual_allowance' => 5])
            ->assertOk()->assertJsonPath('data.type.annual_allowance', 5);
        $this->patchJson('/api/v1/suite/people/leave-types/'.$type, ['is_active' => false])
            ->assertOk()->assertJsonPath('data.type.is_active', false);
        $this->postJson('/api/v1/suite/people/leave', [
            'leave_type_id' => $type, 'from_date' => '2027-04-01', 'to_date' => '2027-04-01',
        ])->assertUnprocessable();
    }

    public function test_leave_approval_refuses_a_second_approved_overlap(): void
    {
        [$workspace, $owner, $ownerSeat] = $this->workspace('overlap');
        $worker = User::factory()->create();
        $workerSeat = $this->seat($workspace, $worker, 'viewer');
        Sanctum::actingAs($owner);
        $this->postJson('/api/v1/suite/people/employees', ['member_id' => $ownerSeat->id, 'employment_type' => 'full_time'])->assertCreated();
        $workerId = $this->postJson('/api/v1/suite/people/employees', ['member_id' => $workerSeat->id, 'employment_type' => 'full_time'])
            ->assertCreated()->json('data.employee.id');
        $type = $this->postJson('/api/v1/suite/people/leave-types', ['name' => 'Annual', 'paid' => true])->assertCreated()->json('data.type.id');

        Sanctum::actingAs($worker);
        $pending = $this->postJson('/api/v1/suite/people/leave', [
            'leave_type_id' => $type, 'from_date' => '2027-05-10', 'to_date' => '2027-05-12',
        ])->assertCreated()->json('data.request.id');

        DB::connection('business')->table('hr_leave_requests')->insert([
            'workspace_id' => $workspace->id,
            'employee_profile_id' => $workerId,
            'leave_type_id' => $type,
            'from_date' => '2027-05-11',
            'to_date' => '2027-05-11',
            'status' => 'approved',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Sanctum::actingAs($owner);
        $this->postJson('/api/v1/suite/people/leave/'.$pending.'/review', ['status' => 'approved'])->assertUnprocessable();
    }

    public function test_dashboard_surfaces_attendance_leave_milestones_and_headcount(): void
    {
        // Pin the hour: the default 09:00 workday start would otherwise label a
        // check-in made at 09:07 (the hour CI happened to run) as late.
        $this->travelTo(Carbon::parse(now('UTC')->toDateString().' 08:00:00', 'UTC'));
        [$workspace, $owner, $ownerSeat] = $this->workspace('dashboard');
        $workspace->update(['timezone' => 'UTC']);
        $worker = User::factory()->create(['name' => 'Birthday Person']);
        $workerSeat = $this->seat($workspace, $worker, 'viewer');
        $leaver = User::factory()->create(['name' => 'Leave Person']);
        $leaverSeat = $this->seat($workspace, $leaver, 'viewer');

        Sanctum::actingAs($owner);
        $this->postJson('/api/v1/suite/people/employees', ['member_id' => $ownerSeat->id, 'employment_type' => 'full_time'])->assertCreated();
        $workerId = $this->postJson('/api/v1/suite/people/employees', ['member_id' => $workerSeat->id, 'employment_type' => 'full_time'])
            ->assertCreated()->json('data.employee.id');
        $leaverId = $this->postJson('/api/v1/suite/people/employees', ['member_id' => $leaverSeat->id, 'employment_type' => 'full_time'])
            ->assertCreated()->json('data.employee.id');

        $birthday = now()->startOfMonth()->subYears(30)->toDateString();
        $joined = now()->startOfMonth()->subYears(3)->toDateString();
        $this->patchJson('/api/v1/suite/people/employees/'.$workerId, [
            'gender' => 'female',
            'date_of_birth' => $birthday,
            'hired_at' => $joined,
            'probation_end_on' => now()->addDays(10)->toDateString(),
        ])->assertOk();
        $this->patchJson('/api/v1/suite/people/employees/'.$leaverId, [
            'gender' => 'male',
            'contract_end_on' => now()->addDays(20)->toDateString(),
        ])->assertOk();

        $type = $this->postJson('/api/v1/suite/people/leave-types', ['name' => 'Casual', 'paid' => true, 'annual_allowance' => 5])->assertCreated()->json('data.type.id');

        Sanctum::actingAs($worker);
        $this->postJson('/api/v1/suite/people/attendance/check-in')->assertCreated();
        $this->postJson('/api/v1/suite/people/attendance/check-out')->assertOk();

        Sanctum::actingAs($leaver);
        $leave = $this->postJson('/api/v1/suite/people/leave', [
            'leave_type_id' => $type, 'from_date' => now()->toDateString(), 'to_date' => now()->toDateString(),
        ])->assertCreated()->json('data.request.id');

        Sanctum::actingAs($owner);
        $this->postJson('/api/v1/suite/people/leave/'.$leave.'/review', ['status' => 'approved'])->assertOk();

        $dashboard = $this->getJson('/api/v1/suite/people')->assertOk();
        $dashboard->assertJsonPath('data.attendance.timezone', 'UTC')
            ->assertJsonPath('data.attendance.counts.present', 1)
            ->assertJsonPath('data.attendance.counts.on_leave', 1)
            ->assertJsonPath('data.headcount.by_gender.female', 1)
            ->assertJsonPath('data.headcount.by_gender.male', 1)
            ->assertJsonPath('data.summary.pending_leave', 0);

        $this->assertSame('Birthday Person', $dashboard->json('data.milestones.birthdays.0.employee.name'));
        $this->assertSame(3, $dashboard->json('data.milestones.anniversaries.0.years'));
        $this->assertCount(1, $dashboard->json('data.milestones.probation_ending'));
        $this->assertCount(1, $dashboard->json('data.milestones.contract_ending'));
        $this->assertSame('Casual', $dashboard->json('data.leave.by_type.0.type'));
        $this->assertSame(1, $dashboard->json('data.leave.by_type.0.days'));

        Sanctum::actingAs($worker);
        $this->getJson('/api/v1/suite/people')->assertOk()
            ->assertJsonPath('data.attendance', null)
            ->assertJsonPath('data.milestones', null)
            ->assertJsonPath('data.headcount', null);
    }

    private function workspace(string $suffix): array
    {
        $owner = User::factory()->create();
        $workspace = SuiteWorkspace::query()->create(['name' => 'Company '.$suffix, 'slug' => 'company-'.$suffix, 'owner_id' => $owner->id]);
        $seat = $this->seat($workspace, $owner, 'owner');

        return [$workspace, $owner, $seat];
    }

    private function seat(SuiteWorkspace $workspace, User $user, string $role): SuiteMember
    {
        return SuiteMember::query()->create(['workspace_id' => $workspace->id, 'user_id' => $user->id, 'role' => $role, 'status' => 'active']);
    }
}
