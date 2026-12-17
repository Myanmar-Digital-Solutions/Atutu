<?php

namespace Tests\Feature;

use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteSetting;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Services\WorkspaceService;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The operator's window onto the Business Suite. Two promises matter here: the page
 * tells the truth about seats and plans it did not create, and reading a workspace
 * changes nothing in it. The writes themselves are the suite's own rules, exercised
 * in AdminSuiteManagementTest.
 */
class AdminSuiteConsoleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->operator = User::factory()->admin()->create();
    }

    private User $operator;

    public function test_index_lists_workspaces_with_their_seats_and_plan(): void
    {
        $owner = User::factory()->create(['name' => 'Shwe Mandalay Traders']);
        $workspace = app(WorkspaceService::class)->create($owner, [
            'name' => 'Golden Teak Works',
            'category' => 'retail',
            'industry' => 'Flooring',
        ]);

        $this->actingAs($this->operator)
            ->get(route('admin.suite.index'))
            ->assertOk()
            ->assertSee('Golden Teak Works')
            ->assertSee($owner->name)
            ->assertSee('Free seats')
            ->assertSee('On a plan');
    }

    public function test_index_only_shows_the_workspace_being_searched_for(): void
    {
        $owner = User::factory()->create();
        $service = app(WorkspaceService::class);
        $service->create($owner, ['name' => 'Bagan Lacquerware']);
        $service->create($owner, ['name' => 'Inle Fishery Supplies']);

        $this->actingAs($this->operator)
            ->get(route('admin.suite.index', ['q' => 'Lacquerware']))
            ->assertOk()
            ->assertSee('Bagan Lacquerware')
            ->assertDontSee('Inle Fishery Supplies');
    }

    public function test_show_lists_the_seats_and_what_each_app_is_configured_to_do(): void
    {
        $owner = User::factory()->create(['name' => 'Nyima Hlaing']);
        $service = app(WorkspaceService::class);
        $workspace = $service->create($owner, ['name' => 'Hlaing Flooring Works', 'category' => 'services']);

        $agent = User::factory()->create(['name' => 'Zaw Min Tun', 'username' => 'zawmin']);
        $service->invite($workspace, $workspace->members()->where('user_id', $owner->id)->firstOrFail(), null, 'zawmin', SuiteMember::ROLE_AGENT, 'Bookkeeper');

        SuiteSetting::query()->create([
            'workspace_id' => $workspace->id,
            'app' => 'accounting',
            'settings' => ['invoice_prefix' => 'HLA'],
        ]);

        $this->actingAs($this->operator)
            ->get(route('admin.suite.show', $workspace))
            ->assertOk()
            ->assertSee('Hlaing Flooring Works')
            ->assertSee('Nyima Hlaing')
            ->assertSee('Zaw Min Tun')
            ->assertSee('Bookkeeper')
            ->assertSee('Books')
            ->assertSee('Support')
            ->assertSee('Never configured');
    }

    public function test_a_member_cannot_open_the_suite_console(): void
    {
        $member = User::factory()->create();
        $workspace = app(WorkspaceService::class)->create($member, ['name' => 'Private Ledger Works']);

        $this->actingAs($member)
            ->get(route('admin.suite.index'))
            ->assertForbidden();

        $this->actingAs($member)
            ->get(route('admin.suite.show', $workspace))
            ->assertForbidden();
    }

    public function test_a_signed_out_visitor_is_sent_to_the_admin_login(): void
    {
        $this->get(route('admin.suite.index'))->assertRedirect(route('admin.login'));
    }

    public function test_console_writes_nothing_to_the_workspace_it_shows(): void
    {
        $owner = User::factory()->create();
        $workspace = app(WorkspaceService::class)->create($owner, ['name' => 'Read Only Teak']);

        $before = SuiteWorkspace::query()->findOrFail($workspace->id);
        $this->actingAs($this->operator)->get(route('admin.suite.show', $workspace))->assertOk();
        $after = SuiteWorkspace::query()->findOrFail($workspace->id);

        $this->assertSame($before->updated_at->toIso8601String(), $after->updated_at->toIso8601String());
        $this->assertSame(1, SuiteMember::query()->where('workspace_id', $workspace->id)->count());
    }
}
