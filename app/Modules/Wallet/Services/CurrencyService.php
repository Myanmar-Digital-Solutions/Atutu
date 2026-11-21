<?php

namespace App\Modules\Wallet\Services;

use App\Modules\Shared\Support\MarketContext;
use App\Modules\Wallet\Models\Currency;
use App\Modules\Wallet\Models\ExchangeRate;
use App\Modules\Wallet\Support\Money;
use Illuminate\Database\Eloquent\Collection;
use InvalidArgumentException;

/**
 * Currency registry, money formatting and FX conversion (Phase 3.7).
 *
 * Amounts are integers in the currency's stored minor units: ATT uses whole
 * units (minor_units 0), THB/SGD/MYR/USD use cents (minor_units 2). Conversion
 * scales between minor units, so 10,000 ATT at 0.0005 USD is 500 (USD cents),
 * not 5. Rates are display/settlement aids; wallets are never auto-converted.
 */
class CurrencyService
{
    public function defaultCode(): string
    {
        return strtoupper(app(MarketContext::class)->currencyCode);
    }

    public function find(string $code): ?Currency
    {
        return Currency::query()->where('code', strtoupper($code))->first();
    }

    /**
     * @return Collection<int, Currency>
     */
    public function active(): Collection
    {
        return Currency::query()->active()->orderBy('position')->orderBy('code')->get();
    }

    public function minorUnits(string $code): int
    {
        return (int) ($this->find($code)?->minor_units ?? 0);
    }

    public function format(int $amount, ?string $code = null, bool $withSymbol = false): string
    {
        $code = strtoupper($code ?? $this->defaultCode());
        $currency = $this->find($code);
        $minor = (int) ($currency?->minor_units ?? 0);

        $value = $minor > 0
            ? number_format($amount / (10 ** $minor), $minor, '.', ',')
            : number_format($amount);

        /*
         * A price currency with a configured display symbol reads Ks 5,000; the
         * registry symbol is only used when a caller explicitly asks for it, so
         * wallet money keeps spelling ATT after the amount.
         */
        if (($symbol = Money::symbol($code)) !== null) {
            return $symbol.' '.$value;
        }

        if ($withSymbol && $currency?->symbol !== null && $currency->symbol !== '') {
            return $currency->symbol.$value;
        }

        return $value.' '.$code;
    }

    public function latestRate(string $from, string $to): ?ExchangeRate
    {
        $from = strtoupper($from);
        $to = strtoupper($to);

        if ($from === $to) {
            return null;
        }

        return ExchangeRate::query()
            ->forPair($from, $to)
            ->where(function ($query): void {
                $query->whereNull('effective_at')->orWhere('effective_at', '<=', now());
            })
            ->orderByDesc('effective_at')
            ->orderByDesc('id')
            ->first();
    }

    public function convert(int $amount, string $from, string $to): int
    {
        $from = strtoupper($from);
        $to = strtoupper($to);

        if ($from === $to) {
            return $amount;
        }

        $rate = $this->latestRate($from, $to);
        $invert = false;

        if ($rate === null && (bool) config('markets.fx.allow_inverse', true)) {
            $rate = $this->latestRate($to, $from);
            $invert = $rate !== null;
        }

        if ($rate === null) {
            throw new InvalidArgumentException("No exchange rate available for {$from} to {$to}.");
        }

        $value = (float) $rate->rate;

        if ($invert) {
            if ($value <= 0.0) {
                throw new InvalidArgumentException("Invalid exchange rate for {$to} to {$from}.");
            }

            $value = 1 / $value;
        }

        // amount is in $from minor units; the result must be in $to minor units.
        $scale = 10 ** ($this->minorUnits($to) - $this->minorUnits($from));

        return (int) round($amount * $value * $scale);
    }

    /**
     * Latest effective direct rate per quote currency for a base currency.
     *
     * @return list<array{quote: string, rate: string, effective_at: string|null, source: string|null}>
     */
    public function ratesFrom(string $base): array
    {
        $base = strtoupper($base);

        return ExchangeRate::query()
            ->where('base_currency', $base)
            ->where(function ($query): void {
                $query->whereNull('effective_at')->orWhere('effective_at', '<=', now());
            })
            ->orderByDesc('effective_at')
            ->orderByDesc('id')
            ->get()
            ->unique('quote_currency')
            ->values()
            ->map(fn (ExchangeRate $rate): array => [
                'quote' => strtoupper((string) $rate->quote_currency),
                'rate' => (string) $rate->rate,
                'effective_at' => $rate->effective_at?->toIso8601String(),
                'source' => $rate->source,
            ])
            ->all();
    }
}
