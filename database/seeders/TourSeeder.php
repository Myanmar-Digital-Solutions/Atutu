<?php

namespace Database\Seeders;

use App\Modules\Tours\Models\Tour;
use App\Modules\Tours\Models\TourDeparture;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;

class TourSeeder extends Seeder
{
    public function run(): void
    {
        $currency = (string) config('atutu.tours.currency', 'MMK');

        $tours = [
            [
                'slug' => 'bagan-sunrise-temples',
                'title' => 'Bagan Sunrise Temples',
                'summary' => 'Cycle between pagodas at dawn and watch the balloons rise over the plain.',
                'description' => 'An early pickup, a quiet cycling route through the temple plain and a breakfast stop before the heat arrives.',
                'category' => Tour::CATEGORY_CULTURAL,
                'city' => 'Bagan',
                'meeting_point' => 'Nyaung-U market entrance',
                'duration_minutes' => 300,
                'includes' => ['Bicycle hire', 'Local guide', 'Breakfast', 'Water'],
                'excludes' => ['Bagan archaeological zone pass', 'Travel insurance'],
                'base_price' => 45000,
                'min_participants' => 2,
                'max_participants' => 12,
                'operator_name' => 'Bagan Trails',
                'is_featured' => true,
                'departure_days' => 2,
                'departure_hour' => 5,
            ],
            [
                'slug' => 'mandalay-hill-food-walk',
                'title' => 'Mandalay Hill Food Walk',
                'summary' => 'Street food, tea shops and sunset from Mandalay Hill.',
                'description' => 'A guided evening walk through the tea shops and night market below Mandalay Hill, ending with sunset views.',
                'category' => Tour::CATEGORY_FOOD,
                'city' => 'Mandalay',
                'meeting_point' => 'Mandalay Hill southern stairway',
                'duration_minutes' => 210,
                'includes' => ['Food tastings', 'Local guide', 'Hill entrance'],
                'excludes' => ['Transport to meeting point', 'Drinks'],
                'base_price' => 32000,
                'min_participants' => 1,
                'max_participants' => 10,
                'operator_name' => 'Mandalay Walks',
                'is_featured' => false,
                'departure_days' => 3,
                'departure_hour' => 16,
            ],
            [
                'slug' => 'hpa-an-cave-trek',
                'title' => 'Hpa-An Cave Trek',
                'summary' => 'A full day through limestone caves, rice paddies and a summit viewpoint.',
                'description' => 'Trek through bat caves and climb to a ridge viewpoint above the paddies with a local Karen guide.',
                'category' => Tour::CATEGORY_TREKKING,
                'city' => 'Hpa-An',
                'meeting_point' => 'Hpa-An clock tower',
                'duration_minutes' => 480,
                'includes' => ['Guide', 'Lunch', 'Cave entrance fees', 'Porter'],
                'excludes' => ['Trekking shoes', 'Personal snacks'],
                'base_price' => 65000,
                'min_participants' => 2,
                'max_participants' => 14,
                'operator_name' => 'Karen Highland Guides',
                'is_featured' => true,
                'departure_days' => 5,
                'departure_hour' => 7,
            ],
        ];

        foreach ($tours as $definition) {
            $days = $definition['departure_days'];
            $hour = $definition['departure_hour'];
            unset($definition['departure_days'], $definition['departure_hour']);

            $tour = Tour::query()->updateOrCreate(
                ['slug' => $definition['slug']],
                $definition + [
                    'currency' => $currency,
                    'status' => Tour::STATUS_PUBLISHED,
                    'published_at' => now()->subDays(10),
                ],
            );

            $startsAt = Carbon::now()->addDays($days)->setTime($hour, 0);

            TourDeparture::query()->updateOrCreate(
                ['tour_id' => $tour->id, 'starts_at' => $startsAt],
                [
                    'ends_at' => $startsAt->copy()->addMinutes((int) $tour->duration_minutes),
                    'capacity' => min(14, (int) $tour->max_participants + 2),
                    'participants' => 0,
                    'price' => (int) $tour->base_price,
                    'status' => TourDeparture::STATUS_SCHEDULED,
                ],
            );
        }
    }
}
