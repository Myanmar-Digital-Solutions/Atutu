<?php

namespace Tests\Feature;

use App\Modules\Payments\Models\Payment;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\LedgerReconciliation;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\ReconciliationService;
use App\Modules\Wallet\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReconciliationTest extends TestCase
{
    use RefreshDatabase;

    private function settledTopUp(string $gateway, int $amount, int $credits = 1): Payment
    {
        $user = User::factory()->create();

        $payment = Payment::query()->create([
            'user_id' => $user->id,
            'gateway' => $gateway,
            'reference' => 'PAY-'.uniqid(),
            'amount' => $amount,
            'currency' => 'ATT',
            'status' => Payment::STATUS_SUCCEEDED,
            'metadata' => ['purpose' => 'wallet_topup'],
        ]);

        $wallets = app(WalletService::class);

        for ($i = 0; $i < $credits; $i++) {
            $wallets->credit($user, $amount, WalletTransaction::REASON_TOPUP, $payment, 'Top-up');
        }

        return $payment;
    }

    public function test_matched_settlement_reconciles_to_zero_variance(): void
    {
        $this->settledTopUp('wave', 5000);

        $row = app(ReconciliationService::class)->reconcile('wave')->first();

        $this->assertSame(5000, $row->provider_amount);
        $this->assertSame(5000, $row->ledger_amount);
        $this->assertSame(0, $row->variance);
        $this->assertSame(LedgerReconciliation::STATUS_MATCHED, $row->status);
        $this->assertSame(1, $row->payment_count);
        $this->assertSame('gateway', $row->details['contra_code']);
    }

    public function test_missing_credit_surfaces_as_variance(): void
    {
        $this->settledTopUp('wave', 5000, 0);

        $row = app(ReconciliationService::class)->reconcile('wave')->first();

        $this->assertSame(5000, $row->provider_amount);
        $this->assertSame(0, $row->ledger_amount);
        $this->assertSame(5000, $row->variance);
        $this->assertSame(LedgerReconciliation::STATUS_VARIANCE, $row->status);
    }

    public function test_duplicate_credit_surfaces_as_negative_variance(): void
    {
        $this->settledTopUp('wave', 5000, 2);

        $row = app(ReconciliationService::class)->reconcile('wave')->first();

        $this->assertSame(5000, $row->provider_amount);
        $this->assertSame(10000, $row->ledger_amount);
        $this->assertSame(-5000, $row->variance);
        $this->assertSame(LedgerReconciliation::STATUS_VARIANCE, $row->status);
    }

    public function test_command_exits_zero_when_matched_and_non_zero_on_variance(): void
    {
        $this->settledTopUp('wave', 5000);
        $this->artisan('ledger:reconcile', ['--provider' => 'wave', '--json' => true])
            ->assertExitCode(0);

        $this->settledTopUp('mock', 3000, 0);
        $this->artisan('ledger:reconcile', ['--provider' => 'mock', '--json' => true])
            ->assertExitCode(1);
    }

    public function test_admin_can_view_and_run_reconciliation(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $this->settledTopUp('wave', 5000);

        $this->get(route('admin.wallets.reconciliations.index'))
            ->assertOk()
            ->assertSee('Reconciliation');

        $this->post(route('admin.wallets.reconciliations.run'))
            ->assertRedirect();

        $this->assertDatabaseHas('ledger_reconciliations', [
            'provider' => 'wave',
            'status' => LedgerReconciliation::STATUS_MATCHED,
        ]);
    }
}
