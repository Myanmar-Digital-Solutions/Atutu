<?php

namespace Tests\Feature;

use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Users\Models\User;
use App\Modules\Workflow\Models\ScheduledTask;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminSystemTest extends TestCase
{
    use RefreshDatabase;

    public function test_admins_can_open_the_system_health_page(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->get(route('admin.system.health'))
            ->assertOk()
            ->assertSee('Overall status')
            ->assertSee('Checks')
            ->assertSee('Scheduled automation')
            ->assertSee('calls:expire-stale')
            ->assertSee('Recent failed jobs');
    }

    public function test_health_page_lists_workspace_tasks_with_their_last_outcome(): void
    {
        $admin = User::factory()->admin()->create();

        $workspace = SuiteWorkspace::query()->create([
            'name' => 'Automation Co',
            'slug' => 'automation-co',
            'status' => 'active',
            'owner_id' => null,
        ]);

        ScheduledTask::query()->create([
            'workspace_id' => $workspace->id,
            'app' => 'books',
            'name' => 'Nightly revenue digest',
            'frequency' => ScheduledTask::FREQUENCY_DAILY,
            'command' => 'list',
            'next_run_at' => now()->addHour(),
            'last_run_at' => now()->subDay(),
            'last_status' => 'failed',
            'is_active' => true,
        ]);

        $this->actingAs($admin)
            ->get(route('admin.system.health'))
            ->assertOk()
            ->assertSee('Workspace scheduled tasks')
            ->assertSee('Nightly revenue digest')
            ->assertSee('Automation Co')
            ->assertSee('Daily')
            ->assertSee('Failed');
    }

    public function test_admins_can_open_the_notification_delivery_monitor(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->get(route('admin.notifications.deliveries'))
            ->assertOk()
            ->assertSee('Delivery channels')
            ->assertSee('Registered devices')
            ->assertSee('Recent push failures');
    }

    public function test_non_admins_cannot_open_system_pages(): void
    {
        $member = User::factory()->create();

        $this->actingAs($member)
            ->get(route('admin.system.health'))
            ->assertForbidden();

        $this->actingAs($member)
            ->get(route('admin.notifications.deliveries'))
            ->assertForbidden();
    }
}
