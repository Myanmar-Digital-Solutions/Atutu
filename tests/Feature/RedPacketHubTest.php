<?php

namespace Tests\Feature;

use App\Modules\Chat\Models\Conversation;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\RedPacket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RedPacketHubTest extends TestCase
{
    use RefreshDatabase;

    private function conversation(User $first, User $second): Conversation
    {
        $conversation = Conversation::query()->create([
            'type' => 'direct',
            'direct_key' => Conversation::directKeyFor($first->id, $second->id),
            'created_by' => $first->id,
        ]);

        $conversation->participants()->attach([$first->id, $second->id]);

        return $conversation;
    }

    private function packet(User $sender, Conversation $conversation, array $attributes = []): RedPacket
    {
        return RedPacket::query()->create(array_merge([
            'number' => 'R'.uniqid(),
            'sender_id' => $sender->id,
            'conversation_id' => $conversation->id,
            'type' => RedPacket::TYPE_LUCKY,
            'total_amount' => 1000,
            'total_count' => 2,
            'remaining_amount' => 1000,
            'remaining_count' => 2,
            'greeting' => 'Best wishes',
            'status' => RedPacket::STATUS_ACTIVE,
            'expires_at' => now()->addDay(),
        ], $attributes));
    }

    public function test_the_hub_lists_only_packets_the_caller_sent_or_can_open(): void
    {
        $aung = User::factory()->create(['name' => 'Aung Aung']);
        $su = User::factory()->create(['name' => 'Su Su']);
        $other = User::factory()->create(['name' => 'Other User']);
        $stranger = User::factory()->create(['name' => 'Stranger']);

        $conversation = $this->conversation($aung, $su);
        $foreignConversation = $this->conversation($other, $stranger);

        $fromAung = $this->packet($aung, $conversation, ['greeting' => 'For you']);
        $fromSu = $this->packet($su, $conversation, ['greeting' => 'Enjoy']);
        $this->packet($other, $foreignConversation, ['greeting' => 'Unrelated']);

        Sanctum::actingAs($su);

        $this->getJson('/api/v1/red-packets')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $fromSu->id)
            ->assertJsonPath('data.1.id', $fromAung->id)
            ->assertJsonPath('data.1.conversation.title', 'Aung Aung')
            ->assertJsonPath('data.1.is_sender', false)
            ->assertJsonPath('data.1.can_claim', true);

        $this->getJson('/api/v1/red-packets?role=received')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $fromAung->id);

        $this->getJson('/api/v1/red-packets?role=sent')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $fromSu->id);
    }

    public function test_the_hub_filters_active_finished_and_expired_packets(): void
    {
        $aung = User::factory()->create(['name' => 'Aung']);
        $su = User::factory()->create(['name' => 'Su']);
        $conversation = $this->conversation($aung, $su);

        $active = $this->packet($aung, $conversation);
        $finished = $this->packet($aung, $conversation, [
            'status' => RedPacket::STATUS_FINISHED,
            'remaining_amount' => 0,
            'remaining_count' => 0,
        ]);
        $expired = $this->packet($aung, $conversation, [
            'expires_at' => now()->subHour(),
        ]);

        Sanctum::actingAs($su);

        $this->getJson('/api/v1/red-packets?state=active')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $active->id);

        $this->getJson('/api/v1/red-packets?state=finished')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $finished->id);

        $this->getJson('/api/v1/red-packets?state=expired')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $expired->id)
            ->assertJsonPath('data.0.can_claim', false);
    }

    public function test_the_hub_accepts_a_limit_of_up_to_one_hundred(): void
    {
        $aung = User::factory()->create();
        $su = User::factory()->create();
        $conversation = $this->conversation($aung, $su);
        $this->packet($aung, $conversation);

        Sanctum::actingAs($su);

        $this->getJson('/api/v1/red-packets?limit=100')
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $this->getJson('/api/v1/red-packets?limit=101')
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'validation_error')
            ->assertJsonPath(
                'error.details.limit.0',
                'The limit field must not be greater than 100.',
            );
    }

    public function test_the_hub_requires_authentication(): void
    {
        $this->getJson('/api/v1/red-packets')->assertUnauthorized();
    }
}
