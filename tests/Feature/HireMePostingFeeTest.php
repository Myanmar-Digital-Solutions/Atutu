<?php

namespace Tests\Feature;

use App\Modules\HireMe\Models\HireRequestEvent;
use App\Modules\HireMe\Models\HireServiceRequest;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class HireMePostingFeeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'atutu.hire_me.posting_fee' => 1000,
            'atutu.hire_me.posting_fee_refund_window_minutes' => 60,
        ]);
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'profession' => 'engineer',
            'title' => 'Posting fee test job',
            'description' => 'Inspect the retaining wall.',
            'budget_type' => HireServiceRequest::BUDGET_FIXED,
            'budget_min' => 5000,
            'budget_max' => 10000,
            'urgency' => HireServiceRequest::URGENCY_FLEXIBLE,
            'address' => 'Mandalay',
            'latitude' => 21.9588,
            'longitude' => 96.0891,
            'job_type' => HireServiceRequest::JOB_TYPE_ONE_OFF,
        ], $overrides);
    }

    private function balance(User $user): int
    {
        return app(WalletService::class)->summary($user)['balance'];
    }

    public function test_posting_fee_is_charged_then_refunded_inside_the_window(): void
    {
        $customer = User::factory()->create();
        app(WalletService::class)->credit($customer, 5000, WalletTransaction::REASON_ADJUSTMENT);

        Sanctum::actingAs($customer);

        $id = (int) $this->postJson('/api/v1/hire/requests', $this->payload())
            ->assertCreated()
            ->assertJsonPath('data.posting_fee', 1000)
            ->json('data.id');

        $this->assertSame(4000, $this->balance($customer));

        $this->assertDatabaseHas('wallet_transactions', [
            'reason' => WalletTransaction::REASON_HIRE_POSTING,
            'amount' => 1000,
        ]);
        $this->assertDatabaseHas('hire_request_events', [
            'service_request_id' => $id,
            'type' => HireRequestEvent::TYPE_POSTING_FEE_PAID,
        ]);

        $this->postJson('/api/v1/hire/requests/'.$id.'/cancel', ['reason' => 'Changed plans.'])
            ->assertOk();

        $this->assertSame(5000, $this->balance($customer));

        $request = HireServiceRequest::query()->findOrFail($id);
        $this->assertNotNull($request->posting_fee_refunded_at);
        $this->assertDatabaseHas('wallet_transactions', [
            'reason' => WalletTransaction::REASON_HIRE_POSTING_REFUND,
            'amount' => 1000,
        ]);
        $this->assertDatabaseHas('hire_request_events', [
            'service_request_id' => $id,
            'type' => HireRequestEvent::TYPE_POSTING_FEE_REFUNDED,
        ]);
    }

    public function test_posting_fee_is_not_refunded_after_the_window(): void
    {
        $customer = User::factory()->create();
        app(WalletService::class)->credit($customer, 5000, WalletTransaction::REASON_ADJUSTMENT);

        Sanctum::actingAs($customer);

        $id = (int) $this->postJson('/api/v1/hire/requests', $this->payload())
            ->assertCreated()
            ->json('data.id');

        $this->travel(61)->minutes();

        $this->postJson('/api/v1/hire/requests/'.$id.'/cancel', ['reason' => 'Late cancellation.'])
            ->assertOk();

        $this->assertSame(4000, $this->balance($customer));
        $this->assertNull(HireServiceRequest::query()->findOrFail($id)->posting_fee_refunded_at);
    }

    public function test_posting_without_funds_is_rejected(): void
    {
        $customer = User::factory()->create();

        Sanctum::actingAs($customer);

        $this->postJson('/api/v1/hire/requests', $this->payload())
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'validation_error')
            ->assertJsonStructure(['error' => ['details' => ['wallet']]]);

        $this->assertSame(0, HireServiceRequest::query()->where('customer_id', $customer->id)->count());
    }
}
