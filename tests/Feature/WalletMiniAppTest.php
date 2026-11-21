<?php

namespace Tests\Feature;

use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\Wallet;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Models\WalletTransfer;
use App\Modules\Wallet\Models\WalletWithdrawal;
use App\Modules\Wallet\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class WalletMiniAppTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');

        // Keep throttle counters out of the way; rate limiting has its own
        // dedicated tests and the array cache survives between test methods.
        config([
            'atutu.limits.payments' => 1000,
            'atutu.limits.pay_code' => 1000,
            'atutu.limits.wallet_pin' => 1000,
        ]);
    }

    private function card(User $user): PaymentMethod
    {
        Sanctum::actingAs($user);

        $id = $this->postJson('/api/payment-methods', [
            'type' => 'card',
            'card_number' => '4242424242424242',
            'exp_month' => 12,
            'exp_year' => now()->year + 2,
            'cvv' => '123',
        ])->assertCreated()->json('id');

        return PaymentMethod::query()->findOrFail($id);
    }

    private function fund(User $user, int $amount): void
    {
        $this->card($user);

        Sanctum::actingAs($user);

        $this->postJson('/api/wallet/topups', [
            'amount' => $amount,
            'payment_method_id' => PaymentMethod::query()
                ->where('user_id', $user->id)
                ->value('id'),
        ])->assertCreated();
    }

    private function walletBalance(User $user): int
    {
        return (int) $user->wallet()->firstOrCreate([], [
            'type' => Wallet::TYPE_USER,
            'balance' => 0,
            'currency' => 'ATT',
        ])->balance;
    }

    private function submitDeposit(User $user, int $amount, string $provider = 'KBZPay'): Payment
    {
        Sanctum::actingAs($user);

        $payload = $this->withHeaders(['Accept' => 'application/json'])
            ->post('/api/wallet/deposits', [
                'amount' => $amount,
                'provider' => $provider,
                'sender_name' => 'Aung Aung',
                'sender_phone' => '09123456789',
                'transaction_reference' => 'SLIP-'.uniqid(),
                'receipt' => UploadedFile::fake()->image('receipt.jpg'),
            ])
            ->assertStatus(202)
            ->assertJsonPath('pending', true)
            ->json();

        return Payment::query()->findOrFail($payload['deposit']['id']);
    }

    public function test_overview_exposes_balances_statistics_account_and_security_state(): void
    {
        $user = User::factory()->create();
        $this->fund($user, 12000);

        Sanctum::actingAs($user);

        $response = $this->getJson('/api/wallet')->assertOk();

        $response
            ->assertJsonPath('balance', 12000)
            ->assertJsonPath('available_balance', 2000)
            ->assertJsonPath('withdrawable', 2000)
            ->assertJsonPath('reserved_balance', 10000)
            ->assertJsonPath('min_balance', 10000)
            ->assertJsonPath('pending_total', 0)
            ->assertJsonPath('pin_set', false)
            ->assertJsonPath('account.status', Wallet::STATUS_ACTIVE);

        $payload = $response->json();
        $wallet = Wallet::query()->where('user_id', $user->id)->firstOrFail();

        $this->assertSame((string) $wallet->account_number, $payload['account']['number']);
        $this->assertMatchesRegularExpression('/^[1-9]\d{15}$/', $payload['account']['number']);
        $this->assertCount(6, $payload['statistics']['months']);
        $this->assertSame(12000, $payload['statistics']['total_in']);
        $this->assertSame(0, $payload['statistics']['total_out']);
        $this->assertSame(12000, $payload['total_deposits']);
        $this->assertSame(1, $payload['methods_count']);
        $this->assertCount(1, $payload['recent']);
    }

    public function test_manual_deposit_is_credited_exactly_once_when_approved(): void
    {
        $user = User::factory()->create();
        $admin = User::factory()->create(['is_admin' => true]);

        $deposit = $this->submitDeposit($user, 1500);

        $this->assertSame('manual', $deposit->gateway);
        $this->assertSame(Payment::STATUS_PENDING, $deposit->status);
        $this->assertSame(0, $this->walletBalance($user));

        app(WalletService::class)->approveTopUp($deposit, $admin);

        $this->assertSame(1500, $this->walletBalance($user));
        $this->assertSame(Payment::STATUS_SUCCEEDED, $deposit->fresh()->status);
        $this->assertSame(1, WalletTransaction::query()
            ->where('user_id', $user->id)
            ->where('reason', WalletTransaction::REASON_TOPUP)
            ->count());

        try {
            app(WalletService::class)->approveTopUp($deposit->fresh(), $admin);
            $this->fail('A reviewed deposit must never be credited twice.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('payment', $exception->errors());
        }

        $this->assertSame(1500, $this->walletBalance($user));
        $this->assertSame(1, WalletTransaction::query()
            ->where('user_id', $user->id)
            ->where('reason', WalletTransaction::REASON_TOPUP)
            ->count());
    }

    public function test_cancelling_a_pending_deposit_marks_it_cancelled_and_blocks_repeats(): void
    {
        $user = User::factory()->create();
        $deposit = $this->submitDeposit($user, 1200);

        Sanctum::actingAs($user);

        $this->postJson('/api/wallet/deposits/'.$deposit->id.'/cancel')
            ->assertOk()
            ->assertJsonPath('deposit.status', Payment::STATUS_CANCELLED);

        $this->postJson('/api/wallet/deposits/'.$deposit->id.'/cancel')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('deposit');

        $this->assertSame(Payment::STATUS_CANCELLED, $deposit->fresh()->status);
        $this->assertSame(0, $this->walletBalance($user));

        $stranger = User::factory()->create();
        Sanctum::actingAs($stranger);

        $this->postJson('/api/wallet/deposits/'.$deposit->id.'/cancel')->assertNotFound();
    }

    public function test_deposit_options_expose_manual_providers_and_reject_card_or_unknown_sources(): void
    {
        $user = User::factory()->create();
        $card = $this->card($user);

        Sanctum::actingAs($user);

        $options = $this->getJson('/api/wallet/deposit-options')->assertOk()->json();

        $this->assertTrue($options['requires_receipt']);
        $providers = array_column($options['providers'], 'provider');
        $this->assertContains('KBZPay', $providers);
        $this->assertContains('KBZ Bank', $providers);

        $this->withHeaders(['Accept' => 'application/json'])
            ->post('/api/wallet/deposits', [
                'amount' => 2000,
                'provider' => 'Wave Money',
                'receipt' => UploadedFile::fake()->image('slip.jpg'),
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('provider');

        $this->withHeaders(['Accept' => 'application/json'])
            ->post('/api/wallet/deposits', [
                'amount' => 2000,
                'payment_method_id' => $card->id,
                'receipt' => UploadedFile::fake()->image('slip.jpg'),
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('payment_method_id');

        $this->assertSame(0, Payment::query()->count());
    }

    public function test_deposit_receipt_is_served_only_to_its_owner(): void
    {
        $user = User::factory()->create();
        $deposit = $this->submitDeposit($user, 1500);

        $this->get('/api/wallet/deposits/'.$deposit->id.'/receipt')
            ->assertOk()
            ->assertHeader('content-type', 'image/jpeg');

        $stranger = User::factory()->create();
        Sanctum::actingAs($stranger);

        $this->get('/api/wallet/deposits/'.$deposit->id.'/receipt')->assertNotFound();
    }

    public function test_withdrawal_quote_reports_fees_and_cancelling_refunds_the_hold(): void
    {
        config([
            'atutu.wallet.withdraw_fee_flat' => 100,
            'atutu.wallet.withdraw_fee_bps' => 100,
        ]);

        $user = User::factory()->create();
        $this->fund($user, 12000);

        Sanctum::actingAs($user);
        $method = $this->card($user);

        $this->postJson('/api/wallet/withdrawals/quote', [
            'amount' => 2000,
            'payment_method_id' => $method->id,
        ])
            ->assertOk()
            ->assertJsonPath('quote.fee', 120)
            ->assertJsonPath('quote.net_amount', 1880)
            ->assertJsonPath('quote.available_balance', 2000)
            ->assertJsonPath('quote.reserved_balance', 10000);

        $withdrawal = $this->postJson('/api/wallet/withdrawals', [
            'amount' => 2000,
            'payment_method_id' => $method->id,
        ])
            ->assertCreated()
            ->assertJsonPath('wallet.balance', 10000)
            ->assertJsonPath('withdrawal.fee', 120)
            ->assertJsonPath('withdrawal.net_amount', 1880)
            ->assertJsonPath('withdrawal.status', WalletWithdrawal::STATUS_PENDING)
            ->json('withdrawal');

        $this->assertSame(10000, $this->walletBalance($user));

        $this->postJson('/api/wallet/withdrawals/'.$withdrawal['id'].'/cancel')
            ->assertOk()
            ->assertJsonPath('wallet.balance', 12000)
            ->assertJsonPath('withdrawal.status', WalletWithdrawal::STATUS_CANCELLED);

        $this->assertSame(12000, $this->walletBalance($user));
        $this->assertSame(1, WalletTransaction::query()
            ->where('user_id', $user->id)
            ->where('reason', WalletTransaction::REASON_PAYOUT)
            ->count());
        $this->assertSame(1, WalletTransaction::query()
            ->where('user_id', $user->id)
            ->where('reason', WalletTransaction::REASON_PAYOUT_REFUND)
            ->count());
    }

    public function test_instant_transfers_charge_the_fee_and_require_the_transaction_pin(): void
    {
        config(['atutu.wallet.min_balance' => 0]);
        config([
            'atutu.wallet.transfer_fee_flat' => 50,
            'atutu.wallet.transfer_fee_bps' => 100,
        ]);

        $sender = User::factory()->create();
        $recipient = User::factory()->create();
        $this->fund($sender, 5000);

        Sanctum::actingAs($sender);

        $this->postJson('/api/wallet/pin', ['pin' => '2468'])
            ->assertOk()
            ->assertJsonPath('pin_set', true);

        $payload = [
            'recipient_id' => $recipient->id,
            'amount' => 2000,
            'note' => 'Lunch',
        ];

        $this->postJson('/api/wallet/transfers/instant', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('pin');

        $this->assertSame(5000, $this->walletBalance($sender));

        $this->postJson('/api/wallet/transfers/instant', $payload + ['pin' => '2468'])
            ->assertCreated()
            ->assertJsonPath('fee', 70)
            ->assertJsonPath('wallet.balance', 2930)
            ->assertJsonPath('transfer.kind', WalletTransfer::KIND_INSTANT)
            ->assertJsonPath('transfer.status', WalletTransfer::STATUS_ACCEPTED);

        $this->assertSame(2930, $this->walletBalance($sender));
        $this->assertSame(2000, $this->walletBalance($recipient));

        $out = WalletTransaction::query()
            ->where('user_id', $sender->id)
            ->where('reason', WalletTransaction::REASON_TRANSFER_OUT)
            ->firstOrFail();
        $in = WalletTransaction::query()
            ->where('user_id', $recipient->id)
            ->where('reason', WalletTransaction::REASON_TRANSFER_IN)
            ->firstOrFail();

        $this->assertSame($out->entry_group, $in->entry_group);
        $this->assertSame(1, WalletTransaction::query()
            ->where('user_id', $sender->id)
            ->where('reason', WalletTransaction::REASON_PLATFORM_FEE)
            ->count());

        $this->postJson('/api/wallet/transfers/instant', [
            'recipient_id' => $sender->id,
            'amount' => 500,
            'pin' => '2468',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('recipient_id');

        $this->assertSame(2930, $this->walletBalance($sender));
    }

    public function test_transfer_cannot_spend_the_locked_reserve(): void
    {
        $sender = User::factory()->create();
        $recipient = User::factory()->create();
        $this->fund($sender, 12000);

        Sanctum::actingAs($sender);

        $this->postJson('/api/wallet/transfers/instant', [
            'recipient_id' => $recipient->id,
            'amount' => 5000,
            'note' => 'Reserve',
        ])->assertUnprocessable();

        $this->assertSame(12000, $this->walletBalance($sender));

        $this->postJson('/api/wallet/transfers/instant', [
            'recipient_id' => $recipient->id,
            'amount' => 2000,
            'note' => 'Above reserve',
        ])->assertCreated();

        $this->assertSame(10000, $this->walletBalance($sender));
    }

    public function test_pin_attempts_lock_out_after_five_failures(): void
    {
        config(['atutu.wallet.min_balance' => 0]);

        $sender = User::factory()->create();
        $recipient = User::factory()->create();
        $this->fund($sender, 5000);

        Sanctum::actingAs($sender);

        $this->postJson('/api/wallet/pin', ['pin' => '2468'])->assertOk();

        $payload = ['recipient_id' => $recipient->id, 'amount' => 1000, 'note' => 'Lockout'];

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/wallet/transfers/instant', $payload + ['pin' => '1357'])
                ->assertUnprocessable()
                ->assertJsonValidationErrors('pin');
        }

        $this->postJson('/api/wallet/transfers/instant', $payload + ['pin' => '2468'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('pin');

        $this->assertSame(5000, $this->walletBalance($sender));
    }

    public function test_paying_a_scanned_pay_code_credits_the_recipient_and_blocks_self_payment(): void
    {
        config(['atutu.wallet.min_balance' => 0]);
        config(['atutu.wallet.transfer_fee_flat' => 20]);

        $payer = User::factory()->create();
        $owner = User::factory()->create();
        $this->fund($payer, 5000);

        Sanctum::actingAs($owner);
        $token = $this->getJson('/api/wallet/pay-code')->assertOk()->json('token');

        Sanctum::actingAs($payer);

        $this->postJson('/api/wallet/pay-code/resolve', ['token' => $token])
            ->assertOk()
            ->assertJsonPath('user.id', $owner->id);

        $this->postJson('/api/wallet/pay', [
            'token' => $token,
            'amount' => 1000,
            'note' => 'Coffee',
        ])
            ->assertCreated()
            ->assertJsonPath('fee', 20)
            ->assertJsonPath('wallet.balance', 3980)
            ->assertJsonPath('transfer.kind', WalletTransfer::KIND_QR)
            ->assertJsonPath('transfer.status', WalletTransfer::STATUS_ACCEPTED);

        $this->assertSame(1000, $this->walletBalance($owner));
        $this->assertSame(3980, $this->walletBalance($payer));

        $ownToken = $this->getJson('/api/wallet/pay-code')->assertOk()->json('token');

        $this->postJson('/api/wallet/pay', ['token' => $ownToken, 'amount' => 500])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('token');

        $this->assertSame(3980, $this->walletBalance($payer));
        $this->assertSame(1, WalletTransfer::query()->where('kind', WalletTransfer::KIND_QR)->count());
    }

    public function test_a_wallet_number_finds_its_owner_typed_plain_or_grouped(): void
    {
        $sender = User::factory()->create();
        $recipient = User::factory()->create();

        $number = (string) app(WalletService::class)->wallet($recipient)->account_number;
        $this->assertMatchesRegularExpression('/^[1-9]\d{15}$/', $number);

        Sanctum::actingAs($sender);

        foreach ([$number, implode(' ', str_split($number, 4))] as $typed) {
            $this->postJson('/api/wallet/transfers/resolve', ['recipient' => $typed])
                ->assertOk()
                ->assertJsonPath('recipient.id', $recipient->id)
                ->assertJsonPath('wallet_number', $number);
        }

        $this->postJson('/api/wallet/transfers/resolve', ['recipient' => '9999999999999999'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('recipient');
    }

    public function test_a_frozen_wallet_cannot_send_money_but_still_receives_approved_deposits(): void
    {
        config(['atutu.wallet.min_balance' => 0]);
        $user = User::factory()->create();
        $recipient = User::factory()->create();
        $this->fund($user, 5000);

        app(WalletService::class)->freeze($user, 'Under review');

        Sanctum::actingAs($user);

        $this->getJson('/api/wallet')
            ->assertOk()
            ->assertJsonPath('status', Wallet::STATUS_FROZEN)
            ->assertJsonPath('restricted', true)
            ->assertJsonPath('restriction_reason', 'Under review');

        $this->postJson('/api/wallet/transfers/instant', [
            'recipient_id' => $recipient->id,
            'amount' => 500,
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('wallet');

        $deposit = $this->submitDeposit($user, 1500);
        app(WalletService::class)->approveTopUp($deposit, User::factory()->create(['is_admin' => true]));

        $this->assertSame(6500, $this->walletBalance($user));

        app(WalletService::class)->unfreeze($user);

        $this->postJson('/api/wallet/transfers/instant', [
            'recipient_id' => $recipient->id,
            'amount' => 500,
        ])->assertCreated();

        $this->assertSame(6000, $this->walletBalance($user));
    }

    public function test_transaction_pin_lifecycle_stores_hashes_and_enforces_the_current_pin(): void
    {
        $user = User::factory()->create();

        Sanctum::actingAs($user);

        $this->getJson('/api/wallet/pin')->assertOk()->assertJsonPath('pin_set', false);

        $this->postJson('/api/wallet/pin', ['pin' => '1234'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('pin');

        $this->postJson('/api/wallet/pin', ['pin' => '2468'])
            ->assertOk()
            ->assertJsonPath('pin_set', true)
            ->assertJsonPath('set_at', fn ($value) => is_string($value) && $value !== '');

        $user->refresh();

        $this->assertNotNull($user->wallet_pin_hash);
        $this->assertNotSame('2468', $user->wallet_pin_hash);
        $this->assertTrue(Hash::check('2468', $user->wallet_pin_hash));

        $this->postJson('/api/wallet/pin', ['pin' => '1357'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('current_pin');

        $this->postJson('/api/wallet/pin', ['pin' => '1357', 'current_pin' => '2468'])
            ->assertOk()
            ->assertJsonPath('pin_set', true);

        $user->refresh();
        $this->assertTrue(Hash::check('1357', $user->wallet_pin_hash));

        $this->deleteJson('/api/wallet/pin', ['pin' => '0000'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('current_pin');

        $this->deleteJson('/api/wallet/pin', ['pin' => '1357'])
            ->assertOk()
            ->assertJsonPath('pin_set', false);

        $this->assertNull($user->fresh()->wallet_pin_hash);
    }

    public function test_history_supports_reference_search_and_blocks_cross_user_access(): void
    {
        config(['atutu.wallet.min_balance' => 0]);
        $sender = User::factory()->create(['name' => 'Aung']);
        $recipient = User::factory()->create(['name' => 'Su']);
        $this->fund($sender, 5000);

        Sanctum::actingAs($sender);

        $transfer = $this->postJson('/api/wallet/transfers/instant', [
            'recipient_id' => $recipient->id,
            'amount' => 1200,
            'note' => 'Taxi',
        ])->assertCreated()->json('transfer');

        $history = $this->getJson('/api/wallet/transactions?limit=50')->assertOk()->json();

        $out = collect($history['data'])->firstWhere('reason', WalletTransaction::REASON_TRANSFER_OUT);

        $this->assertNotNull($out);
        $this->assertSame($transfer['number'], $out['reference_number']);
        $this->assertSame('Su', $out['counterparty']);
        $this->assertSame(3800, $history['balance']);
        $this->assertSame(1200, $history['totals']['out']);

        $search = $this->getJson('/api/wallet/transactions?q='.urlencode($transfer['number']))
            ->assertOk()
            ->json();

        $this->assertCount(1, $search['data']);
        $this->assertSame($transfer['number'], $search['data'][0]['reference_number']);

        $completed = $this->getJson('/api/wallet/transactions?status=accepted')
            ->assertOk()
            ->json('data');

        $this->assertCount(1, $completed);
        $this->assertSame(WalletTransaction::REASON_TRANSFER_OUT, $completed[0]['reason']);

        $detail = $this->getJson('/api/wallet/transactions/'.$out['id'])->assertOk()->json();

        $this->assertSame($transfer['number'], $detail['receipt']['reference']);
        $this->assertSame('transfer', $detail['receipt']['kind']);
        $this->assertSame(1200, $detail['receipt']['net_amount']);

        $this->getJson('/api/wallet/transactions/'.$out['id'].'/receipt')
            ->assertOk()
            ->assertJsonPath('receipt.reference', $transfer['number'])
            ->assertJsonPath('receipt.party', 'Su');

        Sanctum::actingAs($recipient);

        $this->getJson('/api/wallet/transactions/'.$out['id'])->assertNotFound();
        $this->getJson('/api/wallet/transactions/'.$out['id'].'/receipt')->assertNotFound();
    }
}
