<?php

namespace Database\Seeders;

use App\Modules\Wellness\Models\WellnessService;
use App\Modules\Wellness\Models\WellnessVenue;
use Illuminate\Database\Seeder;

class WellnessSeeder extends Seeder
{
    public function run(): void
    {
        $currency = (string) config('atutu.wellness.currency', 'MMK');

        $venues = [
            [
                'slug' => 'lakeside-yoga-studio',
                'name' => 'Lakeside Yoga Studio',
                'type' => WellnessVenue::TYPE_YOGA,
                'description' => 'Morning vinyasa and evening restorative classes overlooking Inya Lake.',
                'address' => '12 Inya Road, Kamayut Township',
                'city' => 'Yangon',
                'area' => 'Kamayut',
                'phone' => '+951 531 2200',
                'open_time' => '06:00',
                'close_time' => '20:00',
                'is_featured' => true,
                'services' => [
                    ['name' => 'Vinyasa Flow', 'type' => 'class', 'duration_minutes' => 60, 'price' => 15000, 'capacity' => 12],
                    ['name' => 'Restorative Evening', 'type' => 'class', 'duration_minutes' => 75, 'price' => 18000, 'capacity' => 10],
                ],
            ],
            [
                'slug' => 'golden-foot-spa',
                'name' => 'Golden Foot Spa',
                'type' => WellnessVenue::TYPE_MASSAGE,
                'description' => 'Traditional Myanmar massage, herbal compresses and reflexology.',
                'address' => '56 Shwe Bontha Street, Pabedan',
                'city' => 'Yangon',
                'area' => 'Pabedan',
                'phone' => '+951 248 7711',
                'open_time' => '09:00',
                'close_time' => '21:00',
                'is_featured' => false,
                'services' => [
                    ['name' => 'Traditional Full Body', 'type' => 'massage', 'duration_minutes' => 60, 'price' => 25000, 'capacity' => 2],
                    ['name' => 'Herbal Compress', 'type' => 'massage', 'duration_minutes' => 90, 'price' => 38000, 'capacity' => 1],
                ],
            ],
            [
                'slug' => 'mandalay-strength-club',
                'name' => 'Mandalay Strength Club',
                'type' => WellnessVenue::TYPE_GYM,
                'description' => 'Open gym, group strength classes and one-to-one personal training.',
                'address' => '31 78th Street, Chanayethazan',
                'city' => 'Mandalay',
                'area' => 'Chanayethazan',
                'phone' => '+952 611 8877',
                'open_time' => '05:30',
                'close_time' => '21:00',
                'is_featured' => true,
                'services' => [
                    ['name' => 'Personal Training', 'type' => 'training', 'duration_minutes' => 60, 'price' => 30000, 'capacity' => 1],
                    ['name' => 'Group Strength', 'type' => 'class', 'duration_minutes' => 45, 'price' => 12000, 'capacity' => 15],
                ],
            ],
        ];

        foreach ($venues as $definition) {
            $services = $definition['services'];
            unset($definition['services']);

            $venue = WellnessVenue::query()->updateOrCreate(
                ['slug' => $definition['slug']],
                $definition + [
                    'currency' => $currency,
                    'status' => WellnessVenue::STATUS_PUBLISHED,
                    'published_at' => now()->subDays(14),
                ],
            );

            foreach ($services as $position => $service) {
                WellnessService::query()->updateOrCreate(
                    ['wellness_venue_id' => $venue->id, 'name' => $service['name']],
                    $service + ['is_active' => true, 'position' => $position],
                );
            }
        }
    }
}
