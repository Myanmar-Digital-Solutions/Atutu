<?php

namespace Tests\Feature;

use App\Modules\Applications\Models\ApplicationFavorite;
use App\Modules\Applications\Models\OrganizationApplication;
use App\Modules\Assistant\Models\AssistantThread;
use App\Modules\Assistant\Models\AssistantTurn;
use App\Modules\Authorization\Models\AccessPolicy;
use App\Modules\Authorization\Models\Permission;
use App\Modules\Authorization\Models\RolePermission;
use App\Modules\Authorization\Models\UserPermission;
use App\Modules\Integrations\Models\ImportJob;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\EmployeeProfile;
use App\Modules\Organization\Models\Team;
use App\Modules\People\Models\AttendanceRecord;
use App\Modules\People\Models\LeaveRequest;
use App\Modules\People\Models\LeaveType;
use App\Modules\Shared\Models\Concerns\BelongsToWorkspace;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\SuiteContext;
use App\Modules\Users\Models\User;
use App\Modules\Workflow\Models\ScheduledTask;
use App\Modules\Workflow\Models\WebhookEndpoint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Every tenant-owned table the EBS foundation added must refuse to cross the
 * workspace line, both on write (the trait fills the context workspace, never a
 * payload) and on read (the global scope filters before any other where clause).
 */
class CorePlatformIsolationTest extends TestCase
{
    use RefreshDatabase;

    private SuiteWorkspace $workspaceA;

    private SuiteWorkspace $workspaceB;

    private SuiteMember $memberA;

    private Permission $permission;

    protected function setUp(): void
    {
        parent::setUp();

        $ownerA = User::factory()->create();
        $ownerB = User::factory()->create();

        $this->workspaceA = SuiteWorkspace::query()->create([
            'name' => 'Workspace A', 'slug' => 'workspace-a', 'status' => 'active', 'owner_id' => $ownerA->id,
        ]);
        $this->workspaceB = SuiteWorkspace::query()->create([
            'name' => 'Workspace B', 'slug' => 'workspace-b', 'status' => 'active', 'owner_id' => $ownerB->id,
        ]);

        $this->memberA = SuiteMember::query()->create([
            'workspace_id' => $this->workspaceA->id,
            'user_id' => $ownerA->id,
            'role' => SuiteMember::ROLE_OWNER,
            'status' => SuiteMember::STATUS_ACTIVE,
            'joined_at' => now(),
        ]);

        SuiteMember::query()->create([
            'workspace_id' => $this->workspaceB->id,
            'user_id' => $ownerB->id,
            'role' => SuiteMember::ROLE_OWNER,
            'status' => SuiteMember::STATUS_ACTIVE,
            'joined_at' => now(),
        ]);

        $this->permission = Permission::query()->create([
            'app' => 'crm', 'key' => 'leads.convert', 'label' => 'Convert leads', 'description' => 'Convert leads',
        ]);
    }

    public function test_creating_inside_a_context_stamps_the_context_workspace(): void
    {
        app(SuiteContext::class)->set($this->workspaceA, $this->memberA);

        $branch = Branch::query()->create(['name' => 'Downtown', 'is_headquarters' => true]);

        $this->assertSame($this->workspaceA->id, $branch->workspace_id);
    }

    public function test_a_read_is_filtered_to_the_context_workspace(): void
    {
        $this->makeRowInBoth(Branch::class, ['name' => 'Branch']);

        app(SuiteContext::class)->set($this->workspaceA, $this->memberA);

        $this->assertSame(1, Branch::query()->count());
        $this->assertSame($this->workspaceA->id, Branch::query()->first()->workspace_id);
    }

    public function test_every_tenant_owned_table_scopes_to_its_workspace(): void
    {
        $cases = [
            Branch::class => ['name' => 'Branch'],
            Department::class => ['name' => 'Department'],
            Team::class => ['name' => 'Team'],
            EmployeeProfile::class => [],
            AttendanceRecord::class => ['checked_in_at' => now()],
            LeaveType::class => ['name' => 'Annual'],
            LeaveRequest::class => ['from_date' => '2027-01-01', 'to_date' => '2027-01-05'],
            OrganizationApplication::class => ['app' => 'crm', 'status' => 'enabled'],
            ApplicationFavorite::class => ['app' => 'crm'],
            AccessPolicy::class => ['name' => 'Block exports', 'effect' => 'deny'],
            RolePermission::class => ['app' => 'crm', 'role' => 'agent'],
            UserPermission::class => ['effect' => 'deny'],
            ImportJob::class => ['subject_type' => 'crm_lead', 'file_path' => 'imports/x.csv'],
            ScheduledTask::class => ['name' => 'Nightly report', 'frequency' => 'daily'],
            WebhookEndpoint::class => ['name' => 'Endpoint', 'url' => 'https://example.test/hook', 'secret_hash' => str_repeat('a', 64)],
            AssistantThread::class => ['title' => 'How do I approve a leave request?'],
            AssistantTurn::class => ['question' => 'How do I approve a leave request?', 'kind' => AssistantTurn::KIND_TASK],
        ];

        $rows = [];

        foreach ($cases as $model => $attributes) {
            $this->assertTrue(
                in_array(BelongsToWorkspace::class, class_uses_recursive($model), true),
                $model.' must use BelongsToWorkspace.',
            );

            $rows[$model] = $this->makeRow($model, $attributes, $this->workspaceA->id);

            $this->assertSame(
                $this->workspaceA->id,
                $rows[$model]->workspace_id,
                $model.' did not stamp its workspace on write.',
            );
        }

        app(SuiteContext::class)->set($this->workspaceB, $this->memberA);

        foreach ($rows as $model => $row) {
            $this->assertSame(
                0,
                $model::query()->whereKey($row->id)->count(),
                $model.' leaked across the workspace line on read.',
            );
        }
    }

    public function test_a_payload_cannot_reassign_the_tenant(): void
    {
        app(SuiteContext::class)->set($this->workspaceA, $this->memberA);

        $branch = new Branch(['name' => 'Branch', 'workspace_id' => $this->workspaceB->id]);
        $branch->save();

        $this->assertSame($this->workspaceA->id, $branch->refresh()->workspace_id);
    }

    private function makeRow(string $model, array $attributes, int $workspaceId)
    {
        $base = match ($model) {
            EmployeeProfile::class => ['user_id' => User::factory()->create()->id],
            AttendanceRecord::class => ['employee_profile_id' => $this->profile($workspaceId)->id],
            LeaveRequest::class => [
                'employee_profile_id' => $this->profile($workspaceId)->id,
                'leave_type_id' => LeaveType::query()->create([
                    'name' => 'Sick leave', 'workspace_id' => $workspaceId,
                ])->id,
            ],
            ApplicationFavorite::class => ['user_id' => User::factory()->create()->id],
            UserPermission::class => [
                'member_id' => $this->memberA->id,
                'permission_id' => $this->permission->id,
            ],
            RolePermission::class => ['permission_id' => $this->permission->id],
            // The guide keeps a transcript per seat, so a turn needs the thread it
            // hangs on and the member it belongs to — neither of which the trait
            // can fill in from a workspace_id.
            AssistantThread::class => ['member_id' => $this->memberA->id],
            AssistantTurn::class => [
                'member_id' => $this->memberA->id,
                'thread_id' => AssistantThread::query()->create([
                    'workspace_id' => $workspaceId, 'member_id' => $this->memberA->id,
                ])->id,
            ],
            default => [],
        };

        return $model::query()->create($attributes + $base + ['workspace_id' => $workspaceId]);
    }

    private function profile(int $workspaceId): EmployeeProfile
    {
        return EmployeeProfile::query()->create([
            'user_id' => User::factory()->create()->id,
            'workspace_id' => $workspaceId,
        ]);
    }

    private function makeRowInBoth(string $model, array $attributes): void
    {
        $model::query()->create($attributes + ['workspace_id' => $this->workspaceA->id]);
        $model::query()->create($attributes + ['workspace_id' => $this->workspaceB->id]);
    }
}
