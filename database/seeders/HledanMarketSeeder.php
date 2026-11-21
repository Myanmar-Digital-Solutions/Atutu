<?php

namespace Database\Seeders;

use App\Modules\MarketPrices\Models\MarketPriceItem;
use App\Modules\MiniApps\Models\Area;
use App\Modules\MiniApps\Models\Business;
use App\Modules\MiniApps\Models\BusinessReview;
use App\Modules\MiniApps\Models\Promotion;
use App\Modules\Users\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class HledanMarketSeeder extends Seeder
{
    /**
     * Demo detail for the flagship street-market listing. Runs after the demo
     * users exist so the review portfolio is attributed to real local accounts.
     */
    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            return;
        }

        $business = Business::query()->where('slug', 'hledan-market')->first()
            ?? Business::query()->where('name', 'like', '%Hledan%')->first();

        if ($business === null) {
            return;
        }

        if ($business->slug !== 'hledan-market') {
            // The importer tags every OSM row with its object id; this listing
            // keeps the short slug so existing links stay valid.
            $business->forceFill(['slug' => 'hledan-market'])->save();
        }

        $area = Area::query()->updateOrCreate(
            ['slug' => 'kamayut'],
            [
                'name' => 'Kamayut',
                'city' => 'Yangon',
                'latitude' => 16.8246,
                'longitude' => 96.1318,
                'position' => 8,
                'is_active' => true,
            ],
        );

        $business->forceFill([
            'category' => Business::CATEGORY_MARKET,
            'subcategory' => 'wet_market',
            'area_id' => $area->id,
            'address' => 'Hledan Road, near Hledan Junction, Kamayut Township, Yangon',
            'website_url' => null,
            'description' => implode("\n\n", [
                'Hledan Market (ဟလဒန်ဈေး) is the street market that spreads along Hledan Road around Hledan Junction in Kamayut Township, a few minutes from Yangon University and about a 15-minute walk from Junction Square. It is a working neighbourhood market rather than a sight: greengrocers stack the morning harvest in front of their stalls, butchers and fish sellers work from shaded shopfronts, and flower and dry-goods stalls sit beside shops selling rice, cooking oil, beans, spices and household basics.',
                'Mornings, roughly 6–10am, are the best time for fresh produce and the widest choice. Fruit and vegetables are usually sold by the viss (1 viss ≈ 1.63 kg), so ask for the price per viss and buy in small quantities if you are cooking for one or two. Bring small kyat notes — almost every stall is cash only and change for large notes can be hard to find.',
                'After about 5pm the pavement turns into an informal street-food strip. Carts selling mohinga, Shan noodles, skewers, fried snacks, samosas and sweet treats light up under warm bulbs, with plastic stools set along the roadside. It is busy, loud and best enjoyed on foot; the lanes are narrow, so expect to share the pavement with porters, shoppers and motorbikes around rush hour.',
                'Practical notes: come before 9am or after 5pm to avoid the worst crowds, keep bags zipped in the crowded lanes, and use the Hledan Junction bus stops for YBS connections. Most stalls close around 9pm on weekdays and a little later on Friday and Saturday nights.',
            ]),
            'cover_url' => 'web/media/hledan-market/cover.jpg',
            'photos' => [
                'web/media/hledan-market/cover.jpg',
                'web/media/hledan-market/produce.jpg',
                'web/media/hledan-market/evening.jpg',
                'web/media/hledan-market/flowers.jpg',
            ],
            'amenities' => [
                'Fresh produce daily',
                'Street food after 5pm',
                'Flower & dry-goods stalls',
                'Meat & fish counters',
                'Cash only',
                'Outdoor stalls',
                'YBS & taxi access',
                'Near Hledan Junction',
            ],
            'services' => ['Fresh Produce', 'Meat & Fish', 'Flowers', 'Dry Goods', 'Street Food'],
            'tags' => ['budget', 'local_favorite', 'outdoor', 'breakfast', 'late_night'],
            'payment_methods' => ['cash'],
            'hours_note' => 'Fresh produce is best before 10am; the street-food carts set up after 5pm.',
            'timezone' => 'Asia/Yangon',
            'opening_hours' => [
                'mon' => '06:00-21:00',
                'tue' => '06:00-21:00',
                'wed' => '06:00-21:00',
                'thu' => '06:00-21:00',
                'fri' => '06:00-22:00',
                'sat' => '06:00-22:00',
                'sun' => '06:00-20:00',
            ],
            'is_active' => true,
        ])->save();

        $this->seedPromotions($business);
        $this->seedReviews($business);
        $this->seedPriceQuotes($business);
    }

    private function seedPriceQuotes(Business $business): void
    {
        $catalogue = [
            'banana' => 3500,
            'mango' => 6500,
            'apple' => 8500,
            'onion' => 5200,
            'potato' => 3800,
            'tomato' => 4300,
            'chili' => 14500,
            'garlic' => 12500,
            'lime' => 2500,
            'carrot' => 4800,
            'paw-san-rice' => 95000,
            'emata-rice' => 62000,
            'cooking-oil' => 13500,
            'sugar' => 4800,
            'salt' => 1200,
            'eggs' => 12500,
            'chicken' => 18500,
            'pork' => 32000,
            'beef' => 28000,
            'fish' => 22000,
            'prawns' => 38000,
            'instant-noodles' => 1300,
            'soft-drink' => 1200,
            'bottled-water' => 500,
            'mohinga' => 2500,
            'shan-noodles' => 2500,
            'tea-leaf-salad' => 3000,
            'milk-tea' => 1200,
            'paratha' => 1000,
        ];

        $items = MarketPriceItem::query()
            ->whereIn('slug', array_keys($catalogue))
            ->pluck('id', 'slug');

        if ($items->isEmpty()) {
            return;
        }

        $start = CarbonImmutable::today()->subDays(4);
        $existing = DB::table('market_price_quotes')
            ->where('source', 'seed')
            ->where('shop_name', 'Hledan Market')
            ->where('recorded_on', '>=', $start->toDateString())
            ->get(['item_id', 'recorded_on'])
            ->mapWithKeys(fn ($row) => [$row->item_id.'|'.substr((string) $row->recorded_on, 0, 10) => true]);

        $rows = [];
        $now = now();

        foreach ($catalogue as $slug => $base) {
            $itemId = $items[$slug] ?? null;

            if ($itemId === null) {
                continue;
            }

            $seed = abs(crc32('hledan|'.$slug));

            for ($offset = 0; $offset < 5; $offset++) {
                $date = $start->addDays($offset);

                if ($existing->has($itemId.'|'.$date->toDateString())) {
                    continue;
                }

                $wave = sin((($date->dayOfYear + $seed % 19) / 6) * 1.2) * 0.03;
                $noise = cos((($date->dayOfYear + $seed % 7) / 2.7)) * 0.012;
                $price = (int) round(($base * (1 + $wave + $noise)) / 10) * 10;

                $rows[] = [
                    'item_id' => $itemId,
                    'business_id' => $business->id,
                    'region' => 'yangon',
                    'price' => max(50, $price),
                    'shop_name' => 'Hledan Market',
                    'latitude' => $business->latitude,
                    'longitude' => $business->longitude,
                    'source' => 'seed',
                    'status' => 'approved',
                    'submitted_by' => null,
                    'reviewed_by' => null,
                    'reviewed_at' => null,
                    'rejection_reason' => null,
                    'note' => null,
                    'recorded_on' => $date->toDateString(),
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('market_price_quotes')->insert($chunk);
        }
    }

    private function seedPromotions(Business $business): void
    {
        $promotions = [
            [
                'title' => 'Evening produce basket',
                'description' => 'Mixed basket of seasonal vegetables from participating stalls, 10% off after 6pm.',
                'code' => 'HLEDAN10',
                'discount_label' => '10% off',
                'ends_in_days' => 21,
            ],
            [
                'title' => 'Friday flower bundle',
                'description' => 'Marigold and jasmine bundle from the flower row, discounted on Friday afternoons.',
                'code' => 'FLOWER5',
                'discount_label' => '500 K off',
                'ends_in_days' => 14,
            ],
        ];

        foreach ($promotions as $promotion) {
            Promotion::query()->updateOrCreate(
                [
                    'business_id' => $business->id,
                    'title' => $promotion['title'],
                ],
                [
                    'description' => $promotion['description'],
                    'code' => $promotion['code'],
                    'discount_label' => $promotion['discount_label'],
                    'starts_at' => CarbonImmutable::now()->subDay(),
                    'ends_at' => CarbonImmutable::now()->addDays($promotion['ends_in_days']),
                    'is_active' => true,
                ],
            );
        }
    }

    private function seedReviews(Business $business): void
    {
        $reviews = [
            ['phone' => '+959100000001', 'rating' => 4, 'days_ago' => 6, 'comment' => 'Went early around 7am for vegetables and everything was fresh and cheaper than the supermarket. The lane gets crowded by 9am, so bring a basket and small notes.'],
            ['phone' => '+959100000002', 'rating' => 5, 'days_ago' => 3, 'comment' => 'My go-to market in Kamayut. The flower stall near the junction is lovely and the evening mohinga carts are worth the trip alone. Cash only, so come prepared.'],
            ['email' => 'tklinn@gmail.com', 'rating' => 4, 'days_ago' => 1, 'comment' => 'Verified visit: produce is well stocked, prices are quoted per viss, and the street-food stalls start setting up after 5pm. The pavement is narrow at rush hour.'],
        ];

        foreach ($reviews as $row) {
            $user = isset($row['phone'])
                ? User::query()->byPhone($row['phone'])->first()
                : User::query()->byEmail($row['email'])->first();

            if ($user === null) {
                continue;
            }

            $review = BusinessReview::query()->updateOrCreate(
                ['business_id' => $business->id, 'user_id' => $user->id],
                ['rating' => $row['rating'], 'comment' => $row['comment']],
            );

            $review->forceFill(['created_at' => CarbonImmutable::now()->subDays($row['days_ago'])])->save();
        }

        $average = $business->reviews()->avg('rating');

        if ($average !== null) {
            $business->forceFill(['rating' => round((float) $average, 1)])->save();
        }
    }
}
