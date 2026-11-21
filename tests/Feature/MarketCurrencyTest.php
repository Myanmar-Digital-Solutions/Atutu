<?php

namespace Tests\Feature;

use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\Wallet;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use App\Modules\Wallet\Support\Money;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\ExchangeRateSeeder;
use Database\Seeders\MarketsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class MarketCurrencyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(CurrencySeeder::class);
        $this->seed(MarketsSeeder::class);
        $this->seed(ExchangeRateSeeder::class);
    }

    public function test_wallets_stay_in_the_platform_currency_whatever_the_market(): void
    {
        $this->getJson('/api/v1/market', ['X-Atutu-Country' => 'TH'])->assertOk();

        $wallet = app(WalletService::class)->wallet(User::factory()->create());

        $this->assertSame('ATT', $wallet->currency);
    }

    public function test_ledger_rows_and_their_counterparty_use_the_wallet_currency(): void
    {
        $this->getJson('/api/v1/market', ['X-Atutu-Country' => 'MY'])->assertOk();

        $user = User::factory()->create();
        $wallets = app(WalletService::class);

        $transaction = $wallets->credit($user, 500, WalletTransaction::REASON_TOPUP, null, 'Top-up');

        $this->assertSame('ATT', $transaction->currency);

        $counterparty = Wallet::query()->whereKey($transaction->counterparty_wallet_id)->firstOrFail();
        $this->assertSame('ATT', $counterparty->currency);
        $this->assertSame('ATT', $counterparty->transactions()->firstOrFail()->currency);
    }

    public function test_moving_money_between_different_currencies_is_refused(): void
    {
        $sender = User::factory()->create();
        $recipient = User::factory()->create();

        $wallets = app(WalletService::class);

        $wallets->wallet($sender);

        // Every wallet is ATT by rule, so one is moved off it by hand to prove
        // the transfer guard still refuses a currency mismatch.
        $wallets->wallet($recipient)->forceFill(['currency' => 'THB'])->save();

        $this->expectException(ValidationException::class);

        $wallets->transferBetween(
            $sender,
            $recipient,
            100,
            WalletTransaction::REASON_TRANSFER_OUT,
            WalletTransaction::REASON_TRANSFER_IN,
        );
    }

    public function test_fx_rates_default_to_the_request_market_currency(): void
    {
        $this->getJson('/api/v1/currencies/rates', ['X-Atutu-Country' => 'TH'])
            ->assertOk()
            ->assertJsonPath('data.base', 'THB')
            ->assertJsonFragment(['quote' => 'ATT']);
    }

    public function test_currency_registry_reports_the_market_default(): void
    {
        $this->getJson('/api/v1/currencies', ['X-Atutu-Country' => 'SG'])
            ->assertOk()
            ->assertJsonPath('data.default', 'SGD');
    }

    public function test_wallet_money_is_att_and_prices_are_kyat_at_parity(): void
    {
        $this->getJson('/api/v1/market', ['X-Atutu-Country' => 'MM'])->assertOk();

        $user = User::factory()->create();
        $wallets = app(WalletService::class);

        $wallets->credit($user, 12000, WalletTransaction::REASON_TOPUP, null, 'Top-up');

        // A Ks 5,000 price takes 5,000 out of an ATT wallet: same integer, no
        // conversion, because the two codes settle one for one.
        $debit = $wallets->debit($user, 5000, WalletTransaction::REASON_PURCHASE, null, 'Kyat price');

        $this->assertSame('ATT', $debit->currency);
        $this->assertSame('MMK', (string) config('atutu.shop.currency'));
        $this->assertSame(7000, (int) $wallets->wallet($user)->balance);

        $this->assertSame('Ks 5,000', Money::price(5000));
        $this->assertSame('5,000 ATT', Money::format(5000, Money::walletCode()));
        $this->assertTrue(Money::interchangeable('ATT', 'MMK'));
    }
}
