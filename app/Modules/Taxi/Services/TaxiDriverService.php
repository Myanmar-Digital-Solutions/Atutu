<?php

namespace App\Modules\Taxi\Services;

use App\Modules\Shared\Http\Concerns\BroadcastsSafely;
use App\Modules\Taxi\Events\TaxiDriverLocationUpdated;
use App\Modules\Taxi\Models\TaxiDriver;
use App\Modules\Taxi\Models\TaxiQuote;
use App\Modules\Taxi\Models\TaxiRide;
use App\Modules\Taxi\Models\TaxiRideOffer;
use App\Modules\Taxi\Models\TaxiVehicleType;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class TaxiDriverService
{
    use BroadcastsSafely;

    public function __construct(
        private readonly TaxiDispatchService $dispatch,
        private readonly TaxiMeterService $meter,
    ) {}

    public function profile(User $user): ?TaxiDriver
    {
        return $user->taxiDriver()
            ->with('vehicleType')
            ->first();
    }

    public function requireProfile(User $user): TaxiDriver
    {
        $driver = $this->profile($user);

        if ($driver === null) {
            throw ValidationException::withMessages([
                'driver' => ['Set up a driver profile before using driver tools.'],
            ]);
        }

        return $driver;
    }

    /**
     * Create a driver application, or re-apply after a rejection.
     *
     * @param  array<string, mixed>  $data
     */
    public function apply(User $user, array $data): TaxiDriver
    {
        $type = TaxiVehicleType::query()->active()->find($data['vehicle_type_id'] ?? null);

        if ($type === null) {
            throw ValidationException::withMessages([
                'vehicle_type_id' => ['Choose an available vehicle type.'],
            ]);
        }

        $driver = $user->taxiDriver()->first();

        if ($driver !== null && $driver->status === TaxiDriver::STATUS_APPROVED) {
            throw ValidationException::withMessages([
                'driver' => ['You are already an approved driver. Update your profile instead.'],
            ]);
        }

        if ($driver === null) {
            $driver = new TaxiDriver(['user_id' => $user->id]);
            $driver->user_id = $user->id;
        }

        $autoApprove = (bool) config('atutu.taxi.auto_approve_drivers', false);

        $driver->forceFill([
            'status' => $autoApprove ? TaxiDriver::STATUS_APPROVED : TaxiDriver::STATUS_PENDING,
            'online' => false,
            'vehicle_type_id' => $type->id,
            'vehicle_make' => trim((string) $data['vehicle_make']),
            'vehicle_model' => trim((string) $data['vehicle_model']),
            'vehicle_color' => trim((string) $data['vehicle_color']),
            'vehicle_year' => isset($data['vehicle_year']) ? (int) $data['vehicle_year'] : null,
            'plate_number' => strtoupper(trim((string) $data['plate_number'])),
            'license_number' => trim((string) $data['license_number']),
            'license_expiry' => $data['license_expiry'] ?? null,
            'nrc_number' => isset($data['nrc_number']) ? trim((string) $data['nrc_number']) : null,
            'service_area' => isset($data['service_area']) ? trim((string) $data['service_area']) : null,
            'approved_at' => $autoApprove ? now() : null,
            'rejected_at' => null,
            'suspended_at' => null,
            'rejection_reason' => null,
        ])->save();

        return $driver->fresh(['vehicleType']);
    }

    /**
     * Approved drivers keep approval while correcting vehicle details; the
     * administrator still sees the latest values.
     *
     * @param  array<string, mixed>  $data
     */
    public function update(User $user, array $data): TaxiDriver
    {
        $driver = $this->requireProfile($user);

        if (isset($data['vehicle_type_id'])) {
            $type = TaxiVehicleType::query()->active()->find($data['vehicle_type_id']);

            if ($type === null) {
                throw ValidationException::withMessages([
                    'vehicle_type_id' => ['Choose an available vehicle type.'],
                ]);
            }

            $driver->vehicle_type_id = $type->id;
        }

        $fields = [
            'vehicle_make',
            'vehicle_model',
            'vehicle_color',
            'plate_number',
            'license_number',
            'nrc_number',
            'service_area',
        ];

        foreach ($fields as $field) {
            if (array_key_exists($field, $data)) {
                $value = $data[$field];
                $driver->{$field} = $value === null || $value === ''
                    ? null
                    : ($field === 'plate_number' ? strtoupper(trim((string) $value)) : trim((string) $value));
            }
        }

        if (array_key_exists('vehicle_year', $data)) {
            $driver->vehicle_year = $data['vehicle_year'] === null ? null : (int) $data['vehicle_year'];
        }

        if (array_key_exists('license_expiry', $data)) {
            $driver->license_expiry = $data['license_expiry'];
        }

        $driver->save();

        return $driver->fresh(['vehicleType']);
    }

    public function setOnline(User $user, bool $online): TaxiDriver
    {
        $driver = $this->requireProfile($user);

        if (! $driver->isApproved()) {
            throw ValidationException::withMessages([
                'driver' => ['Your driver application is still being reviewed.'],
            ]);
        }

        if (! $online) {
            $active = TaxiRide::query()
                ->where('driver_id', $driver->id)
                ->active()
                ->exists();

            if ($active) {
                throw ValidationException::withMessages([
                    'online' => ['Finish or release your active ride before going offline.'],
                ]);
            }
        }

        $driver->forceFill([
            'online' => $online,
            'last_online_at' => $online ? now() : $driver->last_online_at,
            'destination_lat' => $online ? $driver->destination_lat : null,
            'destination_lng' => $online ? $driver->destination_lng : null,
            'destination_address' => $online ? $driver->destination_address : null,
            'destination_expires_at' => $online ? $driver->destination_expires_at : null,
        ])->save();

        return $driver;
    }

    /**
     * Drivers only receive ride offers heading towards their destination.
     *
     * @param  array<string, mixed>|null  $data
     */
    public function setDestination(User $user, ?array $data): TaxiDriver
    {
        $driver = $this->requireProfile($user);

        if (! $driver->isApproved()) {
            throw ValidationException::withMessages([
                'driver' => ['Only approved drivers can set a destination filter.'],
            ]);
        }

        if ($data === null || ! isset($data['latitude'], $data['longitude'])) {
            $driver->forceFill([
                'destination_lat' => null,
                'destination_lng' => null,
                'destination_address' => null,
                'destination_expires_at' => null,
            ])->save();

            return $driver;
        }

        $ttl = max(5, (int) config('atutu.taxi.destination_filter_ttl_minutes', 120));

        $driver->forceFill([
            'destination_lat' => (float) $data['latitude'],
            'destination_lng' => (float) $data['longitude'],
            'destination_address' => isset($data['address']) && trim((string) $data['address']) !== ''
                ? trim((string) $data['address'])
                : null,
            'destination_expires_at' => now()->addMinutes($ttl),
        ])->save();

        return $driver;
    }

    /**
     * @param  array{latitude: float, longitude: float, heading?: float|null, accuracy?: float|null, speed_kph?: float|null}  $data
     */
    public function updateLocation(User $user, array $data): TaxiDriver
    {
        $driver = $this->requireProfile($user);

        if (! $driver->isApproved()) {
            throw ValidationException::withMessages([
                'driver' => ['Only approved drivers can share their location.'],
            ]);
        }

        $driver->forceFill([
            'current_lat' => $data['latitude'],
            'current_lng' => $data['longitude'],
            'heading' => $data['heading'] ?? $driver->heading,
            'accuracy' => $data['accuracy'] ?? null,
            'location_updated_at' => now(),
            'last_online_at' => $driver->online ? now() : $driver->last_online_at,
        ])->save();

        $activeRide = TaxiRide::query()
            ->where('driver_id', $driver->id)
            ->whereIn('status', [
                TaxiRide::STATUS_ASSIGNED,
                TaxiRide::STATUS_ARRIVED,
                TaxiRide::STATUS_IN_PROGRESS,
            ])
            ->latest('id')
            ->first();

        if ($activeRide !== null) {
            if ($activeRide->status === TaxiRide::STATUS_IN_PROGRESS) {
                $this->meter->record($activeRide, $driver, [
                    'latitude' => (float) $driver->current_lat,
                    'longitude' => (float) $driver->current_lng,
                    'heading' => $driver->heading !== null ? (float) $driver->heading : null,
                    'accuracy' => $driver->accuracy !== null ? (float) $driver->accuracy : null,
                    'speed_kph' => isset($data['speed_kph']) ? (float) $data['speed_kph'] : null,
                ]);
            }

            $this->broadcastSafely(new TaxiDriverLocationUpdated($activeRide, $driver));
        } elseif ($driver->online) {
            $this->dispatch->offerOpenRidesToDriver($driver);
        }

        return $driver;
    }

    /**
     * @return Collection<int, TaxiRideOffer>
     */
    public function offers(User $user): Collection
    {
        $driver = $this->requireProfile($user);

        // Driver apps discover rides by polling this list, not by moving, so
        // let each poll pick up searches the driver has not been offered yet.
        if ($driver->isOnline()) {
            $this->dispatch->offerOpenRidesToDriver($driver);
        }

        return TaxiRideOffer::query()
            ->with(['ride.rider', 'ride.vehicleType'])
            ->where('driver_id', $driver->id)
            ->where('status', TaxiRideOffer::STATUS_PENDING)
            ->where('expires_at', '>', now())
            ->orderBy('distance_km')
            ->limit(10)
            ->get();
    }

    public function activeRide(User $user): ?TaxiRide
    {
        $driver = $this->profile($user);

        if ($driver === null) {
            return null;
        }

        return TaxiRide::query()
            ->with(['rider', 'driver.user', 'driver.vehicleType', 'vehicleType'])
            ->where('driver_id', $driver->id)
            ->active()
            ->latest('id')
            ->first();
    }

    /**
     * @return array<string, mixed>
     */
    public function stats(User $user): array
    {
        $driver = $this->requireProfile($user);

        $base = TaxiRide::query()
            ->where('driver_id', $driver->id)
            ->completed();

        $lifetime = (clone $base);
        $today = (clone $base)->where('completed_at', '>=', now()->startOfDay());
        $week = (clone $base)->where('completed_at', '>=', now()->startOfWeek());

        $offers = TaxiRideOffer::query()->where('driver_id', $driver->id)->count();
        $accepted = TaxiRideOffer::query()
            ->where('driver_id', $driver->id)
            ->where('status', TaxiRideOffer::STATUS_ACCEPTED)
            ->count();

        return [
            'rating' => (float) $driver->rating_avg,
            'ratings_count' => $driver->ratings_count,
            'completed_rides' => $driver->completed_rides,
            'cancelled_rides' => $driver->cancelled_rides,
            'acceptance_rate' => $offers > 0 ? round($accepted / $offers, 3) : null,
            'lifetime' => $this->moneySummary($lifetime),
            'today' => $this->moneySummary($today),
            'week' => $this->moneySummary($week),
        ];
    }

    /**
     * @return array{gross: int, commission: int, net: int, rides: int, cash: int, wallet: int, distance_km: float, gps_distance_km: float, average_distance_km: float}
     */
    private function moneySummary(Builder $query): array
    {
        $rides = (clone $query)->get([
            'final_fare',
            'platform_fee',
            'driver_earnings',
            'payment_method',
            'actual_distance_km',
            'distance_km',
            'fare_basis',
            'fare_mode',
            'tracked_points',
            'tip_amount',
        ]);

        $count = $rides->count();
        $distance = (float) $rides->sum(fn (TaxiRide $ride) => in_array(
            $ride->fare_basis,
            ['metered', 'kilometre'],
            true,
        )
            ? (float) $ride->actual_distance_km
            : (float) $ride->distance_km);

        return [
            'gross' => (int) $rides->sum('final_fare'),
            'commission' => (int) $rides->sum('platform_fee'),
            'net' => (int) $rides->sum('driver_earnings'),
            'tips' => (int) $rides->sum('tip_amount'),
            'rides' => $count,
            'cash' => (int) $rides->where('payment_method', 'cash')->sum('final_fare'),
            'wallet' => (int) $rides->where('payment_method', 'wallet')->sum('final_fare'),
            'mobile_money' => (int) $rides
                ->whereIn('payment_method', [
                    TaxiQuote::PAYMENT_KPAY,
                    TaxiQuote::PAYMENT_WAVEPAY,
                    TaxiQuote::PAYMENT_CBPAY,
                ])
                ->sum('final_fare'),
            'distance_km' => round($distance, 2),
            'gps_distance_km' => round((float) $rides->sum(fn (TaxiRide $ride) => (float) ($ride->actual_distance_km ?? 0)), 2),
            'average_distance_km' => $count > 0 ? round($distance / $count, 2) : 0.0,
            'gps_metered_rides' => $rides->where('fare_basis', 'metered')->count(),
            'fare_modes' => [
                'metered' => $rides->where('fare_mode', TaxiVehicleType::MODE_METERED)->count(),
                'kilometre' => $rides->where('fare_mode', TaxiVehicleType::MODE_KILOMETRE)->count(),
                'fixed' => $rides->where('fare_mode', TaxiVehicleType::MODE_FIXED)->count(),
                'route' => $rides->where('fare_mode', TaxiVehicleType::MODE_ROUTE)->count(),
                'negotiated' => $rides->where('fare_mode', TaxiVehicleType::MODE_NEGOTIATED)->count(),
            ],
        ];
    }
}
