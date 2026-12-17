<?php

namespace Tests\Feature;

use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentSettlement;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminPaymentsPanelTest extends TestCase
{
    use RefreshDatabase;

    private function payment(User $user, array $attributes = []): Payment
    {
        $payment = Payment::query()->create(array_merge([
            'user_id' => $user->id,
            'gateway' => 'wallet',
            'gateway_reference' => 'GW-'.uniqid(),
            'amount' => 9000,
            'currency' => 'ATT',
            'status' => Payment::STATUS_SUCCEEDED,
            'description' => 'Panel test payment',
            'paid_at' => now(),
        ], $attributes));

        if (isset($attributes['created_at'])) {
            $payment->forceFill(['created_at' => $attributes['created_at']])->save();
        }

        return $payment;
    }

    private function settleAs(Payment $payment, string $status, ?string $error = null): PaymentSettlement
    {
        $settlement = PaymentSettlement::query()->where('payment_id', $payment->id)->sole();
        $settlement->forceFill(['status' => $status, 'error' => $error, 'attempts' => 2])->save();

        return $settlement->refresh();
    }

    public function test_overview_compares_the_window_with_the_one_before_it(): void
    {
        $admin = User::factory()->admin()->create();
        $member = User::factory()->create();

        $this->payment($member, ['amount' => 9000]);
        $this->payment($member, ['amount' => 3000, 'created_at' => now()->subDays(20)]);

        $this->actingAs($admin);

        $this->get(route('admin.payments.index'))
            ->assertOk()
            ->assertSee('9,000 ATT')
            ->assertSee('+200.0%')
            ->assertSee('Last 7 days')
            ->assertSee('14 days');

        $this->get(route('admin.payments.transactions', ['status' => 'failed']))
            ->assertOk();
    }

    public function test_a_window_with_no_history_reports_no_prior_comparison(): void
    {
        $admin = User::factory()->admin()->create();
        $member = User::factory()->create();

        $this->payment($member, ['created_at' => now()->subDays(40)]);

        $this->actingAs($admin);

        $this->get(route('admin.payments.index'))
            ->assertOk()
            ->assertSee('no prior window');
    }

    public function test_overview_lists_a_confirmed_payment_that_never_settled(): void
    {
        $admin = User::factory()->admin()->create();
        $member = User::factory()->create();

        $payment = $this->payment($member, ['description' => 'Canvas Bag order']);
        $this->settleAs($payment, PaymentSettlement::STATUS_FAILED, 'Order stock is gone');

        $this->actingAs($admin);

        $this->get(route('admin.payments.index'))
            ->assertOk()
            ->assertSee('Order stock is gone')
            ->assertSee('Retry settlement')
            ->assertSee('2 attempts');
    }

    public function test_a_settled_platform_keeps_the_settlement_panel_quiet(): void
    {
        $admin = User::factory()->admin()->create();
        $member = User::factory()->create();

        $this->payment($member);

        $this->actingAs($admin);

        $this->get(route('admin.payments.index'))
            ->assertOk()
            ->assertSee('Every charge the gateway confirmed')
            ->assertDontSee('Retry settlement');
    }

    public function test_admin_can_retry_a_stuck_settlement(): void
    {
        $admin = User::factory()->admin()->create();
        $member = User::factory()->create();

        $payment = $this->payment($member);
        $settlement = $this->settleAs($payment, PaymentSettlement::STATUS_FAILED, 'Order stock is gone');

        $this->actingAs($admin);

        $this->post(route('admin.payments.settlements.retry', $settlement))->assertRedirect();

        $this->assertSame(PaymentSettlement::STATUS_SETTLED, $settlement->refresh()->status);
        $this->assertNull($settlement->error);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'admin.payment_settlement_retried',
            'subject_id' => $settlement->id,
        ]);

        $this->get(route('admin.payments.index'))
            ->assertOk()
            ->assertSee('Every charge the gateway confirmed');
    }

    public function test_a_charge_flagged_for_manual_refund_is_counted_separately(): void
    {
        $admin = User::factory()->admin()->create();
        $member = User::factory()->create();

        $payment = $this->payment($member, ['metadata' => ['manual_refund_required' => true]]);

        $this->actingAs($admin);

        $this->get(route('admin.payments.index'))
            ->assertOk()
            ->assertSee('charge is marked for manual refund');

        $payment->forceFill(['metadata' => null])->save();

        $this->get(route('admin.payments.index'))
            ->assertOk()
            ->assertDontSee('marked for manual refund');
    }

    public function test_recent_payments_show_the_reference_and_settlement_state(): void
    {
        $admin = User::factory()->admin()->create();
        $member = User::factory()->create();

        $payment = $this->payment($member);

        $this->actingAs($admin);

        $this->get(route('admin.payments.index'))
            ->assertOk()
            ->assertSee($payment->reference)
            ->assertSee('Settled');
    }
}
