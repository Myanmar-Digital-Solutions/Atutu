<?php

namespace Database\Seeders;

use App\Modules\Wallet\Models\ExchangeRate;
use Illuminate\Database\Seeder;

/**
 * Sample FX rates for local/testing only. Production rates must come from a
 * real feed; without them conversion fails loudly instead of guessing.
 */
class ExchangeRateSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            return;
        }

        $effectiveAt = now()->subHour()->startOfHour();

        $rates = [
            // Kyat prices settle against the wallet one for one: the split is a
            // label, never a revaluation.
            ['ATT', 'MMK', '1.0000000000'],
            ['MMK', 'ATT', '1.0000000000'],
            ['ATT', 'THB', '0.0016000000'],
            ['ATT', 'SGD', '0.0005500000'],
            ['ATT', 'MYR', '0.0019500000'],
            ['ATT', 'USD', '0.0004800000'],
            ['THB', 'ATT', '625.0000000000'],
            ['SGD', 'ATT', '1818.1818181818'],
            ['MYR', 'ATT', '512.8205128205'],
            ['USD', 'ATT', '2083.3333333333'],
        ];

        foreach ($rates as [$base, $quote, $rate]) {
            ExchangeRate::query()->updateOrCreate(
                [
                    'base_currency' => $base,
                    'quote_currency' => $quote,
                    'effective_at' => $effectiveAt,
                ],
                [
                    'rate' => $rate,
                    'source' => 'sample',
                ],
            );
        }
    }
}
