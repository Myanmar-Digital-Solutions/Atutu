<?php

namespace Database\Seeders;

use App\Modules\Savings\Models\SavingsPlan;
use Illuminate\Database\Seeder;

class SavingsPlansSeeder extends Seeder
{
    public function run(): void
    {
        $currency = (string) config('atutu.wallet.currency', 'ATT');

        $plans = [
            [
                'code' => 'flexi',
                'name' => 'Flexible Savings',
                'description' => 'Earn interest daily and withdraw whenever you need it.',
                'type' => SavingsPlan::TYPE_FLEXI,
                'term_days' => 0,
                'interest_bps' => 150,
                'interest_basis' => SavingsPlan::BASIS_ANNUAL,
                'min_amount' => 1000,
                'max_amount' => 50000000,
                'allow_early_withdrawal' => true,
                'sort_order' => 10,
            ],
            [
                'code' => 'lock_1d',
                'name' => '1-Day Lock',
                'description' => 'One day of discipline at a short-term rate.',
                'type' => SavingsPlan::TYPE_LOCK,
                'term_days' => 1,
                'interest_bps' => 1,
                'interest_basis' => SavingsPlan::BASIS_TERM,
                'min_amount' => 1000,
                'max_amount' => 10000000,
                'allow_early_withdrawal' => false,
                'sort_order' => 20,
            ],
            [
                'code' => 'lock_1w',
                'name' => '1-Week Lock',
                'description' => 'A seven-day lock with a higher rate.',
                'type' => SavingsPlan::TYPE_LOCK,
                'term_days' => 7,
                'interest_bps' => 8,
                'interest_basis' => SavingsPlan::BASIS_TERM,
                'min_amount' => 1000,
                'max_amount' => 10000000,
                'allow_early_withdrawal' => false,
                'sort_order' => 30,
            ],
            [
                'code' => 'lock_1m',
                'name' => '1-Month Lock',
                'description' => 'Lock for 30 days and earn a better return.',
                'type' => SavingsPlan::TYPE_LOCK,
                'term_days' => 30,
                'interest_bps' => 40,
                'interest_basis' => SavingsPlan::BASIS_TERM,
                'min_amount' => 1000,
                'max_amount' => 20000000,
                'allow_early_withdrawal' => false,
                'sort_order' => 40,
            ],
            [
                'code' => 'lock_3m',
                'name' => '3-Month Lock',
                'description' => 'Ninety days of steady growth.',
                'type' => SavingsPlan::TYPE_LOCK,
                'term_days' => 90,
                'interest_bps' => 120,
                'interest_basis' => SavingsPlan::BASIS_TERM,
                'min_amount' => 5000,
                'max_amount' => 30000000,
                'allow_early_withdrawal' => false,
                'sort_order' => 50,
            ],
            [
                'code' => 'lock_6m',
                'name' => '6-Month Lock',
                'description' => 'Half a year at a premium rate.',
                'type' => SavingsPlan::TYPE_LOCK,
                'term_days' => 182,
                'interest_bps' => 250,
                'interest_basis' => SavingsPlan::BASIS_TERM,
                'min_amount' => 10000,
                'max_amount' => 50000000,
                'allow_early_withdrawal' => false,
                'sort_order' => 60,
            ],
            [
                'code' => 'lock_1y',
                'name' => '1-Year Lock',
                'description' => 'Our best rate for long-term savers.',
                'type' => SavingsPlan::TYPE_LOCK,
                'term_days' => 365,
                'interest_bps' => 550,
                'interest_basis' => SavingsPlan::BASIS_TERM,
                'min_amount' => 10000,
                'max_amount' => 100000000,
                'allow_early_withdrawal' => false,
                'sort_order' => 70,
            ],
        ];

        foreach ($plans as $plan) {
            SavingsPlan::query()->firstOrCreate(
                ['code' => $plan['code']],
                $plan + ['currency' => $currency, 'is_active' => true],
            );
        }
    }
}
