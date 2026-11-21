<?php

namespace Database\Seeders;

use App\Modules\Dining\Models\DiningTable;
use App\Modules\Dining\Models\DiningVenue;
use Illuminate\Database\Seeder;

class DiningSeeder extends Seeder
{
    public function run(): void
    {
        $currency = (string) config('atutu.dining.currency', 'MMK');

        $venues = [
            [
                'slug' => 'rangoon-tea-house',
                'name' => 'Rangoon Tea House',
                'cuisine' => 'Burmese',
                'description' => 'Modern Burmese classics and tea-shop snacks in a restored colonial townhouse.',
                'address' => '18 Pansodan Street, Kyauktada Township',
                'city' => 'Yangon',
                'area' => 'Downtown',
                'phone' => '+951 371 2345',
                'price_level' => 2,
                'amenities' => ['Air conditioned', 'Reservations', 'Card payments'],
                'deposit_amount' => 5000,
                'is_featured' => true,
                'tables' => [
                    ['name' => 'Window 1', 'capacity' => 2],
                    ['name' => 'Window 2', 'capacity' => 2],
                    ['name' => 'Garden', 'capacity' => 4],
                    ['name' => 'Family', 'capacity' => 6],
                ],
            ],
            [
                'slug' => 'shan-yoe-restaurant',
                'name' => 'Shan Yoe Restaurant',
                'cuisine' => 'Shan',
                'description' => 'Shan noodles, tofu salad and slow-cooked curries from the hills.',
                'address' => '45 Bogyoke Aung San Road, Pabedan',
                'city' => 'Yangon',
                'area' => 'Pabedan',
                'phone' => '+951 243 9988',
                'price_level' => 1,
                'amenities' => ['Family friendly', 'Takeaway'],
                'deposit_amount' => 0,
                'is_featured' => false,
                'tables' => [
                    ['name' => 'Table 1', 'capacity' => 2],
                    ['name' => 'Table 2', 'capacity' => 4],
                    ['name' => 'Long table', 'capacity' => 8],
                ],
            ],
            [
                'slug' => 'mandalay-riverside-grill',
                'name' => 'Mandalay Riverside Grill',
                'cuisine' => 'Grill & Seafood',
                'description' => 'Sunset dinners over the Irrawaddy with charcoal-grilled river fish.',
                'address' => 'Strand Road, Chanayethazan',
                'city' => 'Mandalay',
                'area' => 'Riverside',
                'phone' => '+952 612 3344',
                'price_level' => 3,
                'amenities' => ['River view', 'Outdoor seating', 'Live music'],
                'deposit_amount' => 10000,
                'is_featured' => true,
                'tables' => [
                    ['name' => 'Deck 1', 'capacity' => 2],
                    ['name' => 'Deck 2', 'capacity' => 4],
                    ['name' => 'Terrace', 'capacity' => 6],
                ],
            ],
        ];

        foreach ($venues as $definition) {
            $tables = $definition['tables'];
            unset($definition['tables']);

            $venue = DiningVenue::query()->updateOrCreate(
                ['slug' => $definition['slug']],
                $definition + [
                    'currency' => $currency,
                    'status' => DiningVenue::STATUS_PUBLISHED,
                    'published_at' => now()->subDays(14),
                    'opening_hours' => ['open' => '10:00', 'close' => '22:00'],
                ],
            );

            foreach ($tables as $position => $table) {
                DiningTable::query()->updateOrCreate(
                    ['dining_venue_id' => $venue->id, 'name' => $table['name']],
                    ['capacity' => $table['capacity'], 'is_active' => true, 'position' => $position],
                );
            }
        }
    }
}
