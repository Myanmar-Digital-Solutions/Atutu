<?php

namespace Tests\Feature;

use App\Modules\Savings\Models\SavingsAccount;
use App\Modules\Savings\Models\SavingsPlan;
use App\Modules\Savings\Models\SavingsTransaction;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\Wallet;
use App\Modules\Wallet\Models\WalletTransaction;
use Database\Seeders\SavingsPlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SavingsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(SavingsPlansSeeder::class);
        Carbon::setTestNow('2026-11-16 09:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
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

    private function plan(string $code): SavingsPlan
    {
        return SavingsPlan::query()->where('code', $code)->firstOrFail();
    }

    private function walletBalance(User $user): int
    {
        return (int) Wallet::query()->where('user_id', $user->id)->value('balance');
    }

    private function openAccount(User $user, string $code, int $amount): array
    {
        Sanctum::actingAs($user);

        return $this->postJson('/api/savings/accounts', [
            'plan_id' => $this->plan($code)->id,
            'amount' => $amount,
        ])->assertCreated()->json('account');
    }

    public function test_plans_are_listed_with_rates(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/savings/plans')
            ->assertOk()
            ->assertJsonPath('plans.0.code', 'flexi')
            ->assertJsonPath('plans.1.code', 'lock_1d')
            ->assertJsonPath('plans.6.code', 'lock_1y')
            ->assertJsonPath('plans.1.interest_rate', 0.01)
            ->assertJsonPath('plans.6.term_label', '1 Year');
    }

    public function test_opening_a_flexible_account_moves_wallet_money_into_savings(): void
    {
        $user = User::factory()->create();
        $this->fund($user, 100000);

        $account = $this->openAccount($user, 'flexi', 50000);

        $this->assertSame(50000, $account['principal']);
        $this->assertSame(50000, $account['balance']);
        $this->assertSame('active', $account['status']);
        $this->assertTrue($account['can_deposit']);
        $this->assertTrue($account['can_withdraw']);
        $this->assertSame(50000, $this->walletBalance($user));

        $this->assertDatabaseHas('savings_transactions', [
            'savings_account_id' => $account['id'],
            'type' => SavingsTransaction::TYPE_DEPOSIT,
            'amount' => 50000,
        ]);

        $this->assertDatabaseHas('wallet_transactions', [
            'user_id' => $user->id,
            'reason' => WalletTransaction::REASON_SAVINGS_DEPOSIT,
            'amount' => 50000,
        ]);

        $pool = Wallet::query()->where('code', 'savings_pool')->firstOrFail();
        $this->assertSame(50000, (int) $pool->balance);
    }

    public function test_flexible_savings_accrue_daily_interest_and_can_be_withdrawn_partially(): void
    {
        $user = User::factory()->create();
        $this->fund($user, 1000000);
        $account = $this->openAccount($user, 'flexi', 1000000);

        Carbon::setTestNow(now()->addDays(10));

        $this->getJson('/api/savings/accounts/'.$account['id'])
            ->assertOk()
            ->assertJsonPath('account.interest_accrued', 410)
            ->assertJsonPath('account.balance', 1000410);

        $this->postJson('/api/savings/accounts/'.$account['id'].'/withdrawals', [
            'amount' => 500000,
        ])
            ->assertOk()
            ->assertJsonPath('payout.total', 500000)
            ->assertJsonPath('payout.interest', 410)
            ->assertJsonPath('payout.principal', 499590)
            ->assertJsonPath('account.principal', 500410)
            ->assertJsonPath('account.status', 'active');

        $this->assertSame(500000, $this->walletBalance($user));

        $this->postJson('/api/savings/accounts/'.$account['id'].'/withdrawals')
            ->assertOk()
            ->assertJsonPath('account.status', 'closed')
            ->assertJsonPath('account.balance', 0);

        $this->assertSame(1000410, $this->walletBalance($user));
        $this->assertSame(
            410,
            (int) SavingsAccount::query()->findOrFail($account['id'])->interest_paid,
        );
    }

    public function test_locked_savings_reject_early_withdrawal_then_pay_at_maturity(): void
    {
        $user = User::factory()->create();
        $this->fund($user, 1000000);
        $account = $this->openAccount($user, 'lock_1w', 500000);

        $this->assertSame(500000, $this->walletBalance($user));

        $this->postJson('/api/savings/accounts/'.$account['id'].'/withdrawals')
            ->assertStatus(422)
            ->assertJsonValidationErrors('account');

        $this->postJson('/api/savings/accounts/'.$account['id'].'/deposits', [
            'amount' => 1000,
        ])->assertStatus(422);

        Carbon::setTestNow(now()->addDays(7));

        $this->postJson('/api/savings/accounts/'.$account['id'].'/withdrawals')
            ->assertOk()
            ->assertJsonPath('payout.interest', 400)
            ->assertJsonPath('payout.principal', 500000)
            ->assertJsonPath('account.status', 'closed');

        $this->assertSame(1000400, $this->walletBalance($user));
    }

    public function test_locked_savings_mature_after_the_full_term(): void
    {
        $user = User::factory()->create();
        $this->fund($user, 2000000);
        $account = $this->openAccount($user, 'lock_1m', 1000000);

        Carbon::setTestNow(now()->addDays(29));

        $this->getJson('/api/savings/accounts/'.$account['id'])
            ->assertOk()
            ->assertJsonPath('account.status', 'active')
            ->assertJsonPath('account.can_withdraw', false)
            ->assertJsonPath('account.interest_accrued', 0);

        Carbon::setTestNow(now()->addDay());

        $this->getJson('/api/savings/accounts/'.$account['id'])
            ->assertOk()
            ->assertJsonPath('account.status', 'matured')
            ->assertJsonPath('account.interest_accrued', 4000)
            ->assertJsonPath('account.balance', 1004000)
            ->assertJsonPath('account.can_withdraw', true);
    }

    public function test_rate_edits_do_not_rewrite_existing_accounts(): void
    {
        $user = User::factory()->create();
        $this->fund($user, 1000000);
        $account = $this->openAccount($user, 'flexi', 1000000);

        $this->plan('flexi')->forceFill(['interest_bps' => 300])->save();

        Carbon::setTestNow(now()->addDays(10));

        $this->getJson('/api/savings/accounts/'.$account['id'])
            ->assertOk()
            ->assertJsonPath('account.interest_accrued', 410);
    }

    public function test_accounts_are_private_to_their_owner(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $this->fund($owner, 100000);
        $account = $this->openAccount($owner, 'flexi', 50000);

        Sanctum::actingAs($other);

        $this->getJson('/api/savings/accounts/'.$account['id'])->assertNotFound();
        $this->postJson('/api/savings/accounts/'.$account['id'].'/withdrawals')->assertNotFound();
    }

    public function test_opening_respects_plan_minimums_and_wallet_balance(): void
    {
        $user = User::factory()->create();
        $this->fund($user, 10000);

        Sanctum::actingAs($user);

        $this->postJson('/api/savings/accounts', [
            'plan_id' => $this->plan('lock_1y')->id,
            'amount' => 5000,
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('amount');

        $this->postJson('/api/savings/accounts', [
            'plan_id' => $this->plan('flexi')->id,
            'amount' => 50000,
        ])->assertStatus(422);

        $this->assertSame(10000, $this->walletBalance($user));
        $this->assertDatabaseCount('savings_accounts', 0);
    }

    public function test_flexible_top_ups_respect_the_plan_floor_and_a_closed_account_refuses_more_money(): void
    {
        $user = User::factory()->create();
        $this->fund($user, 200000);
        $account = $this->openAccount($user, 'flexi', 100000);

        $this->postJson('/api/savings/accounts/'.$account['id'].'/deposits', [
            'amount' => 500,
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('amount');

        $this->postJson('/api/savings/accounts/'.$account['id'].'/deposits', [
            'amount' => 5000,
        ])
            ->assertCreated()
            ->assertJsonPath('account.principal', 105000)
            ->assertJsonPath('account.balance', 105000);

        $this->assertSame(95000, $this->walletBalance($user));
        $this->assertSame(2, SavingsTransaction::query()
            ->where('savings_account_id', $account['id'])
            ->where('type', SavingsTransaction::TYPE_DEPOSIT)
            ->count());

        $this->postJson('/api/savings/accounts/'.$account['id'].'/withdrawals')
            ->assertOk()
            ->assertJsonPath('account.status', 'closed');

        $this->postJson('/api/savings/accounts/'.$account['id'].'/deposits', [
            'amount' => 1000,
        ])->assertStatus(422);

        $this->postJson('/api/savings/accounts/'.$account['id'].'/withdrawals', [
            'amount' => 1000,
        ])->assertStatus(422);

        $this->assertSame(200000, $this->walletBalance($user));
    }

    public function test_matured_locked_savings_must_be_taken_in_full_and_cannot_close_twice(): void
    {
        $user = User::factory()->create();
        $this->fund($user, 600000);
        $account = $this->openAccount($user, 'lock_1w', 500000);

        Carbon::setTestNow(now()->addDays(7));

        $this->getJson('/api/savings/accounts/'.$account['id'])
            ->assertOk()
            ->assertJsonPath('account.status', 'matured')
            ->assertJsonPath('account.balance', 500400);

        $this->postJson('/api/savings/accounts/'.$account['id'].'/withdrawals', [
            'amount' => 100000,
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('amount');

        $this->assertSame(100000, $this->walletBalance($user));

        $this->postJson('/api/savings/accounts/'.$account['id'].'/withdrawals')
            ->assertOk()
            ->assertJsonPath('account.status', 'closed');

        $this->assertSame(600400, $this->walletBalance($user));

        $this->postJson('/api/savings/accounts/'.$account['id'].'/withdrawals', [
            'amount' => 1,
        ])->assertStatus(422);

        $this->assertSame(600400, $this->walletBalance($user));
    }

    public function test_the_scheduled_command_accrues_flexible_interest_and_matures_locked_accounts_once(): void
    {
        $user = User::factory()->create();
        $this->fund($user, 2000000);
        $flexi = $this->openAccount($user, 'flexi', 1000000);
        $locked = $this->openAccount($user, 'lock_1w', 500000);

        Carbon::setTestNow(now()->addDays(8));

        $this->artisan('savings:process')->assertSuccessful();

        $flexiRow = SavingsAccount::query()->findOrFail($flexi['id']);
        $lockedRow = SavingsAccount::query()->findOrFail($locked['id']);

        $this->assertSame(328, (int) $flexiRow->interest_accrued);
        $this->assertSame(SavingsAccount::STATUS_ACTIVE, $flexiRow->status);
        $this->assertSame(400, (int) $lockedRow->interest_accrued);
        $this->assertSame(SavingsAccount::STATUS_MATURED, $lockedRow->status);

        $this->artisan('savings:process')->assertSuccessful();

        $this->assertSame(328, (int) $flexiRow->fresh()->interest_accrued);
        $this->assertSame(400, (int) $lockedRow->fresh()->interest_accrued);

        $this->getJson('/api/savings')
            ->assertOk()
            ->assertJsonPath('total_principal', 1500000)
            ->assertJsonPath('total_interest', 728)
            ->assertJsonPath('total_balance', 1500728)
            ->assertJsonPath('active_count', 2)
            ->assertJsonCount(2, 'accounts');
    }

    public function test_an_inactive_plan_cannot_be_opened_and_an_empty_book_summarises_to_zero(): void
    {
        $user = User::factory()->create();
        $this->fund($user, 100000);

        Sanctum::actingAs($user);
        $this->getJson('/api/savings')
            ->assertOk()
            ->assertJsonPath('total_principal', 0)
            ->assertJsonPath('total_interest', 0)
            ->assertJsonPath('total_balance', 0)
            ->assertJsonPath('active_count', 0)
            ->assertJsonCount(0, 'accounts');

        $plan = $this->plan('flexi');
        $plan->forceFill(['is_active' => false])->save();

        $this->postJson('/api/savings/accounts', [
            'plan_id' => $plan->id,
            'amount' => 50000,
        ])->assertNotFound();

        $this->assertSame(100000, $this->walletBalance($user));
        $this->assertDatabaseCount('savings_accounts', 0);
    }
}
