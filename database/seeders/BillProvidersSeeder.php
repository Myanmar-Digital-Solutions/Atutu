<?php

namespace Database\Seeders;

use App\Modules\Bills\Models\BillProduct;
use App\Modules\Bills\Models\BillProvider;
use Illuminate\Database\Seeder;

class BillProvidersSeeder extends Seeder
{
    public function run(): void
    {
        $providers = [
            [
                'slug' => 'mpt',
                'name' => 'MPT',
                'category' => BillProvider::CATEGORY_MOBILE,
                'description' => 'Top up MPT mobile credit or buy an MPT data package.',
                'icon' => 'smartphone',
                'color' => '#1B5EA8',
                'account_label' => 'Phone number',
                'account_hint' => '09 123 456 789 or +959…',
            ],
            [
                'slug' => 'atom',
                'name' => 'ATOM',
                'category' => BillProvider::CATEGORY_MOBILE,
                'description' => 'Top up ATOM credit or buy an ATOM data package.',
                'icon' => 'smartphone',
                'color' => '#E11D48',
                'account_label' => 'Phone number',
                'account_hint' => '09 123 456 789 or +959…',
            ],
            [
                'slug' => 'ooredoo',
                'name' => 'Ooredoo',
                'category' => BillProvider::CATEGORY_MOBILE,
                'description' => 'Top up Ooredoo credit or buy an Ooredoo data package.',
                'icon' => 'smartphone',
                'color' => '#C8102E',
                'account_label' => 'Phone number',
                'account_hint' => '09 123 456 789 or +959…',
            ],
            [
                'slug' => 'mytel',
                'name' => 'Mytel',
                'category' => BillProvider::CATEGORY_MOBILE,
                'description' => 'Top up Mytel credit or buy a Mytel data package.',
                'icon' => 'smartphone',
                'color' => '#0072BC',
                'account_label' => 'Phone number',
                'account_hint' => '09 123 456 789 or +959…',
            ],
            [
                'slug' => 'mpt-fibre',
                'name' => 'MPT Fibre',
                'category' => BillProvider::CATEGORY_INTERNET,
                'description' => 'Pay your monthly MPT home fibre bill.',
                'icon' => 'wifi',
                'color' => '#1B5EA8',
                'account_label' => 'Customer ID',
                'account_hint' => 'Printed on your MPT bill or contract.',
            ],
            [
                'slug' => '5bb',
                'name' => '5BB Broadband',
                'category' => BillProvider::CATEGORY_INTERNET,
                'description' => 'Pay your 5BB wireless broadband subscription.',
                'icon' => 'wifi',
                'color' => '#F59E0B',
                'account_label' => 'Customer ID',
                'account_hint' => 'Printed on your 5BB bill.',
            ],
            [
                'slug' => 'global-net',
                'name' => 'Global Net',
                'category' => BillProvider::CATEGORY_INTERNET,
                'description' => 'Pay your Global Net home internet bill.',
                'icon' => 'wifi',
                'color' => '#0EA5E9',
                'account_label' => 'Customer ID',
                'account_hint' => 'Printed on your Global Net bill.',
            ],
            [
                'slug' => 'yesc',
                'name' => 'YESC',
                'category' => BillProvider::CATEGORY_ELECTRICITY,
                'description' => 'Pay your Yangon Electricity Supply Corporation bill.',
                'icon' => 'bolt',
                'color' => '#D97706',
                'account_label' => 'Meter number',
                'account_hint' => 'The meter number on your electricity bill.',
            ],
            [
                'slug' => 'mesc',
                'name' => 'MESC',
                'category' => BillProvider::CATEGORY_ELECTRICITY,
                'description' => 'Pay your Mandalay Electricity Supply Corporation bill.',
                'icon' => 'bolt',
                'color' => '#B45309',
                'account_label' => 'Meter number',
                'account_hint' => 'The meter number on your electricity bill.',
            ],
            [
                'slug' => 'ycdc-water',
                'name' => 'YCDC Water',
                'category' => BillProvider::CATEGORY_WATER,
                'description' => 'Pay your Yangon City Development Committee water bill.',
                'icon' => 'droplet',
                'color' => '#0284C7',
                'account_label' => 'Customer ID',
                'account_hint' => 'The customer ID on your water bill.',
            ],
            [
                'slug' => 'mcdc-water',
                'name' => 'MCDC Water',
                'category' => BillProvider::CATEGORY_WATER,
                'description' => 'Pay your Mandalay City Development Committee water bill.',
                'icon' => 'droplet',
                'color' => '#0369A1',
                'account_label' => 'Customer ID',
                'account_hint' => 'The customer ID on your water bill.',
            ],
        ];

        $topups = [1000, 2000, 3000, 5000, 10000, 20000, 50000];
        $packages = [
            ['name' => '1 GB · 7 days', 'amount' => 3000, 'validity_days' => 7],
            ['name' => '3 GB · 7 days', 'amount' => 6000, 'validity_days' => 7],
            ['name' => '5 GB · 30 days', 'amount' => 12000, 'validity_days' => 30],
            ['name' => '10 GB · 30 days', 'amount' => 20000, 'validity_days' => 30],
            ['name' => '20 GB · 30 days', 'amount' => 35000, 'validity_days' => 30],
        ];

        foreach ($providers as $position => $data) {
            $provider = BillProvider::query()->updateOrCreate(
                ['slug' => $data['slug']],
                [
                    ...$data,
                    'is_active' => true,
                    'sort_order' => $position,
                ],
            );

            if ($provider->category !== BillProvider::CATEGORY_MOBILE) {
                continue;
            }

            foreach ($topups as $index => $amount) {
                BillProduct::query()->updateOrCreate(
                    ['sku' => $provider->slug.'-topup-'.$amount],
                    [
                        'bill_provider_id' => $provider->id,
                        'name' => number_format($amount).' ATT credit',
                        'type' => BillProduct::TYPE_TOPUP,
                        'amount' => $amount,
                        'validity_days' => null,
                        'description' => 'Straight credit top-up.',
                        'is_active' => true,
                        'sort_order' => $index,
                    ],
                );
            }

            foreach ($packages as $index => $package) {
                BillProduct::query()->updateOrCreate(
                    ['sku' => $provider->slug.'-data-'.($index + 1)],
                    [
                        'bill_provider_id' => $provider->id,
                        'name' => $package['name'],
                        'type' => BillProduct::TYPE_DATA,
                        'amount' => $package['amount'],
                        'validity_days' => $package['validity_days'],
                        'description' => 'Mobile data package.',
                        'is_active' => true,
                        'sort_order' => $index,
                    ],
                );
            }
        }
    }
}
