<?php

namespace Tests\Feature;

use App\Modules\Chat\Events\MessageSent;
use App\Modules\Chat\Events\MessageUpdated;
use App\Modules\Chat\Models\Conversation;
use App\Modules\Users\Models\User;
use App\Modules\Users\Models\UserBlock;
use App\Modules\Wallet\Models\RedPacket;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Models\WalletTransfer;
use App\Modules\Wallet\Models\WalletWithdrawal;
use App\Modules\Wallet\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class WalletLogicTest extends TestCase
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
            'title' => 'Money group',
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

    private function methodId(User $user): int
    {
        Sanctum::actingAs($user);

        return (int) $this->getJson('/api/payment-methods')->json('data.0.id');
    }

    public function test_a_previous_claimer_reopening_an_expired_packet_still_settles_the_refund(): void
    {
        $sender = User::factory()->create();
        $first = User::factory()->create();
        $second = User::factory()->create();
        $conversation = $this->groupConversation($sender, $first, $second);

        $this->fund($sender, 5000);

        $payload = $this->postJson('/api/conversations/'.$conversation->id.'/red-packets', [
            'total_amount' => 2000,
            'count' => 2,
            'type' => 'equal',
        ])->assertCreated()->json();

        $redPacket = RedPacket::query()->findOrFail($payload['red_packet']['id']);

        Sanctum::actingAs($first);
        $this->postJson('/api/red-packets/'.$redPacket->id.'/claim')
            ->assertOk()
            ->assertJsonPath('claim.amount', 1000);

        $redPacket->forceFill(['expires_at' => now()->subMinute()])->save();

        // Reopening as a previous claimer must still settle the expiry.
        $this->postJson('/api/red-packets/'.$redPacket->id.'/claim')
            ->assertOk()
            ->assertJsonPath('claim.amount', 1000)
            ->assertJsonPath('red_packet.status', RedPacket::STATUS_EXPIRED)
            ->assertJsonPath('red_packet.remaining_amount', 0)
            ->assertJsonPath('red_packet.remaining_count', 0);

        Sanctum::actingAs($second);
        $this->postJson('/api/red-packets/'.$redPacket->id.'/claim')->assertUnprocessable();

        $this->assertSame(4000, $this->balance($sender));
        $this->assertSame(1000, $this->balance($first));
        $this->assertSame(0, $this->balance($second));
    }

    public function test_equal_packets_distribute_every_unit_exactly(): void
    {
        $sender = User::factory()->create();
        $members = User::factory()->count(3)->create()->all();
        $conversation = $this->groupConversation($sender, ...$members);

        $this->fund($sender, 5000);

        $payload = $this->postJson('/api/conversations/'.$conversation->id.'/red-packets', [
            'total_amount' => 1000,
            'count' => 3,
            'type' => 'equal',
        ])->assertCreated()->json();

        $redPacketId = $payload['red_packet']['id'];
        $claimed = [];

        foreach ($members as $member) {
            Sanctum::actingAs($member);
            $claimed[] = (int) $this->postJson('/api/red-packets/'.$redPacketId.'/claim')
                ->assertOk()
                ->json('claim.amount');
        }

        $this->assertSame([334, 333, 333], $claimed);
        $this->assertSame(1000, array_sum($claimed));

        $redPacket = RedPacket::query()->findOrFail($redPacketId);
        $this->assertSame(RedPacket::STATUS_FINISHED, $redPacket->status);
        $this->assertSame(0, $redPacket->remaining_amount);
        $this->assertSame(0, $redPacket->remaining_count);
    }

    public function test_lucky_packets_conserve_the_total_amount(): void
    {
        $sender = User::factory()->create();
        $members = User::factory()->count(3)->create()->all();
        $conversation = $this->groupConversation($sender, ...$members);

        $this->fund($sender, 5000);

        $redPacketId = $this->postJson('/api/conversations/'.$conversation->id.'/red-packets', [
            'total_amount' => 1000,
            'count' => 3,
            'type' => 'lucky',
        ])->assertCreated()->json('red_packet.id');

        $claimed = [];

        foreach ($members as $member) {
            Sanctum::actingAs($member);
            $claimed[] = (int) $this->postJson('/api/red-packets/'.$redPacketId.'/claim')
                ->assertOk()
                ->json('claim.amount');
        }

        $this->assertSame(1000, array_sum($claimed));
        $this->assertSame(RedPacket::STATUS_FINISHED, RedPacket::query()->findOrFail($redPacketId)->status);
        $this->assertSame(4000, $this->balance($sender));
    }

    public function test_accepting_a_transfer_twice_credits_the_recipient_once(): void
    {
        $sender = User::factory()->create();
        $recipient = User::factory()->create();
        $conversation = $this->directConversation($sender, $recipient);

        $this->fund($sender, 5000);

        Sanctum::actingAs($sender);
        $transferId = $this->postJson('/api/wallet/transfers', [
            'recipient_id' => $recipient->id,
            'conversation_id' => $conversation->id,
            'amount' => 1000,
        ])->assertCreated()->json('transfer.id');

        Sanctum::actingAs($recipient);
        $this->postJson('/api/wallet/transfers/'.$transferId.'/accept')->assertOk();
        $this->postJson('/api/wallet/transfers/'.$transferId.'/accept')->assertUnprocessable();

        $this->assertSame(1000, $this->balance($recipient));
        $this->assertSame(4000, $this->balance($sender));
        $this->assertSame(1, WalletTransaction::query()
            ->where('user_id', $recipient->id)
            ->where('reason', WalletTransaction::REASON_TRANSFER_IN)
            ->count());
    }

    public function test_returning_a_transfer_twice_refunds_the_sender_once(): void
    {
        $sender = User::factory()->create();
        $recipient = User::factory()->create();
        $conversation = $this->directConversation($sender, $recipient);

        $this->fund($sender, 5000);

        Sanctum::actingAs($sender);
        $transferId = $this->postJson('/api/wallet/transfers', [
            'recipient_id' => $recipient->id,
            'conversation_id' => $conversation->id,
            'amount' => 1000,
        ])->assertCreated()->json('transfer.id');

        Sanctum::actingAs($recipient);
        $this->postJson('/api/wallet/transfers/'.$transferId.'/return')->assertOk();
        $this->postJson('/api/wallet/transfers/'.$transferId.'/return')->assertUnprocessable();

        $this->assertSame(5000, $this->balance($sender));
        $this->assertSame(0, $this->balance($recipient));
        $this->assertSame(1, WalletTransaction::query()
            ->where('user_id', $sender->id)
            ->where('reason', WalletTransaction::REASON_TRANSFER_REFUND)
            ->count());
    }

    public function test_an_expired_transfer_cannot_be_accepted_and_refunds_once(): void
    {
        $sender = User::factory()->create();
        $recipient = User::factory()->create();
        $conversation = $this->directConversation($sender, $recipient);

        $this->fund($sender, 5000);

        Sanctum::actingAs($sender);
        $transferId = $this->postJson('/api/wallet/transfers', [
            'recipient_id' => $recipient->id,
            'conversation_id' => $conversation->id,
            'amount' => 1000,
        ])->assertCreated()->json('transfer.id');

        WalletTransfer::query()->whereKey($transferId)->update(['expires_at' => now()->subMinute()]);

        Sanctum::actingAs($recipient);
        $this->postJson('/api/wallet/transfers/'.$transferId.'/accept')->assertUnprocessable();
        $this->postJson('/api/wallet/transfers/'.$transferId.'/accept')->assertUnprocessable();

        $this->assertSame(5000, $this->balance($sender));
        $this->assertSame(0, $this->balance($recipient));
        $this->assertSame(1, WalletTransaction::query()
            ->where('user_id', $sender->id)
            ->where('reason', WalletTransaction::REASON_TRANSFER_REFUND)
            ->count());
    }

    public function test_transfers_to_a_blocked_user_are_forbidden(): void
    {
        $sender = User::factory()->create();
        $recipient = User::factory()->create();

        $this->fund($sender, 5000);

        UserBlock::query()->create([
            'blocker_id' => $recipient->id,
            'blocked_id' => $sender->id,
        ]);

        Sanctum::actingAs($sender);
        $this->postJson('/api/wallet/transfers', [
            'recipient_id' => $recipient->id,
            'amount' => 1000,
        ])->assertForbidden();

        $this->assertSame(5000, $this->balance($sender));
        $this->assertSame(0, WalletTransfer::query()->count());
    }

    public function test_withdrawals_cannot_dip_into_the_minimum_balance(): void
    {
        $user = User::factory()->create();
        $this->fund($user, 12000);

        $method = $this->methodId($user);

        $this->postJson('/api/wallet/withdrawals', [
            'amount' => 12000,
            'payment_method_id' => $method,
        ])->assertUnprocessable()->assertJsonValidationErrors('amount');

        $this->postJson('/api/wallet/withdrawals', [
            'amount' => 3000,
            'payment_method_id' => $method,
        ])->assertUnprocessable()->assertJsonValidationErrors('amount');

        $this->assertSame(0, WalletWithdrawal::query()->count());

        $this->postJson('/api/wallet/withdrawals', [
            'amount' => 2000,
            'payment_method_id' => $method,
        ])->assertCreated();

        $this->assertSame(10000, $this->balance($user));
        $this->assertSame(1, WalletWithdrawal::query()->count());
        $this->assertSame(1, WalletTransaction::query()
            ->where('user_id', $user->id)
            ->where('reason', WalletTransaction::REASON_PAYOUT)
            ->count());

        $this->postJson('/api/wallet/withdrawals', [
            'amount' => 1000,
            'payment_method_id' => $method,
        ])->assertUnprocessable();

        $this->assertSame(10000, $this->balance($user));
        $this->assertSame(1, WalletWithdrawal::query()->count());
    }

    public function test_wallet_endpoint_exposes_the_locked_minimum_balance(): void
    {
        $user = User::factory()->create();
        $this->fund($user, 12000);

        Sanctum::actingAs($user);

        $this->getJson('/api/wallet')
            ->assertOk()
            ->assertJsonPath('balance', 12000)
            ->assertJsonPath('min_balance', 10000)
            ->assertJsonPath('withdrawable', 2000);
    }

    public function test_wallet_history_exposes_reference_numbers_and_counterparties(): void
    {
        $sender = User::factory()->create(['name' => 'Aung']);
        $member = User::factory()->create(['name' => 'Su']);
        $conversation = $this->groupConversation($sender, $member);

        $this->fund($sender, 11000);
        $method = $this->methodId($sender);

        $this->postJson('/api/wallet/withdrawals', [
            'amount' => 1000,
            'payment_method_id' => $method,
        ])->assertCreated();

        $packetNumber = $this->postJson('/api/conversations/'.$conversation->id.'/red-packets', [
            'total_amount' => 1000,
            'count' => 1,
        ])->assertCreated()->json('red_packet.number');

        $packetId = RedPacket::query()->where('number', $packetNumber)->value('id');

        Sanctum::actingAs($member);
        $this->postJson('/api/red-packets/'.$packetId.'/claim')->assertOk();

        $history = $this->getJson('/api/wallet/transactions?limit=50')
            ->assertOk()
            ->json('data');

        $incoming = collect($history)->firstWhere('reason', WalletTransaction::REASON_RED_PACKET_IN);
        $this->assertNotNull($incoming);
        $this->assertSame($packetNumber, $incoming['reference_number']);
        $this->assertSame('RedPacket', $incoming['reference_type']);
        $this->assertSame('Aung', $incoming['counterparty']);

        Sanctum::actingAs($sender);
        $history = $this->getJson('/api/wallet/transactions?limit=50')
            ->assertOk()
            ->json('data');

        $outgoing = collect($history)->firstWhere('reason', WalletTransaction::REASON_RED_PACKET_OUT);
        $this->assertSame($packetNumber, $outgoing['reference_number']);

        $withdrawal = collect($history)->firstWhere('reason', WalletTransaction::REASON_PAYOUT);
        $this->assertStringStartsWith('W', $withdrawal['reference_number']);
        $this->assertSame('WalletWithdrawal', $withdrawal['reference_type']);
    }

    public function test_closing_the_last_direct_conversation_refunds_open_red_packets(): void
    {
        $sender = User::factory()->create();
        $recipient = User::factory()->create();
        $conversation = $this->directConversation($sender, $recipient);

        $this->fund($sender, 5000);

        $packetId = $this->postJson('/api/conversations/'.$conversation->id.'/red-packets', [
            'total_amount' => 2000,
            'count' => 2,
            'type' => 'equal',
        ])->assertCreated()->json('red_packet.id');

        Sanctum::actingAs($sender);
        $this->deleteJson('/api/conversations/'.$conversation->id)->assertNoContent();

        // The packet stays claimable while the other participant remains.
        $this->assertNotNull(RedPacket::query()->find($packetId));
        $this->assertSame(3000, $this->balance($sender));

        Sanctum::actingAs($recipient);
        $this->deleteJson('/api/conversations/'.$conversation->id)->assertNoContent();

        $this->assertNull(RedPacket::query()->find($packetId));
        $this->assertSame(5000, $this->balance($sender));
        $this->assertSame(1, WalletTransaction::query()
            ->where('user_id', $sender->id)
            ->where('reason', WalletTransaction::REASON_RED_PACKET_REFUND)
            ->count());
    }

    public function test_removing_the_last_group_member_refunds_open_red_packets(): void
    {
        $owner = User::factory()->create();
        $member = User::factory()->create();
        $conversation = $this->groupConversation($owner, $member);

        $this->fund($owner, 5000);

        $packetId = $this->postJson('/api/conversations/'.$conversation->id.'/red-packets', [
            'total_amount' => 1500,
            'count' => 3,
            'type' => 'equal',
        ])->assertCreated()->json('red_packet.id');

        Sanctum::actingAs($member);
        $this->deleteJson('/api/conversations/'.$conversation->id.'/participants/'.$member->id)
            ->assertNoContent();

        Sanctum::actingAs($owner);
        $this->deleteJson('/api/conversations/'.$conversation->id.'/participants/'.$owner->id)
            ->assertNoContent();

        $this->assertNull(RedPacket::query()->find($packetId));
        $this->assertSame(5000, $this->balance($owner));
        $this->assertSame(1, WalletTransaction::query()
            ->where('user_id', $owner->id)
            ->where('reason', WalletTransaction::REASON_RED_PACKET_REFUND)
            ->count());
    }

    public function test_transfer_endpoints_return_the_authoritative_wallet_balance(): void
    {
        $sender = User::factory()->create();
        $recipient = User::factory()->create();
        $conversation = $this->directConversation($sender, $recipient);

        $this->fund($sender, 5000);

        Sanctum::actingAs($sender);
        $transfer = $this->postJson('/api/wallet/transfers', [
            'recipient_id' => $recipient->id,
            'conversation_id' => $conversation->id,
            'amount' => 1200,
        ])
            ->assertCreated()
            ->assertJsonPath('wallet.balance', 3800)
            ->assertJsonPath('wallet.currency', 'ATT')
            ->json();

        Sanctum::actingAs($recipient);
        $this->postJson('/api/wallet/transfers/'.$transfer['transfer']['id'].'/accept')
            ->assertOk()
            ->assertJsonPath('wallet.balance', 1200)
            ->assertJsonPath('wallet.currency', 'ATT');
    }

    public function test_rejected_withdrawals_refund_the_held_amount(): void
    {
        $user = User::factory()->create();
        $this->fund($user, 12000);
        $method = $this->methodId($user);

        Sanctum::actingAs($user);
        $withdrawalId = $this->postJson('/api/wallet/withdrawals', [
            'amount' => 2000,
            'payment_method_id' => $method,
        ])
            ->assertCreated()
            ->assertJsonPath('withdrawal.status', WalletWithdrawal::STATUS_PENDING)
            ->json('withdrawal.id');

        $this->assertSame(10000, $this->balance($user));

        $reviewer = User::factory()->create(['is_admin' => true]);
        app(WalletService::class)->rejectWithdrawal(
            WalletWithdrawal::query()->findOrFail($withdrawalId),
            $reviewer,
            'Account name mismatch',
        );

        $this->assertSame(12000, $this->balance($user));
        $this->assertSame(
            WalletWithdrawal::STATUS_FAILED,
            WalletWithdrawal::query()->findOrFail($withdrawalId)->status,
        );
        $this->assertSame(1, WalletTransaction::query()
            ->where('user_id', $user->id)
            ->where('reason', WalletTransaction::REASON_PAYOUT_REFUND)
            ->count());
    }
}
