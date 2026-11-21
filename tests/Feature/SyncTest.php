<?php

namespace Tests\Feature;

use App\Modules\Chat\Models\Conversation;
use App\Modules\Chat\Models\Message;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SyncTest extends TestCase
{
    use RefreshDatabase;

    private function conversation(User $first, User $second): Conversation
    {
        $conversation = Conversation::create([
            'type' => 'direct',
            'direct_key' => Conversation::directKeyFor($first->id, $second->id),
            'created_by' => $first->id,
        ]);

        $conversation->participants()->attach([$first->id, $second->id]);

        return $conversation;
    }

    private function message(Conversation $conversation, User $sender, string $body): Message
    {
        return Message::create([
            'conversation_id' => $conversation->id,
            'user_id' => $sender->id,
            'body' => $body,
            'type' => 'text',
        ]);
    }

    public function test_sync_catches_up_on_messages_after_a_cursor_across_threads(): void
    {
        $me = User::factory()->create();
        $peerA = User::factory()->create();
        $peerB = User::factory()->create();

        $first = $this->conversation($me, $peerA);
        $second = $this->conversation($me, $peerB);
        $hidden = $this->conversation($peerA, $peerB);

        $one = $this->message($first, $peerA, 'One');
        $two = $this->message($second, $peerB, 'Two');
        $three = $this->message($first, $peerA, 'Three');
        $unrelated = $this->message($hidden, $peerB, 'Not mine');

        Sanctum::actingAs($me);

        $response = $this->getJson('/api/messages/sync?after_id='.$one->id.'&limit=1')
            ->assertOk()
            ->assertJsonPath('has_more', true)
            ->assertJsonPath('next_after_id', $two->id)
            ->assertJsonPath('messages.0.id', $two->id);

        $this->assertNotContains(
            $unrelated->id,
            collect($response->json('messages'))->pluck('id')->all(),
        );

        $next = $this->getJson('/api/messages/sync?after_id='.$two->id)
            ->assertOk()
            ->assertJsonPath('has_more', false)
            ->assertJsonPath('messages.0.id', $three->id)
            ->assertJsonPath('next_after_id', $three->id);

        $this->assertSame([$three->id], collect($next->json('messages'))->pluck('id')->all());

        $this->assertSame(
            $three->id,
            (int) $first->participants()->whereKey($me->id)->first()->pivot->last_delivered_message_id,
        );
    }

    public function test_conversation_messages_support_an_after_id_cursor(): void
    {
        $me = User::factory()->create();
        $peer = User::factory()->create();
        $conversation = $this->conversation($me, $peer);

        $one = $this->message($conversation, $peer, 'One');
        $two = $this->message($conversation, $peer, 'Two');
        $three = $this->message($conversation, $peer, 'Three');

        Sanctum::actingAs($me);

        $response = $this->getJson("/api/conversations/{$conversation->id}/messages?after_id={$one->id}")
            ->assertOk()
            ->assertJsonPath('has_more', false);

        $this->assertSame(
            [$two->id, $three->id],
            collect($response->json('data'))->pluck('id')->all(),
        );

        $this->getJson("/api/conversations/{$conversation->id}/messages?after_id={$one->id}&before_id={$three->id}")
            ->assertStatus(422)
            ->assertJsonValidationErrors('after_id');
    }

    public function test_sync_reports_deleted_messages_and_changed_conversations_since_a_timestamp(): void
    {
        $me = User::factory()->create();
        $peer = User::factory()->create();
        $conversation = $this->conversation($me, $peer);
        $message = $this->message($conversation, $peer, 'Delete me');

        $since = now()->subMinute()->toIso8601String();
        $message->delete();

        Sanctum::actingAs($me);

        $this->getJson('/api/messages/sync?since='.urlencode($since))
            ->assertOk()
            ->assertJsonPath('deleted.0.id', $message->id)
            ->assertJsonPath('deleted.0.conversation_id', $conversation->id)
            ->assertJsonPath('conversations.0.id', $conversation->id)
            ->assertJsonPath('conversations.0.unread_count', 0);
    }
}
