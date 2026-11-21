<?php

namespace App\Modules\Taxi\Services;

use App\Modules\Integrations\Services\IntegrationEventBridge;
use App\Modules\Memberships\Models\LoyaltyTransaction;
use App\Modules\Memberships\Services\LoyaltyService;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Shared\Http\Concerns\BroadcastsSafely;
use App\Modules\Taxi\Events\TaxiRideUpdated;
use App\Modules\Taxi\Models\TaxiDriver;
use App\Modules\Taxi\Models\TaxiQuote;
use App\Modules\Taxi\Models\TaxiRide;
use App\Modules\Taxi\Models\TaxiRideCounter;
use App\Modules\Taxi\Models\TaxiRideOffer;
use App\Modules\Taxi\Models\TaxiRideStop;
use App\Modules\Taxi\Models\TaxiVehicleType;
use App\Modules\TripAlerts\Services\TripAlertService;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use App\Modules\Wallet\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class TaxiRideService
{
    use BroadcastsSafely;

    public function __construct(
        private readonly TaxiPricingService $pricing,
        private readonly TaxiDispatchService $dispatch,
        private readonly TaxiMeterService $meter,
        private readonly WalletService $wallets,
        private readonly NotificationService $notifications,
        private readonly IntegrationEventBridge $integrations,
        private readonly LoyaltyService $loyalty,
        private readonly TaxiPromotionService $promotions,
        private readonly TripAlertService $tripAlerts,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function quote(User $user, array $data): TaxiQuote
    {
        $type = TaxiVehicleType::query()->active()->find($data['vehicle_type_id'] ?? null);

        if ($type === null) {
            throw ValidationException::withMessages([
                'vehicle_type_id' => ['Choose an available vehicle type.'],
            ]);
        }

        $payment = (string) ($data['payment_method'] ?? TaxiQuote::PAYMENT_CASH);

        if (! in_array($payment, TaxiQuote::PAYMENT_METHODS, true)) {
            throw ValidationException::withMessages([
                'payment_method' => ['Choose cash, wallet, KBZPay, WavePay or CB Pay.'],
            ]);
        }

        $pickupLat = (float) $data['pickup_lat'];
        $pickupLng = (float) $data['pickup_lng'];
        $dropoffLat = (float) $data['dropoff_lat'];
        $dropoffLng = (float) $data['dropoff_lng'];
        $stops = $this->normalizeStops($data['stops'] ?? []);

        $fareMode = (string) ($data['fare_mode'] ?? '');
        $fareMode = $fareMode === '' ? $type->defaultFareMode() : $fareMode;

        if ($fareMode !== TaxiVehicleType::MODE_ROUTE && ! $type->supportsFareMode($fareMode)) {
            throw ValidationException::withMessages([
                'fare_mode' => ['This ride type does not support the selected fare mode.'],
            ]);
        }

        $fixedRoute = $fareMode === TaxiVehicleType::MODE_ROUTE
            ? $this->pricing->fixedRouteFor($pickupLat, $pickupLng, $dropoffLat, $dropoffLng, $type->id)
            : null;

        if ($fareMode === TaxiVehicleType::MODE_ROUTE && $fixedRoute === null) {
            throw ValidationException::withMessages([
                'fare_mode' => ['No fixed route covers this pickup and drop-off.'],
            ]);
        }

        $scheduledAt = $this->parseScheduledAt($data['scheduled_at'] ?? null);
        $hasLuggage = (bool) ($data['has_luggage'] ?? false);
        $offeredFare = isset($data['offered_fare']) ? (int) $data['offered_fare'] : null;
        $preferences = $this->normalizePreferences($data['preferences'] ?? []);
        $pickupNote = isset($data['pickup_note']) && trim((string) $data['pickup_note']) !== ''
            ? trim((string) $data['pickup_note'])
            : null;
        $promotionCode = isset($data['promotion_code']) && trim((string) $data['promotion_code']) !== ''
            ? strtoupper(trim((string) $data['promotion_code']))
            : null;

        if ($fareMode === TaxiVehicleType::MODE_NEGOTIATED) {
            if ($offeredFare === null) {
                throw ValidationException::withMessages([
                    'offered_fare' => ['Propose the fare you want to pay.'],
                ]);
            }

            $offeredFare = $this->assertNegotiable(
                $pickupLat,
                $pickupLng,
                $dropoffLat,
                $dropoffLng,
                $type,
                $stops,
                $offeredFare,
            );
        } else {
            $offeredFare = null;
        }

        $estimate = $this->pricing->estimate(
            $pickupLat,
            $pickupLng,
            $dropoffLat,
            $dropoffLng,
            $type,
            null,
            $fareMode,
            $stops,
            $offeredFare,
            $fixedRoute !== null ? (int) $fixedRoute->fare : null,
            $scheduledAt ?? now(),
            $hasLuggage,
        );

        $subtotal = (int) $estimate['total_fare'];
        $promotion = null;
        $discount = 0;

        if ($promotionCode !== null) {
            $preview = $this->promotions->preview($user, $promotionCode, (int) $type->id, $subtotal);
            $promotion = $preview['promotion'];
            $discount = (int) $preview['discount'];
        }

        return TaxiQuote::query()->create([
            'token' => Str::random(40),
            'user_id' => $user->id,
            'vehicle_type_id' => $type->id,
            'pickup_lat' => $pickupLat,
            'pickup_lng' => $pickupLng,
            'pickup_address' => trim((string) $data['pickup_address']),
            'dropoff_lat' => $dropoffLat,
            'dropoff_lng' => $dropoffLng,
            'dropoff_address' => trim((string) $data['dropoff_address']),
            'distance_km' => $estimate['distance_km'],
            'duration_minutes' => $estimate['duration_minutes'],
            'surge_multiplier' => $estimate['surge_multiplier'],
            'base_fare' => $estimate['base_fare'],
            'distance_fare' => $estimate['distance_fare'],
            'time_fare' => $estimate['time_fare'],
            'minimum_adjustment' => $estimate['minimum_adjustment'],
            'total_fare' => max(0, $subtotal - $discount),
            'fare_mode' => $fareMode,
            'fixed_route_id' => $fixedRoute?->id,
            'stops' => $stops === [] ? null : $stops,
            'scheduled_at' => $scheduledAt,
            'has_luggage' => $hasLuggage,
            'promotion_id' => $promotion?->id,
            'promotion_code' => $promotion?->code,
            'discount_amount' => $discount,
            'preferences' => $preferences === [] ? null : $preferences,
            'pickup_note' => $pickupNote,
            'offered_fare' => $offeredFare,
            'night_surcharge' => $estimate['night_surcharge'],
            'peak_surcharge' => $estimate['peak_surcharge'],
            'weather_surcharge' => $estimate['weather_surcharge'],
            'luggage_fee' => $estimate['luggage_fee'],
            'fare_min' => $estimate['fare_min'],
            'fare_max' => $estimate['fare_max'],
            'currency' => (string) $type->currency,
            'payment_method' => $payment,
            'expires_at' => now()->addSeconds(
                max(30, (int) config('atutu.taxi.quote_ttl_seconds', 180)),
            ),
        ])->load(['vehicleType', 'fixedRoute']);
    }

    /**
     * The trip priced for every active ride type so the booking screen can show
     * a real fare beside each option instead of only its minimum. Quote
     * discounts are left out: each figure is what that type costs for the trip.
     *
     * @param  array<string, mixed>  $data
     * @return array<int, array<string, mixed>>
     */
    public function fareComparison(array $data): array
    {
        $types = TaxiVehicleType::query()->active()->orderBy('sort_order')->orderBy('id')->get();
        $pickupLat = (float) $data['pickup_lat'];
        $pickupLng = (float) $data['pickup_lng'];
        $dropoffLat = (float) $data['dropoff_lat'];
        $dropoffLng = (float) $data['dropoff_lng'];
        $stops = $this->normalizeStops($data['stops'] ?? []);
        $scheduledAt = $this->parseScheduledAt($data['scheduled_at'] ?? null);
        $hasLuggage = (bool) ($data['has_luggage'] ?? false);
        $fares = [];

        foreach ($types as $type) {
            $fareMode = $type->defaultFareMode();
            $fixedRouteFare = null;

            if ($fareMode === TaxiVehicleType::MODE_ROUTE) {
                $route = $this->pricing->fixedRouteFor($pickupLat, $pickupLng, $dropoffLat, $dropoffLng, (int) $type->id);
                $fixedRouteFare = $route === null ? null : (int) $route->fare;
            }

            $estimate = $this->pricing->estimate(
                $pickupLat,
                $pickupLng,
                $dropoffLat,
                $dropoffLng,
                $type,
                null,
                $fareMode,
                $stops,
                null,
                $fixedRouteFare,
                $scheduledAt ?? now(),
                $hasLuggage,
            );

            $fares[] = [
                'vehicle_type_id' => (int) $type->id,
                'currency' => (string) $type->currency,
                'fare_mode' => $fareMode,
                'surge_multiplier' => (float) $estimate['surge_multiplier'],
                'total_fare' => (int) $estimate['total_fare'],
            ];
        }

        return $fares;
    }

    public function book(User $user, TaxiQuote $quote, ?string $notes = null): TaxiRide
    {
        if ((int) $quote->user_id !== (int) $user->id) {
            throw ValidationException::withMessages([
                'quote_id' => ['This fare quote belongs to another rider.'],
            ]);
        }

        if ($quote->isExpired()) {
            throw ValidationException::withMessages([
                'quote_id' => ['This fare quote has expired. Request a fresh quote.'],
            ]);
        }

        if (TaxiRide::query()->where('quote_id', $quote->id)->exists()) {
            throw ValidationException::withMessages([
                'quote_id' => ['This fare quote was already used for a ride.'],
            ]);
        }

        $this->expireStaleSearches($user);

        $existing = TaxiRide::query()
            ->where('rider_id', $user->id)
            ->active()
            ->count();

        if ($existing >= max(1, (int) config('atutu.taxi.max_active_rides_per_rider', 1))) {
            throw ValidationException::withMessages([
                'ride' => ['Finish or cancel your current ride before booking another.'],
            ]);
        }

        $type = $quote->vehicleType()->first();

        if ($type === null || ! $type->is_active) {
            throw ValidationException::withMessages([
                'quote_id' => ['This ride type is no longer available.'],
            ]);
        }

        $scheduledAt = $quote->scheduled_at;
        $isScheduled = $scheduledAt !== null;
        $held = 0;

        // A scheduled ride is not held days in advance; the wallet is charged
        // when the booking activates shortly before pickup.
        if ($quote->payment_method === TaxiQuote::PAYMENT_WALLET && ! $isScheduled) {
            $balance = (int) $this->wallets->summary($user)['balance'];

            if ($balance < (int) $quote->total_fare) {
                throw ValidationException::withMessages([
                    'wallet' => [
                        'Your wallet balance is too low for this ride. Top up or pay with cash.',
                    ],
                ]);
            }
        }

        $ride = DB::transaction(function () use ($user, $quote, $notes, $type, &$held): TaxiRide {
            /** @var TaxiQuote $locked */
            $locked = TaxiQuote::query()->lockForUpdate()->findOrFail($quote->id);

            if ($locked->isExpired()) {
                throw ValidationException::withMessages([
                    'quote_id' => ['This fare quote has expired. Request a fresh quote.'],
                ]);
            }

            if (TaxiRide::query()->where('quote_id', $locked->id)->exists()) {
                throw ValidationException::withMessages([
                    'quote_id' => ['This fare quote was already used for a ride.'],
                ]);
            }

            $activeRides = TaxiRide::query()
                ->where('rider_id', $user->id)
                ->active()
                ->lockForUpdate()
                ->count();

            if ($activeRides >= max(1, (int) config('atutu.taxi.max_active_rides_per_rider', 1))) {
                throw ValidationException::withMessages([
                    'ride' => ['Finish or cancel your current ride before booking another.'],
                ]);
            }

            $scheduledAt = $locked->scheduled_at;
            $dispatchLead = max(1, (int) config('atutu.taxi.scheduled.dispatch_lead_minutes', 15));

            $ride = TaxiRide::query()->create([
                'code' => $this->rideCode(),
                'rider_id' => $user->id,
                'driver_id' => null,
                'vehicle_type_id' => $type->id,
                'quote_id' => $locked->id,
                'status' => $scheduledAt !== null ? TaxiRide::STATUS_SCHEDULED : TaxiRide::STATUS_SEARCHING,
                'payment_method' => $locked->payment_method,
                'pickup_lat' => $locked->pickup_lat,
                'pickup_lng' => $locked->pickup_lng,
                'pickup_address' => $locked->pickup_address,
                'dropoff_lat' => $locked->dropoff_lat,
                'dropoff_lng' => $locked->dropoff_lng,
                'dropoff_address' => $locked->dropoff_address,
                'distance_km' => $locked->distance_km,
                'duration_minutes' => $locked->duration_minutes,
                'fare_mode' => $locked->fareMode(),
                'fixed_route_id' => $locked->fixed_route_id,
                'surge_multiplier' => $locked->surge_multiplier,
                'base_fare' => $locked->base_fare,
                'distance_fare' => $locked->distance_fare,
                'time_fare' => $locked->time_fare,
                'waiting_fare' => 0,
                'night_surcharge' => $locked->night_surcharge,
                'peak_surcharge' => $locked->peak_surcharge,
                'weather_surcharge' => $locked->weather_surcharge,
                'luggage_fee' => $locked->luggage_fee,
                'surcharge_total' => (int) $locked->night_surcharge
                    + (int) $locked->peak_surcharge
                    + (int) $locked->weather_surcharge
                    + (int) $locked->luggage_fee,
                'promotion_id' => $locked->promotion_id,
                'promotion_code' => $locked->promotion_code,
                'discount_amount' => (int) $locked->discount_amount,
                'preferences' => $locked->preferences,
                'pickup_note' => $locked->pickup_note,
                'pickup_pin' => $this->pickupPin(),
                'offered_fare' => $locked->offered_fare,
                'agreed_fare' => $locked->isNegotiated() ? $locked->offered_fare : null,
                'fare_min' => $locked->fare_min,
                'fare_max' => $locked->fare_max,
                'scheduled_at' => $scheduledAt,
                'scheduled_dispatch_at' => $scheduledAt?->copy()->subMinutes($dispatchLead),
                'estimated_fare' => $locked->total_fare,
                'currency' => $locked->currency,
                'notes' => $notes !== null && trim($notes) !== '' ? trim($notes) : null,
                'search_expires_at' => $scheduledAt !== null
                    ? null
                    : now()->addSeconds(max(30, (int) config('atutu.taxi.search_ttl_seconds', 120))),
                'metadata' => [],
            ]);

            foreach ($locked->stopPoints() as $index => $stop) {
                $ride->stops()->create([
                    'sequence' => $index + 1,
                    'latitude' => $stop['latitude'],
                    'longitude' => $stop['longitude'],
                    'address' => $stop['address'],
                    'status' => TaxiRideStop::STATUS_PENDING,
                ]);
            }

            $subtotal = (int) $locked->total_fare + (int) $locked->discount_amount;
            $this->promotions->redeem($user, $locked, $ride, $subtotal);

            if ($locked->payment_method === TaxiQuote::PAYMENT_WALLET && $scheduledAt === null) {
                $held = (int) $locked->total_fare;

                $this->wallets->debit(
                    $user,
                    $held,
                    WalletTransaction::REASON_TAXI_FARE,
                    $ride,
                    'Ride fare hold '.$ride->code,
                    ['ride_code' => $ride->code, 'kind' => 'hold'],
                );

                $ride->forceFill([
                    'metadata' => ['wallet_held' => $held],
                ])->save();
            }

            $ride->events()->create([
                'actor_id' => $user->id,
                'type' => 'requested',
                'message' => 'Ride requested.',
                'latitude' => $ride->pickup_lat,
                'longitude' => $ride->pickup_lng,
            ]);

            return $ride;
        });

        $ride = $ride->fresh(['rider', 'driver.user', 'driver.vehicleType', 'vehicleType', 'stops']);

        if ($ride->status === TaxiRide::STATUS_SCHEDULED) {
            $this->broadcastSafely(new TaxiRideUpdated($ride));
        } else {
            $this->dispatch->dispatch($ride);
            $this->broadcastSafely(new TaxiRideUpdated($ride));
        }

        $this->integrations->event('taxi.ride_requested', [
            'ride_id' => $ride->id,
            'ride_code' => $ride->code,
            'rider_id' => $ride->rider_id,
            'vehicle_type_id' => $ride->vehicle_type_id,
            'payment_method' => $ride->payment_method,
            'fare_mode' => $ride->fareMode(),
            'scheduled_at' => optional($ride->scheduled_at)->toIso8601String(),
            'estimated_fare' => $ride->estimated_fare,
            'currency' => $ride->currency,
            'pickup' => [
                'lat' => $ride->pickup_lat,
                'lng' => $ride->pickup_lng,
                'address' => $ride->pickup_address,
            ],
            'dropoff' => [
                'lat' => $ride->dropoff_lat,
                'lng' => $ride->dropoff_lng,
                'address' => $ride->dropoff_address,
            ],
            'status' => $ride->status,
        ]);

        return $ride->fresh(['rider', 'driver.user', 'driver.vehicleType', 'vehicleType', 'stops']);
    }

    /**
     * @return array{ride: TaxiRide, cancelled: bool}
     */
    public function cancelByRider(User $rider, TaxiRide $ride, ?string $reason = null): array
    {
        if ((int) $ride->rider_id !== (int) $rider->id) {
            throw ValidationException::withMessages([
                'ride' => ['You can only cancel your own rides.'],
            ]);
        }

        $result = DB::transaction(function () use ($rider, $ride, $reason): array {
            /** @var TaxiRide $locked */
            $locked = TaxiRide::query()->lockForUpdate()->findOrFail($ride->id);

            if ($locked->isCancelled()) {
                return ['ride' => $locked, 'cancelled' => false];
            }

            if ($locked->isCompleted() || $locked->status === TaxiRide::STATUS_IN_PROGRESS) {
                throw ValidationException::withMessages([
                    'ride' => ['This ride can no longer be cancelled.'],
                ]);
            }

            $type = $locked->vehicleType()->firstOrFail();
            $fee = $this->cancellationFee($locked, $type);
            $held = (int) ($locked->metadata['wallet_held'] ?? 0);

            if ($held > 0) {
                $refund = max(0, $held - $fee);

                if ($refund > 0) {
                    $this->wallets->credit(
                        $rider,
                        $refund,
                        WalletTransaction::REASON_TAXI_REFUND,
                        $locked,
                        'Ride cancelled — fare refund',
                        ['ride_code' => $locked->code],
                    );
                }

                $this->payCancellation($locked, $fee);
            } elseif ($fee > 0) {
                $this->wallets->debit(
                    $rider,
                    $fee,
                    WalletTransaction::REASON_TAXI_CANCELLATION,
                    $locked,
                    'Ride cancellation fee',
                    ['ride_code' => $locked->code],
                    allowNegative: true,
                );

                $this->payCancellation($locked, $fee);
            }

            $this->closeOffers($locked);

            $locked->forceFill([
                'status' => TaxiRide::STATUS_CANCELLED,
                'cancelled_at' => now(),
                'cancelled_by' => TaxiRide::CANCELLED_BY_RIDER,
                'cancellation_reason' => $reason !== null && trim($reason) !== ''
                    ? trim($reason)
                    : 'Cancelled by rider.',
                'cancellation_fee' => $fee,
                'metadata' => [
                    ...($locked->metadata ?? []),
                    'wallet_held' => 0,
                    'wallet_refunded' => max(0, $held - $fee),
                ],
            ])->save();

            $locked->events()->create([
                'actor_id' => $rider->id,
                'type' => 'cancelled',
                'message' => $fee > 0
                    ? 'Rider cancelled. Cancellation fee applied.'
                    : 'Rider cancelled the ride.',
                'data' => ['fee' => $fee, 'refunded' => max(0, $held - $fee)],
            ]);

            $this->promotions->releaseForRide($locked);

            return ['ride' => $locked, 'cancelled' => true];
        });

        /** @var TaxiRide $ride */
        $ride = $result['ride'];

        $this->broadcastSafely(new TaxiRideUpdated($ride->load([
            'rider',
            'driver.user',
            'driver.vehicleType',
            'vehicleType',
        ])));

        $driverUserId = $ride->driver?->user_id;

        if ($result['cancelled'] && $driverUserId !== null) {
            $this->notifications->notify(
                (int) $driverUserId,
                'taxi.ride_cancelled',
                'Ride cancelled',
                'The rider cancelled ride '.$ride->code.'.',
                [
                    'ride_id' => $ride->id,
                    'ride_code' => $ride->code,
                    'status' => $ride->status,
                    'cancelled_by' => 'rider',
                ],
            );
        }

        return $result;
    }

    public function cancelByDriver(User $driverUser, TaxiRide $ride, ?string $reason = null): TaxiRide
    {
        $driver = $driverUser->taxiDriver()->firstOrFail();

        if ((int) $ride->driver_id !== (int) $driver->id) {
            throw ValidationException::withMessages([
                'ride' => ['This ride is not assigned to you.'],
            ]);
        }

        if ($ride->status === TaxiRide::STATUS_IN_PROGRESS) {
            throw ValidationException::withMessages([
                'ride' => ['A ride in progress cannot be released. Contact support instead.'],
            ]);
        }

        $requeue = DB::transaction(function () use ($driver, $ride, $reason): bool {
            /** @var TaxiRide $locked */
            $locked = TaxiRide::query()->lockForUpdate()->findOrFail($ride->id);

            if (! $locked->isActive()) {
                return false;
            }

            $driver->increment('cancelled_rides');
            $this->closeOffers($locked);

            $locked->forceFill([
                'driver_id' => null,
                'status' => TaxiRide::STATUS_SEARCHING,
                'assigned_at' => null,
                'arrived_at' => null,
                'search_expires_at' => now()->addSeconds(
                    max(30, (int) config('atutu.taxi.search_ttl_seconds', 120)),
                ),
            ])->save();

            $locked->events()->create([
                'actor_id' => $driver->user_id,
                'type' => 'driver_released',
                'message' => $reason !== null && trim($reason) !== ''
                    ? trim($reason)
                    : 'Driver released the ride.',
            ]);

            return true;
        });

        $ride = $ride->fresh(['rider', 'driver.user', 'driver.vehicleType', 'vehicleType']);

        if ($requeue) {
            $this->dispatch->dispatch($ride);
        }

        $this->broadcastSafely(new TaxiRideUpdated(
            $ride->fresh(['rider', 'driver.user', 'driver.vehicleType', 'vehicleType']),
        ));

        if ($requeue) {
            $this->notifyRider(
                $ride,
                'taxi.ride_released',
                'Finding another driver',
                'Your driver could not complete the pickup. We are searching for another driver.',
                ['cancelled_by' => 'driver'],
            );
        } else {
            $this->notifyRider(
                $ride,
                'taxi.ride_cancelled',
                'Ride cancelled',
                'The ride was cancelled by the driver.',
                ['cancelled_by' => 'driver'],
            );
        }

        return $ride;
    }

    public function arrive(User $driverUser, TaxiRide $ride): TaxiRide
    {
        $this->assertDriverOwns($driverUser, $ride, [TaxiRide::STATUS_ASSIGNED]);

        $ride = DB::transaction(function () use ($driverUser, $ride): TaxiRide {
            /** @var TaxiRide $locked */
            $locked = TaxiRide::query()->lockForUpdate()->findOrFail($ride->id);

            if ($locked->status === TaxiRide::STATUS_ARRIVED) {
                return $locked;
            }

            if ($locked->status !== TaxiRide::STATUS_ASSIGNED) {
                throw ValidationException::withMessages([
                    'ride' => ['The rider is not waiting for an arrival update.'],
                ]);
            }

            $locked->forceFill([
                'status' => TaxiRide::STATUS_ARRIVED,
                'arrived_at' => now(),
            ])->save();

            $locked->events()->create([
                'actor_id' => $driverUser->id,
                'type' => 'arrived',
                'message' => 'Driver arrived at the pickup point.',
                'latitude' => $locked->pickup_lat,
                'longitude' => $locked->pickup_lng,
            ]);

            return $locked;
        });

        $ride = $this->broadcastRide($ride);

        $this->notifyRider(
            $ride,
            'taxi.driver_arrived',
            'Your driver has arrived',
            ($ride->driver?->user?->displayName() ?? 'Your driver').' is waiting at the pickup point.',
            ['driver_id' => $ride->driver_id],
        );

        return $ride;
    }

    public function start(User $driverUser, TaxiRide $ride, ?string $pin = null): TaxiRide
    {
        $driver = $this->assertDriverOwns($driverUser, $ride, [TaxiRide::STATUS_ARRIVED]);

        $ride = DB::transaction(function () use ($driverUser, $driver, $ride, $pin): TaxiRide {
            /** @var TaxiRide $locked */
            $locked = TaxiRide::query()->lockForUpdate()->findOrFail($ride->id);

            if ($locked->status === TaxiRide::STATUS_IN_PROGRESS) {
                return $locked;
            }

            if ($locked->status !== TaxiRide::STATUS_ARRIVED) {
                throw ValidationException::withMessages([
                    'ride' => ['Mark yourself arrived before starting the trip.'],
                ]);
            }

            if ($locked->hasPickupPin() && (bool) config('atutu.taxi.pickup_pin.enabled', true)) {
                $provided = preg_replace('/\D/', '', (string) $pin);

                if ($provided === null || ! hash_equals((string) $locked->pickup_pin, $provided)) {
                    throw ValidationException::withMessages([
                        'pin' => ['Ask the rider for their 4-digit pickup PIN.'],
                    ]);
                }
            }

            $type = $locked->vehicleType()->firstOrFail();
            $waiting = $this->meter->waitingFare($locked, $type);

            $locked->forceFill([
                'status' => TaxiRide::STATUS_IN_PROGRESS,
                'started_at' => now(),
                'waiting_fare' => $waiting,
                'actual_distance_km' => 0,
                'tracked_points' => 0,
                'pickup_verified_at' => $locked->hasPickupPin() ? now() : $locked->pickup_verified_at,
            ])->save();

            $start = $this->meter->start($locked, $driver);

            $locked->events()->create([
                'actor_id' => $driverUser->id,
                'type' => 'started',
                'message' => 'Trip started — kilometre meter running.',
                'latitude' => $start->latitude,
                'longitude' => $start->longitude,
                'data' => [
                    'waiting_fare' => $waiting,
                    'meter_started_at' => optional($start->recorded_at)->toIso8601String(),
                ],
            ]);

            return $locked;
        });

        $ride = $this->broadcastRide($ride);

        $this->notifyRider(
            $ride,
            'taxi.ride_started',
            'Trip started',
            'Your ride to '.$ride->dropoff_address.' is on the way.',
            ['driver_id' => $ride->driver_id],
        );

        return $ride;
    }

    public function complete(
        User $driverUser,
        TaxiRide $ride,
        int $tollFee = 0,
        int $parkingFee = 0,
        ?string $paymentReference = null,
    ): TaxiRide {
        $driver = $this->assertDriverOwns(
            $driverUser,
            $ride,
            [TaxiRide::STATUS_IN_PROGRESS, TaxiRide::STATUS_COMPLETED],
        );

        $tollFee = max(0, min($tollFee, (int) config('atutu.taxi.extras.max_toll_fee', 50000)));
        $parkingFee = max(0, min($parkingFee, (int) config('atutu.taxi.extras.max_parking_fee', 50000)));
        $paymentReference = $paymentReference !== null && trim($paymentReference) !== ''
            ? trim($paymentReference)
            : null;

        if ($ride->status === TaxiRide::STATUS_IN_PROGRESS
            && TaxiQuote::isDirectPayment((string) $ride->payment_method)
            && (bool) config('atutu.taxi.require_payment_reference', false)
            && $paymentReference === null
            && (string) $ride->payment_method !== TaxiQuote::PAYMENT_CASH) {
            throw ValidationException::withMessages([
                'payment_reference' => ['Enter the mobile money transaction reference.'],
            ]);
        }

        $ride = DB::transaction(function () use (
            $driver,
            $driverUser,
            $ride,
            $tollFee,
            $parkingFee,
            $paymentReference,
        ): TaxiRide {
            /** @var TaxiRide $locked */
            $locked = TaxiRide::query()->lockForUpdate()->findOrFail($ride->id);

            if ($locked->isCompleted()) {
                return $locked;
            }

            if ($locked->status !== TaxiRide::STATUS_IN_PROGRESS) {
                throw ValidationException::withMessages([
                    'ride' => ['Only a trip in progress can be completed.'],
                ]);
            }

            $type = $locked->vehicleType()->firstOrFail();
            $completedAt = now();

            $breakdown = $this->meter->finalize($locked, $type, $completedAt, $tollFee, $parkingFee);
            $grossFare = (int) $breakdown['final_fare'];
            $discount = max(0, min((int) $locked->discount_amount, $grossFare));
            $final = $grossFare - $discount;
            $platformFee = $this->pricing->platformFee($final, $type);
            $driverShare = max(0, $final - $platformFee);
            $metadata = $locked->metadata ?? [];

            if ($locked->payment_method === TaxiQuote::PAYMENT_WALLET) {
                $this->settleWalletFare($locked, $final, $metadata['wallet_held'] ?? 0, $driver, $driverShare, $platformFee);
            } else {
                $this->settleCashCommission($driverUser, $locked, $platformFee);
            }

            $locked->forceFill([
                'status' => TaxiRide::STATUS_COMPLETED,
                'completed_at' => $completedAt,
                'actual_distance_km' => $breakdown['actual_distance_km'],
                'actual_duration_minutes' => $breakdown['actual_duration_minutes'],
                'fare_basis' => $breakdown['fare_basis'],
                'distance_fare' => $breakdown['distance_fare'],
                'time_fare' => $breakdown['time_fare'],
                'waiting_fare' => $breakdown['waiting_fare'],
                'toll_fee' => $tollFee,
                'parking_fee' => $parkingFee,
                'surcharge_total' => (int) $locked->night_surcharge
                    + (int) $locked->peak_surcharge
                    + (int) $locked->weather_surcharge
                    + (int) $locked->luggage_fee
                    + $tollFee
                    + $parkingFee,
                'payment_reference' => $paymentReference ?? $locked->payment_reference,
                'payment_confirmed_at' => TaxiQuote::isDirectPayment((string) $locked->payment_method)
                    ? $completedAt
                    : null,
                'final_fare' => $final,
                'discount_amount' => $discount,
                'platform_fee' => $platformFee,
                'driver_earnings' => $driverShare,
                'metadata' => [
                    ...$metadata,
                    'wallet_held' => 0,
                    'settled_at' => $completedAt->toIso8601String(),
                    'fare_basis' => $breakdown['fare_basis'],
                    'minimum_adjustment' => $breakdown['minimum_adjustment'],
                    'gross_fare' => $grossFare,
                    'discount_amount' => $discount,
                    'promotion_code' => $locked->promotion_code,
                ],
            ])->save();

            $driver->increment('completed_rides');

            if ($locked->rider !== null) {
                $this->loyalty->awardSpend(
                    $locked->rider,
                    $final,
                    LoyaltyTransaction::SOURCE_TAXI_RIDE,
                    (int) $locked->id,
                    'Taxi ride '.$locked->code,
                );
            }

            $locked->events()->create([
                'actor_id' => $driverUser->id,
                'type' => 'completed',
                'message' => match ($breakdown['fare_basis']) {
                    'metered' => 'Trip completed — billed on the GPS kilometre meter.',
                    'kilometre' => 'Trip completed — billed per kilometre.',
                    'fixed', 'route' => 'Trip completed — billed at the locked fare.',
                    'negotiated' => 'Trip completed — billed at the agreed fare.',
                    default => 'Trip completed — billed on the quoted estimate.',
                },
                'data' => [
                    'fare_basis' => $breakdown['fare_basis'],
                    'actual_distance_km' => $breakdown['actual_distance_km'],
                    'actual_duration_minutes' => $breakdown['actual_duration_minutes'],
                    'tracked_points' => (int) $locked->tracked_points,
                    'toll_fee' => $tollFee,
                    'parking_fee' => $parkingFee,
                    'gross_fare' => $grossFare,
                    'discount_amount' => $discount,
                    'final_fare' => $final,
                    'platform_fee' => $platformFee,
                    'driver_earnings' => $driverShare,
                    'payment_reference' => $paymentReference,
                ],
            ]);

            return $locked;
        });

        $ride = $this->broadcastRide($ride);

        $this->notifyRider(
            $ride,
            'taxi.ride_completed',
            'Trip completed',
            'Your fare was '.Money::format((int) $ride->final_fare, $ride->currency).'. Thanks for riding with Atutu.',
            [
                'driver_id' => $ride->driver_id,
                'final_fare' => (int) $ride->final_fare,
                'currency' => $ride->currency,
            ],
        );

        $this->tripAlerts->arriveRide($ride);

        return $ride;
    }

    public function rate(User $user, TaxiRide $ride, int $rating, ?string $review = null): TaxiRide
    {
        if (! $ride->isCompleted()) {
            throw ValidationException::withMessages([
                'ride' => ['Only completed rides can be rated.'],
            ]);
        }

        $driver = $ride->driver()->with('user')->first();
        $isRider = (int) $ride->rider_id === (int) $user->id;
        $isDriver = $driver !== null && (int) $driver->user_id === (int) $user->id;

        if (! $isRider && ! $isDriver) {
            throw ValidationException::withMessages([
                'ride' => ['You did not take part in this ride.'],
            ]);
        }

        DB::transaction(function () use ($ride, $rating, $review, $isRider, $driver): void {
            /** @var TaxiRide $locked */
            $locked = TaxiRide::query()->lockForUpdate()->findOrFail($ride->id);

            if ($isRider) {
                if ($locked->rider_rated_at !== null) {
                    throw ValidationException::withMessages([
                        'rating' => ['You already rated this ride.'],
                    ]);
                }

                $locked->forceFill([
                    'rider_rating' => $rating,
                    'rider_review' => $review,
                    'rider_rated_at' => now(),
                ])->save();

                if ($driver !== null) {
                    $count = (int) $driver->ratings_count;
                    $average = (float) $driver->rating_avg;
                    $newCount = $count + 1;

                    $driver->forceFill([
                        'ratings_count' => $newCount,
                        'rating_avg' => round((($average * $count) + $rating) / $newCount, 2),
                    ])->save();
                }

                return;
            }

            if ($locked->driver_rated_at !== null) {
                throw ValidationException::withMessages([
                    'rating' => ['You already rated this rider.'],
                ]);
            }

            $locked->forceFill([
                'driver_rating' => $rating,
                'driver_review' => $review,
                'driver_rated_at' => now(),
            ])->save();
        });

        return $ride->fresh(['rider', 'driver.user', 'driver.vehicleType', 'vehicleType']);
    }

    /**
     * A rider may raise a negotiated offer while the ride is still searching.
     */
    public function updateOffer(User $rider, TaxiRide $ride, int $offeredFare): TaxiRide
    {
        if ((int) $ride->rider_id !== (int) $rider->id) {
            throw ValidationException::withMessages([
                'ride' => ['You can only change your own ride.'],
            ]);
        }

        if ($ride->fareMode() !== TaxiVehicleType::MODE_NEGOTIATED) {
            throw ValidationException::withMessages([
                'ride' => ['Only negotiated rides accept a new fare offer.'],
            ]);
        }

        if ($ride->status !== TaxiRide::STATUS_SEARCHING) {
            throw ValidationException::withMessages([
                'ride' => ['The fare can only change while a driver is being searched.'],
            ]);
        }

        $type = $ride->vehicleType()->firstOrFail();
        $amount = $this->assertNegotiable(
            (float) $ride->pickup_lat,
            (float) $ride->pickup_lng,
            (float) $ride->dropoff_lat,
            (float) $ride->dropoff_lng,
            $type,
            $ride->stops()->get()->map(fn (TaxiRideStop $stop) => [
                'latitude' => (float) $stop->latitude,
                'longitude' => (float) $stop->longitude,
            ])->all(),
            $offeredFare,
        );

        $ride->forceFill([
            'offered_fare' => $amount,
            'agreed_fare' => $amount,
            'estimated_fare' => $amount,
            'fare_min' => $amount,
            'fare_max' => $amount,
            'search_expires_at' => now()->addSeconds(
                max(30, (int) config('atutu.taxi.search_ttl_seconds', 120)),
            ),
        ])->save();

        $ride->events()->create([
            'actor_id' => $rider->id,
            'type' => 'offer_updated',
            'message' => 'Rider raised the fare offer to '.Money::format($amount, $ride->currency).'.',
            'data' => ['offered_fare' => $amount],
        ]);

        $ride = $this->broadcastRide($ride);
        $this->dispatch->dispatch($ride);

        return $ride;
    }

    /**
     * A driver proposes a different price for a negotiated ride.
     */
    public function counterOffer(User $driverUser, TaxiRide $ride, int $amount): TaxiRideCounter
    {
        $driver = $this->requireDispatchableDriver($driverUser);

        if ($ride->fareMode() !== TaxiVehicleType::MODE_NEGOTIATED) {
            throw ValidationException::withMessages([
                'ride' => ['Only negotiated rides accept counter-offers.'],
            ]);
        }

        if ($ride->status !== TaxiRide::STATUS_SEARCHING) {
            throw ValidationException::withMessages([
                'ride' => ['This ride is no longer negotiating.'],
            ]);
        }

        if (! $this->pricing->destinationMatches($driver, (float) $ride->dropoff_lat, (float) $ride->dropoff_lng)) {
            throw ValidationException::withMessages([
                'ride' => ['This trip is outside your destination filter.'],
            ]);
        }

        $type = $ride->vehicleType()->firstOrFail();
        $stops = $ride->stops()->get()->map(fn (TaxiRideStop $stop) => [
            'latitude' => (float) $stop->latitude,
            'longitude' => (float) $stop->longitude,
        ])->all();

        $amount = $this->assertNegotiable(
            (float) $ride->pickup_lat,
            (float) $ride->pickup_lng,
            (float) $ride->dropoff_lat,
            (float) $ride->dropoff_lng,
            $type,
            $stops,
            $amount,
        );

        TaxiRideCounter::query()
            ->where('ride_id', $ride->id)
            ->where('driver_id', $driver->id)
            ->where('status', TaxiRideCounter::STATUS_PENDING)
            ->update([
                'status' => TaxiRideCounter::STATUS_CANCELLED,
                'responded_at' => now(),
            ]);

        $counter = TaxiRideCounter::query()->create([
            'ride_id' => $ride->id,
            'driver_id' => $driver->id,
            'amount' => $amount,
            'currency' => (string) $ride->currency,
            'status' => TaxiRideCounter::STATUS_PENDING,
            'expires_at' => now()->addSeconds(
                max(15, (int) config('atutu.taxi.negotiation.counter_ttl_seconds', 60)),
            ),
        ]);

        $ride->events()->create([
            'actor_id' => $driverUser->id,
            'type' => 'counter_offer',
            'message' => 'Driver countered with '.Money::format($amount, $ride->currency).'.',
            'data' => ['counter_id' => $counter->id, 'amount' => $amount],
        ]);

        $this->notifyRider(
            $ride,
            'taxi.counter_offer',
            'Driver counter-offer',
            'A driver offers to take you for '.Money::format($amount, $ride->currency).'.',
            ['counter_id' => $counter->id, 'amount' => $amount, 'driver_id' => $driver->id],
        );

        return $counter;
    }

    public function acceptCounter(User $rider, TaxiRideCounter $counter): TaxiRide
    {
        $ride = DB::transaction(function () use ($rider, $counter): TaxiRide {
            /** @var TaxiRideCounter $lockedCounter */
            $lockedCounter = TaxiRideCounter::query()->lockForUpdate()->findOrFail($counter->id);

            /** @var TaxiRide $lockedRide */
            $lockedRide = TaxiRide::query()->lockForUpdate()->findOrFail($lockedCounter->ride_id);

            if ((int) $lockedRide->rider_id !== (int) $rider->id) {
                throw ValidationException::withMessages([
                    'counter' => ['This counter-offer is for another rider.'],
                ]);
            }

            if (! $lockedCounter->isPending()) {
                throw ValidationException::withMessages([
                    'counter' => ['This counter-offer is no longer available.'],
                ]);
            }

            if ($lockedCounter->isExpired()) {
                $lockedCounter->forceFill(['status' => TaxiRideCounter::STATUS_EXPIRED])->save();

                throw ValidationException::withMessages([
                    'counter' => ['This counter-offer has expired.'],
                ]);
            }

            if ($lockedRide->status !== TaxiRide::STATUS_SEARCHING || $lockedRide->driver_id !== null) {
                throw ValidationException::withMessages([
                    'counter' => ['This ride already has a driver.'],
                ]);
            }

            $driver = TaxiDriver::query()->with('user')->findOrFail($lockedCounter->driver_id);

            if (! $driver->isOnline()) {
                throw ValidationException::withMessages([
                    'counter' => ['The driver is offline now.'],
                ]);
            }

            $active = TaxiRide::query()
                ->where('driver_id', $driver->id)
                ->active()
                ->count();

            if ($active >= max(1, (int) config('atutu.taxi.max_active_rides_per_driver', 1))) {
                throw ValidationException::withMessages([
                    'counter' => ['The driver is busy with another ride.'],
                ]);
            }

            $lockedCounter->forceFill([
                'status' => TaxiRideCounter::STATUS_ACCEPTED,
                'responded_at' => now(),
            ])->save();

            TaxiRideCounter::query()
                ->where('ride_id', $lockedRide->id)
                ->where('id', '!=', $lockedCounter->id)
                ->where('status', TaxiRideCounter::STATUS_PENDING)
                ->update([
                    'status' => TaxiRideCounter::STATUS_CANCELLED,
                    'responded_at' => now(),
                ]);

            $this->closeOffers($lockedRide);

            $lockedRide->forceFill([
                'driver_id' => $driver->id,
                'status' => TaxiRide::STATUS_ASSIGNED,
                'assigned_at' => now(),
                'search_expires_at' => null,
                'agreed_fare' => (int) $lockedCounter->amount,
                'estimated_fare' => (int) $lockedCounter->amount,
                'fare_min' => (int) $lockedCounter->amount,
                'fare_max' => (int) $lockedCounter->amount,
            ])->save();

            $lockedRide->events()->create([
                'actor_id' => $rider->id,
                'type' => 'accepted',
                'message' => 'Rider accepted the driver counter-offer.',
                'data' => ['driver_id' => $driver->id, 'agreed_fare' => $lockedCounter->amount],
            ]);

            return $lockedRide;
        });

        $ride = $this->broadcastRide($ride);
        $driverUserId = (int) $ride->driver()->value('user_id');

        if ($driverUserId > 0) {
            $this->notifications->notify(
                $driverUserId,
                'taxi.counter_accepted',
                'Fare accepted',
                'The rider accepted your counter-offer of '
                    .Money::format((int) $ride->agreed_fare, $ride->currency).'.',
                [
                    'ride_id' => $ride->id,
                    'ride_code' => $ride->code,
                    'agreed_fare' => (int) $ride->agreed_fare,
                ],
            );
        }

        return $ride;
    }

    public function declineCounter(User $rider, TaxiRideCounter $counter): TaxiRideCounter
    {
        $ride = $counter->ride()->first();

        if ($ride === null || (int) $ride->rider_id !== (int) $rider->id) {
            throw ValidationException::withMessages([
                'counter' => ['This counter-offer is for another rider.'],
            ]);
        }

        if ($counter->isPending()) {
            $counter->forceFill([
                'status' => TaxiRideCounter::STATUS_DECLINED,
                'responded_at' => now(),
            ])->save();
        }

        return $counter;
    }

    /**
     * Drivers mark intermediate stops as arrived, completed or skipped.
     */
    public function updateStop(
        User $driverUser,
        TaxiRide $ride,
        TaxiRideStop $stop,
        string $status,
    ): TaxiRideStop {
        $this->assertDriverOwns($driverUser, $ride, [TaxiRide::STATUS_IN_PROGRESS]);

        if ((int) $stop->ride_id !== (int) $ride->id) {
            throw ValidationException::withMessages([
                'stop' => ['This stop belongs to another ride.'],
            ]);
        }

        if (! in_array($status, [
            TaxiRideStop::STATUS_ARRIVED,
            TaxiRideStop::STATUS_COMPLETED,
            TaxiRideStop::STATUS_SKIPPED,
        ], true)) {
            throw ValidationException::withMessages([
                'status' => ['Choose arrived, completed or skipped.'],
            ]);
        }

        $stop->forceFill([
            'status' => $status,
            'arrived_at' => $status === TaxiRideStop::STATUS_ARRIVED && $stop->arrived_at === null
                ? now()
                : $stop->arrived_at,
            'completed_at' => in_array($status, [
                TaxiRideStop::STATUS_COMPLETED,
                TaxiRideStop::STATUS_SKIPPED,
            ], true)
                ? now()
                : $stop->completed_at,
        ])->save();

        $ride->events()->create([
            'actor_id' => $driverUser->id,
            'type' => 'stop_'.$status,
            'message' => 'Stop '.$stop->sequence.' marked '.$status.'.',
            'latitude' => $stop->latitude,
            'longitude' => $stop->longitude,
            'data' => ['stop_id' => $stop->id, 'sequence' => $stop->sequence],
        ]);

        $this->notifyRider(
            $ride,
            'taxi.stop_'.$status,
            'Stop update',
            $status === TaxiRideStop::STATUS_SKIPPED
                ? 'Stop '.$stop->sequence.' was skipped.'
                : 'Stop '.$stop->sequence.' is '.$status.'.',
            ['stop_id' => $stop->id, 'stop_status' => $status],
        );

        return $stop->fresh();
    }

    /**
     * A tip is a separate wallet transfer from rider to driver and is never
     * part of the metered fare.
     */
    public function tip(User $rider, TaxiRide $ride, int $amount): TaxiRide
    {
        if ((int) $ride->rider_id !== (int) $rider->id) {
            throw ValidationException::withMessages([
                'ride' => ['You can only tip your own rides.'],
            ]);
        }

        if (! $ride->isCompleted()) {
            throw ValidationException::withMessages([
                'ride' => ['You can tip after the trip is completed.'],
            ]);
        }

        if ((int) $ride->tip_amount > 0) {
            throw ValidationException::withMessages([
                'amount' => ['You already tipped this driver for this ride.'],
            ]);
        }

        $maximum = max(0, (int) config('atutu.taxi.extras.max_tip', 100000));

        if ($amount <= 0 || $amount > $maximum) {
            throw ValidationException::withMessages([
                'amount' => ['Choose a tip between 1 and '.number_format($maximum).'.'],
            ]);
        }

        $driver = $ride->driver()->with('user')->first();

        if ($driver === null || $driver->user === null) {
            throw ValidationException::withMessages([
                'ride' => ['This ride has no driver to tip.'],
            ]);
        }

        $this->wallets->transferBetween(
            $rider,
            $driver->user,
            $amount,
            WalletTransaction::REASON_TAXI_TIP,
            WalletTransaction::REASON_TAXI_TIP,
            $ride,
            'Tip for ride '.$ride->code,
            'Tip received for ride '.$ride->code,
            ['ride_code' => $ride->code],
            ['ride_code' => $ride->code],
        );

        $ride->forceFill(['tip_amount' => $amount])->save();

        $ride->events()->create([
            'actor_id' => $rider->id,
            'type' => 'tipped',
            'message' => 'Rider tipped '.Money::format($amount, $ride->currency).'.',
            'data' => ['tip_amount' => $amount],
        ]);

        $this->notifications->notify(
            (int) $driver->user_id,
            'taxi.tip_received',
            'Tip received',
            'The rider tipped you '.Money::format($amount, $ride->currency).'.',
            ['ride_id' => $ride->id, 'ride_code' => $ride->code, 'tip_amount' => $amount],
        );

        return $ride->fresh(['rider', 'driver.user', 'driver.vehicleType', 'vehicleType']);
    }

    /**
     * The driver reports that the rider never showed up after the grace
     * period. The rider is charged the no-show fee and the driver is
     * compensated like a late cancellation.
     */
    public function noShow(User $driverUser, TaxiRide $ride): TaxiRide
    {
        $this->assertDriverOwns(
            $driverUser,
            $ride,
            [TaxiRide::STATUS_ASSIGNED, TaxiRide::STATUS_ARRIVED],
        );

        $grace = max(0, (int) config('atutu.taxi.no_show_grace_minutes', 5));
        $reference = $ride->assigned_at ?? $ride->created_at;

        if ($reference !== null && $reference->copy()->addMinutes($grace)->isFuture()) {
            throw ValidationException::withMessages([
                'ride' => ['Wait '.$grace.' minutes after accepting before reporting a no-show.'],
            ]);
        }

        $type = $ride->vehicleType()->firstOrFail();
        $fee = (int) $type->cancellation_fee;

        $ride = DB::transaction(function () use ($driverUser, $ride, $fee): TaxiRide {
            /** @var TaxiRide $locked */
            $locked = TaxiRide::query()->lockForUpdate()->findOrFail($ride->id);

            $held = (int) ($locked->metadata['wallet_held'] ?? 0);
            $rider = User::query()->findOrFail($locked->rider_id);

            if ($held > 0) {
                $refund = max(0, $held - $fee);

                if ($refund > 0) {
                    $this->wallets->credit(
                        $rider,
                        $refund,
                        WalletTransaction::REASON_TAXI_REFUND,
                        $locked,
                        'No-show — remaining fare refund',
                        ['ride_code' => $locked->code],
                    );
                }

                $this->payCancellation($locked, $fee);
            } elseif ($fee > 0) {
                $this->wallets->debit(
                    $rider,
                    $fee,
                    WalletTransaction::REASON_TAXI_CANCELLATION,
                    $locked,
                    'No-show fee',
                    ['ride_code' => $locked->code, 'kind' => 'no_show'],
                    allowNegative: true,
                );

                $this->payCancellation($locked, $fee);
            }

            $this->closeOffers($locked);

            $locked->forceFill([
                'status' => TaxiRide::STATUS_CANCELLED,
                'cancelled_at' => now(),
                'cancelled_by' => TaxiRide::CANCELLED_BY_DRIVER,
                'cancellation_reason' => 'Rider did not show up at the pickup point.',
                'cancellation_fee' => $fee,
                'metadata' => [
                    ...($locked->metadata ?? []),
                    'wallet_held' => 0,
                    'no_show' => true,
                    'wallet_refunded' => max(0, $held - $fee),
                ],
            ])->save();

            $locked->events()->create([
                'actor_id' => $driverUser->id,
                'type' => 'no_show',
                'message' => 'Driver reported that the rider did not show up.',
                'data' => ['fee' => $fee],
            ]);

            $this->promotions->releaseForRide($locked);

            return $locked;
        });

        $ride = $this->broadcastRide($ride);

        $this->notifyRider(
            $ride,
            'taxi.no_show',
            'Ride cancelled — no-show',
            'Your driver reported that nobody was at the pickup point. A no-show fee was applied.',
            ['fee' => $fee, 'cancelled_by' => 'driver'],
        );

        return $ride;
    }

    /**
     * A rider whose unanswered search outlived its window must not be blocked
     * from booking again, even when the scheduler never ran.
     */
    private function expireStaleSearches(User $user): void
    {
        TaxiRide::query()
            ->where('rider_id', $user->id)
            ->where('status', TaxiRide::STATUS_SEARCHING)
            ->where('search_expires_at', '<=', now())
            ->get()
            ->each(fn (TaxiRide $stale) => $this->dispatch->expireSearchIfDue($stale));
    }

    /**
     * @param  array<int, mixed>  $stops
     * @return list<array{latitude: float, longitude: float, address: string}>
     */
    private function normalizeStops(array $stops): array
    {
        $maximum = max(0, (int) config('atutu.taxi.stops.max', 3));
        $stops = array_slice(array_values($stops), 0, $maximum);

        return array_map(fn (array $stop) => [
            'latitude' => (float) ($stop['latitude'] ?? 0),
            'longitude' => (float) ($stop['longitude'] ?? 0),
            'address' => trim((string) ($stop['address'] ?? '')),
        ], $stops);
    }

    private function parseScheduledAt(mixed $value): ?Carbon
    {
        if ($value === null || $value === '') {
            return null;
        }

        $at = Carbon::parse($value instanceof \DateTimeInterface ? $value : (string) $value);
        $minLead = max(0, (int) config('atutu.taxi.scheduled.min_lead_minutes', 30));
        $maxDays = max(1, (int) config('atutu.taxi.scheduled.max_days', 7));

        if ($at->lt(now()->addMinutes($minLead))) {
            throw ValidationException::withMessages([
                'scheduled_at' => ['Schedule the ride at least '.$minLead.' minutes ahead.'],
            ]);
        }

        if ($at->gt(now()->addDays($maxDays))) {
            throw ValidationException::withMessages([
                'scheduled_at' => ['Rides can be scheduled up to '.$maxDays.' days ahead.'],
            ]);
        }

        return $at;
    }

    /**
     * @param  array<int, array{latitude: float, longitude: float}>  $stops
     */
    private function assertNegotiable(
        float $pickupLat,
        float $pickupLng,
        float $dropoffLat,
        float $dropoffLng,
        TaxiVehicleType $type,
        array $stops,
        int $amount,
    ): int {
        [$minimum, $maximum] = $this->negotiationBounds(
            $pickupLat,
            $pickupLng,
            $dropoffLat,
            $dropoffLng,
            $type,
            $stops,
        );

        if ($amount < $minimum || $amount > $maximum) {
            throw ValidationException::withMessages([
                'offered_fare' => [
                    'Offer between '.number_format($minimum).' and '.number_format($maximum).'.',
                ],
            ]);
        }

        return $amount;
    }

    /**
     * @param  array<int, array{latitude: float, longitude: float}>  $stops
     * @return array{0: int, 1: int}
     */
    private function negotiationBounds(
        float $pickupLat,
        float $pickupLng,
        float $dropoffLat,
        float $dropoffLng,
        TaxiVehicleType $type,
        array $stops,
    ): array {
        $metrics = $this->pricing->routeMetrics($pickupLat, $pickupLng, $dropoffLat, $dropoffLng, $stops);
        $reference = (int) $type->base_fare
            + (int) round($metrics['distance_km'] * (int) $type->per_km_fare)
            + $metrics['duration_minutes'] * (int) $type->per_minute_fare;

        $minimumRatio = max(0.1, (float) config('atutu.taxi.negotiation.min_ratio', 0.6));
        $maximumMultiplier = max(1.0, (float) config('atutu.taxi.negotiation.max_multiplier', 2.0));

        $minimum = max(1, (int) $this->pricing->roundUp((int) round($reference * $minimumRatio)));
        $maximum = max($minimum, (int) $this->pricing->roundUp((int) round($reference * $maximumMultiplier)));

        return [$minimum, $maximum];
    }

    /**
     * Anonymised nearby cars for the rider map.
     *
     * @return array<int, array<string, mixed>>
     */
    public function nearbyDrivers(
        float $lat,
        float $lng,
        ?int $vehicleTypeId = null,
        float $radiusKm = 5,
    ): array {
        [$minLat, $maxLat, $minLng, $maxLng] = $this->pricing->bounds($lat, $lng, $radiusKm);
        $freshness = max(1, (int) config('atutu.taxi.map.nearby_freshness_minutes', 2));

        $query = TaxiDriver::query()
            ->dispatchable()
            ->recentlyLocated($freshness)
            // A driver carrying a rider is not an available car on the map.
            ->whereDoesntHave('rides', fn ($query) => $query->whereIn('status', TaxiRide::ACTIVE_STATUSES))
            ->with('vehicleType')
            ->whereBetween('current_lat', [$minLat, $maxLat])
            ->whereBetween('current_lng', [$minLng, $maxLng])
            ->limit(100);

        if ($vehicleTypeId !== null) {
            $query->where('vehicle_type_id', $vehicleTypeId);
        }

        return $query->get()
            ->map(function (TaxiDriver $driver) use ($lat, $lng, $radiusKm): ?array {
                $distance = $this->pricing->distanceKm(
                    $lat,
                    $lng,
                    (float) $driver->current_lat,
                    (float) $driver->current_lng,
                );

                return $distance <= $radiusKm ? [
                    'id' => $driver->id,
                    'vehicle_type' => $driver->vehicleType?->code,
                    'latitude' => (float) $driver->current_lat,
                    'longitude' => (float) $driver->current_lng,
                    'heading' => $driver->heading,
                    'distance_km' => round($distance, 2),
                    'eta_minutes' => max(1, (int) ceil($distance / 25 * 60)),
                    'updated_at' => optional($driver->location_updated_at)->toIso8601String(),
                    'age_seconds' => $driver->location_updated_at === null
                        ? null
                        : max(0, now()->getTimestamp() - $driver->location_updated_at->getTimestamp()),
                ] : null;
            })
            ->filter()
            ->sortBy('distance_km')
            ->take(30)
            ->values()
            ->all();
    }

    public function acceptOffer(User $driverUser, TaxiRideOffer $offer): TaxiRide
    {
        $driver = $this->requireDispatchableDriver($driverUser);

        $ride = DB::transaction(function () use ($driver, $driverUser, $offer): TaxiRide {
            /** @var TaxiRideOffer $lockedOffer */
            $lockedOffer = TaxiRideOffer::query()->lockForUpdate()->findOrFail($offer->id);

            if ((int) $lockedOffer->driver_id !== (int) $driver->id) {
                throw ValidationException::withMessages([
                    'offer' => ['This offer belongs to another driver.'],
                ]);
            }

            if (! $lockedOffer->isPending()) {
                throw ValidationException::withMessages([
                    'offer' => ['This offer is no longer available.'],
                ]);
            }

            if ($lockedOffer->isExpired()) {
                $lockedOffer->forceFill([
                    'status' => TaxiRideOffer::STATUS_EXPIRED,
                ])->save();

                throw ValidationException::withMessages([
                    'offer' => ['This offer has expired.'],
                ]);
            }

            /** @var TaxiRide $lockedRide */
            $lockedRide = TaxiRide::query()->lockForUpdate()->findOrFail($lockedOffer->ride_id);

            if ($lockedRide->status !== TaxiRide::STATUS_SEARCHING || $lockedRide->driver_id !== null) {
                throw ValidationException::withMessages([
                    'offer' => ['Another driver has already accepted this ride.'],
                ]);
            }

            if (! $this->pricing->destinationMatches(
                $driver,
                (float) $lockedRide->dropoff_lat,
                (float) $lockedRide->dropoff_lng,
            )) {
                throw ValidationException::withMessages([
                    'offer' => ['This trip is outside your destination filter.'],
                ]);
            }

            $active = TaxiRide::query()
                ->where('driver_id', $driver->id)
                ->active()
                ->lockForUpdate()
                ->count();

            if ($active >= max(1, (int) config('atutu.taxi.max_active_rides_per_driver', 1))) {
                throw ValidationException::withMessages([
                    'offer' => ['Finish your current ride before accepting another.'],
                ]);
            }

            $lockedOffer->forceFill([
                'status' => TaxiRideOffer::STATUS_ACCEPTED,
                'responded_at' => now(),
            ])->save();

            TaxiRideOffer::query()
                ->where('ride_id', $lockedRide->id)
                ->where('id', '!=', $lockedOffer->id)
                ->where('status', TaxiRideOffer::STATUS_PENDING)
                ->update([
                    'status' => TaxiRideOffer::STATUS_CANCELLED,
                    'responded_at' => now(),
                ]);

            $lockedRide->forceFill([
                'driver_id' => $driver->id,
                'status' => TaxiRide::STATUS_ASSIGNED,
                'assigned_at' => now(),
                'search_expires_at' => null,
            ])->save();

            $lockedRide->events()->create([
                'actor_id' => $driverUser->id,
                'type' => 'accepted',
                'message' => 'Driver accepted the ride.',
                'data' => ['driver_id' => $driver->id],
            ]);

            return $lockedRide;
        });

        $ride = $this->broadcastRide($ride);

        $this->notifyRider(
            $ride,
            'taxi.ride_assigned',
            'Driver on the way',
            ($driver->user?->displayName() ?? 'Your driver').' accepted your ride and is on the way.',
            [
                'driver_id' => $driver->id,
                'vehicle' => trim(($driver->vehicle_color ?? '').' '.($driver->vehicle_model ?? '')),
                'plate_number' => $driver->plate_number,
            ],
        );

        return $ride;
    }

    /**
     * Accept buffered GPS breadcrumbs while the trip is running.
     *
     * @param  array<int, array<string, mixed>>  $points
     * @return array{accepted: int, ignored: int, ride: TaxiRide}
     */
    public function recordTrackPoints(User $driverUser, TaxiRide $ride, array $points): array
    {
        $driver = $this->assertDriverOwns($driverUser, $ride, [TaxiRide::STATUS_IN_PROGRESS]);
        $result = $this->meter->recordMany($ride, $driver, $points);

        if ($result['accepted'] > 0) {
            $latest = $this->latestPoint($points);

            if ($latest !== null) {
                $this->tripAlerts->observeRide($ride, $latest[0], $latest[1]);
            }
        }

        return [
            ...$result,
            'ride' => $ride->fresh(['rider', 'driver.user', 'driver.vehicleType', 'vehicleType']),
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $points
     * @return array{0: float, 1: float}|null
     */
    private function latestPoint(array $points): ?array
    {
        foreach (array_reverse($points) as $point) {
            $lat = $point['latitude'] ?? $point['lat'] ?? null;
            $lng = $point['longitude'] ?? $point['lng'] ?? null;

            if ($lat !== null && $lng !== null) {
                return [(float) $lat, (float) $lng];
            }
        }

        return null;
    }

    public function declineOffer(User $driverUser, TaxiRideOffer $offer): TaxiRideOffer
    {
        $driver = $driverUser->taxiDriver()->first();

        if ($driver === null || (int) $offer->driver_id !== (int) $driver->id) {
            throw ValidationException::withMessages([
                'offer' => ['This offer belongs to another driver.'],
            ]);
        }

        if ($offer->isPending() && ! $offer->isExpired()) {
            $offer->forceFill([
                'status' => TaxiRideOffer::STATUS_DECLINED,
                'responded_at' => now(),
            ])->save();
        }

        return $offer;
    }

    private function requireDispatchableDriver(User $user): TaxiDriver
    {
        $driver = $user->taxiDriver()->with('vehicleType')->first();

        if ($driver === null || ! $driver->isApproved()) {
            throw ValidationException::withMessages([
                'driver' => ['Only approved drivers can accept rides.'],
            ]);
        }

        if (! $driver->online) {
            throw ValidationException::withMessages([
                'driver' => ['Go online before accepting rides.'],
            ]);
        }

        if ($driver->vehicleType !== null && ! $driver->vehicleType->is_active) {
            throw ValidationException::withMessages([
                'driver' => ['Your vehicle type is currently unavailable.'],
            ]);
        }

        return $driver;
    }

    private function assertDriverOwns(User $driverUser, TaxiRide $ride, array $allowed): TaxiDriver
    {
        $driver = $driverUser->taxiDriver()->first();

        if ($driver === null || (int) $ride->driver_id !== (int) $driver->id) {
            throw ValidationException::withMessages([
                'ride' => ['This ride is not assigned to you.'],
            ]);
        }

        if (! in_array($ride->status, $allowed, true)) {
            throw ValidationException::withMessages([
                'ride' => ['The ride is not in a state for this action.'],
            ]);
        }

        return $driver;
    }

    private function broadcastRide(TaxiRide $ride): TaxiRide
    {
        $ride = $ride->fresh(['rider', 'driver.user', 'driver.vehicleType', 'vehicleType']);

        $this->broadcastSafely(new TaxiRideUpdated($ride));

        return $ride;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function notifyRider(TaxiRide $ride, string $type, string $title, string $body, array $data = []): void
    {
        $this->notifications->notify(
            (int) $ride->rider_id,
            $type,
            $title,
            $body,
            [
                'ride_id' => $ride->id,
                'ride_code' => $ride->code,
                'status' => $ride->status,
                ...$data,
            ],
        );
    }

    private function closeOffers(TaxiRide $ride): void
    {
        TaxiRideOffer::query()
            ->where('ride_id', $ride->id)
            ->where('status', TaxiRideOffer::STATUS_PENDING)
            ->update([
                'status' => TaxiRideOffer::STATUS_CANCELLED,
                'responded_at' => now(),
            ]);
    }

    private function cancellationFee(TaxiRide $ride, TaxiVehicleType $type): int
    {
        if ($ride->driver_id === null) {
            return 0;
        }

        if (! in_array($ride->status, [TaxiRide::STATUS_ASSIGNED, TaxiRide::STATUS_ARRIVED], true)) {
            return 0;
        }

        $grace = max(0, (int) config('atutu.taxi.cancellation_grace_seconds', 120));

        if ($ride->assigned_at !== null && $ride->assigned_at->copy()->addSeconds($grace)->isFuture()) {
            return 0;
        }

        return (int) $type->cancellation_fee;
    }

    private function payCancellation(TaxiRide $ride, int $fee): void
    {
        if ($fee <= 0) {
            return;
        }

        $driver = $ride->driver()->with('user')->first();

        if ($driver === null || $driver->user === null) {
            $this->wallets->recordTaxiFee($fee, $ride, 'Ride cancellation fee');

            return;
        }

        $shareBps = max(0, min(10000, (int) config('atutu.taxi.cancellation_driver_share_bps', 7000)));
        $driverShare = (int) round($fee * $shareBps / 10000);

        if ($driverShare > 0) {
            $this->wallets->credit(
                $driver->user,
                $driverShare,
                WalletTransaction::REASON_TAXI_COMPENSATION,
                $ride,
                'Cancellation compensation',
                ['ride_code' => $ride->code],
            );
        }

        $this->wallets->recordTaxiFee($fee - $driverShare, $ride, 'Ride cancellation fee');
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function settleWalletFare(
        TaxiRide $ride,
        int $final,
        int $held,
        TaxiDriver $driver,
        int $driverShare,
        int $platformFee,
    ): void {
        $rider = User::query()->findOrFail($ride->rider_id);
        $difference = $final - $held;

        if ($difference > 0) {
            $this->wallets->debit(
                $rider,
                $difference,
                WalletTransaction::REASON_TAXI_FARE,
                $ride,
                'Ride fare balance',
                ['ride_code' => $ride->code, 'kind' => 'balance'],
                allowNegative: true,
            );
        } elseif ($difference < 0) {
            $this->wallets->credit(
                $rider,
                abs($difference),
                WalletTransaction::REASON_TAXI_REFUND,
                $ride,
                'Ride fare adjustment',
                ['ride_code' => $ride->code],
            );
        }

        $driverUser = $driver->user ?? User::query()->findOrFail($driver->user_id);

        if ($driverShare > 0) {
            $this->wallets->credit(
                $driverUser,
                $driverShare,
                WalletTransaction::REASON_TAXI_EARNING,
                $ride,
                'Ride earnings '.$ride->code,
                ['ride_code' => $ride->code],
            );
        }

        $this->wallets->recordTaxiFee($platformFee, $ride, 'Ride commission '.$ride->code);
    }

    private function settleCashCommission(User $driverUser, TaxiRide $ride, int $platformFee): void
    {
        if ($platformFee <= 0) {
            return;
        }

        $this->wallets->debit(
            $driverUser,
            $platformFee,
            WalletTransaction::REASON_TAXI_COMMISSION,
            $ride,
            'Cash ride commission '.$ride->code,
            ['ride_code' => $ride->code],
            allowNegative: true,
        );
    }

    /**
     * @return list<string>
     */
    private function normalizePreferences(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $allowed = array_keys((array) config('atutu.taxi.preferences', []));
        $values = array_values(array_unique(array_map(
            fn ($value) => is_string($value) ? strtolower(trim($value)) : '',
            $raw,
        )));

        return array_values(array_intersect($allowed, array_filter($values)));
    }

    private function pickupPin(): string
    {
        $length = max(4, min(6, (int) config('atutu.taxi.pickup_pin.length', 4)));

        return str_pad(
            (string) random_int(0, (10 ** $length) - 1),
            $length,
            '0',
            STR_PAD_LEFT,
        );
    }

    private function rideCode(): string
    {
        do {
            $code = 'TX'.now()->format('ymd').strtoupper(Str::random(5));
        } while (TaxiRide::query()->where('code', $code)->exists());

        return $code;
    }
}
