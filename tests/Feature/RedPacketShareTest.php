<?php

namespace Tests\Feature;

use App\Modules\Chat\Models\Conversation;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\RedPacket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RedPacketShareTest extends TestCase
{
    use RefreshDatabase;

    private function fund(User $user, int $amount): void
    {
        Sanctum::actingAs($user);

        $method = $this->postJson('/api/payment-methods', [
            'type' => 'card',
            'card_number' => '4242424242424242',
            'exp_month' => 12,
            'exp_year' => now()->year + 2,
            'cvv' => '123',
        ])->assertCreated()->json('id');

        $this->postJson('/api/wallet/topups', [
            'amount' => $amount,
            'payment_method_id' => $method,
        ])->assertCreated();
    }

    private function balance(User $user): int
    {
        return (int) $user->wallet()->firstOrCreate([], [
            'balance' => 0,
            'currency' => 'ATT',
        ])->balance;
    }

    public function test_a_user_can_create_a_shareable_red_packet_with_a_code(): void
    {
        $sender = User::factory()->create();
        $this->fund($sender, 3000);

        Sanctum::actingAs($sender);
        $payload = $this->postJson('/api/red-packets', [
            'total_amount' => 2000,
            'count' => 4,
            'greeting' => 'Lucky draw',
            'type' => 'lucky',
        ])
            ->assertCreated()
            ->assertJsonPath('red_packet.is_shared', true)
            ->assertJsonPath('red_packet.conversation_id', null)
            ->assertJsonPath('red_packet.remaining_count', 4)
            ->json();

        $code = $payload['red_packet']['share_code'];

        $this->assertMatchesRegularExpression('/^[A-Z0-9]{8}$/', $code);
        $this->assertSame(1000, $this->balance($sender));
        $this->assertDatabaseHas('red_packets', [
            'id' => $payload['red_packet']['id'],
            'share_code' => $code,
            'conversation_id' => null,
            'message_id' => null,
        ]);
    }

    public function test_anyone_with_the_code_can_claim_once_until_the_packet_is_empty(): void
    {
        $sender = User::factory()->create();
        $first = User::factory()->create();
        $second = User::factory()->create();
        $this->fund($sender, 5000);

        Sanctum::actingAs($sender);
        $payload = $this->postJson('/api/red-packets', [
            'total_amount' => 2000,
            'count' => 2,
            'type' => 'equal',
        ])->assertCreated()->json();

        $code = $payload['red_packet']['share_code'];
        $packetId = $payload['red_packet']['id'];

        // Sequential ids are not a shortcut: without the code there is no
        // way to view or claim a shared packet.
        $stranger = User::factory()->create();
        Sanctum::actingAs($stranger);
        $this->getJson('/api/red-packets/'.$packetId)->assertNotFound();
        $this->getJson('/api/red-packets/'.$packetId.'/claims')->assertNotFound();
        $this->postJson('/api/red-packets/'.$packetId.'/claim')->assertNotFound();

        Sanctum::actingAs($first);
        $this->getJson('/api/red-packets/code/'.strtolower($code))
            ->assertOk()
            ->assertJsonPath('red_packet.share_code', $code)
            ->assertJsonPath('red_packet.can_claim', true);

        $this->postJson('/api/red-packets/code/'.$code.'/claim')
            ->assertOk()
            ->assertJsonPath('claim.amount', 1000)
            ->assertJsonPath('red_packet.claimed_by_me', true)
            ->assertJsonPath('red_packet.remaining_count', 1);

        // A claimer can revisit the packet in their hub afterwards.
        $this->getJson('/api/red-packets/'.$packetId)->assertOk();

        // Opening again returns the original claim instead of paying twice.
        $this->postJson('/api/red-packets/code/'.$code.'/claim')
            ->assertOk()
            ->assertJsonPath('claim.amount', 1000)
            ->assertJsonPath('red_packet.remaining_count', 1);

        Sanctum::actingAs($second);
        $this->postJson('/api/red-packets/code/'.$code.'/claim')
            ->assertOk()
            ->assertJsonPath('claim.amount', 1000);

        $this->getJson('/api/red-packets/code/'.$code)
            ->assertOk()
            ->assertJsonPath('red_packet.status', RedPacket::STATUS_FINISHED)
            ->assertJsonPath('red_packet.remaining_count', 0)
            ->assertJsonPath('red_packet.can_claim', false);

        $this->assertSame(1000, $this->balance($first));
        $this->assertSame(1000, $this->balance($second));
        $this->assertSame(3000, $this->balance($sender));
    }

    public function test_the_sender_cannot_claim_their_own_shareable_packet(): void
    {
        $sender = User::factory()->create();
        $this->fund($sender, 2000);

        Sanctum::actingAs($sender);
        $code = $this->postJson('/api/red-packets', [
            'total_amount' => 1000,
            'count' => 1,
        ])->assertCreated()->json('red_packet.share_code');

        $this->postJson('/api/red-packets/code/'.$code.'/claim')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('red_packet');

        $this->assertSame(1000, $this->balance($sender));
    }

    public function test_unknown_share_codes_are_not_found(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/red-packets/code/ZZZZZZZZ')->assertNotFound();
        $this->postJson('/api/red-packets/code/ZZZZZZZZ/claim')->assertNotFound();

        // Short or malformed codes must be handled as unknown packets, not as
        // an unmatched route with a framework 404 message.
        $this->getJson('/api/red-packets/code/111')
            ->assertNotFound()
            ->assertJsonPath('message', 'Red packet not found.');
        $this->postJson('/api/red-packets/code/111/claim')->assertNotFound();
    }

    public function test_share_codes_require_authentication(): void
    {
        $this->getJson('/api/red-packets/code/ABCD2345')->assertUnauthorized();
    }

    public function test_the_hub_lists_shareable_packets_only_for_the_sender_and_claimers(): void
    {
        $sender = User::factory()->create();
        $claimer = User::factory()->create();
        $stranger = User::factory()->create();
        $this->fund($sender, 3000);

        Sanctum::actingAs($sender);
        $code = $this->postJson('/api/red-packets', [
            'total_amount' => 2000,
            'count' => 2,
            'type' => 'equal',
        ])->assertCreated()->json('red_packet.share_code');

        Sanctum::actingAs($sender);
        $this->getJson('/api/red-packets?role=sent')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.share_code', $code);

        Sanctum::actingAs($claimer);
        $this->getJson('/api/red-packets')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->postJson('/api/red-packets/code/'.$code.'/claim')->assertOk();
        $this->getJson('/api/red-packets?role=received')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.share_code', $code);

        Sanctum::actingAs($stranger);
        $this->getJson('/api/red-packets')
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_unclaimed_shareable_packet_money_returns_to_the_sender_when_expired(): void
    {
        $sender = User::factory()->create();
        $claimant = User::factory()->create();
        $this->fund($sender, 5000);

        Sanctum::actingAs($sender);
        $payload = $this->postJson('/api/red-packets', [
            'total_amount' => 2000,
            'count' => 2,
            'type' => 'lucky',
        ])->assertCreated()->json();

        /** @var RedPacket $packet */
        $packet = RedPacket::query()->findOrFail($payload['red_packet']['id']);
        $packet->forceFill(['expires_at' => now()->subMinute()])->save();

        Sanctum::actingAs($claimant);
        $this->postJson('/api/red-packets/code/'.$packet->share_code.'/claim')
            ->assertUnprocessable();

        $this->assertSame(5000, $this->balance($sender));
        $this->assertSame(0, $this->balance($claimant));
        $this->assertSame(RedPacket::STATUS_EXPIRED, $packet->refresh()->status);
    }

    public function test_lucky_split_pays_out_exactly_the_total_in_whole_units(): void
    {
        $sender = User::factory()->create();
        $this->fund($sender, 2000);

        Sanctum::actingAs($sender);
        $payload = $this->postJson('/api/red-packets', [
            'total_amount' => 1000,
            'count' => 7,
            'type' => 'lucky',
        ])->assertCreated()->json();

        $code = $payload['red_packet']['share_code'];
        $claims = [];

        for ($index = 0; $index < 7; $index++) {
            Sanctum::actingAs(User::factory()->create());
            $claims[] = $this->postJson('/api/red-packets/code/'.strtolower($code).'/claim')
                ->assertOk()
                ->json('claim.amount');
        }

        $this->assertSame(1000, array_sum($claims));
        $this->assertGreaterThanOrEqual(1, min($claims));

        Sanctum::actingAs($sender);
        $this->getJson('/api/red-packets/'.$payload['red_packet']['id'])
            ->assertOk()
            ->assertJsonPath('red_packet.status', RedPacket::STATUS_FINISHED)
            ->assertJsonPath('red_packet.remaining_amount', 0)
            ->assertJsonPath('red_packet.remaining_count', 0);
    }

    public function test_equal_split_distributes_remainder_units_exactly(): void
    {
        $sender = User::factory()->create();
        $this->fund($sender, 1000);

        Sanctum::actingAs($sender);
        $code = $this->postJson('/api/red-packets', [
            'total_amount' => 1000,
            'count' => 3,
            'type' => 'equal',
        ])->assertCreated()->json('red_packet.share_code');

        $claims = [];

        for ($index = 0; $index < 3; $index++) {
            Sanctum::actingAs(User::factory()->create());
            $claims[] = $this->postJson('/api/red-packets/code/'.$code.'/claim')
                ->assertOk()
                ->json('claim.amount');
        }

        sort($claims);

        $this->assertSame([333, 333, 334], $claims);
    }

    public function test_expiry_refunds_only_the_unclaimed_remainder(): void
    {
        $sender = User::factory()->create();
        $claimant = User::factory()->create();
        $this->fund($sender, 5000);

        Sanctum::actingAs($sender);
        $payload = $this->postJson('/api/red-packets', [
            'total_amount' => 1000,
            'count' => 4,
            'type' => 'lucky',
        ])->assertCreated()->json();

        $packetId = $payload['red_packet']['id'];
        $code = $payload['red_packet']['share_code'];

        Sanctum::actingAs($claimant);
        $claimed = $this->postJson('/api/red-packets/code/'.$code.'/claim')
            ->assertOk()
            ->json('claim.amount');

        /** @var RedPacket $packet */
        $packet = RedPacket::query()->findOrFail($packetId);
        $packet->forceFill(['expires_at' => now()->subMinute()])->save();

        Sanctum::actingAs(User::factory()->create());
        $this->postJson('/api/red-packets/code/'.$code.'/claim')->assertUnprocessable();

        $this->assertSame(5000 - $claimed, $this->balance($sender));
        $this->assertSame($claimed, $this->balance($claimant));
        $this->assertSame(RedPacket::STATUS_EXPIRED, $packet->refresh()->status);
        $this->assertSame(0, $packet->remaining_amount);
    }

    public function test_share_codes_are_unique_and_avoid_ambiguous_characters(): void
    {
        $sender = User::factory()->create();
        $this->fund($sender, 1000);

        Sanctum::actingAs($sender);
        $codes = [];

        for ($index = 0; $index < 8; $index++) {
            $codes[] = $this->postJson('/api/red-packets', [
                'total_amount' => 100,
                'count' => 1,
            ])->assertCreated()->json('red_packet.share_code');
        }

        $this->assertCount(8, array_unique($codes));

        foreach ($codes as $code) {
            $this->assertMatchesRegularExpression('/^[A-HJ-NP-Z2-9]{8}$/', $code);
        }
    }

    public function test_a_finished_packet_cannot_be_claimed_again(): void
    {
        $sender = User::factory()->create();
        $first = User::factory()->create();
        $this->fund($sender, 1000);

        Sanctum::actingAs($sender);
        $code = $this->postJson('/api/red-packets', [
            'total_amount' => 1000,
            'count' => 1,
            'type' => 'equal',
        ])->assertCreated()->json('red_packet.share_code');

        Sanctum::actingAs($first);
        $this->postJson('/api/red-packets/code/'.$code.'/claim')
            ->assertOk()
            ->assertJsonPath('claim.amount', 1000);

        Sanctum::actingAs(User::factory()->create());
        $this->postJson('/api/red-packets/code/'.$code.'/claim')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('red_packet');
    }

    public function test_chat_red_packets_remain_private_to_the_conversation(): void
    {
        $sender = User::factory()->create();
        $member = User::factory()->create();
        $outsider = User::factory()->create();
        $conversation = Conversation::query()->create([
            'type' => 'direct',
            'direct_key' => Conversation::directKeyFor($sender->id, $member->id),
            'created_by' => $sender->id,
        ]);
        $conversation->participants()->attach([$sender->id, $member->id]);

        $this->fund($sender, 2000);

        Sanctum::actingAs($sender);
        $id = $this->postJson('/api/conversations/'.$conversation->id.'/red-packets', [
            'total_amount' => 1000,
            'count' => 1,
        ])->assertCreated()->json('red_packet.id');

        Sanctum::actingAs($outsider);
        $this->getJson('/api/red-packets/'.$id)->assertNotFound();
        $this->postJson('/api/red-packets/'.$id.'/claim')->assertNotFound();
    }
}
