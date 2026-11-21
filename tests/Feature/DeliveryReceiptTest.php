<?php

namespace Tests\Feature;

use App\Modules\Chat\Events\ConversationRead;
use App\Modules\Chat\Events\MessagesDelivered;
use App\Modules\Chat\Events\MessagesRead;
use App\Modules\Chat\Models\Conversation;
use App\Modules\Chat\Models\Message;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DeliveryReceiptTest extends TestCase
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

    public function test_delivered_endpoint_advances_the_marker_and_broadcasts(): void
    {
        $me = User::factory()->create();
        $peer = User::factory()->create();
        $conversation = $this->conversation($me, $peer);
        $first = $this->message($conversation, $peer, 'One');
        $second = $this->message($conversation, $peer, 'Two');

        Event::fake([MessagesDelivered::class]);

        Sanctum::actingAs($me);

        $this->postJson("/api/conversations/{$conversation->id}/delivered", [
            'message_id' => $first->id,
        ])->assertOk()->assertJsonPath('last_delivered_message_id', $first->id);

        $this->assertSame(
            $first->id,
            (int) $conversation->participants()->whereKey($me->id)->first()->pivot->last_delivered_message_id,
        );

        $this->postJson("/api/conversations/{$conversation->id}/delivered")
            ->assertOk()
            ->assertJsonPath('last_delivered_message_id', $second->id);

        Event::assertDispatched(
            MessagesDelivered::class,
            fn (MessagesDelivered $event) => $event->conversationId === $conversation->id
                && $event->userId === $me->id
                && $event->lastDeliveredMessageId === $second->id,
        );
    }

    public function test_reading_a_conversation_also_marks_it_delivered(): void
    {
        $me = User::factory()->create();
        $peer = User::factory()->create();
        $conversation = $this->conversation($me, $peer);
        $message = $this->message($conversation, $peer, 'Hello');

        Event::fake([ConversationRead::class, MessagesRead::class, MessagesDelivered::class]);

        Sanctum::actingAs($me);

        $this->postJson("/api/conversations/{$conversation->id}/read")
            ->assertOk()
            ->assertJsonPath('last_read_message_id', $message->id);

        $pivot = $conversation->participants()->whereKey($me->id)->first()->pivot;

        $this->assertSame($message->id, (int) $pivot->last_read_message_id);
        $this->assertSame($message->id, (int) $pivot->last_delivered_message_id);
        Event::assertDispatched(MessagesRead::class);

        // Reader-owned channels stay in sync even when receipts are off.
        Event::assertDispatched(
            ConversationRead::class,
            fn (ConversationRead $event) => $event->userId === $me->id
                && $event->conversationId === $conversation->id
                && $event->lastReadMessageId === $message->id,
        );
    }

    public function test_conversation_payload_exposes_peer_delivery_state(): void
    {
        $me = User::factory()->create();
        $peer = User::factory()->create();
        $conversation = $this->conversation($me, $peer);
        $message = $this->message($conversation, $peer, 'Hello');

        Sanctum::actingAs($me);
        $this->postJson("/api/conversations/{$conversation->id}/delivered", [
            'message_id' => $message->id,
        ])->assertOk();

        Sanctum::actingAs($peer);

        $this->getJson("/api/conversations/{$conversation->id}")
            ->assertOk()
            ->assertJsonPath('peer_last_delivered_message_id', $message->id)
            ->assertJsonPath('last_delivered_message_id', 0);
    }

    public function test_delivery_rejects_messages_from_another_conversation(): void
    {
        $me = User::factory()->create();
        $peer = User::factory()->create();
        $stranger = User::factory()->create();
        $conversation = $this->conversation($me, $peer);
        $other = $this->conversation($me, $stranger);
        $message = $this->message($other, $stranger, 'Elsewhere');

        Sanctum::actingAs($me);

        $this->postJson("/api/conversations/{$conversation->id}/delivered", [
            'message_id' => $message->id,
        ])->assertStatus(422)->assertJsonValidationErrors('message_id');
    }
}
