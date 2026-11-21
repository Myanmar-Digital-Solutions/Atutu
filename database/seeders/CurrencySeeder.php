<?php

namespace Database\Seeders;

use App\Modules\Wallet\Models\Currency;
use Illuminate\Database\Seeder;

class CurrencySeeder extends Seeder
{
    public function run(): void
    {
        $currencies = [
            ['code' => 'ATT', 'name' => 'Atutu', 'symbol' => 'A', 'minor_units' => 0, 'position' => 0],
            ['code' => 'MMK', 'name' => 'Myanmar Kyat', 'symbol' => 'Ks', 'minor_units' => 0, 'position' => 1],
            ['code' => 'USD', 'name' => 'US Dollar', 'symbol' => '$', 'minor_units' => 2, 'position' => 2],
            ['code' => 'THB', 'name' => 'Thai Baht', 'symbol' => '฿', 'minor_units' => 2, 'position' => 3],
            ['code' => 'SGD', 'name' => 'Singapore Dollar', 'symbol' => 'S$', 'minor_units' => 2, 'position' => 4],
            ['code' => 'CNY', 'name' => 'Chinese Yuan', 'symbol' => '¥', 'minor_units' => 2, 'position' => 5],
            ['code' => 'MYR', 'name' => 'Malaysian Ringgit', 'symbol' => 'RM', 'minor_units' => 2, 'position' => 6],
        ];

        foreach ($currencies as $currency) {
            Currency::query()->updateOrCreate(
                ['code' => $currency['code']],
                $currency + ['is_active' => true],
            );
        }
    }
}
