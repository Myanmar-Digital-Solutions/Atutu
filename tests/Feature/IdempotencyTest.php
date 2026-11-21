<?php

namespace Tests\Feature;

use App\Modules\Chat\Events\MessageSent;
use App\Modules\Shared\Models\IdempotencyKey;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransfer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class IdempotencyTest extends TestCase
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
        return (int) $user->wallet()->firstOrFail()->balance;
    }

    public function test_retried_transfer_with_the_same_key_is_replayed_without_double_spending(): void
    {
        $sender = User::factory()->create();
        $recipient = User::factory()->create();
        $this->fund($sender, 50000);
        Sanctum::actingAs($sender);

        $payload = ['recipient_id' => $recipient->id, 'amount' => 5000];
        $headers = ['Idempotency-Key' => 'retry-key-0001'];

        $first = $this->postJson('/api/wallet/transfers', $payload, $headers)->assertCreated();
        $second = $this->postJson('/api/wallet/transfers', $payload, $headers)->assertCreated();

        $second->assertHeader('Idempotency-Replayed', 'true');
        $first->assertHeaderMissing('Idempotency-Replayed');

        $this->assertSame(
            $first->json('transfer.number'),
            $second->json('transfer.number'),
        );
        $this->assertSame(1, WalletTransfer::query()->count());
        $this->assertSame(45000, $this->balance($sender->refresh()));
    }

    public function test_requests_without_the_header_are_not_deduplicated(): void
    {
        $sender = User::factory()->create();
        $recipient = User::factory()->create();
        $this->fund($sender, 50000);
        Sanctum::actingAs($sender);

        $payload = ['recipient_id' => $recipient->id, 'amount' => 5000];

        $this->postJson('/api/wallet/transfers', $payload)->assertCreated();
        $this->postJson('/api/wallet/transfers', $payload)->assertCreated();

        $this->assertSame(2, WalletTransfer::query()->count());
        $this->assertSame(40000, $this->balance($sender->refresh()));
    }

    public function test_reusing_a_key_with_a_different_payload_is_rejected(): void
    {
        $sender = User::factory()->create();
        $recipient = User::factory()->create();
        $this->fund($sender, 50000);
        Sanctum::actingAs($sender);

        $headers = ['Idempotency-Key' => 'retry-key-0002'];

        $this->postJson('/api/wallet/transfers', [
            'recipient_id' => $recipient->id,
            'amount' => 5000,
        ], $headers)->assertCreated();

        $this->postJson('/api/wallet/transfers', [
            'recipient_id' => $recipient->id,
            'amount' => 7000,
        ], $headers)->assertStatus(422);

        $this->assertSame(1, WalletTransfer::query()->count());
    }

    public function test_malformed_keys_are_rejected(): void
    {
        $sender = User::factory()->create();
        $recipient = User::factory()->create();
        $this->fund($sender, 50000);
        Sanctum::actingAs($sender);

        $this->postJson('/api/wallet/transfers', [
            'recipient_id' => $recipient->id,
            'amount' => 5000,
        ], ['Idempotency-Key' => 'bad key!'])->assertStatus(422);

        $this->assertSame(0, WalletTransfer::query()->count());
    }

    public function test_keys_are_scoped_per_user(): void
    {
        $first = User::factory()->create();
        $second = User::factory()->create();
        $recipient = User::factory()->create();
        $this->fund($first, 50000);
        $this->fund($second, 50000);

        $headers = ['Idempotency-Key' => 'shared-key-0001'];
        $payload = ['recipient_id' => $recipient->id, 'amount' => 5000];

        Sanctum::actingAs($first);
        $this->postJson('/api/wallet/transfers', $payload, $headers)->assertCreated();

        Sanctum::actingAs($second);
        $this->postJson('/api/wallet/transfers', $payload, $headers)->assertCreated();

        $this->assertSame(2, WalletTransfer::query()->count());
    }

    public function test_stale_pending_records_can_be_taken_over(): void
    {
        $sender = User::factory()->create();
        $recipient = User::factory()->create();
        $this->fund($sender, 50000);

        $payload = ['recipient_id' => $recipient->id, 'amount' => 5000];
        $body = json_encode($payload);

        IdempotencyKey::query()->create([
            'user_id' => $sender->id,
            'scope' => 'api/wallet/transfers',
            'key' => 'stale-key-0001',
            'request_hash' => hash('sha256', (string) $body),
        ])->forceFill(['created_at' => now()->subHours(2)])->save();

        Sanctum::actingAs($sender);

        $response = $this->call('POST', '/api/wallet/transfers', [], [], [], [
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_IDEMPOTENCY_KEY' => 'stale-key-0001',
            'CONTENT_TYPE' => 'application/json',
        ], $body);

        $response->assertCreated();

        $record = IdempotencyKey::query()->where('key', 'stale-key-0001')->firstOrFail();

        $this->assertTrue($record->isCompleted());
        $this->assertSame(1, WalletTransfer::query()->count());
    }

    public function test_fresh_pending_records_conflict_instead_of_double_spending(): void
    {
        $sender = User::factory()->create();
        $recipient = User::factory()->create();
        $this->fund($sender, 50000);

        $payload = ['recipient_id' => $recipient->id, 'amount' => 5000];
        $body = json_encode($payload);

        IdempotencyKey::query()->create([
            'user_id' => $sender->id,
            'scope' => 'api/wallet/transfers',
            'key' => 'fresh-key-0001',
            'request_hash' => hash('sha256', (string) $body),
        ]);

        Sanctum::actingAs($sender);

        $response = $this->call('POST', '/api/wallet/transfers', [], [], [], [
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_IDEMPOTENCY_KEY' => 'fresh-key-0001',
            'CONTENT_TYPE' => 'application/json',
        ], $body);

        $response->assertStatus(409);
        $this->assertSame(0, WalletTransfer::query()->count());
    }

    public function test_completed_keys_are_pruned_after_the_retention_window(): void
    {
        $user = User::factory()->create();

        $old = IdempotencyKey::query()->create([
            'user_id' => $user->id,
            'scope' => 'api/wallet/transfers',
            'key' => 'old-key-000001',
            'request_hash' => hash('sha256', '{}'),
            'response_code' => 201,
            'response_body' => '{}',
            'completed_at' => now()->subDays(8),
        ]);
        $old->forceFill(['created_at' => now()->subDays(8)])->save();

        $fresh = IdempotencyKey::query()->create([
            'user_id' => $user->id,
            'scope' => 'api/wallet/transfers',
            'key' => 'new-key-000001',
            'request_hash' => hash('sha256', '{}'),
            'response_code' => 201,
            'response_body' => '{}',
            'completed_at' => now(),
        ]);

        $this->artisan('model:prune', ['--path' => 'app/Modules'])->assertSuccessful();

        $this->assertDatabaseMissing('idempotency_keys', ['id' => $old->id]);
        $this->assertDatabaseHas('idempotency_keys', ['id' => $fresh->id]);
    }
}
