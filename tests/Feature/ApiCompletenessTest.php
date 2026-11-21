<?php

namespace Tests\Feature;

use App\Modules\Chat\Models\Conversation;
use App\Modules\Chat\Models\Message;
use App\Modules\Contacts\Models\Contact;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ApiCompletenessTest extends TestCase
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

    public function test_profiles_can_be_fetched_by_username_or_id(): void
    {
        $me = User::factory()->create();
        $peer = User::factory()->create(['username' => 'thiri']);

        Sanctum::actingAs($me);

        $this->getJson('/api/users/thiri')
            ->assertOk()
            ->assertJsonPath('id', $peer->id);

        $this->getJson("/api/users/{$peer->id}")
            ->assertOk()
            ->assertJsonPath('id', $peer->id);

        $this->getJson('/api/users/missing')->assertNotFound();
    }

    public function test_contacts_can_be_deleted_individually_and_entirely(): void
    {
        $me = User::factory()->create();
        $other = User::factory()->create();

        $mine = Contact::create([
            'user_id' => $me->id,
            'name' => 'Mine',
            'phone' => '+959100000010',
            'last_synced_at' => now(),
        ]);

        $theirs = Contact::create([
            'user_id' => $other->id,
            'name' => 'Theirs',
            'phone' => '+959100000011',
            'last_synced_at' => now(),
        ]);

        Sanctum::actingAs($me);

        $this->deleteJson("/api/contacts/{$theirs->id}")->assertNotFound();
        $this->deleteJson("/api/contacts/{$mine->id}")->assertNoContent();
        $this->assertDatabaseMissing('contacts', ['id' => $mine->id]);

        Contact::create([
            'user_id' => $me->id,
            'name' => 'Second',
            'phone' => '+959100000012',
            'last_synced_at' => now(),
        ]);

        $this->deleteJson('/api/contacts')->assertNoContent();
        $this->assertSame(0, Contact::where('user_id', $me->id)->count());
        $this->assertSame(1, Contact::where('user_id', $other->id)->count());
    }

    public function test_direct_conversations_can_be_deleted_for_one_user_and_reopened(): void
    {
        $me = User::factory()->create();
        $peer = User::factory()->create();
        $conversation = $this->directConversation($me, $peer);

        Sanctum::actingAs($me);

        $this->deleteJson("/api/conversations/{$conversation->id}")->assertNoContent();
        $this->assertDatabaseMissing('conversation_user', [
            'conversation_id' => $conversation->id,
            'user_id' => $me->id,
        ]);
        $this->assertDatabaseHas('conversations', ['id' => $conversation->id]);

        $this->getJson('/api/conversations')
            ->assertOk()
            ->assertJsonMissing(['id' => $conversation->id]);

        $this->postJson('/api/conversations', ['user_id' => $peer->id])
            ->assertOk()
            ->assertJsonPath('id', $conversation->id);

        $this->assertDatabaseHas('conversation_user', [
            'conversation_id' => $conversation->id,
            'user_id' => $me->id,
        ]);

        $this->deleteJson("/api/conversations/{$conversation->id}")->assertNoContent();

        Sanctum::actingAs($peer);

        $this->deleteJson("/api/conversations/{$conversation->id}")->assertNoContent();
        $this->assertDatabaseMissing('conversations', ['id' => $conversation->id]);
    }

    public function test_groups_cannot_be_deleted_through_the_conversation_endpoint(): void
    {
        $me = User::factory()->create();
        $peer = User::factory()->create();

        $group = Conversation::create([
            'type' => 'group',
            'title' => 'Team',
            'created_by' => $me->id,
        ]);
        $group->participants()->attach([$me->id, $peer->id]);

        Sanctum::actingAs($me);

        $this->deleteJson("/api/conversations/{$group->id}")->assertUnprocessable();
        $this->assertDatabaseHas('conversations', ['id' => $group->id]);
    }

    public function test_reactions_can_be_removed(): void
    {
        $me = User::factory()->create();
        $peer = User::factory()->create();
        $conversation = $this->directConversation($me, $peer);

        $message = Message::create([
            'conversation_id' => $conversation->id,
            'user_id' => $peer->id,
            'body' => 'Hello',
            'type' => 'text',
        ]);

        Sanctum::actingAs($me);

        $this->postJson("/api/conversations/{$conversation->id}/messages/{$message->id}/reactions", [
            'emoji' => '👍',
        ])->assertOk();

        $this->assertDatabaseHas('message_reactions', [
            'message_id' => $message->id,
            'user_id' => $me->id,
        ]);

        $this->deleteJson("/api/conversations/{$conversation->id}/messages/{$message->id}/reactions")
            ->assertNoContent();

        $this->assertDatabaseMissing('message_reactions', [
            'message_id' => $message->id,
            'user_id' => $me->id,
        ]);
    }

    public function test_call_history_and_report_aliases_are_available(): void
    {
        $me = User::factory()->create();

        Sanctum::actingAs($me);

        $this->getJson('/api/calls/history')->assertOk();
        $this->getJson('/api/reports/mine')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_reports_can_be_created_and_listed_for_the_reporter(): void
    {
        $me = User::factory()->create();
        $target = User::factory()->create();

        Sanctum::actingAs($me);

        $created = $this->postJson('/api/reports', [
            'target_type' => 'user',
            'target_id' => $target->id,
            'category' => 'fraud',
            'description' => 'Impersonating a business account.',
        ])
            ->assertCreated()
            ->assertJsonPath('category', 'fraud')
            ->json();

        $this->getJson('/api/reports/mine')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $created['id']);

        $this->postJson('/api/reports', [
            'target_type' => 'user',
            'target_id' => $target->id,
            'category' => 'fraud',
        ])->assertUnprocessable();

        $this->postJson('/api/reports', [
            'target_type' => 'user',
            'target_id' => $me->id,
            'category' => 'spam',
        ])->assertUnprocessable();

        $this->postJson('/api/reports', [
            'target_type' => 'user',
            'target_id' => $target->id,
            'category' => 'not_a_category',
        ])->assertUnprocessable();
    }
}
