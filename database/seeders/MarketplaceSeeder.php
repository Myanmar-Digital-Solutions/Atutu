<?php

namespace Database\Seeders;

use App\Modules\Marketplace\Models\MarketplaceListing;
use App\Modules\Users\Models\User;
use Illuminate\Database\Seeder;

class MarketplaceSeeder extends Seeder
{
    public function run(): void
    {
        $sellers = [
            ['phone' => '+959300000001', 'name' => 'Ko Min', 'username' => 'komin'],
            ['phone' => '+959300000002', 'name' => 'Nandar Thrift', 'username' => 'nandarthrift'],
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
                'slug' => 'iphone-13-pro-128gb',
                'user_id' => $users['komin']->id,
                'title' => 'iPhone 13 Pro 128GB',
                'description' => 'Graphite, 89% battery health. Box, cable and unused case included. No scratches, always kept in a cover.',
                'listing_type' => MarketplaceListing::TYPE_SELL,
                'category' => MarketplaceListing::CATEGORY_PHONES,
                'condition' => MarketplaceListing::CONDITION_GOOD,
                'price_type' => MarketplaceListing::PRICE_NEGOTIABLE,
                'price' => 1250000,
                'brand' => 'Apple',
                'model' => 'iPhone 13 Pro',
                'location' => 'Yangon, Hlaing',
                'delivery_options' => [MarketplaceListing::DELIVERY_PICKUP, MarketplaceListing::DELIVERY_LOCAL],
                'is_featured' => true,
            ],
            [
                'slug' => 'honda-click-125i-2021',
                'user_id' => $users['komin']->id,
                'title' => 'Honda Click 125i 2021',
                'description' => 'Well maintained, original parts, license and papers ready. Two helmets included.',
                'listing_type' => MarketplaceListing::TYPE_SELL,
                'category' => MarketplaceListing::CATEGORY_VEHICLES,
                'condition' => MarketplaceListing::CONDITION_GOOD,
                'price_type' => MarketplaceListing::PRICE_FIXED,
                'price' => 3350000,
                'brand' => 'Honda',
                'model' => 'Click 125i',
                'location' => 'Yangon, Insein',
                'delivery_options' => [MarketplaceListing::DELIVERY_PICKUP],
            ],
            [
                'slug' => 'vintage-denim-jacket',
                'user_id' => $users['nandarthrift']->id,
                'title' => 'Vintage denim jacket',
                'description' => 'Oversized fit, like-new condition. Fits medium to large. Thrifted from Japan.',
                'listing_type' => MarketplaceListing::TYPE_SELL,
                'category' => MarketplaceListing::CATEGORY_FASHION,
                'condition' => MarketplaceListing::CONDITION_LIKE_NEW,
                'price_type' => MarketplaceListing::PRICE_FIXED,
                'price' => 45000,
                'brand' => 'Levi’s',
                'location' => 'Mandalay',
                'delivery_options' => [MarketplaceListing::DELIVERY_SHIPPING],
            ],
            [
                'slug' => 'ikea-study-desk',
                'user_id' => $users['nandarthrift']->id,
                'title' => 'IKEA study desk',
                'description' => 'White desk, 120x60cm, small scuff on one leg. Moving out, must collect this week.',
                'listing_type' => MarketplaceListing::TYPE_SELL,
                'category' => MarketplaceListing::CATEGORY_HOME,
                'condition' => MarketplaceListing::CONDITION_FAIR,
                'price_type' => MarketplaceListing::PRICE_FIXED,
                'price' => 85000,
                'brand' => 'IKEA',
                'location' => 'Yangon, Bahan',
                'delivery_options' => [MarketplaceListing::DELIVERY_PICKUP],
            ],
            [
                'slug' => 'free-moving-boxes',
                'user_id' => $users['nandarthrift']->id,
                'title' => 'Free moving boxes',
                'description' => 'About 12 sturdy cardboard boxes from our move. Collect from Bahan.',
                'listing_type' => MarketplaceListing::TYPE_SELL,
                'category' => MarketplaceListing::CATEGORY_HOME,
                'condition' => MarketplaceListing::CONDITION_GOOD,
                'price_type' => MarketplaceListing::PRICE_FREE,
                'price' => null,
                'location' => 'Yangon, Bahan',
                'delivery_options' => [MarketplaceListing::DELIVERY_PICKUP],
            ],
            [
                'slug' => 'wanted-nintendo-switch',
                'user_id' => $users['komin']->id,
                'title' => 'Wanted: Nintendo Switch OLED',
                'description' => 'Looking for a clean OLED Switch with Joy-Cons. Show me condition photos and your price.',
                'listing_type' => MarketplaceListing::TYPE_WANTED,
                'category' => MarketplaceListing::CATEGORY_ELECTRONICS,
                'condition' => null,
                'price_type' => MarketplaceListing::PRICE_NEGOTIABLE,
                'price' => 900000,
                'location' => 'Yangon',
            ],
        ];

        foreach ($listings as $listing) {
            MarketplaceListing::query()->updateOrCreate(
                ['slug' => $listing['slug']],
                array_merge([
                    'description' => null,
                    'brand' => null,
                    'model' => null,
                    'quantity' => 1,
                    'currency' => 'MMK',
                    'delivery_options' => null,
                    'contact_phone' => null,
                    'contact_email' => null,
                    'is_featured' => false,
                    'status' => MarketplaceListing::STATUS_ACTIVE,
                    'views_count' => 0,
                    'favorites_count' => 0,
                    'offers_count' => 0,
                    'expires_at' => now()->addDays(30),
                ], $listing),
            );
        }
    }
}
