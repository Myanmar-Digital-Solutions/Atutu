<?php

namespace Database\Seeders;

use App\Modules\Mingalarpar\Models\MingalarparOffer;
use App\Modules\Mingalarpar\Models\MingalarparPartner;
use App\Modules\Mingalarpar\Models\MingalarparTier;
use App\Modules\MiniApps\Models\Business;
use Illuminate\Database\Seeder;

class MingalarparSeeder extends Seeder
{
    public function run(): void
    {
        $tiers = [
            [
                'key' => 'silver',
                'name' => 'Silver',
                'rank' => 1,
                'color' => '#94A3B8',
                'discount_percent' => 5,
                'max_discount' => 5000,
                'min_spend' => 10000,
                'monthly_usage_limit' => 2,
                'yearly_price' => 30000,
                'perks' => ['5% off at partner venues', '2 visits per month', 'Up to 5,000 A off per visit'],
            ],
            [
                'key' => 'gold',
                'name' => 'Gold',
                'rank' => 2,
                'color' => '#D4AF37',
                'discount_percent' => 10,
                'max_discount' => 10000,
                'min_spend' => 15000,
                'monthly_usage_limit' => 3,
                'yearly_price' => 60000,
                'perks' => ['10% off at partner venues', '3 visits per month', 'Up to 10,000 A off per visit'],
            ],
            [
                'key' => 'platinum',
                'name' => 'Platinum',
                'rank' => 3,
                'color' => '#CBD5E1',
                'discount_percent' => 15,
                'max_discount' => 20000,
                'min_spend' => 20000,
                'monthly_usage_limit' => 5,
                'yearly_price' => 120000,
                'perks' => ['15% off at partner venues', '5 visits per month', 'Up to 20,000 A off per visit', 'Priority partner support'],
            ],
            [
                'key' => 'diamond',
                'name' => 'Diamond',
                'rank' => 4,
                'color' => '#38BDF8',
                'discount_percent' => 20,
                'max_discount' => 35000,
                'min_spend' => 25000,
                'monthly_usage_limit' => 8,
                'yearly_price' => 240000,
                'perks' => ['20% off at partner venues', '8 visits per month', 'Up to 35,000 A off per visit', 'Seasonal bonus offers'],
            ],
            [
                'key' => 'black',
                'name' => 'Black',
                'rank' => 5,
                'color' => '#111827',
                'discount_percent' => 25,
                'max_discount' => 50000,
                'min_spend' => 30000,
                'monthly_usage_limit' => null,
                'yearly_price' => 480000,
                'perks' => ['25% off at partner venues', 'Unlimited monthly visits', 'Up to 50,000 A off per visit', 'Concierge partner support'],
            ],
        ];

        foreach ($tiers as $position => $data) {
            $tier = MingalarparTier::query()->firstOrCreate(
                ['key' => $data['key']],
                [
                    ...$data,
                    'currency' => 'MMK',
                    'is_active' => true,
                ],
            );

            MingalarparOffer::query()->firstOrCreate(
                ['slug' => $data['key'].'-annual'],
                [
                    'tier_id' => $tier->id,
                    'name' => $tier->name.' Annual Card',
                    'description' => 'One year of '.$tier->name.' card discounts at every Mingalarpar partner.',
                    'kind' => MingalarparOffer::KIND_STANDARD,
                    'price' => $data['yearly_price'],
                    'currency' => 'MMK',
                    'duration_days' => 365,
                    'bonus_discount_percent' => 0,
                    'per_user_limit' => 1,
                    'position' => $position + 1,
                    'is_active' => true,
                ],
            );
        }

        $gold = MingalarparTier::query()->where('key', 'gold')->first();

        if ($gold !== null) {
            MingalarparOffer::query()->firstOrCreate(
                ['slug' => 'festival-gold-card'],
                [
                    'tier_id' => $gold->id,
                    'name' => 'Festival Gold Card',
                    'description' => 'A three-month promotional Gold card with a seasonal bonus at partner venues.',
                    'kind' => MingalarparOffer::KIND_SEASONAL,
                    'price' => 25000,
                    'currency' => 'MMK',
                    'duration_days' => 90,
                    'bonus_discount_percent' => 5,
                    'starts_at' => now()->startOfDay(),
                    'ends_at' => now()->addDays(90)->endOfDay(),
                    'quota' => 500,
                    'per_user_limit' => 1,
                    'position' => 100,
                    'is_active' => true,
                ],
            );
        }

        if (app()->environment('local')) {
            Business::query()
                ->active()
                ->whereIn('category', [Business::CATEGORY_RESTAURANT, Business::CATEGORY_CAFE])
                ->orderBy('id')
                ->limit(3)
                ->get()
                ->each(fn (Business $business) => MingalarparPartner::query()->firstOrCreate(
                    ['business_id' => $business->id],
                    [
                        'status' => MingalarparPartner::STATUS_ACTIVE,
                        'daily_limit_per_user' => 1,
                        'joined_at' => now(),
                        'is_active' => true,
                    ],
                ));
        }
    }
}
