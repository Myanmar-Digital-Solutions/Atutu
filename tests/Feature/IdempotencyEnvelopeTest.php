<?php

namespace Tests\Feature;

use App\Modules\Chat\Events\MessageSent;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransfer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class IdempotencyEnvelopeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake([MessageSent::class]);
    }

    private function fund(User $user, int $amount): void
    {
        Sanctum::actingAs($user);

        $method = $this->postJson('/api/v1/payment-methods', [
            'type' => 'card',
            'card_number' => '4242424242424242',
            'exp_month' => 12,
            'exp_year' => now()->year + 2,
            'cvv' => '123',
        ])->json('data.id');

        $this->postJson('/api/v1/wallet/topups', [
            'amount' => $amount,
            'payment_method_id' => $method,
        ]);
    }

    public function test_v1_replay_is_enveloped_identically_to_the_first_response(): void
    {
        $sender = User::factory()->create();
        $recipient = User::factory()->create();
        $this->fund($sender, 50000);
        Sanctum::actingAs($sender);

        $payload = ['recipient_id' => $recipient->id, 'amount' => 5000];
        $headers = ['Idempotency-Key' => 'v1-probe-key-001'];

        $first = $this->postJson('/api/v1/wallet/transfers', $payload, $headers)->assertCreated();
        $second = $this->postJson('/api/v1/wallet/transfers', $payload, $headers)->assertCreated();

        // The replay must carry the same /api/v1 envelope as the original.
        $second->assertJsonPath('success', true);
        $second->assertHeader('Idempotency-Replayed', 'true');
        $first->assertHeaderMissing('Idempotency-Replayed');

        $this->assertSame(
            $first->json('data.transfer.number'),
            $second->json('data.transfer.number'),
        );
        $this->assertSame(
            $first->json('data.wallet.balance'),
            $second->json('data.wallet.balance'),
        );
        $this->assertSame(1, WalletTransfer::query()->count());
    }

    public function test_failed_money_operation_records_its_error_and_replays_it(): void
    {
        $sender = User::factory()->create();
        $recipient = User::factory()->create();
        // Sender is unfunded, so the transfer fails on insufficient balance.
        Sanctum::actingAs($sender);

        $payload = ['recipient_id' => $recipient->id, 'amount' => 5000];
        $headers = ['Idempotency-Key' => 'v1-probe-key-002'];

        $first = $this->postJson('/api/v1/wallet/transfers', $payload, $headers)->assertStatus(422);
        $second = $this->postJson('/api/v1/wallet/transfers', $payload, $headers)->assertStatus(422);

        // The failure is recorded (not left pending), so the retry replays the
        // same 422 rather than a 409 conflict, and nothing was spent.
        $second->assertJsonPath('success', false);
        $second->assertHeader('Idempotency-Replayed', 'true');
        $this->assertSame(0, WalletTransfer::query()->count());
    }
}
