<?php

namespace Database\Seeders;

use App\Modules\Cinema\Models\CinemaMovie;
use App\Modules\Cinema\Models\CinemaShowtime;
use App\Modules\Cinema\Models\CinemaVenue;
use App\Modules\Cinema\Services\CinemaTicketingService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;

class CinemaSeeder extends Seeder
{
    public function run(): void
    {
        $currency = (string) config('atutu.cinema.currency', 'MMK');

        $venues = [
            [
                'slug' => 'junction-city-cinema',
                'name' => 'Junction City Cinema',
                'address' => 'Corner of Bogyoke Aung San & 27th Street, Pabedan',
                'city' => 'Yangon',
                'screen_count' => 6,
                'is_featured' => true,
                'description' => 'Downtown multiplex with Dolby Atmos screens, recliner rows and a late-night snack bar.',
                'phone' => '+95 9 770 001 100',
                'latitude' => 16.7796000,
                'longitude' => 96.1556000,
                'amenities' => ['Parking', 'Dolby Atmos', 'Recliners', 'Snack bar', 'Wheelchair access'],
            ],
            [
                'slug' => 'mandalay-complex-cinema',
                'name' => 'Mandalay Complex Cinema',
                'address' => '78th Street, Chanayethazan',
                'city' => 'Mandalay',
                'screen_count' => 3,
                'is_featured' => false,
                'description' => 'Neighbourhood cinema opposite the Zegyo clock tower with three remastered screens.',
                'phone' => '+95 9 770 002 200',
                'latitude' => 21.9750000,
                'longitude' => 96.0833000,
                'amenities' => ['Parking', 'Snack bar', 'Air conditioned'],
            ],
        ];

        foreach ($venues as $definition) {
            CinemaVenue::query()->updateOrCreate(
                ['slug' => $definition['slug']],
                $definition + [
                    'currency' => $currency,
                    'status' => CinemaVenue::STATUS_PUBLISHED,
                    'published_at' => now()->subDays(21),
                ],
            );
        }

        $movies = [
            [
                'slug' => 'the-last-ferry',
                'title' => 'The Last Ferry',
                'synopsis' => 'Two strangers share the final river crossing of the night and a secret they cannot keep.',
                'genres' => ['Drama', 'Mystery'],
                'duration_minutes' => 118,
                'age_rating' => 'PG-13',
                'language' => 'Burmese',
                'is_featured' => true,
            ],
            [
                'slug' => 'golden-rock-run',
                'title' => 'Golden Rock Run',
                'synopsis' => 'A courier races a monsoon storm across the delta to deliver a wedding ring.',
                'genres' => ['Action', 'Adventure'],
                'duration_minutes' => 104,
                'age_rating' => 'PG',
                'language' => 'Burmese',
                'is_featured' => false,
            ],
            [
                'slug' => 'puppet-master',
                'title' => 'Puppet Master',
                'synopsis' => 'A traditional marionette troupe is haunted by the strings it cuts.',
                'genres' => ['Horror', 'Folklore'],
                'duration_minutes' => 96,
                'age_rating' => '18+',
                'language' => 'Burmese',
                'is_featured' => false,
            ],
        ];

        foreach ($movies as $definition) {
            CinemaMovie::query()->updateOrCreate(
                ['slug' => $definition['slug']],
                $definition + [
                    'status' => CinemaMovie::STATUS_PUBLISHED,
                    'published_at' => now()->subDays(7),
                    'release_date' => now()->subDays(3)->toDateString(),
                ],
            );
        }

        $junction = CinemaVenue::query()->where('slug', 'junction-city-cinema')->first();
        $mandalay = CinemaVenue::query()->where('slug', 'mandalay-complex-cinema')->first();
        $ferry = CinemaMovie::query()->where('slug', 'the-last-ferry')->first();
        $goldenRock = CinemaMovie::query()->where('slug', 'golden-rock-run')->first();
        $puppet = CinemaMovie::query()->where('slug', 'puppet-master')->first();

        if ($junction === null || $mandalay === null || $ferry === null || $goldenRock === null || $puppet === null) {
            return;
        }

        $ticketing = app(CinemaTicketingService::class);

        $schedule = function (CinemaVenue $venue, CinemaMovie $movie, string $offset, string $time, string $screen, int $price, array $options = []) use ($ticketing): void {
            $startsAt = Carbon::parse($offset)->setTimeFromTimeString($time);

            $exists = CinemaShowtime::query()
                ->where('cinema_venue_id', $venue->id)
                ->where('cinema_movie_id', $movie->id)
                ->where('starts_at', $startsAt)
                ->exists();

            if ($exists) {
                return;
            }

            $soldOut = (bool) ($options['sold_out'] ?? false);
            unset($options['sold_out']);

            /** @var CinemaShowtime $showtime */
            $showtime = $ticketing->createShowtime(array_merge([
                'cinema_venue_id' => $venue->id,
                'cinema_movie_id' => $movie->id,
                'screen_name' => $screen,
                'starts_at' => $startsAt->toIso8601String(),
                'base_price' => $price,
                'total_seats' => 140,
            ], $options));

            if ($soldOut) {
                $showtime->forceFill(['seats_sold' => $showtime->total_seats])->save();
            }
        };

        // Junction City: general admission and reserved-seat screens.
        $schedule($junction, $ferry, '+1 day', '19:00', 'Screen 1', 6000, ['total_seats' => 160]);
        $schedule($junction, $ferry, '+2 days', '21:15', 'Screen 1', 5500, ['total_seats' => 160]);
        $schedule($junction, $goldenRock, '+1 day', '17:30', 'Screen 2', 5000, ['seat_rows' => 8, 'seats_per_row' => 12, 'aisle_after' => 6]);
        $schedule($junction, $goldenRock, '+3 days', '20:00', 'Screen 3', 5000, ['total_seats' => 90]);
        $schedule($junction, $puppet, '+2 days', '22:00', 'Screen 4', 6500, ['total_seats' => 72, 'sold_out' => true]);

        // Mandalay Complex: one reserved-seat screen.
        $schedule($mandalay, $ferry, '+2 days', '18:00', 'Screen 1', 4500, ['total_seats' => 120]);
        $schedule($mandalay, $goldenRock, '+1 day', '20:30', 'Screen 2', 4500, ['seat_rows' => 6, 'seats_per_row' => 10, 'aisle_after' => 5]);
        $schedule($mandalay, $puppet, '+1 day', '16:00', 'Screen 3', 4000, ['total_seats' => 90]);
    }
}
