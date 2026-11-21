<?php

namespace Database\Seeders;

use App\Modules\BusinessAccounts\Models\BusinessAddon;
use App\Modules\BusinessAccounts\Models\BusinessPlan;
use Illuminate\Database\Seeder;

class BusinessAccountsSeeder extends Seeder
{
    public function run(): void
    {
        $currency = config('atutu.business_accounts.currency', 'MMK');

        $plans = [
            [
                'name' => 'Starter',
                'slug' => 'starter',
                'description' => 'Everything a small shop needs to get listed.',
                'price' => 0,
                'duration_days' => 30,
                'max_products' => 25,
                'broadcast_monthly_limit' => 0,
                'verified_badge' => false,
                'analytics' => false,
                'channel_slots' => 0,
                'perks' => ['Up to 25 products', 'Basic shop analytics', 'Directory listing'],
                'position' => 0,
            ],
            [
                'name' => 'Business Pro',
                'slug' => 'business-pro',
                'description' => 'Grow with a verified badge, broadcasts and analytics.',
                'price' => 15000,
                'duration_days' => 30,
                'max_products' => 250,
                'broadcast_monthly_limit' => 4,
                'verified_badge' => true,
                'analytics' => true,
                'channel_slots' => 1,
                'perks' => [
                    'Verified business badge',
                    '250 product slots',
                    '4 broadcasts a month',
                    'Advanced analytics',
                ],
                'position' => 1,
            ],
            [
                'name' => 'Business Premium',
                'slug' => 'business-premium',
                'description' => 'The full toolkit for high-volume business accounts.',
                'price' => 35000,
                'duration_days' => 30,
                'max_products' => null,
                'broadcast_monthly_limit' => 12,
                'verified_badge' => true,
                'analytics' => true,
                'channel_slots' => 3,
                'perks' => [
                    'Verified business badge',
                    'Unlimited products',
                    '12 broadcasts a month',
                    'Advanced analytics',
                    'Priority support',
                ],
                'position' => 2,
            ],
        ];

        foreach ($plans as $plan) {
            BusinessPlan::query()->updateOrCreate(
                ['slug' => $plan['slug']],
                $plan + ['currency' => $currency, 'is_active' => true],
            );
        }

        $addons = [
            [
                'name' => 'Verified Badge',
                'slug' => 'verified-badge',
                'description' => 'Show a verified checkmark on your shop and directory listing.',
                'price' => 5000,
                'duration_days' => 30,
                'effect_key' => BusinessAddon::EFFECT_VERIFIED_BADGE,
                'effect_value' => 1,
                'perks' => ['Verified checkmark across Atutu'],
                'position' => 0,
            ],
            [
                'name' => 'Broadcast Pack',
                'slug' => 'broadcast-pack',
                'description' => 'Add 10 customer broadcasts for the next 30 days.',
                'price' => 7500,
                'duration_days' => 30,
                'effect_key' => BusinessAddon::EFFECT_BROADCAST_MONTHLY_LIMIT,
                'effect_value' => 10,
                'perks' => ['10 extra broadcasts'],
                'position' => 1,
            ],
            [
                'name' => 'Analytics Pro',
                'slug' => 'analytics-pro',
                'description' => 'See revenue trends, top products and customer counts.',
                'price' => 9000,
                'duration_days' => 30,
                'effect_key' => BusinessAddon::EFFECT_ANALYTICS,
                'effect_value' => 1,
                'perks' => ['30-day revenue and product insights'],
                'position' => 2,
            ],
            [
                'name' => 'Product Slots +75',
                'slug' => 'product-slots-75',
                'description' => 'Add 75 product slots to your current plan.',
                'price' => 6000,
                'duration_days' => 30,
                'effect_key' => BusinessAddon::EFFECT_MAX_PRODUCTS,
                'effect_value' => 75,
                'perks' => ['75 extra product slots'],
                'position' => 3,
            ],
        ];

        foreach ($addons as $addon) {
            BusinessAddon::query()->updateOrCreate(
                ['slug' => $addon['slug']],
                $addon + ['currency' => $currency, 'is_active' => true],
            );
        }
    }
}
