<?php

namespace App\Modules\Taxi\Services;

use App\Modules\Taxi\Models\TaxiDriver;
use App\Modules\Taxi\Models\TaxiRide;
use App\Modules\Taxi\Models\TaxiRideOffer;
use App\Modules\Users\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class TaxiInsightsService
{
    public function __construct(private readonly TaxiPricingService $pricing) {}

    /**
     * An anonymised demand heatmap for the driver app. Cells are coarse enough
     * that an individual rider cannot be identified from a bucket.
     *
     * @return array<string, mixed>
     */
    public function demand(
        User $user,
        float $latitude,
        float $longitude,
        ?float $radiusKm = null,
        ?int $hours = null,
        ?int $vehicleTypeId = null,
    ): array {
        $radius = max(1.0, min(20.0, $radiusKm ?? (float) config('atutu.taxi.insights.radius_km', 8)));
        $window = max(1, min(24, $hours ?? (int) config('atutu.taxi.insights.window_hours', 6)));
        $precision = max(1, min(3, (int) config('atutu.taxi.insights.cell_precision', 2)));

        [$minLat, $maxLat, $minLng, $maxLng] = $this->pricing->bounds($latitude, $longitude, $radius);

        $rides = TaxiRide::query()
            ->where('created_at', '>=', now()->subHours($window))
            ->whereBetween('pickup_lat', [$minLat, $maxLat])
            ->whereBetween('pickup_lng', [$minLng, $maxLng])
            ->when($vehicleTypeId !== null, fn ($query) => $query
                ->where('vehicle_type_id', $vehicleTypeId))
            ->limit(5000)
            ->get(['pickup_lat', 'pickup_lng', 'status', 'estimated_fare', 'final_fare']);

        $drivers = TaxiDriver::query()
            ->dispatchable()
            ->recentlyLocated()
            ->whereBetween('current_lat', [$minLat, $maxLat])
            ->whereBetween('current_lng', [$minLng, $maxLng])
            ->when($vehicleTypeId !== null, fn ($query) => $query
                ->where('vehicle_type_id', $vehicleTypeId))
            ->limit(2000)
            ->get(['current_lat', 'current_lng']);

        $cells = [];

        foreach ($rides as $ride) {
            $key = $this->cellKey((float) $ride->pickup_lat, (float) $ride->pickup_lng, $precision);

            $cell = $cells[$key] ?? [
                'latitude' => round((float) $ride->pickup_lat, $precision),
                'longitude' => round((float) $ride->pickup_lng, $precision),
                'requests' => 0,
                'completed' => 0,
                'cancelled' => 0,
                'fare_total' => 0,
                'fare_count' => 0,
                'drivers' => 0,
            ];

            $cell['requests']++;

            if ($ride->status === TaxiRide::STATUS_COMPLETED) {
                $cell['completed']++;
            } elseif ($ride->status === TaxiRide::STATUS_CANCELLED) {
                $cell['cancelled']++;
            }

            $fare = $ride->final_fare ?? $ride->estimated_fare;

            if ($fare !== null) {
                $cell['fare_total'] += (int) $fare;
                $cell['fare_count']++;
            }

            $cells[$key] = $cell;
        }

        foreach ($drivers as $driver) {
            $key = $this->cellKey((float) $driver->current_lat, (float) $driver->current_lng, $precision);

            if (! isset($cells[$key])) {
                $cells[$key] = [
                    'latitude' => round((float) $driver->current_lat, $precision),
                    'longitude' => round((float) $driver->current_lng, $precision),
                    'requests' => 0,
                    'completed' => 0,
                    'cancelled' => 0,
                    'fare_total' => 0,
                    'fare_count' => 0,
                    'drivers' => 0,
                ];
            }

            $cells[$key]['drivers']++;
        }

        $minimum = max(1.0, (float) config('atutu.taxi.surge_min_multiplier', 1.0));
        $maximum = max($minimum, (float) config('atutu.taxi.surge_max_multiplier', 2.0));
        $surgeEnabled = (bool) config('atutu.taxi.surge_enabled', true);

        $payload = array_map(function (array $cell) use ($minimum, $maximum, $surgeEnabled): array {
            $supply = max(0, (int) $cell['drivers']);
            $demand = (int) $cell['requests'];

            $surge = $minimum;

            if ($surgeEnabled && $demand > 0) {
                $surge = $supply <= 0
                    ? $maximum
                    : 1 + min(1.0, ($demand / $supply - 1) * 0.25);
                $surge = round(min($maximum, max($minimum, $surge)), 2);
            }

            return [
                'latitude' => $cell['latitude'],
                'longitude' => $cell['longitude'],
                'requests' => $demand,
                'completed' => (int) $cell['completed'],
                'cancelled' => (int) $cell['cancelled'],
                'drivers' => $supply,
                'average_fare' => $cell['fare_count'] > 0
                    ? (int) round($cell['fare_total'] / $cell['fare_count'])
                    : 0,
                'surge_multiplier' => $surge,
                'score' => $demand > 0 ? round($demand / max(1, $supply), 2) : 0.0,
            ];
        }, array_values($cells));

        usort($payload, fn (array $a, array $b) => $b['score'] <=> $a['score']);

        return [
            'center' => ['latitude' => $latitude, 'longitude' => $longitude],
            'radius_km' => $radius,
            'window_hours' => $window,
            'cells' => array_slice($payload, 0, 60),
            'totals' => [
                'requests' => $rides->count(),
                'online_drivers' => $drivers->count(),
                'currency' => (string) config('atutu.taxi.currency', 'MMK'),
            ],
            'generated_at' => now()->toIso8601String(),
        ];
    }

    /**
     * Performance card shown on the driver dashboard: acceptance, completion,
     * a seven-day earnings series and the busiest dropoff areas.
     *
     * @return array<string, mixed>
     */
    public function driverMetrics(TaxiDriver $driver): array
    {
        $acceptedOffers = TaxiRideOffer::query()
            ->where('driver_id', $driver->id)
            ->where('status', TaxiRideOffer::STATUS_ACCEPTED)
            ->count();
        $offers = TaxiRideOffer::query()->where('driver_id', $driver->id)->count();

        $completed = TaxiRide::query()
            ->where('driver_id', $driver->id)
            ->where('status', TaxiRide::STATUS_COMPLETED)
            ->get([
                'id',
                'dropoff_address',
                'rider_rating',
                'final_fare',
                'driver_earnings',
                'actual_distance_km',
                'distance_km',
                'fare_basis',
                'completed_at',
                'tip_amount',
            ]);

        $cancelled = TaxiRide::query()
            ->where('driver_id', $driver->id)
            ->where('status', TaxiRide::STATUS_CANCELLED)
            ->count();

        $finished = $completed->count() + $cancelled;
        $currencies = (string) config('atutu.taxi.currency', 'MMK');

        $series = collect(range(6, 0))->map(function (int $daysAgo) use ($completed, $currencies): array {
            $day = Carbon::today()->subDays($daysAgo);
            $rides = $completed->filter(fn (TaxiRide $ride) => $ride->completed_at !== null
                && $ride->completed_at->isSameDay($day));

            return [
                'date' => $day->toDateString(),
                'rides' => $rides->count(),
                'earnings' => (int) $rides->sum('driver_earnings'),
                'tips' => (int) $rides->sum('tip_amount'),
                'currency' => $currencies,
            ];
        })->values()->all();

        $distribution = collect([1, 2, 3, 4, 5])->mapWithKeys(fn (int $star) => [
            (string) $star => $completed->where('rider_rating', $star)->count(),
        ])->all();

        $areas = $completed
            ->filter(fn (TaxiRide $ride) => is_string($ride->dropoff_address) && $ride->dropoff_address !== '')
            ->groupBy('dropoff_address')
            ->map(fn (Collection $rides, string $address) => [
                'address' => $address,
                'rides' => $rides->count(),
                'earnings' => (int) $rides->sum('driver_earnings'),
            ])
            ->sortByDesc('rides')
            ->take(5)
            ->values()
            ->all();

        $distance = $completed->sum(fn (TaxiRide $ride) => in_array($ride->fare_basis, ['metered', 'kilometre'], true)
            ? (float) $ride->actual_distance_km
            : (float) $ride->distance_km);

        return [
            'currency' => $currencies,
            'rating' => [
                'average' => (float) $driver->rating_avg,
                'count' => (int) $driver->ratings_count,
                'distribution' => $distribution,
            ],
            'offers' => [
                'received' => $offers,
                'accepted' => $acceptedOffers,
                'acceptance_rate' => $offers > 0 ? round($acceptedOffers / $offers, 3) : null,
            ],
            'rides' => [
                'completed' => $completed->count(),
                'cancelled' => $cancelled,
                'completion_rate' => $finished > 0 ? round($completed->count() / $finished, 3) : null,
                'cancellation_rate' => $finished > 0 ? round($cancelled / $finished, 3) : null,
                'distance_km' => round((float) $distance, 2),
            ],
            'earnings' => [
                'lifetime' => (int) $completed->sum('driver_earnings'),
                'tips' => (int) $completed->sum('tip_amount'),
                'average_per_ride' => $completed->count() > 0
                    ? (int) round($completed->sum('driver_earnings') / $completed->count())
                    : 0,
            ],
            'series' => $series,
            'top_areas' => $areas,
            'generated_at' => now()->toIso8601String(),
        ];
    }

    private function cellKey(float $latitude, float $longitude, int $precision): string
    {
        return round($latitude, $precision).':'.round($longitude, $precision);
    }
}
