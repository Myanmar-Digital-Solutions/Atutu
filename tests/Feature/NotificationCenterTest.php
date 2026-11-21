<?php

namespace Tests\Feature;

use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class NotificationCenterTest extends TestCase
{
    use RefreshDatabase;

    private function seedInbox(User $user): void
    {
        $user->userNotifications()->create(['type' => 'message', 'title' => 'Chat']);
        $user->userNotifications()->create(['type' => 'order.paid', 'title' => 'Order paid', 'read_at' => now()]);
        $user->userNotifications()->create(['type' => 'order.shipped', 'title' => 'Order shipped']);
        $user->userNotifications()->create(['type' => 'weather.alert', 'title' => 'Weather']);
        $user->userNotifications()->create(['type' => 'admin.announcement', 'title' => 'Notice']);
    }

    public function test_the_inbox_filters_by_group_state_and_type_and_reports_counts(): void
    {
        $user = User::factory()->create();
        $this->seedInbox($user);

        Sanctum::actingAs($user);

        $money = $this->getJson('/api/notifications?group=money&with_counts=1')->assertOk();
        $money->assertJsonCount(2, 'data');
        $money->assertJsonPath('filters.group', 'money');
        $money->assertJsonPath('counts.total', 5);
        $money->assertJsonPath('counts.unread', 4);
        $money->assertJsonPath('counts.read', 1);
        $money->assertJsonPath('counts.groups.money.total', 2);
        $money->assertJsonPath('counts.groups.social.total', 1);

        $this->getJson('/api/notifications?group=social')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.group', 'social')
            ->assertJsonPath('data.0.type', 'message');

        $this->getJson('/api/notifications?group=system')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.type', 'admin.announcement');

        $this->getJson('/api/notifications?state=read')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.is_read', true);

        $this->getJson('/api/notifications?type=order.shipped')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.type', 'order.shipped');
    }

    public function test_the_counts_endpoint_tallies_every_group_and_type(): void
    {
        $user = User::factory()->create();
        $this->seedInbox($user);

        Sanctum::actingAs($user);

        $counts = $this->getJson('/api/notifications/counts')
            ->assertOk()
            ->assertJsonPath('total', 5)
            ->assertJsonPath('unread', 4)
            ->assertJsonPath('read', 1)
            ->assertJsonPath('groups.money.total', 2)
            ->assertJsonPath('groups.money.unread', 1)
            ->assertJsonPath('groups.social.unread', 1)
            ->assertJsonPath('groups.services.unread', 1)
            ->assertJsonPath('groups.system.unread', 1)
            ->assertJsonPath('groups.travel.total', 0);

        $types = collect($counts->json('types'))->keyBy('type');

        $this->assertSame(5, $types->count());
        $this->assertSame('money', $types['order.paid']['group']);
        $this->assertSame(0, $types['order.paid']['unread']);
        $this->assertSame('social', $types['message']['group']);

        $this->getJson('/api/notifications/counts?group=money')
            ->assertOk()
            ->assertJsonPath('total', 5)
            ->assertJsonPath('groups.social.total', 1);
    }

    public function test_mark_all_read_can_be_scoped_to_a_group_or_type(): void
    {
        $user = User::factory()->create();
        $this->seedInbox($user);

        Sanctum::actingAs($user);

        $this->postJson('/api/notifications/read-all', ['group' => 'money'])
            ->assertOk()
            ->assertJsonPath('updated', 1)
            ->assertJsonPath('group', 'money')
            ->assertJsonPath('unread_count', 3);

        $this->getJson('/api/notifications/unread-count')
            ->assertOk()
            ->assertJsonPath('unread_count', 3);

        $this->postJson('/api/notifications/read-all', ['type' => 'weather.alert'])
            ->assertOk()
            ->assertJsonPath('updated', 1)
            ->assertJsonPath('unread_count', 2);

        $this->postJson('/api/notifications/read-all')
            ->assertOk()
            ->assertJsonPath('updated', 2)
            ->assertJsonPath('unread_count', 0);
    }

    public function test_the_legacy_unread_flag_still_filters_the_feed(): void
    {
        $user = User::factory()->create();
        $this->seedInbox($user);

        Sanctum::actingAs($user);

        $this->getJson('/api/notifications?unread=1')
            ->assertOk()
            ->assertJsonCount(4, 'data')
            ->assertJsonPath('filters.state', 'unread');
    }
}
