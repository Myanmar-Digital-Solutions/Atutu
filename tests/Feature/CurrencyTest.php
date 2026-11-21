<?php

namespace Tests\Feature;

use App\Modules\Wallet\Models\Currency;
use App\Modules\Wallet\Models\ExchangeRate;
use App\Modules\Wallet\Services\CurrencyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

class CurrencyTest extends TestCase
{
    use RefreshDatabase;

    private function seedCurrencies(): void
    {
        Currency::query()->create(['code' => 'ATT', 'name' => 'Atutu', 'symbol' => 'A', 'minor_units' => 0, 'position' => 0]);
        Currency::query()->create(['code' => 'USD', 'name' => 'US Dollar', 'symbol' => '$', 'minor_units' => 2, 'position' => 1]);
        Currency::query()->create(['code' => 'THB', 'name' => 'Thai Baht', 'symbol' => '฿', 'minor_units' => 2, 'position' => 2, 'is_active' => false]);
    }

    public function test_currencies_endpoint_lists_active_currencies_and_the_default(): void
    {
        $this->seedCurrencies();

        $this->getJson('/api/v1/currencies')
            ->assertOk()
            ->assertJsonPath('data.default', 'MMK')
            ->assertJsonCount(2, 'data.currencies')
            ->assertJsonPath('data.currencies.0.code', 'ATT')
            ->assertJsonPath('data.currencies.0.minor_units', 0)
            ->assertJsonPath('data.currencies.1.code', 'USD')
            ->assertJsonPath('data.currencies.1.minor_units', 2);
    }

    public function test_a_bare_amount_follows_the_market_and_att_keeps_no_minor_units(): void
    {
        $this->seedCurrencies();
        $currencies = app(CurrencyService::class);

        $this->assertSame('Ks 5,000', $currencies->format(5000));
        $this->assertSame('5,000 ATT', $currencies->format(5000, 'ATT'));
        $this->assertSame('A5,000', $currencies->format(5000, 'ATT', true));
    }

    public function test_minor_unit_currencies_format_with_decimals(): void
    {
        $this->seedCurrencies();
        $currencies = app(CurrencyService::class);

        $this->assertSame('50.00 USD', $currencies->format(5000, 'USD'));
        $this->assertSame('$50.00', $currencies->format(5000, 'USD', true));
    }

    public function test_conversion_uses_the_latest_effective_rate(): void
    {
        $this->seedCurrencies();
        $currencies = app(CurrencyService::class);

        ExchangeRate::query()->create([
            'base_currency' => 'ATT', 'quote_currency' => 'USD', 'rate' => '0.0004', 'effective_at' => now()->subDay(),
        ]);
        ExchangeRate::query()->create([
            'base_currency' => 'ATT', 'quote_currency' => 'USD', 'rate' => '0.0005', 'effective_at' => now()->subHour(),
        ]);
        // A future rate must not be used yet.
        ExchangeRate::query()->create([
            'base_currency' => 'ATT', 'quote_currency' => 'USD', 'rate' => '9', 'effective_at' => now()->addDay(),
        ]);

        // USD stores cents, so 10,000 ATT at 0.0005 is 500 cents (US$5.00).
        $this->assertSame(500, $currencies->convert(10000, 'ATT', 'USD'));
    }

    public function test_conversion_scales_between_minor_units(): void
    {
        $this->seedCurrencies();
        $currencies = app(CurrencyService::class);

        ExchangeRate::query()->create([
            'base_currency' => 'ATT', 'quote_currency' => 'THB', 'rate' => '0.0016', 'effective_at' => now()->subHour(),
        ]);

        // 10,000 ATT * 0.0016 = 16 baht = 1,600 satang.
        $this->assertSame(1600, $currencies->convert(10000, 'ATT', 'THB'));
    }

    public function test_conversion_uses_the_inverse_pair_when_only_one_direction_exists(): void
    {
        $this->seedCurrencies();
        $currencies = app(CurrencyService::class);

        ExchangeRate::query()->create([
            'base_currency' => 'ATT', 'quote_currency' => 'USD', 'rate' => '0.0005', 'effective_at' => now()->subHour(),
        ]);

        // 500 cents / 0.0005 = 10,000 ATT.
        $this->assertSame(10000, $currencies->convert(500, 'USD', 'ATT'));
    }

    public function test_rates_endpoint_returns_the_latest_direct_rate_per_quote(): void
    {
        $this->seedCurrencies();
        app(CurrencyService::class);

        ExchangeRate::query()->create([
            'base_currency' => 'ATT', 'quote_currency' => 'USD', 'rate' => '0.0004', 'effective_at' => now()->subDay(),
        ]);
        ExchangeRate::query()->create([
            'base_currency' => 'ATT', 'quote_currency' => 'USD', 'rate' => '0.0005', 'effective_at' => now()->subHour(),
        ]);

        $this->getJson('/api/v1/currencies/rates?base=ATT')
            ->assertOk()
            ->assertJsonPath('data.base', 'ATT')
            ->assertJsonCount(1, 'data.rates')
            ->assertJsonPath('data.rates.0.quote', 'USD')
            ->assertJsonPath('data.rates.0.rate', '0.0005000000');
    }

    public function test_rates_endpoint_rejects_an_unknown_base_currency(): void
    {
        $this->seedCurrencies();

        $this->getJson('/api/v1/currencies/rates?base=ZZZ')
            ->assertStatus(422);
    }

    public function test_converting_the_same_currency_is_a_no_op(): void
    {
        $this->seedCurrencies();
        $currencies = app(CurrencyService::class);

        $this->assertSame(1234, $currencies->convert(1234, 'ATT', 'ATT'));
    }

    public function test_conversion_without_a_rate_is_refused(): void
    {
        $this->seedCurrencies();
        $currencies = app(CurrencyService::class);

        $this->expectException(InvalidArgumentException::class);
        $currencies->convert(1000, 'ATT', 'USD');
    }
}
