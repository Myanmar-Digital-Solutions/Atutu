<?php

namespace Tests\Feature;

use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\Wallet;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class DoubleEntryLedgerTest extends TestCase
{
    use RefreshDatabase;

    private function wallets(): WalletService
    {
        return app(WalletService::class);
    }

    public function test_credit_and_debit_post_balancing_counterparty_legs(): void
    {
        $user = User::factory()->create();
        $wallets = $this->wallets();

        $wallets->credit($user, 5000, WalletTransaction::REASON_TOPUP, null, 'Top up');
        $wallets->debit($user, 1200, WalletTransaction::REASON_ADJUSTMENT, null, 'Correction');

        $this->assertSame(3800, (int) $user->wallet()->first()->balance);
        $this->assertSame(0, (int) Wallet::query()->sum('balance'));
        $this->assertSame(-5000, (int) $wallets->system(WalletService::ACCOUNT_GATEWAY)->balance);
        $this->assertSame(1200, (int) $wallets->system(WalletService::ACCOUNT_ADJUSTMENTS)->balance);

        [$primary, $counterparty] = WalletTransaction::query()
            ->where('reason', WalletTransaction::REASON_TOPUP)
            ->orderBy('id')
            ->get()
            ->all();

        $this->assertSame(WalletTransaction::TYPE_CREDIT, $primary->type);
        $this->assertSame(WalletTransaction::TYPE_DEBIT, $counterparty->type);
        $this->assertSame($primary->entry_group, $counterparty->entry_group);
        $this->assertSame($primary->wallet_id, $counterparty->counterparty_wallet_id);
        $this->assertSame($counterparty->wallet_id, $primary->counterparty_wallet_id);
        $this->assertNull($counterparty->user_id);
        $this->assertSame(WalletService::ACCOUNT_GATEWAY, $counterparty->wallet->code);
    }

    public function test_qr_transfer_pairs_the_two_user_wallets_directly(): void
    {
        config(['atutu.wallet.min_balance' => 0]);
        $payer = User::factory()->create();
        $recipient = User::factory()->create();
        $wallets = $this->wallets();

        $wallets->credit($payer, 5000, WalletTransaction::REASON_TOPUP);

        $wallets->transferBetween(
            $payer,
            $recipient,
            1500,
            WalletTransaction::REASON_QR_PAYMENT,
            WalletTransaction::REASON_QR_RECEIVE,
            null,
            'QR payment',
            'QR payment received',
        );

        $outgoing = WalletTransaction::query()->where('reason', WalletTransaction::REASON_QR_PAYMENT)->sole();
        $incoming = WalletTransaction::query()->where('reason', WalletTransaction::REASON_QR_RECEIVE)->sole();

        $this->assertSame($outgoing->entry_group, $incoming->entry_group);
        $this->assertSame($outgoing->wallet_id, $incoming->counterparty_wallet_id);
        $this->assertSame($incoming->wallet_id, $outgoing->counterparty_wallet_id);
        $this->assertNotNull($outgoing->user_id);
        $this->assertNotNull($incoming->user_id);
        $this->assertSame(3500, (int) $payer->wallet()->first()->balance);
        $this->assertSame(1500, (int) $recipient->wallet()->first()->balance);
        $this->assertSame(0, (int) $wallets->system(WalletService::ACCOUNT_ESCROW)->balance);
        $this->assertSame(0, (int) Wallet::query()->sum('balance'));
    }

    public function test_pending_transfer_moves_value_through_escrow(): void
    {
        $sender = User::factory()->create();
        $recipient = User::factory()->create();
        $wallets = $this->wallets();

        $wallets->credit($sender, 5000, WalletTransaction::REASON_TOPUP);
        $wallets->debit($sender, 1000, WalletTransaction::REASON_TRANSFER_OUT);

        $this->assertSame(1000, (int) $wallets->system(WalletService::ACCOUNT_ESCROW)->balance);
        $this->assertSame(0, (int) Wallet::query()->sum('balance'));

        $wallets->credit($recipient, 1000, WalletTransaction::REASON_TRANSFER_IN);

        $this->assertSame(0, (int) $wallets->system(WalletService::ACCOUNT_ESCROW)->balance);
        $this->assertSame(4000, (int) $sender->wallet()->first()->balance);
        $this->assertSame(1000, (int) $recipient->wallet()->first()->balance);
        $this->assertSame(0, (int) Wallet::query()->sum('balance'));
    }

    public function test_admin_ledger_pages_expose_system_accounts_and_counterparties(): void
    {
        $admin = User::factory()->admin()->create();
        $user = User::factory()->create(['name' => 'Ledger Customer']);
        $wallets = $this->wallets();

        $wallets->credit($user, 5000, WalletTransaction::REASON_TOPUP, null, 'Top up');

        $this->actingAs($admin)
            ->get(route('admin.wallets.index'))
            ->assertOk()
            ->assertSee('System accounts')
            ->assertSee('Payment gateway clearing')
            ->assertSee('Ledger Customer');

        $gateway = $wallets->system(WalletService::ACCOUNT_GATEWAY);

        $this->actingAs($admin)
            ->get(route('admin.wallets.show', $gateway))
            ->assertOk()
            ->assertSee('Contra account')
            ->assertDontSee('Adjust balance');

        $this->actingAs($admin)
            ->get(route('admin.wallets.show', $user->wallet()->first()))
            ->assertOk()
            ->assertSee('Counterparty')
            ->assertSee('Payment gateway clearing');
    }

    public function test_insufficient_transfer_leaves_both_wallets_untouched(): void
    {
        $payer = User::factory()->create();
        $recipient = User::factory()->create();
        $wallets = $this->wallets();

        $wallets->credit($payer, 500, WalletTransaction::REASON_TOPUP);

        try {
            $wallets->transferBetween(
                $payer,
                $recipient,
                1000,
                WalletTransaction::REASON_QR_PAYMENT,
                WalletTransaction::REASON_QR_RECEIVE,
            );

            $this->fail('The transfer should have been rejected.');
        } catch (ValidationException) {
            // Expected.
        }

        $this->assertSame(500, (int) $payer->wallet()->first()->balance);
        $this->assertSame(0, (int) $recipient->wallet()->first()->balance);
        $this->assertSame(0, WalletTransaction::query()->where('reason', WalletTransaction::REASON_QR_PAYMENT)->count());
    }
}
