<?php

namespace Tests\Feature;

use App\Modules\Users\Models\User;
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
            ->assertSee('Recent failed jobs');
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
