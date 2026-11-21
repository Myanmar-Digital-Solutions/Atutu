<?php

namespace Database\Seeders;

use App\Modules\Memberships\Models\MembershipPlan;
use App\Modules\Shop\Models\Coupon;
use App\Modules\Shop\Models\Discount;
use Illuminate\Database\Seeder;

class CommerceSeeder extends Seeder
{
    public function run(): void
    {
        $currency = config('atutu.memberships.currency', 'MMK');

        $plans = [
            [
                'name' => 'Atutu Premium',
                'slug' => 'atutu-premium',
                'description' => 'Every premium perk unlocked, billed monthly or yearly.',
                'price' => 5000,
                'duration_days' => 30,
                'discount_percent' => 10,
                'yearly_discount_percent' => 17,
                'free_shipping' => true,
                'points_multiplier' => 2,
                'perks' => [
                    '10% off every order',
                    'Free delivery on all orders',
                    '2x loyalty points',
                    'Premium member badge',
                    'Priority support',
                    'Early access to member deals',
                ],
                'position' => 0,
            ],
        ];

        foreach ($plans as $plan) {
            MembershipPlan::query()->updateOrCreate(
                ['slug' => $plan['slug']],
                $plan + ['currency' => $currency, 'is_active' => true],
            );
        }

        MembershipPlan::query()
            ->whereIn('slug', ['atutu-plus', 'atutu-pro'])
            ->update(['is_active' => false]);

        $coupons = [
            [
                'code' => 'WELCOME10',
                'name' => 'Welcome 10% off',
                'description' => 'A one-time welcome discount for your first order.',
                'type' => Coupon::TYPE_PERCENT,
                'value' => 10,
                'min_subtotal' => 10000,
                'max_discount' => 5000,
                'usage_limit' => null,
                'per_user_limit' => 1,
                'applies_to' => Coupon::APPLIES_ALL,
            ],
            [
                'code' => 'SAVE5000',
                'name' => 'Save 5,000',
                'description' => 'Flat 5,000 off orders over 50,000.',
                'type' => Coupon::TYPE_FIXED,
                'value' => 5000,
                'min_subtotal' => 50000,
                'max_discount' => null,
                'usage_limit' => 200,
                'per_user_limit' => 2,
                'applies_to' => Coupon::APPLIES_ALL,
            ],
        ];

        foreach ($coupons as $coupon) {
            Coupon::query()->updateOrCreate(
                ['code' => $coupon['code']],
                $coupon + [
                    'starts_at' => now()->subDay(),
                    'ends_at' => now()->addDays(60),
                    'is_active' => true,
                ],
            );
        }

        Discount::query()->updateOrCreate(
            ['name' => 'Weekend sale'],
            [
                'description' => 'Automatic 5% off orders over 20,000.',
                'type' => Discount::TYPE_PERCENT,
                'value' => 5,
                'min_subtotal' => 20000,
                'max_discount' => 10000,
                'applies_to' => Discount::APPLIES_ALL,
                'priority' => 10,
                'starts_at' => now()->startOfWeek(),
                'ends_at' => now()->endOfWeek(),
                'is_active' => true,
            ],
        );
    }
}
