<?php

namespace App\Modules\Wallet\Support;

/**
 * Money in Atutu is a whole integer number of units, so what tells wallet ATT
 * apart from a Kyat price is only the label printed next to it. Every formatter
 * goes through here: configured symbols lead the amount (Ks 5,000), everything
 * else spells its code out after it (5,000 ATT).
 */
final class Money
{
    /**
     * The currency the system holds: wallets, top-ups, bills and fees.
     */
    public static function walletCode(): string
    {
        return strtoupper((string) config('atutu.money.wallet_currency', 'ATT'));
    }

    /**
     * The currency customers are quoted in: catalogue prices, fares, salaries.
     */
    public static function priceCode(): string
    {
        return strtoupper((string) config('atutu.money.price_currency', 'MMK'));
    }

    /**
     * @return array<string, string>
     */
    public static function symbols(): array
    {
        /** @var array<string, string> $symbols */
        $symbols = (array) config('atutu.money.symbols', ['MMK' => 'Ks']);

        return array_change_key_case($symbols, CASE_UPPER);
    }

    public static function symbol(?string $code): ?string
    {
        $code = strtoupper(trim((string) $code));

        if ($code === '') {
            return null;
        }

        $symbol = self::symbols()[$code] ?? null;

        return $symbol === null || $symbol === '' ? null : $symbol;
    }

    /**
     * Ks for a Kyat amount, ATT for a wallet amount.
     */
    public static function label(?string $code): string
    {
        $code = strtoupper(trim((string) $code));

        return self::symbol($code) ?? ($code !== '' ? $code : self::walletCode());
    }

    public static function priceLabel(): string
    {
        return self::label(self::priceCode());
    }

    public static function walletLabel(): string
    {
        return self::label(self::walletCode());
    }

    /**
     * A null amount is a column that was never filled in, and prints as zero the
     * way number_format() did before every template went through here.
     */
    public static function format(int|float|null $amount, ?string $code = null, int $minorUnits = 0): string
    {
        $code = strtoupper(trim((string) $code)) ?: self::walletCode();
        $amount ??= 0;
        $value = $minorUnits > 0
            ? number_format($amount / (10 ** $minorUnits), $minorUnits, '.', ',')
            : number_format((float) $amount);

        $symbol = self::symbol($code);

        return $symbol === null ? $value.' '.$code : $symbol.' '.$value;
    }

    /**
     * A price the customer is quoted, in the market price currency.
     */
    public static function price(int|float|null $amount, ?string $code = null): string
    {
        return self::format($amount, $code ?? self::priceCode());
    }

    /**
     * Wallet money and quoted prices are the same number, so a Kyat price
     * settles against an ATT wallet without conversion. Anything else still has
     * to match, which keeps a real foreign-currency record out of the wallet.
     */
    public static function interchangeable(?string $left, ?string $right): bool
    {
        $left = strtoupper(trim((string) $left));
        $right = strtoupper(trim((string) $right));

        if ($left === '' || $right === '' || $left === $right) {
            return true;
        }

        $parity = [self::walletCode(), self::priceCode()];

        return in_array($left, $parity, true) && in_array($right, $parity, true);
    }
}
