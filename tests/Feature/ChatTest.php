<?php

namespace Tests\Feature;

use App\Modules\Chat\Events\MessageSent;
use App\Modules\Chat\Models\Conversation;
use App\Modules\Chat\Models\Message;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ChatTest extends TestCase
{
    use RefreshDatabase;

    private function directConversation(User $me, User $peer): Conversation
    {
        $conversation = Conversation::create([
            'type' => 'direct',
            'direct_key' => Conversation::directKeyFor($me->id, $peer->id),
            'created_by' => $me->id,
        ]);

        $conversation->participants()->attach([$me->id, $peer->id]);

        return $conversation;
    }

    public function test_users_can_be_found_by_phone_or_username(): void
    {
        $me = User::factory()->create(['phone' => '+959100000001']);
        $peer = User::factory()->create(['phone' => '+959100000002', 'username' => 'aung']);

        Sanctum::actingAs($me);

        $this->getJson('/api/users/search?q='.urlencode('+95 9 100 000 002'))
            ->assertOk()
            ->assertJsonPath('id', $peer->id);

        $this->getJson('/api/users/search?q=@aung')
            ->assertOk()
            ->assertJsonPath('id', $peer->id);

        $this->getJson('/api/users/search?q=aung')
            ->assertOk()
            ->assertJsonPath('id', $peer->id);

        $this->getJson('/api/users/search?q=%40AUNG')
            ->assertOk()
            ->assertJsonPath('id', $peer->id);
    }

    public function test_search_returns_404_for_unknown_users_and_never_matches_self(): void
    {
        $me = User::factory()->create(['phone' => '+959100000001', 'username' => 'me']);

        Sanctum::actingAs($me);

        $this->getJson('/api/users/search?q=@nobody')->assertNotFound();
        $this->getJson('/api/users/search?q=me')->assertNotFound();
    }

    public function test_starting_a_direct_conversation_twice_returns_the_same_thread(): void
    {
        $me = User::factory()->create();
        $peer = User::factory()->create();

        Sanctum::actingAs($me);

        $first = $this->postJson('/api/conversations', ['user_id' => $peer->id])
            ->assertCreated()
            ->json();

        $second = $this->postJson('/api/conversations', ['user_id' => $peer->id])
            ->assertOk()
            ->json();

        $this->assertSame($first['id'], $second['id']);
        $this->assertSame($peer->id, $second['peer']['id']);
        $this->assertSame(2, Conversation::sole()->participants()->count());

        Sanctum::actingAs($peer);

        $this->postJson('/api/conversations', ['user_id' => $me->id])
            ->assertOk()
            ->assertJsonPath('id', $first['id']);
    }

    public function test_reopening_a_thread_reports_its_unread_messages(): void
    {
        $me = User::factory()->create();
        $peer = User::factory()->create();
        $conversation = $this->directConversation($me, $peer);

        Sanctum::actingAs($peer);
        $this->postJson("/api/conversations/{$conversation->id}/messages", ['body' => 'One'])->assertCreated();
        $this->postJson("/api/conversations/{$conversation->id}/messages", ['body' => 'Two'])->assertCreated();

        Sanctum::actingAs($me);

        $this->postJson('/api/conversations', ['user_id' => $peer->id])
            ->assertOk()
            ->assertJsonPath('id', $conversation->id)
            ->assertJsonPath('unread_count', 2);
    }

    public function test_a_conversation_with_yourself_is_rejected(): void
    {
        $me = User::factory()->create();

        Sanctum::actingAs($me);

        $this->postJson('/api/conversations', ['user_id' => $me->id])
            ->assertStatus(422)
            ->assertJsonValidationErrors('user_id');
    }

    public function test_sending_a_message_updates_the_thread_and_marks_it_read_for_the_sender(): void
    {
        $me = User::factory()->create(['name' => 'Me']);
        $peer = User::factory()->create(['name' => 'Peer']);
        $conversation = $this->directConversation($me, $peer);

        Event::fake([MessageSent::class]);

        Sanctum::actingAs($me);

        $response = $this->postJson("/api/conversations/{$conversation->id}/messages", [
            'body' => '  Mingalaba  ',
        ]);

        $response->assertCreated()
            ->assertJsonPath('body', 'Mingalaba')
            ->assertJsonPath('sender.id', $me->id)
            ->assertJsonPath('type', 'text');

        $message = Message::sole();

        $this->assertSame($conversation->id, $message->conversation_id);
        $this->assertSame($message->id, $conversation->fresh()->last_message_id);
        $this->assertNotNull($conversation->fresh()->last_message_at);

        $this->assertSame(
            $message->id,
            $conversation->participants()->whereKey($me->id)->first()->pivot->last_read_message_id,
        );

        Event::assertDispatched(MessageSent::class);
    }

    public function test_client_id_makes_sending_idempotent(): void
    {
        $me = User::factory()->create();
        $peer = User::factory()->create();
        $conversation = $this->directConversation($me, $peer);

        Sanctum::actingAs($me);

        $clientId = '11111111-2222-4333-8444-555555555555';
        $payload = ['body' => 'Hello', 'client_id' => $clientId];

        $first = $this->postJson("/api/conversations/{$conversation->id}/messages", $payload)
            ->assertCreated()
            ->json();

        $second = $this->postJson("/api/conversations/{$conversation->id}/messages", $payload)
            ->assertOk()
            ->json();

        $this->assertSame($first['id'], $second['id']);
        $this->assertSame(1, Message::count());
    }

    public function test_client_ids_are_scoped_to_the_sender(): void
    {
        $me = User::factory()->create();
        $peer = User::factory()->create();
        $conversation = $this->directConversation($me, $peer);

        Sanctum::actingAs($me);
        $mine = $this->postJson("/api/conversations/{$conversation->id}/messages", [
            'body' => 'Mine',
            'client_id' => 'same-client-id',
        ])->assertCreated()->json();

        Sanctum::actingAs($peer);
        $theirs = $this->postJson("/api/conversations/{$conversation->id}/messages", [
            'body' => 'Theirs',
            'client_id' => 'same-client-id',
        ])->assertCreated()->json();

        $this->assertNotSame($mine['id'], $theirs['id']);
        $this->assertSame(2, Message::count());
    }

    public function test_outsiders_cannot_read_or_send_messages(): void
    {
        $me = User::factory()->create();
        $peer = User::factory()->create();
        $outsider = User::factory()->create();
        $conversation = $this->directConversation($me, $peer);

        Sanctum::actingAs($outsider);

        $this->getJson("/api/conversations/{$conversation->id}/messages")->assertForbidden();
        $this->postJson("/api/conversations/{$conversation->id}/messages", ['body' => 'Hi'])->assertForbidden();
        $this->postJson("/api/conversations/{$conversation->id}/read")->assertForbidden();

        $this->assertSame(0, Message::count());
    }

    public function test_unread_count_tracks_peer_messages_until_marked_read(): void
    {
        $me = User::factory()->create();
        $peer = User::factory()->create();
        $conversation = $this->directConversation($me, $peer);

        Sanctum::actingAs($peer);
        $this->postJson("/api/conversations/{$conversation->id}/messages", ['body' => 'One'])->assertCreated();
        $this->postJson("/api/conversations/{$conversation->id}/messages", ['body' => 'Two'])->assertCreated();

        Sanctum::actingAs($me);

        $unread = $this->getJson('/api/conversations')->assertOk()->json('data');
        $this->assertCount(1, $unread);
        $this->assertSame(2, $unread[0]['unread_count']);
        $this->assertSame('Two', $unread[0]['last_message']['body']);

        $this->postJson("/api/conversations/{$conversation->id}/read")->assertOk();

        $read = $this->getJson('/api/conversations')->assertOk()->json('data');
        $this->assertSame(0, $read[0]['unread_count']);
    }

    public function test_message_history_is_paginated_newest_first_from_the_api(): void
    {
        $me = User::factory()->create();
        $peer = User::factory()->create();
        $conversation = $this->directConversation($me, $peer);

        $ids = [];
        for ($i = 1; $i <= 55; $i++) {
            $ids[] = $conversation->messages()->create([
                'user_id' => $peer->id,
                'body' => "Message {$i}",
                'type' => 'text',
            ])->id;
        }

        Sanctum::actingAs($me);

        $page = $this->getJson("/api/conversations/{$conversation->id}/messages")
            ->assertOk()
            ->assertJsonPath('has_more', true)
            ->json('data');

        $this->assertCount(50, $page);
        $this->assertSame('Message 6', $page[0]['body']);
        $this->assertSame('Message 55', $page[49]['body']);

        $older = $this->getJson("/api/conversations/{$conversation->id}/messages?before_id={$page[0]['id']}")
            ->assertOk()
            ->assertJsonPath('has_more', false)
            ->json('data');

        $this->assertCount(5, $older);
        $this->assertSame('Message 1', $older[0]['body']);
    }

    public function test_conversations_are_ordered_by_latest_activity(): void
    {
        $me = User::factory()->create();
        $first = User::factory()->create();
        $second = User::factory()->create();
        $firstConversation = $this->directConversation($me, $first);
        $firstConversation->forceFill(['created_at' => now()->subHour()])->save();
        $secondConversation = $this->directConversation($me, $second);

        Sanctum::actingAs($me);

        $this->postJson("/api/conversations/{$secondConversation->id}/messages", ['body' => 'Now'])->assertCreated();

        $conversations = $this->getJson('/api/conversations')->assertOk()->json('data');

        $this->assertSame($secondConversation->id, $conversations[0]['id']);
        $this->assertSame($firstConversation->id, $conversations[1]['id']);
    }
}
