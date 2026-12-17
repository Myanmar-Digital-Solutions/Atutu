<?php

namespace Tests\Feature;

use App\Modules\HireMe\Models\HireInvoice;
use App\Modules\HireMe\Models\HireProfile;
use App\Modules\HireMe\Models\HireServiceRequest;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentSettlement;
use App\Modules\Payments\Services\SettlementService;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PaymentSettlementTest extends TestCase
{
    use RefreshDatabase;

    private function fakeWebhook(): void
    {
        config([
            'services.webhooks.endpoints' => [[
                'url' => 'https://hooks.example.test/settlements',
                'secret' => 'settlement-secret',
                'events' => ['*'],
            ]],
        ]);

        Http::fake([
            'hooks.example.test/*' => Http::response(['ok' => true], 200),
        ]);
    }

    private function payment(User $user, array $attributes = []): Payment
    {
        return Payment::query()->create(array_merge([
            'user_id' => $user->id,
            'gateway' => 'wallet',
            'gateway_reference' => 'GW-'.uniqid(),
            'amount' => 150000,
            'currency' => 'ATT',
            'status' => Payment::STATUS_SUCCEEDED,
            'description' => 'Settlement test payment',
            'metadata' => ['purpose' => 'order'],
            'paid_at' => now(),
        ], $attributes));
    }

    public function test_payment_observer_records_settlement_and_emits_module_events(): void
    {
        $this->fakeWebhook();

        $user = User::factory()->create();
        $payment = $this->payment($user);

        $settlement = PaymentSettlement::query()->where('payment_id', $payment->id)->sole();

        $this->assertSame('shop', $settlement->module);
        $this->assertSame('order.settled', $settlement->event);
        $this->assertSame(PaymentSettlement::STATUS_SETTLED, $settlement->status);
        $this->assertSame(150000, $settlement->amount);
        $this->assertNotNull($settlement->settled_at);

        $this->assertDatabaseHas('webhook_deliveries', ['event' => 'order.settled'], 'business');

        $payment->update([
            'status' => Payment::STATUS_REFUNDED,
            'refunded_at' => now(),
        ]);

        $this->assertSame(PaymentSettlement::STATUS_REFUNDED, $settlement->refresh()->status);
        $this->assertDatabaseHas('webhook_deliveries', ['event' => 'shop.refunded'], 'business');

        $failed = $this->payment($user, [
            'status' => Payment::STATUS_FAILED,
            'failure_reason' => 'Provider declined',
            'paid_at' => null,
        ]);

        $this->assertDatabaseHas('payment_settlements', [
            'payment_id' => $failed->id,
            'status' => PaymentSettlement::STATUS_FAILED,
            'error' => 'Provider declined',
        ]);
        $this->assertDatabaseHas('webhook_deliveries', ['event' => 'shop.settlement_failed'], 'business');
    }

    public function test_user_sees_only_their_own_settlements(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();

        $ownPayment = $this->payment($owner);
        $otherPayment = $this->payment($other, ['metadata' => ['purpose' => 'wallet_topup']]);

        Sanctum::actingAs($owner);

        $this->getJson('/api/v1/settlements')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.payment_id', $ownPayment->id)
            ->assertJsonPath('data.0.module', 'shop')
            ->assertJsonPath('meta.total', 1);

        $this->getJson('/api/v1/settlements?module=wallet')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $ownSettlement = PaymentSettlement::query()->where('payment_id', $ownPayment->id)->sole();
        $otherSettlement = PaymentSettlement::query()->where('payment_id', $otherPayment->id)->sole();

        $this->getJson("/api/v1/settlements/{$ownSettlement->id}")
            ->assertOk()
            ->assertJsonPath('data.payment.reference', $ownPayment->reference);

        $this->getJson("/api/v1/settlements/{$otherSettlement->id}")->assertForbidden();
    }

    public function test_admin_can_list_summarise_export_and_retry_settlements(): void
    {
        $admin = User::factory()->admin()->create();
        $user = User::factory()->create();

        $payment = $this->payment($user, [
            'metadata' => ['purpose' => 'wallet_topup'],
            'gateway' => 'wave',
        ]);

        $settlement = PaymentSettlement::query()->where('payment_id', $payment->id)->sole();

        Sanctum::actingAs($admin);

        $this->getJson('/api/v1/admin/settlements')
            ->assertOk()
            ->assertJsonPath('meta.summary.settled', 1)
            ->assertJsonPath('meta.summary.settled_amount', 150000)
            ->assertJsonPath('data.0.module', 'wallet');

        $this->getJson('/api/v1/admin/settlements?module=wallet')
            ->assertOk()
            ->assertJsonPath('meta.summary.count', 1);

        $this->getJson('/api/v1/admin/settlements/summary')
            ->assertOk()
            ->assertJsonPath('data.totals.count', 1)
            ->assertJsonPath('data.totals.settled_amount', 150000)
            ->assertJsonPath('data.by_module.0.module', 'wallet');

        $this->getJson("/api/v1/admin/settlements/{$settlement->id}")
            ->assertOk()
            ->assertJsonPath('data.status', PaymentSettlement::STATUS_SETTLED)
            ->assertJsonPath('data.payment.user_id', $user->id);

        $this->get('/api/v1/admin/settlements/export')
            ->assertOk()
            ->assertHeader('content-type', 'text/csv; charset=UTF-8');

        $this->postJson(
            "/api/v1/admin/settlements/{$settlement->id}/retry",
            [],
            ['Idempotency-Key' => 'settlement-retry-0001'],
        )
            ->assertOk()
            ->assertJsonPath('data.status', PaymentSettlement::STATUS_SETTLED)
            ->assertJsonPath('data.handler', 'WalletTopUpSettlementHandler');

        $this->assertDatabaseCount('payment_settlements', 1);
    }

    public function test_hire_invoice_gateway_settlement_posts_the_ledger_legs(): void
    {
        $customer = User::factory()->create();
        $professional = User::factory()->create();

        HireProfile::query()->create([
            'user_id' => $professional->id,
            'provider_type' => HireProfile::PROVIDER_INDIVIDUAL,
            'profession' => HireProfile::PROFESSION_ENGINEER,
            'headline' => 'Settlement engineer',
            'hourly_rate' => 12000,
            'experience_years' => 4,
            'service_radius_km' => 20,
            'status' => HireProfile::STATUS_APPROVED,
            'approved_at' => now(),
        ]);

        $serviceRequest = HireServiceRequest::query()->create([
            'code' => 'HIR-SETTLE-'.substr(uniqid(), -8),
            'customer_id' => $customer->id,
            'professional_id' => $professional->id,
            'profession' => HireProfile::PROFESSION_ENGINEER,
            'title' => 'Settlement job',
            'description' => 'Fix the wiring.',
            'budget_type' => HireServiceRequest::BUDGET_FIXED,
            'budget_min' => 5000,
            'budget_max' => 5000,
            'urgency' => HireServiceRequest::URGENCY_FLEXIBLE,
            'address' => 'Mandalay',
            'latitude' => 21.9588,
            'longitude' => 96.0891,
            'status' => HireServiceRequest::STATUS_IN_PROGRESS,
            'payment_status' => HireServiceRequest::PAYMENT_UNPAID,
            'job_type' => HireServiceRequest::JOB_TYPE_ONE_OFF,
            'agreed_amount' => 5000,
            'sessions_total' => 1,
        ]);

        $invoice = HireInvoice::query()->create([
            'number' => 'INV-SETTLE-1',
            'service_request_id' => $serviceRequest->id,
            'sequence' => 1,
            'customer_id' => $customer->id,
            'professional_id' => $professional->id,
            'currency' => 'ATT',
            'items' => [['label' => 'Session', 'amount' => 5000]],
            'subtotal' => 5000,
            'platform_fee' => 500,
            'total' => 5000,
            'professional_payout' => 4500,
            'commission_bps' => 1000,
            'commission_status' => HireInvoice::COMMISSION_PENDING,
            'status' => HireInvoice::STATUS_PAYMENT_SENT,
            'issued_at' => now(),
        ]);

        $payment = Payment::query()->create([
            'user_id' => $customer->id,
            'gateway' => 'wave',
            'gateway_reference' => 'WAVE-INV-'.uniqid(),
            'amount' => 5000,
            'currency' => 'ATT',
            'status' => Payment::STATUS_PENDING,
            'description' => 'HireMe invoice '.$invoice->number,
            'subject_type' => $invoice->getMorphClass(),
            'subject_id' => $invoice->id,
            'metadata' => ['purpose' => 'hire_me_invoice'],
        ]);

        $settlement = app(SettlementService::class)->completeGatewaySettlement($payment->refresh());

        $this->assertSame('hire', $settlement->module);
        $this->assertSame('hire.invoice_settled', $settlement->event);
        $this->assertSame(PaymentSettlement::STATUS_SETTLED, $settlement->status);
        $this->assertSame('HireInvoiceSettlementHandler', $settlement->handler);
        $this->assertSame(500, $settlement->commission_amount);
        $this->assertSame(4500, $settlement->metadata['professional_payout'] ?? null);

        $invoice->refresh();
        $this->assertSame(HireInvoice::STATUS_PAID, $invoice->status);
        $this->assertSame(HireInvoice::COMMISSION_COLLECTED, $invoice->commission_status);

        $wallets = app(WalletService::class);
        $this->assertSame(4500, (int) $wallets->wallet($professional->refresh())->balance);
        $this->assertSame(-5000, (int) $wallets->system('gateway:wave')->refresh()->balance);
        $this->assertSame(0, (int) $wallets->system(WalletService::ACCOUNT_HIRE_CLEARING)->refresh()->balance);
        $this->assertSame(500, (int) $wallets->system(WalletService::ACCOUNT_PLATFORM_REVENUE)->refresh()->balance);
    }

    public function test_non_admin_cannot_reach_admin_settlement_endpoints(): void
    {
        $user = User::factory()->create();
        $payment = $this->payment($user);
        $settlement = PaymentSettlement::query()->where('payment_id', $payment->id)->sole();

        Sanctum::actingAs($user);

        $this->getJson('/api/v1/admin/settlements')->assertForbidden();
        $this->getJson("/api/v1/admin/settlements/{$settlement->id}")->assertForbidden();
        $this->postJson("/api/v1/admin/settlements/{$settlement->id}/retry")->assertForbidden();
    }
}
