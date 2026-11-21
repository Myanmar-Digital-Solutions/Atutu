<?php

namespace App\Modules\Trade\Support;

class TradeMoney
{
    /**
     * Currencies whose minor unit equals the major unit.
     *
     * @var list<string>
     */
    private const ZERO_DECIMAL = [
        'ATT', 'MMK', 'BIF', 'CLP', 'DJF', 'GNF', 'ISK', 'JPY', 'KHR', 'KMF',
        'KRW', 'LAK', 'PYG', 'RWF', 'UGX', 'VND', 'VUV', 'XAF', 'XOF', 'XPF',
    ];

    public static function currency(?string $currency = null): string
    {
        $value = strtoupper(trim((string) ($currency ?: config('atutu.trades.currency', 'MMK'))));

        return preg_match('/^[A-Z]{3}$/', $value) === 1 ? $value : 'MMK';
    }

    public static function exponent(?string $currency = null): int
    {
        return in_array(self::currency($currency), self::ZERO_DECIMAL, true) ? 0 : 2;
    }
}
