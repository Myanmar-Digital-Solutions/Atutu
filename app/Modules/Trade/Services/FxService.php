<?php

namespace App\Modules\Trade\Services;

use App\Modules\Trade\Models\TradeFxRate;
use App\Modules\Trade\Support\TradeMoney;
use App\Modules\Users\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Reference FX rates managed by operations. Conversion is used for display
 * and settlement quoting; wallet balances are always posted in the order's
 * own currency through the existing ledger.
 */
class FxService
{
    public function rate(string $base, string $quote, ?Carbon $at = null): ?float
    {
        $base = strtoupper(trim($base));
        $quote = strtoupper(trim($quote));

        if ($base === '' || $quote === '') {
            return null;
        }

        if ($base === $quote) {
            return 1.0;
        }

        $at = $at ?? now();

        $rate = $this->latestRate($base, $quote, $at);

        if ($rate !== null) {
            return $rate;
        }

        $inverse = $this->latestRate($quote, $base, $at);

        return $inverse !== null && $inverse > 0 ? 1 / $inverse : null;
    }

    /**
     * @return array{from: string, to: string, rate: float, amount: int, source_amount: int}|null
     */
    public function convert(int $amount, string $from, string $to, ?Carbon $at = null): ?array
    {
        $from = TradeMoney::currency($from);
        $to = TradeMoney::currency($to);
        $rate = $this->rate($from, $to, $at);

        if ($rate === null) {
            return null;
        }

        $fromExponent = TradeMoney::exponent($from);
        $toExponent = TradeMoney::exponent($to);

        $major = $amount / (10 ** $fromExponent);
        $converted = (int) round($major * $rate * (10 ** $toExponent));

        return [
            'from' => $from,
            'to' => $to,
            'rate' => $rate,
            'source_amount' => $amount,
            'amount' => $converted,
        ];
    }

    /**
     * @return Collection<int, TradeFxRate>
     */
    public function latest(?string $base = null): Collection
    {
        return TradeFxRate::query()
            ->active()
            ->when($base !== null && $base !== '', fn ($query) => $query->where('base_currency', strtoupper($base)))
            ->where(fn ($query) => $query
                ->whereNull('expires_at')
                ->orWhere('expires_at', '>=', now()))
            ->orderBy('base_currency')
            ->orderBy('quote_currency')
            ->orderByDesc('effective_at')
            ->get()
            ->unique(fn (TradeFxRate $rate) => $rate->base_currency.'/'.$rate->quote_currency)
            ->values();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function upsert(User $actor, array $attributes): TradeFxRate
    {
        $base = TradeMoney::currency($attributes['base_currency'] ?? null);
        $quote = TradeMoney::currency($attributes['quote_currency'] ?? null);

        if ($base === $quote) {
            throw ValidationException::withMessages([
                'quote_currency' => ['Choose two different currencies.'],
            ]);
        }

        $rate = (float) ($attributes['rate'] ?? 0);

        if ($rate <= 0) {
            throw ValidationException::withMessages([
                'rate' => ['Enter a positive exchange rate.'],
            ]);
        }

        $maxSpread = max(0, (int) config('atutu.trades.fx.max_spread_bps', 500));
        $inverse = $this->rate($quote, $base);

        if ($maxSpread > 0 && $inverse !== null && $inverse > 0) {
            $implied = 1 / $inverse;
            $spreadBps = (int) round(abs($rate - $implied) / $implied * 10000);

            if ($spreadBps > $maxSpread) {
                throw ValidationException::withMessages([
                    'rate' => ['This rate differs from the reverse pair by more than '.$maxSpread.' bps.'],
                ]);
            }
        }

        $effectiveAt = isset($attributes['effective_at']) && $attributes['effective_at'] !== null
            ? Carbon::parse((string) $attributes['effective_at'])
            : now();
        $expiresAt = isset($attributes['expires_at']) && $attributes['expires_at'] !== null
            ? Carbon::parse((string) $attributes['expires_at'])
            : null;

        if ($expiresAt !== null && $expiresAt->lessThanOrEqualTo($effectiveAt)) {
            throw ValidationException::withMessages([
                'expires_at' => ['The expiry must be after the effective time.'],
            ]);
        }

        return DB::transaction(function () use ($actor, $base, $quote, $rate, $effectiveAt, $expiresAt, $attributes): TradeFxRate {
            TradeFxRate::query()
                ->forPair($base, $quote)
                ->where('is_active', true)
                ->update(['is_active' => false]);

            return TradeFxRate::query()->create([
                'base_currency' => $base,
                'quote_currency' => $quote,
                'rate' => $rate,
                'source' => trim((string) ($attributes['source'] ?? 'manual')),
                'effective_at' => $effectiveAt,
                'expires_at' => $expiresAt,
                'is_active' => true,
                'created_by' => $actor->id,
            ]);
        });
    }

    private function latestRate(string $base, string $quote, Carbon $at): ?float
    {
        $rate = TradeFxRate::query()
            ->forPair($base, $quote)
            ->active()
            ->where('effective_at', '<=', $at)
            ->where(fn ($query) => $query
                ->whereNull('expires_at')
                ->orWhere('expires_at', '>=', $at))
            ->orderByDesc('effective_at')
            ->orderByDesc('id')
            ->value('rate');

        return $rate === null ? null : (float) $rate;
    }
}
