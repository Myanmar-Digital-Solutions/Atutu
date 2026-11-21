<?php

namespace Tests\Feature;

use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\LedgerPeriod;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\LedgerPeriodService;
use App\Modules\Wallet\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Tests\TestCase;

class LedgerPeriodTest extends TestCase
{
    use RefreshDatabase;

    private function balancedTopUp(int $amount = 5000): User
    {
        $user = User::factory()->create();
        app(WalletService::class)->credit($user, $amount, WalletTransaction::REASON_TOPUP, null, 'Top-up');

        return $user;
    }

    private function orphanCredit(User $user, int $amount): void
    {
        $wallet = app(WalletService::class)->wallet($user);

        DB::table('wallet_transactions')->insert([
            'wallet_id' => $wallet->id,
            'user_id' => $user->id,
            'entry_group' => (string) Str::ulid(),
            'type' => WalletTransaction::TYPE_CREDIT,
            'reason' => WalletTransaction::REASON_TOPUP,
            'amount' => $amount,
            'balance_after' => $wallet->balance + $amount,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_trial_balance_nets_to_zero_for_balanced_legs(): void
    {
        $this->balancedTopUp(5000);

        $trial = app(LedgerPeriodService::class)->trialBalance(now()->startOfDay(), now()->endOfDay());

        $this->assertSame(5000, $trial['total_credits']);
        $this->assertSame(5000, $trial['total_debits']);
        $this->assertSame(0, $trial['trial_balance']);
        $this->assertSame(2, $trial['entry_count']);
    }

    public function test_balanced_period_closes_and_command_exits_zero(): void
    {
        $this->balancedTopUp(5000);

        $period = app(LedgerPeriodService::class)->close(
            now()->startOfDay(),
            now()->endOfDay(),
            'Today',
        );

        $this->assertSame(LedgerPeriod::STATUS_CLOSED, $period->status);
        $this->assertNotNull($period->closed_at);
        $this->assertSame(0, $period->trial_balance);

        $this->artisan('ledger:close', [
            '--from' => now()->subDay()->format('Y-m-d'),
            '--to' => now()->subDay()->format('Y-m-d'),
            '--label' => 'Yesterday command',
            '--json' => true,
        ])->assertExitCode(0);
    }

    public function test_unbalanced_period_is_not_closed_and_command_fails(): void
    {
        $user = $this->balancedTopUp(5000);
        $this->orphanCredit($user, 1000);

        $period = app(LedgerPeriodService::class)->close(
            now()->startOfDay(),
            now()->endOfDay(),
            'Broken',
        );

        $this->assertSame(LedgerPeriod::STATUS_VARIANCE, $period->status);
        $this->assertNull($period->closed_at);
        $this->assertSame(1000, $period->trial_balance);

        $this->artisan('ledger:close', [
            '--from' => now()->format('Y-m-d'),
            '--to' => now()->format('Y-m-d'),
            '--json' => true,
        ])->assertExitCode(1);
    }

    public function test_closed_period_cannot_be_closed_again(): void
    {
        $this->balancedTopUp(5000);
        $service = app(LedgerPeriodService::class);

        $service->close(now()->startOfDay(), now()->endOfDay(), 'Today');

        $this->expectException(InvalidArgumentException::class);
        $service->close(now()->startOfDay(), now()->endOfDay(), 'Today again');
    }

    public function test_admin_can_view_trial_balance_and_close_a_period(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);
        $this->balancedTopUp(5000);

        $this->get(route('admin.wallets.periods.index'))
            ->assertOk()
            ->assertSee('Trial balance');

        $this->post(route('admin.wallets.periods.close'), [
            'from' => now()->format('Y-m-d'),
            'to' => now()->format('Y-m-d'),
            'label' => 'Admin close',
        ])->assertRedirect();

        $this->assertDatabaseHas('ledger_periods', [
            'label' => 'Admin close',
            'status' => LedgerPeriod::STATUS_CLOSED,
        ]);
    }
}
