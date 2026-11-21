<?php

namespace Database\Seeders;

use App\Modules\Trade\Models\TradeListing;
use App\Modules\Users\Models\User;
use Illuminate\Database\Seeder;

class TradeSeeder extends Seeder
{
    public function run(): void
    {
        $sellers = [
            ['phone' => '+959200000001', 'name' => 'Shwe Trade Co.', 'username' => 'shwetrade'],
            ['phone' => '+959200000002', 'name' => 'Mandalay Wholesale', 'username' => 'mdytrade'],
        ];

        $users = [];

        foreach ($sellers as $seller) {
            $user = User::query()->byPhone($seller['phone'])->first();

            if ($user === null) {
                $user = User::query()->create([
                    'phone' => $seller['phone'],
                    'name' => $seller['name'],
                ]);
            }

            if ($user->username === null && ! User::query()->byUsername($seller['username'])->exists()) {
                $user->forceFill(['username' => $seller['username']])->save();
            }

            $users[$seller['username']] = $user;
        }

        $listings = [
            [
                'slug' => 'emata-rice-wholesale',
                'user_id' => $users['shwetrade']->id,
                'title' => 'Emata rice — 50kg bags',
                'trade_type' => TradeListing::TYPE_B2B,
                'intent' => TradeListing::INTENT_OFFER,
                'category' => TradeListing::CATEGORY_AGRICULTURE,
                'description' => 'Fresh Emata rice from Ayeyarwady mills. Minimum order 20 bags, delivery within Yangon.',
                'quantity' => 800,
                'unit' => 'bag',
                'price' => 72000,
                'currency' => 'MMK',
                'min_order' => 20,
                'location' => 'Yangon',
            ],
            [
                'slug' => 'solar-home-kits-retail',
                'user_id' => $users['shwetrade']->id,
                'title' => 'Solar home kits — retail',
                'trade_type' => TradeListing::TYPE_B2C,
                'intent' => TradeListing::INTENT_OFFER,
                'category' => TradeListing::CATEGORY_ELECTRONICS,
                'description' => 'Complete solar panel, battery and LED kit for small homes. One-year warranty.',
                'quantity' => 45,
                'unit' => 'set',
                'price' => 285000,
                'currency' => 'MMK',
                'min_order' => 1,
                'location' => 'Yangon',
            ],
            [
                'slug' => 'used-mobile-phones-marketplace',
                'user_id' => $users['mdytrade']->id,
                'title' => 'Used mobile phones — mixed lots',
                'trade_type' => TradeListing::TYPE_MARKETPLACE,
                'intent' => TradeListing::INTENT_OFFER,
                'category' => TradeListing::CATEGORY_ELECTRONICS,
                'description' => 'Mixed lots of tested Android phones. Photos and condition notes available on request.',
                'quantity' => 120,
                'unit' => 'unit',
                'price' => 95000,
                'currency' => 'MMK',
                'min_order' => 5,
                'location' => 'Mandalay',
            ],
            [
                'slug' => 'wanted-cotton-yarn',
                'user_id' => $users['mdytrade']->id,
                'title' => 'Wanted: cotton yarn for weaving',
                'trade_type' => TradeListing::TYPE_B2B,
                'intent' => TradeListing::INTENT_WANT,
                'category' => TradeListing::CATEGORY_TEXTILES,
                'description' => 'Looking for reliable cotton yarn suppliers, 30s count, monthly quantity around 2 tonnes.',
                'quantity' => 2000,
                'unit' => 'kg',
                'price' => null,
                'currency' => 'MMK',
                'min_order' => 200,
                'location' => 'Mandalay',
            ],
        ];

        foreach ($listings as $listing) {
            TradeListing::query()->updateOrCreate(
                ['slug' => $listing['slug']],
                array_merge($listing, [
                    'expires_at' => now()->addDays(60),
                    'status' => TradeListing::STATUS_ACTIVE,
                    'is_featured' => $listing['slug'] === 'emata-rice-wholesale',
                    'contact_phone' => null,
                    'contact_email' => null,
                ]),
            );
        }
    }
}
