<?php

namespace Tests\Feature;

use App\Modules\Authorization\Models\Permission;
use App\Modules\Authorization\Services\PermissionService;
use App\Modules\Authorization\Support\PermissionResolver;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class PermissionResolutionTest extends TestCase
{
    use RefreshDatabase;

    private SuiteWorkspace $workspace;

    private PermissionService $permissions;

    private PermissionResolver $resolver;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        $owner = User::factory()->create();

        $this->workspace = SuiteWorkspace::query()->create([
            'name' => 'Trader', 'slug' => 'trader', 'status' => 'active', 'owner_id' => $owner->id,
        ]);

        $this->permissions = app(PermissionService::class);
        $this->resolver = app(PermissionResolver::class);

        $this->permissions->syncCatalogue();
    }

    private function member(string $role): SuiteMember
    {
        return SuiteMember::query()->create([
            'workspace_id' => $this->workspace->id,
            'user_id' => User::factory()->create()->id,
            'role' => $role,
            'status' => SuiteMember::STATUS_ACTIVE,
            'joined_at' => now(),
        ]);
    }

    public function test_the_catalogue_seeds_from_code(): void
    {
        $this->assertDatabaseHas('suite_permissions', ['app' => 'crm', 'key' => 'leads.convert']);
    }

    public function test_ownership_holds_every_permission(): void
    {
        $owner = $this->member(SuiteMember::ROLE_OWNER);

        $this->assertTrue($this->resolver->allows($owner, 'crm', 'leads.convert'));
    }

    public function test_the_tier_baseline_gives_managers_and_above_unconfigured_permissions(): void
    {
        $manager = $this->member(SuiteMember::ROLE_MANAGER);
        $agent = $this->member(SuiteMember::ROLE_AGENT);

        $this->assertTrue($this->resolver->allows($manager, 'desk', 'tickets.escalate'));
        $this->assertFalse($this->resolver->allows($agent, 'desk', 'tickets.escalate'));
    }

    public function test_an_explicit_role_grant_uses_explicit_mode(): void
    {
        $agent = $this->member(SuiteMember::ROLE_AGENT);
        $manager = $this->member(SuiteMember::ROLE_MANAGER);

        $this->permissions->grant($this->workspace, 'crm', 'agent', 'leads.convert');

        // Once a workspace configures grants for a permission, roles without one lose it.
        $this->assertTrue($this->resolver->allows($agent, 'crm', 'leads.convert'));
        $this->assertFalse($this->resolver->allows($manager, 'crm', 'leads.convert'));
    }

    public function test_a_deny_override_beats_everything_below_ownership(): void
    {
        $manager = $this->member(SuiteMember::ROLE_MANAGER);

        $this->permissions->override($this->workspace, $manager, 'crm', 'parties.export', 'deny');

        $this->assertFalse($this->resolver->allows($manager, 'crm', 'parties.export'));
    }

    public function test_an_allow_override_lifts_a_seat_above_its_tier(): void
    {
        $viewer = $this->member(SuiteMember::ROLE_VIEWER);

        $this->permissions->override($this->workspace, $viewer, 'accounting', 'documents.approve', 'allow');

        $this->assertTrue($this->resolver->allows($viewer, 'accounting', 'documents.approve'));
    }

    public function test_an_expired_override_stops_applying(): void
    {
        $viewer = $this->member(SuiteMember::ROLE_VIEWER);

        $this->permissions->overrideWithExpiry(
            $this->workspace,
            $viewer,
            'accounting',
            'documents.approve',
            'allow',
            now()->subHour(),
        );

        $this->assertFalse($this->resolver->allows($viewer, 'accounting', 'documents.approve'));
    }

    public function test_an_unknown_permission_denies(): void
    {
        $manager = $this->member(SuiteMember::ROLE_MANAGER);

        $this->assertFalse($this->resolver->allows($manager, 'crm', 'not.a.permission'));
    }

    public function test_a_key_nobody_configured_leaves_the_app_in_charge(): void
    {
        $agent = $this->member(SuiteMember::ROLE_AGENT);
        $viewer = $this->member(SuiteMember::ROLE_VIEWER);

        // The whole rule denies both: the tier baseline behind a grant-less key is
        // manager-and-above, and an agent is not a manager.
        $this->assertFalse($this->resolver->allows($agent, 'crm', 'leads.edit'));
        $this->assertFalse($this->resolver->allows($viewer, 'crm', 'leads.edit'));

        // What the apps ask is whether this workspace has narrowed the key. It has
        // not, so yesterday's button still works and the seat floor decides alone.
        $this->assertTrue($this->resolver->permits($agent, 'crm', 'leads.edit'));
        $this->assertTrue($this->resolver->permits($viewer, 'crm', 'leads.edit'));

        // A key the catalogue never heard of is equally unconfigured: the request is
        // judged by the seat floor, the way it was before granular permissions
        // existed — which is why a typo costs a check rather than opening a door.
        $this->assertFalse($this->resolver->isConfigured($agent, 'crm', 'not.a.permission'));
        $this->assertTrue($this->resolver->permits($agent, 'crm', 'not.a.permission'));
    }

    public function test_a_grant_narrows_only_the_roles_it_names(): void
    {
        $agent = $this->member(SuiteMember::ROLE_AGENT);
        $manager = $this->member(SuiteMember::ROLE_MANAGER);
        $owner = $this->member(SuiteMember::ROLE_OWNER);

        $this->permissions->grant($this->workspace, 'crm', 'agent', 'leads.edit');

        $this->assertTrue($this->resolver->permits($agent, 'crm', 'leads.edit'));
        $this->assertFalse($this->resolver->permits($manager, 'crm', 'leads.edit'));
        $this->assertTrue($this->resolver->permits($owner, 'crm', 'leads.edit'));
    }

    public function test_a_per_seat_deny_narrows_that_seat_and_nobody_else(): void
    {
        $manager = $this->member(SuiteMember::ROLE_MANAGER);
        $agent = $this->member(SuiteMember::ROLE_AGENT);

        $this->permissions->override($this->workspace, $manager, 'crm', 'leads.edit', 'deny');

        $this->assertFalse($this->resolver->permits($manager, 'crm', 'leads.edit'));
        $this->assertTrue($this->resolver->permits($agent, 'crm', 'leads.edit'));
    }

    public function test_a_lapsed_override_stops_narrowing(): void
    {
        $agent = $this->member(SuiteMember::ROLE_AGENT);

        $this->permissions->overrideWithExpiry(
            $this->workspace,
            $agent,
            'crm',
            'leads.edit',
            'deny',
            now()->subMinute(),
        );

        // A deny that has run out leaves nothing configured behind it, so the seat
        // returns to its app floor instead of sitting on a silence that denies.
        $this->assertFalse($this->resolver->isConfigured($agent, 'crm', 'leads.edit'));
        $this->assertTrue($this->resolver->permits($agent, 'crm', 'leads.edit'));
    }

    public function test_a_workspace_cannot_see_another_workspaces_grants(): void
    {
        $other = SuiteWorkspace::query()->create([
            'name' => 'Other', 'slug' => 'other', 'status' => 'active', 'owner_id' => User::factory()->create()->id,
        ]);

        $manager = $this->member(SuiteMember::ROLE_MANAGER);

        $this->permissions->grant($other, 'crm', 'manager', 'leads.convert');

        // Explicit grants live per workspace; the first workspace stays in tier mode.
        $this->assertTrue($this->resolver->allows($manager, 'crm', 'leads.convert'));

        $this->assertSame(
            1,
            \App\Modules\Authorization\Models\RolePermission::query()->where('workspace_id', $other->id)->count(),
        );
        $this->assertSame(
            0,
            \App\Modules\Authorization\Models\RolePermission::query()->where('workspace_id', $this->workspace->id)->count(),
        );
    }
}
