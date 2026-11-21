<?php

namespace Tests\Feature;

use App\Modules\Calls\Models\Call;
use App\Modules\Chat\Events\ConversationPinned;
use App\Modules\Chat\Events\MessageDeleted;
use App\Modules\Chat\Events\MessageReactionUpdated;
use App\Modules\Chat\Models\Conversation;
use App\Modules\Chat\Models\Message;
use App\Modules\Chat\Models\MessageReaction;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MessageActionsTest extends TestCase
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

    private function messageIn(Conversation $conversation, User $sender, string $body = 'Hello'): Message
    {
        return $conversation->messages()->create([
            'user_id' => $sender->id,
            'body' => $body,
            'type' => 'text',
        ]);
    }

    public function test_a_message_can_reply_to_another_message_in_the_same_thread(): void
    {
        Event::fake([\App\Modules\Chat\Events\MessageSent::class]);

        $me = User::factory()->create();
        $peer = User::factory()->create();
        $conversation = $this->directConversation($me, $peer);
        $original = $this->messageIn($conversation, $peer, 'Original');

        Sanctum::actingAs($me);

        $this->postJson("/api/conversations/{$conversation->id}/messages", [
            'body' => 'Reply body',
            'reply_to_id' => $original->id,
        ])
            ->assertCreated()
            ->assertJsonPath('reply_to_id', $original->id)
            ->assertJsonPath('reply_to.id', $original->id)
            ->assertJsonPath('reply_to.body', 'Original')
            ->assertJsonPath('reply_to.sender_name', $peer->name);
    }

    public function test_replies_to_messages_in_another_thread_are_rejected(): void
    {
        $me = User::factory()->create();
        $peer = User::factory()->create();
        $other = User::factory()->create();
        $conversation = $this->directConversation($me, $peer);
        $foreign = $this->directConversation($me, $other);
        $foreignMessage = $this->messageIn($foreign, $other);

        Sanctum::actingAs($me);

        $this->postJson("/api/conversations/{$conversation->id}/messages", [
            'body' => 'Reply body',
            'reply_to_id' => $foreignMessage->id,
        ])->assertJsonValidationErrors('reply_to_id');
    }

    public function test_reactions_toggle_and_aggregate_per_emoji(): void
    {
        Event::fake([MessageReactionUpdated::class]);

        $me = User::factory()->create();
        $peer = User::factory()->create();
        $conversation = $this->directConversation($me, $peer);
        $message = $this->messageIn($conversation, $peer);
        $url = "/api/conversations/{$conversation->id}/messages/{$message->id}/reactions";

        Sanctum::actingAs($me);
        $this->postJson($url, ['emoji' => '👍'])
            ->assertOk()
            ->assertJsonPath('reactions.0.emoji', '👍')
            ->assertJsonPath('reactions.0.count', 1)
            ->assertJsonPath('reactions.0.user_ids.0', $me->id);

        Sanctum::actingAs($peer);
        $this->postJson($url, ['emoji' => '👍'])
            ->assertOk()
            ->assertJsonPath('reactions.0.count', 2);

        $this->assertSame(2, MessageReaction::where('message_id', $message->id)->count());
        Event::assertDispatched(MessageReactionUpdated::class);

        Sanctum::actingAs($me);
        $this->postJson($url, ['emoji' => '👍'])->assertOk();
        $this->assertSame(
            [$peer->id],
            MessageReaction::where('message_id', $message->id)->pluck('user_id')->all(),
        );

        $this->postJson($url, ['emoji' => '👍'])->assertOk();
        $this->assertSame(2, MessageReaction::where('message_id', $message->id)->count());
    }

    public function test_messages_can_be_deleted_and_pins_are_cleared(): void
    {
        Event::fake([MessageDeleted::class, ConversationPinned::class]);

        $me = User::factory()->create();
        $peer = User::factory()->create();
        $conversation = $this->directConversation($me, $peer);
        $message = $this->messageIn($conversation, $me);

        Sanctum::actingAs($peer);
        $this->postJson("/api/conversations/{$conversation->id}/pin", [
            'message_id' => $message->id,
        ])->assertOk();

        $this->postJson("/api/conversations/{$conversation->id}/messages/{$message->id}/reactions", [
            'emoji' => '🔥',
        ])->assertOk();

        Sanctum::actingAs($me);
        $this->deleteJson("/api/conversations/{$conversation->id}/messages/{$message->id}")
            ->assertNoContent();

        $this->assertSoftDeleted('messages', ['id' => $message->id]);
        $this->assertNull($conversation->fresh()->pinned_message_id);

        $this->getJson("/api/conversations/{$conversation->id}/messages")
            ->assertOk()
            ->assertJsonCount(0, 'data');

        Event::assertDispatched(MessageDeleted::class);
        Event::assertDispatched(
            ConversationPinned::class,
            fn (ConversationPinned $event) => $event->pinnedMessage === null,
        );
    }

    public function test_only_the_author_can_delete_a_message(): void
    {
        $me = User::factory()->create();
        $peer = User::factory()->create();
        $conversation = $this->directConversation($me, $peer);
        $message = $this->messageIn($conversation, $me);

        Sanctum::actingAs($peer);

        $this->deleteJson("/api/conversations/{$conversation->id}/messages/{$message->id}")
            ->assertForbidden();

        $this->assertNotSoftDeleted('messages', ['id' => $message->id]);
    }

    public function test_participants_can_pin_and_unpin_a_message(): void
    {
        Event::fake([ConversationPinned::class]);

        $me = User::factory()->create();
        $peer = User::factory()->create();
        $conversation = $this->directConversation($me, $peer);
        $message = $this->messageIn($conversation, $peer);

        Sanctum::actingAs($me);

        $this->postJson("/api/conversations/{$conversation->id}/pin", ['message_id' => $message->id])
            ->assertOk()
            ->assertJsonPath('pinned_message.id', $message->id);

        $this->assertSame($message->id, $conversation->fresh()->pinned_message_id);
        $this->assertNotNull($conversation->fresh()->pinned_at);

        $this->getJson('/api/conversations')
            ->assertOk()
            ->assertJsonPath('data.0.pinned_message.id', $message->id);

        $this->deleteJson("/api/conversations/{$conversation->id}/pin")
            ->assertOk()
            ->assertJsonPath('pinned_message', null);

        $this->assertNull($conversation->fresh()->pinned_message_id);
        Event::assertDispatchedTimes(ConversationPinned::class, 2);
    }

    public function test_messages_can_be_forwarded_to_other_conversations(): void
    {
        Event::fake([\App\Modules\Chat\Events\MessageSent::class]);

        $me = User::factory()->create();
        $peer = User::factory()->create();
        $other = User::factory()->create();
        $source = $this->directConversation($me, $peer);
        $target = $this->directConversation($me, $other);
        $message = $this->messageIn($source, $peer, 'Forward me');

        Sanctum::actingAs($me);

        $this->postJson(
            "/api/conversations/{$source->id}/messages/{$message->id}/forward",
            ['conversation_ids' => [$target->id]],
        )
            ->assertCreated()
            ->assertJsonPath('data.0.body', 'Forward me')
            ->assertJsonPath('data.0.conversation_id', $target->id);

        $this->assertSame(1, $target->messages()->count());
        $this->assertSame($message->body, $target->messages()->sole()->body);
        $this->assertSame($target->messages()->sole()->id, $target->fresh()->last_message_id);
    }

    public function test_forwarding_requires_membership_in_the_target_conversation(): void
    {
        $me = User::factory()->create();
        $peer = User::factory()->create();
        $strangerA = User::factory()->create();
        $strangerB = User::factory()->create();
        $source = $this->directConversation($me, $peer);
        $foreign = $this->directConversation($strangerA, $strangerB);
        $message = $this->messageIn($source, $me);

        Sanctum::actingAs($me);

        $this->postJson(
            "/api/conversations/{$source->id}/messages/{$message->id}/forward",
            ['conversation_ids' => [$foreign->id]],
        )->assertForbidden();

        $this->assertSame(0, $foreign->messages()->count());
    }

    public function test_call_history_lists_only_my_calls_newest_first(): void
    {
        $me = User::factory()->create();
        $peer = User::factory()->create();
        $strangerA = User::factory()->create();
        $strangerB = User::factory()->create();
        $mine = $this->directConversation($me, $peer);
        $theirs = $this->directConversation($strangerA, $strangerB);

        $first = Call::create([
            'conversation_id' => $mine->id,
            'caller_id' => $me->id,
            'callee_id' => $peer->id,
            'status' => Call::STATUS_ENDED,
            'ended_reason' => 'ended',
            'ended_at' => now(),
        ]);
        $second = Call::create([
            'conversation_id' => $mine->id,
            'caller_id' => $peer->id,
            'callee_id' => $me->id,
            'status' => Call::STATUS_ENDED,
            'ended_reason' => 'rejected',
            'ended_at' => now(),
        ]);
        Call::create([
            'conversation_id' => $theirs->id,
            'caller_id' => $strangerA->id,
            'callee_id' => $strangerB->id,
            'status' => Call::STATUS_ENDED,
            'ended_reason' => 'ended',
            'ended_at' => now(),
        ]);

        Sanctum::actingAs($me);

        $this->getJson('/api/calls')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $second->id)
            ->assertJsonPath('data.1.id', $first->id)
            ->assertJsonPath('data.0.caller.id', $peer->id)
            ->assertJsonPath('data.0.callee.id', $me->id);
    }
}
