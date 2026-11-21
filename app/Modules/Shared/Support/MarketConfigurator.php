<?php

namespace App\Modules\Shared\Support;

final class MarketConfigurator
{
    /**
     * Point every module currency key at the resolved market currency.
     */
    public function apply(MarketContext $context): void
    {
        $currency = $context->currencyCode;

        foreach ((array) config('markets.currency_config_keys', []) as $key) {
            if (! is_string($key) || $key === '') {
                continue;
            }

            if (config($key) !== $currency) {
                config([$key => $currency]);
            }
        }
    }
}
