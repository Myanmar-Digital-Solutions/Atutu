<?php

namespace Tests\Feature;

use App\Modules\Chat\Events\MessageSent;
use App\Modules\Chat\Models\Conversation;
use App\Modules\Chat\Models\Message;
use App\Modules\Notifications\Events\NotificationCreated;
use App\Modules\Notifications\Events\NotificationUpdated;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class NotificationTest extends TestCase
{
    use RefreshDatabase;

    private function conversation(User $a, User $b): Conversation
    {
        $conversation = Conversation::query()->create([
            'type' => 'direct',
            'direct_key' => Conversation::directKeyFor($a->id, $b->id),
            'created_by' => $a->id,
        ]);

        $conversation->participants()->attach([$a->id, $b->id]);

        return $conversation;
    }

    public function test_sending_a_message_creates_a_notification_for_the_recipient(): void
    {
        $sender = User::factory()->create(['name' => 'Sender']);
        $recipient = User::factory()->create();
        $conversation = $this->conversation($sender, $recipient);

        $message = Message::query()->create([
            'conversation_id' => $conversation->id,
            'user_id' => $sender->id,
            'body' => 'Are you free?',
            'type' => 'text',
        ]);

        MessageSent::dispatch($message);

        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $recipient->id,
            'type' => 'message',
            'title' => 'Sender',
        ]);

        $this->assertDatabaseMissing('user_notifications', [
            'user_id' => $sender->id,
            'type' => 'message',
        ]);

        Sanctum::actingAs($recipient);

        $this->getJson('/api/notifications')
            ->assertOk()
            ->assertJsonPath('data.0.type', 'message')
            ->assertJsonPath('data.0.read_at', null)
            ->assertJsonPath('unread_count', 1);

        $this->getJson('/api/notifications/unread-count')
            ->assertOk()
            ->assertJsonPath('unread_count', 1);

        $notificationId = $this->getJson('/api/notifications')->json('data.0.id');

        $this->postJson('/api/notifications/'.$notificationId.'/read')
            ->assertOk()
            ->assertJsonPath('id', $notificationId)
            ->assertJsonPath('is_read', true);

        $this->assertDatabaseMissing('user_notifications', [
            'id' => $notificationId,
            'read_at' => null,
        ]);

        $this->postJson('/api/notifications/read-all')->assertOk();

        $this->getJson('/api/notifications/unread-count')
            ->assertOk()
            ->assertJsonPath('unread_count', 0);
    }

    public function test_an_incoming_chat_message_pushes_the_row_so_the_other_side_gets_a_banner(): void
    {
        $sender = User::factory()->create(['name' => 'Sender']);
        $recipient = User::factory()->create();
        $conversation = $this->conversation($sender, $recipient);

        $recipient->userNotifications()->create([
            'type' => 'system',
            'title' => 'Earlier notice',
        ]);

        $message = Message::query()->create([
            'conversation_id' => $conversation->id,
            'user_id' => $sender->id,
            'body' => 'Are you free?',
            'type' => 'text',
        ]);

        Event::fake([NotificationCreated::class]);

        MessageSent::dispatch($message);

        $delivered = null;

        Event::assertDispatched(
            NotificationCreated::class,
            function (NotificationCreated $event) use ($recipient, $conversation, &$delivered) {
                if ($event->userId !== $recipient->id || $event->notification === null) {
                    return false;
                }

                $delivered = $event;

                return $event->notification->type === 'message'
                    && $event->notification->title === 'Sender'
                    && $event->notification->data['conversation_id'] === $conversation->id
                    && $event->unreadCount === 2;
            },
        );

        $this->assertSame('Are you free?', $delivered->broadcastWith()['notification']['body']);
        $this->assertSame(2, $delivered->broadcastWith()['unread_count']);
    }

    public function test_reading_and_deleting_notifications_broadcast_the_new_state(): void
    {
        $user = User::factory()->create();
        $first = $user->userNotifications()->create([
            'type' => 'system',
            'title' => 'First',
        ]);
        $second = $user->userNotifications()->create([
            'type' => 'system',
            'title' => 'Second',
        ]);

        Sanctum::actingAs($user);
        Event::fake([NotificationUpdated::class]);

        $this->postJson('/api/notifications/'.$first->id.'/read')->assertOk();

        Event::assertDispatched(NotificationUpdated::class, fn (NotificationUpdated $event) => (
            $event->userId === $user->id
            && $event->action === 'read'
            && $event->notificationId === $first->id
            && $event->unreadCount === 1
            && $event->notification?->isRead() === true
        ));

        $this->postJson('/api/notifications/read-all')->assertOk();

        Event::assertDispatched(NotificationUpdated::class, fn (NotificationUpdated $event) => (
            $event->action === 'read_all' && $event->unreadCount === 0
        ));

        $this->deleteJson('/api/notifications/'.$second->id)->assertNoContent();

        Event::assertDispatched(NotificationUpdated::class, fn (NotificationUpdated $event) => (
            $event->action === 'deleted'
            && $event->notificationId === $second->id
            && $event->unreadCount === 0
            && $event->notification === null
        ));
    }

    public function test_notifications_are_private_and_can_be_deleted(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();

        $notification = $owner->userNotifications()->create([
            'type' => 'admin.announcement',
            'title' => 'Welcome',
            'body' => 'Hello there',
        ]);

        Sanctum::actingAs($other);

        $this->postJson('/api/notifications/'.$notification->id.'/read')->assertNotFound();
        $this->deleteJson('/api/notifications/'.$notification->id)->assertNotFound();

        Sanctum::actingAs($owner);

        $this->deleteJson('/api/notifications/'.$notification->id)->assertNoContent();

        $this->assertDatabaseMissing('user_notifications', ['id' => $notification->id]);
    }

    public function test_each_notification_exposes_the_app_screen_to_open(): void
    {
        $user = User::factory()->create();

        $user->userNotifications()->create([
            'type' => 'message',
            'title' => 'New message',
            'data' => ['conversation_id' => 12, 'message_id' => 34],
        ]);
        $user->userNotifications()->create([
            'type' => 'order.paid',
            'title' => 'Order confirmed',
            'data' => ['order_id' => 8],
        ]);
        $user->userNotifications()->create([
            'type' => 'hire.session_cancelled',
            'title' => 'Session cancelled',
            'data' => ['service_request_id' => 5, 'session_id' => 9],
        ]);
        $user->userNotifications()->create([
            'type' => 'admin.announcement',
            'title' => 'Maintenance',
        ]);
        $user->userNotifications()->create([
            'type' => 'ad.completed',
            'title' => 'Campaign completed',
            'data' => ['ad_id' => 21, 'status' => 'completed', 'refunded' => 500],
        ]);
        $user->userNotifications()->create([
            'type' => 'shop.return.approved',
            'title' => 'Return approved',
            'data' => ['return_id' => 4, 'order_id' => 8],
        ]);

        Sanctum::actingAs($user);

        $notifications = collect($this->getJson('/api/notifications')->assertOk()->json('data'))
            ->keyBy('type');

        $this->assertSame('chat', $notifications['message']['target']['screen']);
        $this->assertSame(
            ['conversation_id' => 12, 'message_id' => 34],
            $notifications['message']['target']['params'],
        );

        $this->assertSame('order', $notifications['order.paid']['target']['screen']);
        $this->assertSame(['order_id' => 8], $notifications['order.paid']['target']['params']);

        $this->assertSame('hire_session', $notifications['hire.session_cancelled']['target']['screen']);
        $this->assertSame(
            ['service_request_id' => 5, 'session_id' => 9],
            $notifications['hire.session_cancelled']['target']['params'],
        );

        $this->assertSame('notifications', $notifications['admin.announcement']['target']['screen']);
        $this->assertSame([], $notifications['admin.announcement']['target']['params']);

        $this->assertSame('ad', $notifications['ad.completed']['target']['screen']);
        $this->assertSame(
            ['ad_id' => 21, 'status' => 'completed', 'refunded' => 500],
            $notifications['ad.completed']['target']['params'],
        );

        $this->assertSame('order', $notifications['shop.return.approved']['target']['screen']);
        $this->assertSame(
            ['order_id' => 8, 'return_id' => 4],
            $notifications['shop.return.approved']['target']['params'],
        );
    }

    public function test_a_single_notification_can_be_opened_and_is_marked_read(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();

        $notification = $owner->userNotifications()->create([
            'type' => 'order.status',
            'title' => 'Order shipped',
            'data' => ['order_id' => 77, 'status' => 'shipped'],
        ]);

        Sanctum::actingAs($other);

        $this->getJson('/api/notifications/'.$notification->id)->assertNotFound();

        Sanctum::actingAs($owner);
        Event::fake([NotificationUpdated::class]);

        $this->getJson('/api/notifications/'.$notification->id)
            ->assertOk()
            ->assertJsonPath('id', $notification->id)
            ->assertJsonPath('is_read', true)
            ->assertJsonPath('target.screen', 'order')
            ->assertJsonPath('target.params.order_id', 77)
            ->assertJsonPath('target.params.status', 'shipped');

        Event::assertDispatched(NotificationUpdated::class, fn (NotificationUpdated $event) => (
            $event->action === 'read'
            && $event->notificationId === $notification->id
            && $event->notification?->isRead() === true
        ));

        $this->assertNotNull($notification->refresh()->read_at);

        $this->getJson('/api/notifications/'.$notification->id)
            ->assertOk()
            ->assertJsonPath('is_read', true);

        Event::assertDispatchedTimes(NotificationUpdated::class, 1);
    }

    public function test_admins_can_broadcast_notifications_and_review_the_feed(): void
    {
        $admin = User::factory()->admin()->create(['email' => 'admin@atutu.test', 'password' => 'secret-pass']);
        $first = User::factory()->create();
        $second = User::factory()->create();
        User::factory()->banned()->create();

        $this->actingAs($admin)
            ->post(route('admin.notifications.broadcast'), [
                'audience' => 'all',
                'type' => 'admin.maintenance',
                'title' => 'Scheduled maintenance',
                'body' => 'The app will be read-only tonight.',
            ])
            ->assertRedirect()
            ->assertSessionHas('status');

        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $first->id,
            'type' => 'admin.maintenance',
        ]);
        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $second->id,
            'type' => 'admin.maintenance',
        ]);
        $this->assertDatabaseMissing('user_notifications', [
            'user_id' => $admin->id,
            'type' => 'admin.maintenance',
        ]);

        $this->get(route('admin.notifications.index'))
            ->assertOk()
            ->assertSee('Scheduled maintenance');

        $this->actingAs($admin)
            ->post(route('admin.notifications.broadcast'), [
                'audience' => 'user',
                'user_id' => $first->id,
                'type' => 'admin.direct',
                'title' => 'Just for you',
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $first->id,
            'type' => 'admin.direct',
        ]);
    }
}
