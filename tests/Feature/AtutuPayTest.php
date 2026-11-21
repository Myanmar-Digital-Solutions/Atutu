<?php

namespace Tests\Feature;

use App\Modules\Chat\Events\MessageSent;
use App\Modules\Chat\Events\MessageUpdated;
use App\Modules\Chat\Models\Conversation;
use App\Modules\Chat\Models\Message;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\RedPacket;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Models\WalletTransfer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AtutuPayTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake([MessageSent::class, MessageUpdated::class]);
    }

    private function directConversation(User $first, User $second): Conversation
    {
        $conversation = Conversation::query()->create([
            'type' => 'direct',
            'direct_key' => Conversation::directKeyFor($first->id, $second->id),
            'created_by' => $first->id,
        ]);

        $conversation->participants()->attach([$first->id, $second->id]);

        return $conversation;
    }

    private function groupConversation(User ...$users): Conversation
    {
        $conversation = Conversation::query()->create([
            'type' => 'group',
            'title' => 'Lucky group',
            'created_by' => $users[0]->id,
        ]);

        $conversation->participants()->attach(array_map(
            fn (User $user) => $user->id,
            $users,
        ));

        return $conversation;
    }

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

    private function transfer(User $sender, User $recipient, Conversation $conversation, int $amount, ?string $note = null): array
    {
        Sanctum::actingAs($sender);

        return $this->postJson('/api/wallet/transfers', [
            'recipient_id' => $recipient->id,
            'conversation_id' => $conversation->id,
            'amount' => $amount,
            'note' => $note,
        ])->assertCreated()->json();
    }

    public function test_a_chat_transfer_is_held_until_the_recipient_accepts(): void
    {
        $sender = User::factory()->create(['name' => 'Aung']);
        $recipient = User::factory()->create(['name' => 'Su']);
        $conversation = $this->directConversation($sender, $recipient);

        $this->fund($sender, 10000);

        $payload = $this->transfer($sender, $recipient, $conversation, 2500, 'Tickets');

        $this->assertSame('pending', $payload['transfer']['status']);
        $this->assertSame('transfer', $payload['message']['type']);
        $this->assertSame($recipient->id, $payload['message']['transfer']['recipient']['id']);
        $this->assertSame('pending', $payload['message']['transfer']['status']);
        $this->assertSame(7500, $this->balance($sender));
        $this->assertSame(0, $this->balance($recipient));

        Sanctum::actingAs($recipient);

        $accepted = $this->postJson('/api/wallet/transfers/'.$payload['transfer']['id'].'/accept')
            ->assertOk()
            ->assertJsonPath('transfer.status', 'accepted')
            ->assertJsonPath('message.transfer.status', 'accepted')
            ->json();

        $this->assertSame('accepted', $accepted['transfer']['status']);
        $this->assertSame(2500, $this->balance($recipient));
        $this->assertSame(7500, $this->balance($sender));

        $this->getJson('/api/conversations/'.$conversation->id.'/messages')
            ->assertOk()
            ->assertJsonPath('data.0.type', 'transfer')
            ->assertJsonPath('data.0.transfer.status', 'accepted');

        $this->assertDatabaseHas('wallet_transactions', [
            'user_id' => $sender->id,
            'reason' => WalletTransaction::REASON_TRANSFER_OUT,
            'amount' => 2500,
        ]);
        $this->assertDatabaseHas('wallet_transactions', [
            'user_id' => $recipient->id,
            'reason' => WalletTransaction::REASON_TRANSFER_IN,
            'amount' => 2500,
        ]);
    }

    public function test_only_the_recipient_can_accept_and_a_pending_transfer_can_be_returned(): void
    {
        $sender = User::factory()->create();
        $recipient = User::factory()->create();
        $stranger = User::factory()->create();
        $conversation = $this->directConversation($sender, $recipient);

        $this->fund($sender, 5000);
        $payload = $this->transfer($sender, $recipient, $conversation, 1200);

        Sanctum::actingAs($stranger);
        $this->postJson('/api/wallet/transfers/'.$payload['transfer']['id'].'/accept')
            ->assertForbidden();

        Sanctum::actingAs($recipient);
        $this->postJson('/api/wallet/transfers/'.$payload['transfer']['id'].'/return')
            ->assertOk()
            ->assertJsonPath('transfer.status', 'returned');

        $this->assertSame(5000, $this->balance($sender));
        $this->assertSame(0, $this->balance($recipient));

        $this->postJson('/api/wallet/transfers/'.$payload['transfer']['id'].'/accept')
            ->assertUnprocessable();
    }

    public function test_expired_transfers_return_money_to_the_sender(): void
    {
        $sender = User::factory()->create();
        $recipient = User::factory()->create();
        $conversation = $this->directConversation($sender, $recipient);

        $this->fund($sender, 5000);
        $payload = $this->transfer($sender, $recipient, $conversation, 2000);

        /** @var WalletTransfer $transfer */
        $transfer = WalletTransfer::query()->findOrFail($payload['transfer']['id']);
        $transfer->forceFill(['expires_at' => now()->subMinute()])->save();

        Sanctum::actingAs($recipient);

        $this->getJson('/api/wallet/transfers/'.$transfer->id)
            ->assertOk()
            ->assertJsonPath('transfer.status', 'expired');

        $this->assertSame(5000, $this->balance($sender));
        $this->assertSame(0, $this->balance($recipient));

        $this->artisan('wallet:expire')->assertExitCode(0);
    }

    public function test_personal_pay_code_resolves_and_pays_the_recipient(): void
    {
        config(['atutu.wallet.min_balance' => 0]);
        $payer = User::factory()->create();
        $recipient = User::factory()->create(['name' => 'Su', 'username' => 'su']);
        $this->fund($payer, 4000);

        Sanctum::actingAs($recipient);
        $code = $this->getJson('/api/wallet/pay-code')
            ->assertOk()
            ->json();

        $this->assertStringStartsWith('atutu://pay/', $code['payload']);

        Sanctum::actingAs($payer);

        $this->postJson('/api/wallet/pay-code/resolve', ['token' => $code['payload']])
            ->assertOk()
            ->assertJsonPath('user.id', $recipient->id);

        $payment = $this->postJson('/api/wallet/pay', [
            'token' => $code['payload'],
            'amount' => 1500,
            'note' => 'Coffee',
        ])
            ->assertCreated()
            ->assertJsonPath('transfer.kind', 'qr')
            ->assertJsonPath('transfer.status', 'accepted')
            ->json();

        $this->assertSame(2500, $this->balance($payer));
        $this->assertSame(1500, $this->balance($recipient));
        $this->assertSame('Coffee', $payment['transfer']['note']);

        $this->postJson('/api/wallet/pay', [
            'token' => 'v1.invalid',
            'amount' => 100,
        ])->assertUnprocessable();

        Sanctum::actingAs($recipient);
        $this->postJson('/api/wallet/pay', [
            'token' => $code['payload'],
            'amount' => 100,
        ])->assertUnprocessable();
    }

    public function test_wallet_withdrawals_debit_the_ledger_and_respect_limits(): void
    {
        $user = User::factory()->create();
        $this->fund($user, 13000);

        $method = $this->getJson('/api/payment-methods')->json('data.0.id');

        $this->postJson('/api/wallet/withdrawals', [
            'amount' => 3000,
            'payment_method_id' => $method,
        ])
            ->assertCreated()
            ->assertJsonPath('wallet.balance', 10000)
            ->assertJsonPath('withdrawal.status', 'pending')
            ->assertJsonPath('transaction.reason', WalletTransaction::REASON_PAYOUT);

        $this->assertSame(10000, $this->balance($user));

        $this->postJson('/api/wallet/withdrawals', [
            'amount' => 500,
            'payment_method_id' => $method,
        ])->assertUnprocessable();

        $other = User::factory()->create();
        Sanctum::actingAs($other);
        $this->postJson('/api/wallet/withdrawals', [
            'amount' => 1000,
            'payment_method_id' => $method,
        ])->assertNotFound();
    }

    public function test_red_packets_are_split_between_conversation_members(): void
    {
        $sender = User::factory()->create();
        $first = User::factory()->create();
        $second = User::factory()->create();
        $third = User::factory()->create();
        $conversation = $this->groupConversation($sender, $first, $second, $third);

        $this->fund($sender, 10000);

        $payload = $this->postJson('/api/conversations/'.$conversation->id.'/red-packets', [
            'total_amount' => 3000,
            'count' => 3,
            'greeting' => 'Happy Thingyan',
            'type' => 'equal',
        ])
            ->assertCreated()
            ->assertJsonPath('red_packet.remaining_count', 3)
            ->assertJsonPath('message.type', 'red_packet')
            ->json();

        $redPacketId = $payload['red_packet']['id'];
        $this->assertSame(7000, $this->balance($sender));

        Sanctum::actingAs($sender);
        $this->postJson('/api/red-packets/'.$redPacketId.'/claim')->assertUnprocessable();

        foreach ([$first, $second, $third] as $user) {
            Sanctum::actingAs($user);
            $this->postJson('/api/red-packets/'.$redPacketId.'/claim')
                ->assertOk()
                ->assertJsonPath('claim.amount', 1000)
                ->assertJsonPath('red_packet.claimed_by_me', true);
        }

        $this->assertSame(1000, $this->balance($first));
        $this->assertSame(1000, $this->balance($second));
        $this->assertSame(1000, $this->balance($third));

        Sanctum::actingAs($first);
        $this->getJson('/api/red-packets/'.$redPacketId)
            ->assertOk()
            ->assertJsonPath('red_packet.status', 'finished')
            ->assertJsonPath('red_packet.remaining_count', 0)
            ->assertJsonPath('red_packet.claims.0.user.id', $third->id);
    }

    public function test_unclaimed_red_packet_balances_return_to_the_sender_when_expired(): void
    {
        $sender = User::factory()->create();
        $member = User::factory()->create();
        $conversation = $this->groupConversation($sender, $member);

        $this->fund($sender, 5000);

        $payload = $this->postJson('/api/conversations/'.$conversation->id.'/red-packets', [
            'total_amount' => 2000,
            'count' => 2,
        ])->assertCreated()->json();

        /** @var RedPacket $redPacket */
        $redPacket = RedPacket::query()->findOrFail($payload['red_packet']['id']);
        $redPacket->forceFill(['expires_at' => now()->subMinute()])->save();

        Sanctum::actingAs($member);
        $this->postJson('/api/red-packets/'.$redPacket->id.'/claim')
            ->assertUnprocessable();

        $this->assertSame(5000, $this->balance($sender));
        $this->assertSame(0, $this->balance($member));
        $this->assertSame(RedPacket::STATUS_EXPIRED, $redPacket->refresh()->status);
    }

    public function test_money_messages_cannot_be_forwarded(): void
    {
        $sender = User::factory()->create();
        $recipient = User::factory()->create();
        $conversation = $this->directConversation($sender, $recipient);

        $this->fund($sender, 5000);
        $this->transfer($sender, $recipient, $conversation, 1000);

        $message = Message::query()->where('type', 'transfer')->firstOrFail();

        $this->postJson('/api/conversations/'.$conversation->id.'/messages/'.$message->id.'/forward', [
            'conversation_ids' => [$conversation->id],
        ])->assertUnprocessable();
    }
}
