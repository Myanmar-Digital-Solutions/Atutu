<?php

namespace Tests\Feature;

use App\Modules\Chat\Events\ConversationRead;
use App\Modules\Chat\Events\MessageSent;
use App\Modules\Chat\Models\Conversation;
use App\Modules\Notifications\Events\NotificationCreated;
use App\Modules\Notifications\Events\NotificationUpdated;
use App\Modules\Notifications\Models\UserNotification;
use App\Modules\Users\Models\User;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BroadcastTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'broadcasting.default' => 'reverb',
            'broadcasting.connections.reverb.key' => 'test-key',
            'broadcasting.connections.reverb.secret' => 'test-secret',
            'broadcasting.connections.reverb.app_id' => '123',
        ]);

        // phpunit boots with the null broadcaster, so channel callbacks must be
        // re-registered onto the reverb connection resolved above.
        require base_path('routes/channels.php');
    }

    private function conversationBetween(User $me, User $peer): Conversation
    {
        $conversation = Conversation::create([
            'type' => 'direct',
            'direct_key' => Conversation::directKeyFor($me->id, $peer->id),
            'created_by' => $me->id,
        ]);

        $conversation->participants()->attach([$me->id, $peer->id]);

        return $conversation;
    }

    public function test_message_sent_broadcasts_on_the_conversation_and_each_participant_channel(): void
    {
        $me = User::factory()->create(['name' => 'Me']);
        $peer = User::factory()->create(['name' => 'Peer']);
        $conversation = $this->conversationBetween($me, $peer);

        $message = $conversation->messages()->create([
            'user_id' => $me->id,
            'body' => 'Hello there',
            'type' => 'text',
        ]);

        $event = new MessageSent($message);

        $this->assertInstanceOf(ShouldBroadcastNow::class, $event);
        $this->assertSame('message.sent', $event->broadcastAs());

        $channels = array_map(fn ($channel) => $channel->name, $event->broadcastOn());
        sort($channels);

        $expected = [
            'private-conversation.'.$conversation->id,
            'private-user.'.$me->id,
            'private-user.'.$peer->id,
        ];
        sort($expected);

        $this->assertSame($expected, $channels);

        $payload = $event->broadcastWith();
        $this->assertSame('Hello there', $payload['message']['body']);
        $this->assertSame($me->id, $payload['message']['sender']['id']);
        $this->assertSame($conversation->id, $payload['message']['conversation_id']);
    }

    public function test_notification_created_broadcasts_only_to_the_owner_channel(): void
    {
        $user = User::factory()->create();

        $notification = UserNotification::create([
            'user_id' => $user->id,
            'type' => 'message',
            'title' => 'New message',
            'data' => ['conversation_id' => 5],
        ]);

        $event = new NotificationCreated($user->id, $notification);

        $this->assertInstanceOf(ShouldBroadcastNow::class, $event);
        $this->assertSame('notification.created', $event->broadcastAs());
        $this->assertSame(
            ['private-user.'.$user->id],
            array_map(fn ($channel) => $channel->name, $event->broadcastOn()),
        );

        $payload = $event->broadcastWith();
        $this->assertSame('notification.created', $payload['event']);
        $this->assertSame($notification->id, $payload['notification']['id']);
        $this->assertFalse($payload['notification']['is_read']);
    }

    public function test_bulk_notification_ping_omits_the_payload(): void
    {
        $user = User::factory()->create();

        $event = new NotificationCreated($user->id);

        $this->assertSame(['event' => 'notification.created'], $event->broadcastWith());
    }

    public function test_notification_created_carries_the_authoritative_unread_count(): void
    {
        $user = User::factory()->create();

        $notification = UserNotification::create([
            'user_id' => $user->id,
            'type' => 'system',
            'title' => 'Hello',
        ]);

        $payload = (new NotificationCreated($user->id, $notification, 3))->broadcastWith();

        $this->assertSame(3, $payload['unread_count']);
        $this->assertSame($notification->id, $payload['notification']['id']);
    }

    public function test_notification_updated_broadcasts_to_the_owner_channel_only(): void
    {
        $user = User::factory()->create();

        $notification = UserNotification::create([
            'user_id' => $user->id,
            'type' => 'message',
            'title' => 'New message',
            'read_at' => now(),
        ]);

        $event = new NotificationUpdated($user->id, 'read', $notification->id, 2, $notification);

        $this->assertInstanceOf(ShouldBroadcastNow::class, $event);
        $this->assertSame('notification.updated', $event->broadcastAs());
        $this->assertSame(
            ['private-user.'.$user->id],
            array_map(fn ($channel) => $channel->name, $event->broadcastOn()),
        );

        $payload = $event->broadcastWith();
        $this->assertSame('notification.updated', $payload['event']);
        $this->assertSame('read', $payload['action']);
        $this->assertSame($notification->id, $payload['notification_id']);
        $this->assertSame(2, $payload['unread_count']);
        $this->assertTrue($payload['notification']['is_read']);
    }

    public function test_deleted_notification_update_omits_the_model(): void
    {
        $payload = (new NotificationUpdated(5, 'deleted', 9, 0))->broadcastWith();

        $this->assertSame('deleted', $payload['action']);
        $this->assertSame(9, $payload['notification_id']);
        $this->assertArrayNotHasKey('notification', $payload);
    }

    public function test_conversation_read_broadcasts_to_the_readers_devices_only(): void
    {
        $user = User::factory()->create();
        $readAt = now()->toIso8601String();

        $event = new ConversationRead($user->id, 42, 100, $readAt);

        $this->assertInstanceOf(ShouldBroadcastNow::class, $event);
        $this->assertSame('conversation.read', $event->broadcastAs());
        $this->assertSame(
            ['private-user.'.$user->id],
            array_map(fn ($channel) => $channel->name, $event->broadcastOn()),
        );
        $this->assertSame([
            'event' => 'conversation.read',
            'conversation_id' => 42,
            'last_read_message_id' => 100,
            'read_at' => $readAt,
        ], $event->broadcastWith());
    }

    public function test_participants_can_authorize_private_conversation_channel(): void
    {
        $me = User::factory()->create();
        $peer = User::factory()->create();
        $conversation = $this->conversationBetween($me, $peer);

        Sanctum::actingAs($me);

        $this->postJson('/api/broadcasting/auth', [
            'socket_id' => '1234.5678',
            'channel_name' => 'private-conversation.'.$conversation->id,
        ])
            ->assertOk()
            ->assertJsonStructure(['auth']);
    }

    public function test_outsiders_cannot_authorize_a_conversation_channel(): void
    {
        $me = User::factory()->create();
        $peer = User::factory()->create();
        $outsider = User::factory()->create();
        $conversation = $this->conversationBetween($me, $peer);

        Sanctum::actingAs($outsider);

        $this->postJson('/api/broadcasting/auth', [
            'socket_id' => '1234.5678',
            'channel_name' => 'private-conversation.'.$conversation->id,
        ])->assertForbidden();
    }

    public function test_users_can_only_authorize_their_own_private_channel(): void
    {
        $me = User::factory()->create();
        $peer = User::factory()->create();

        Sanctum::actingAs($me);

        $this->postJson('/api/broadcasting/auth', [
            'socket_id' => '1234.5678',
            'channel_name' => 'private-user.'.$me->id,
        ])
            ->assertOk()
            ->assertJsonStructure(['auth']);

        $this->postJson('/api/broadcasting/auth', [
            'socket_id' => '1234.5678',
            'channel_name' => 'private-user.'.$peer->id,
        ])->assertForbidden();
    }

    public function test_broadcast_auth_requires_authentication(): void
    {
        $me = User::factory()->create();

        $this->postJson('/api/broadcasting/auth', [
            'socket_id' => '1234.5678',
            'channel_name' => 'private-user.'.$me->id,
        ])->assertUnauthorized();
    }
}
