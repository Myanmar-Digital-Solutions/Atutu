<?php

namespace App\Modules\Taxi\Services;

use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Shared\Http\Concerns\BroadcastsSafely;
use App\Modules\Taxi\Events\TaxiRideOfferCreated;
use App\Modules\Taxi\Events\TaxiRideUpdated;
use App\Modules\Taxi\Models\TaxiDriver;
use App\Modules\Taxi\Models\TaxiQuote;
use App\Modules\Taxi\Models\TaxiRide;
use App\Modules\Taxi\Models\TaxiRideCounter;
use App\Modules\Taxi\Models\TaxiRideOffer;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class TaxiDispatchService
{
    use BroadcastsSafely;

    public function __construct(
        private readonly TaxiPricingService $pricing,
        private readonly WalletService $wallets,
        private readonly NotificationService $notifications,
        private readonly TaxiPromotionService $promotions,
    ) {}

    /**
     * Offer an open ride to the closest available drivers. A driver is never
     * asked twice while their offer is live or already answered; an expired
     * offer is re-sent because the ride is still open.
     *
     * @return Collection<int, TaxiRideOffer>
     */
    public function dispatch(TaxiRide $ride): Collection
    {
        if ($ride->status !== TaxiRide::STATUS_SEARCHING || $ride->driver_id !== null) {
            return collect();
        }

        $radius = max(0.5, (float) config('atutu.taxi.offer_radius_km', 8));
        [$minLat, $maxLat, $minLng, $maxLng] = $this->pricing->bounds(
            (float) $ride->pickup_lat,
            (float) $ride->pickup_lng,
            $radius,
        );

        $alreadyOffered = TaxiRideOffer::query()
            ->where('ride_id', $ride->id)
            ->blocking()
            ->pluck('driver_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $candidates = TaxiDriver::query()
            ->dispatchable()
            ->recentlyLocated()
            ->where('vehicle_type_id', $ride->vehicle_type_id)
            ->whereBetween('current_lat', [$minLat, $maxLat])
            ->whereBetween('current_lng', [$minLng, $maxLng])
            ->limit(100)
            ->get()
            ->reject(fn (TaxiDriver $driver) => in_array($driver->id, $alreadyOffered, true))
            ->filter(fn (TaxiDriver $driver) => $this->pricing->destinationMatches(
                $driver,
                (float) $ride->dropoff_lat,
                (float) $ride->dropoff_lng,
            ))
            ->map(fn (TaxiDriver $driver) => [
                'driver' => $driver,
                'distance' => $this->pricing->distanceKm(
                    (float) $ride->pickup_lat,
                    (float) $ride->pickup_lng,
                    (float) $driver->current_lat,
                    (float) $driver->current_lng,
                ),
            ])
            ->filter(fn (array $row) => $row['distance'] <= $radius)
            ->sortBy('distance')
            ->take(max(1, (int) config('atutu.taxi.max_offers', 6)));

        $ttl = max(5, (int) config('atutu.taxi.offer_ttl_seconds', 25));
        $offers = collect();

        foreach ($candidates as $row) {
            /** @var TaxiDriver $driver */
            $driver = $row['driver'];

            $offer = $this->issueOffer($ride, $driver, (float) $row['distance'], $ttl);

            if ($offer === null) {
                continue;
            }

            $offers->push($offer);
            $this->broadcastSafely(new TaxiRideOfferCreated($offer));
        }

        if ($offers->isNotEmpty()) {
            $this->broadcastSafely(new TaxiRideUpdated($ride));
        }

        return $offers;
    }

    /**
     * Give an unassigned ride a fresh search window and try current drivers.
     */
    public function release(TaxiRide $ride): void
    {
        $ride->forceFill([
            'driver_id' => null,
            'status' => TaxiRide::STATUS_SEARCHING,
            'assigned_at' => null,
            'search_expires_at' => now()->addSeconds(
                max(30, (int) config('atutu.taxi.search_ttl_seconds', 120)),
            ),
        ])->save();

        TaxiRideOffer::query()
            ->where('ride_id', $ride->id)
            ->where('status', TaxiRideOffer::STATUS_PENDING)
            ->update(['status' => TaxiRideOffer::STATUS_CANCELLED]);

        $this->dispatch($ride->refresh());
    }

    /**
     * A driver who just came online (or moved) may not have been in range when
     * an open ride was first dispatched, so offer nearby searches directly.
     *
     * @return Collection<int, TaxiRideOffer>
     */
    public function offerOpenRidesToDriver(TaxiDriver $driver): Collection
    {
        if (
            ! $driver->isOnline()
            || ! $driver->hasLocation()
            || ! $driver->isRecentlyLocated()
            || $driver->activeRide()->exists()
        ) {
            return collect();
        }

        $radius = max(0.5, (float) config('atutu.taxi.offer_radius_km', 8));
        [$minLat, $maxLat, $minLng, $maxLng] = $this->pricing->bounds(
            (float) $driver->current_lat,
            (float) $driver->current_lng,
            $radius,
        );

        $rides = TaxiRide::query()
            ->where('status', TaxiRide::STATUS_SEARCHING)
            ->where('vehicle_type_id', $driver->vehicle_type_id)
            ->where('search_expires_at', '>', now())
            ->whereBetween('pickup_lat', [$minLat, $maxLat])
            ->whereBetween('pickup_lng', [$minLng, $maxLng])
            ->whereDoesntHave('offers', fn ($query) => $query
                ->where('driver_id', $driver->id)
                ->blocking())
            ->orderBy('id')
            ->limit(20)
            ->get()
            ->map(fn (TaxiRide $ride) => [
                'ride' => $ride,
                'distance' => $this->pricing->distanceKm(
                    (float) $driver->current_lat,
                    (float) $driver->current_lng,
                    (float) $ride->pickup_lat,
                    (float) $ride->pickup_lng,
                ),
            ])
            ->filter(fn (array $row) => $row['distance'] <= $radius)
            ->filter(fn (array $row) => $this->pricing->destinationMatches(
                $driver,
                (float) $row['ride']->dropoff_lat,
                (float) $row['ride']->dropoff_lng,
            ))
            ->sortBy('distance')
            ->take(3);

        $offers = collect();
        $ttl = max(5, (int) config('atutu.taxi.offer_ttl_seconds', 25));

        foreach ($rides as $row) {
            /** @var TaxiRide $ride */
            $ride = $row['ride'];

            $offer = $this->issueOffer($ride, $driver, (float) $row['distance'], $ttl);

            if ($offer === null) {
                continue;
            }

            $offers->push($offer);
            $this->broadcastSafely(new TaxiRideOfferCreated($offer));
        }

        return $offers;
    }

    /**
     * Create a new offer, or renew one the driver missed inside the response
     * window. Declined or otherwise answered offers stay closed; only an
     * expired offer is re-sent, so a still-searching ride keeps reaching
     * drivers while it is open.
     */
    private function issueOffer(TaxiRide $ride, TaxiDriver $driver, float $distanceKm, int $ttl): ?TaxiRideOffer
    {
        $attributes = [
            'status' => TaxiRideOffer::STATUS_PENDING,
            'distance_km' => round($distanceKm, 2),
            'eta_minutes' => max(1, (int) ceil($distanceKm / 25 * 60)),
            'expires_at' => now()->addSeconds($ttl),
        ];

        $offer = TaxiRideOffer::query()->firstOrCreate(
            ['ride_id' => $ride->id, 'driver_id' => $driver->id],
            $attributes,
        );

        if ($offer->wasRecentlyCreated) {
            return $offer;
        }

        if ($offer->status !== TaxiRideOffer::STATUS_EXPIRED) {
            return null;
        }

        $offer->forceFill([...$attributes, 'responded_at' => null])->save();

        return $offer;
    }

    /**
     * Cancel a search that outlived its window. The scheduler normally ends
     * these, but API polls also resolve them so a rider is never stuck on a
     * dead search when the scheduler is not running.
     */
    public function expireSearchIfDue(TaxiRide $ride): TaxiRide
    {
        if ($ride->status !== TaxiRide::STATUS_SEARCHING) {
            return $ride;
        }

        if ($ride->search_expires_at !== null && $ride->search_expires_at->isFuture()) {
            return $ride;
        }

        $this->cancelExpiredSearch($ride);

        return $ride->refresh();
    }

    public function expireOffers(): int
    {
        return TaxiRideOffer::query()
            ->where('status', TaxiRideOffer::STATUS_PENDING)
            ->where('expires_at', '<=', now())
            ->update(['status' => TaxiRideOffer::STATUS_EXPIRED]);
    }

    public function expireCounters(): int
    {
        return TaxiRideCounter::query()
            ->where('status', TaxiRideCounter::STATUS_PENDING)
            ->where('expires_at', '<=', now())
            ->update(['status' => TaxiRideCounter::STATUS_EXPIRED]);
    }

    /**
     * Scheduled rides become live searches shortly before pickup. The wallet
     * hold is taken here rather than at booking time.
     */
    public function activateScheduled(): int
    {
        $rides = TaxiRide::query()
            ->where('status', TaxiRide::STATUS_SCHEDULED)
            ->whereNotNull('scheduled_dispatch_at')
            ->where('scheduled_dispatch_at', '<=', now())
            ->limit(100)
            ->get();

        $activated = 0;

        foreach ($rides as $ride) {
            if ($this->activateScheduledRide($ride)) {
                $activated++;
            }
        }

        return $activated;
    }

    private function activateScheduledRide(TaxiRide $ride): bool
    {
        $rider = null;
        $cancelled = false;

        /** @var TaxiRide|null $result */
        $result = DB::transaction(function () use ($ride, &$rider, &$cancelled): ?TaxiRide {
            /** @var TaxiRide $locked */
            $locked = TaxiRide::query()->lockForUpdate()->find($ride->id);

            if ($locked === null || $locked->status !== TaxiRide::STATUS_SCHEDULED) {
                return null;
            }

            $rider = $locked->rider()->first();
            $held = 0;

            if ($locked->payment_method === TaxiQuote::PAYMENT_WALLET) {
                $balance = $rider === null ? 0 : (int) $this->wallets->summary($rider)['balance'];

                if ($balance < (int) $locked->estimated_fare) {
                    $cancelled = true;

                    $locked->forceFill([
                        'status' => TaxiRide::STATUS_CANCELLED,
                        'cancelled_at' => now(),
                        'cancelled_by' => TaxiRide::CANCELLED_BY_SYSTEM,
                        'cancellation_reason' => 'Scheduled ride cancelled — wallet balance too low.',
                    ])->save();

                    $locked->events()->create([
                        'type' => 'cancelled',
                        'message' => 'Scheduled ride cancelled because the wallet balance was too low.',
                    ]);

                    $this->promotions->releaseForRide($locked);

                    return $locked;
                }

                $held = (int) $locked->estimated_fare;

                $this->wallets->debit(
                    $rider,
                    $held,
                    WalletTransaction::REASON_TAXI_FARE,
                    $locked,
                    'Scheduled ride fare hold '.$locked->code,
                    ['ride_code' => $locked->code, 'kind' => 'hold'],
                );
            }

            $locked->forceFill([
                'status' => TaxiRide::STATUS_SEARCHING,
                'search_expires_at' => now()->addSeconds(
                    max(30, (int) config('atutu.taxi.search_ttl_seconds', 120)),
                ),
                'metadata' => [...($locked->metadata ?? []), 'wallet_held' => $held],
            ])->save();

            $locked->events()->create([
                'type' => 'scheduled_activated',
                'message' => 'Scheduled ride is now searching for a driver.',
                'data' => ['wallet_held' => $held],
            ]);

            return $locked;
        });

        if ($result === null) {
            return false;
        }

        $this->broadcastSafely(new TaxiRideUpdated($result));

        if ($cancelled) {
            if ($rider !== null) {
                $this->notifications->notify(
                    (int) $rider->id,
                    'taxi.scheduled_cancelled',
                    'Scheduled ride cancelled',
                    'Your scheduled ride '.$result->code
                        .' was cancelled because your wallet balance is too low.',
                    [
                        'ride_id' => $result->id,
                        'ride_code' => $result->code,
                        'status' => $result->status,
                    ],
                );
            }

            return false;
        }

        $this->dispatch($result->refresh());

        return true;
    }

    /**
     * Background sweep: expire stale offers, cancel unanswered searches and
     * take drivers offline when their location has gone stale.
     *
     * @return array{offers: int, rides: int, drivers: int, scheduled: int, counters: int}
     */
    public function sweep(): array
    {
        $scheduled = $this->activateScheduled();
        $counters = $this->expireCounters();
        $offers = $this->expireOffers();

        $searching = TaxiRide::query()
            ->where('status', TaxiRide::STATUS_SEARCHING)
            ->where('search_expires_at', '<=', now())
            ->limit(100)
            ->get();

        foreach ($searching as $ride) {
            $this->cancelExpiredSearch($ride);
        }

        $staleMinutes = max(1, (int) config('atutu.taxi.driver_location_ttl_minutes', 10));

        $drivers = TaxiDriver::query()
            ->where('online', true)
            ->where(function ($query) use ($staleMinutes) {
                $query->whereNull('location_updated_at')
                    ->orWhere('location_updated_at', '<=', now()->subMinutes($staleMinutes));
            })
            ->whereDoesntHave('rides', fn ($query) => $query->whereIn('status', TaxiRide::ACTIVE_STATUSES))
            ->update(['online' => false]);

        return [
            'offers' => $offers,
            'rides' => $searching->count(),
            'drivers' => $drivers,
            'scheduled' => $scheduled,
            'counters' => $counters,
        ];
    }

    /**
     * Release the rider's wallet hold when nobody accepted in time.
     */
    private function cancelExpiredSearch(TaxiRide $ride): void
    {
        DB::transaction(function () use ($ride): void {
            /** @var TaxiRide $locked */
            $locked = TaxiRide::query()->lockForUpdate()->find($ride->id);

            if ($locked === null || $locked->status !== TaxiRide::STATUS_SEARCHING) {
                return;
            }

            $held = (int) ($locked->metadata['wallet_held'] ?? 0);

            if ($held > 0 && $locked->payment_method === TaxiQuote::PAYMENT_WALLET) {
                $rider = $locked->rider()->first();

                if ($rider !== null) {
                    $this->wallets->credit(
                        $rider,
                        $held,
                        WalletTransaction::REASON_TAXI_REFUND,
                        $locked,
                        'No driver available — fare refund',
                        ['ride_code' => $locked->code],
                    );
                }
            }

            TaxiRideOffer::query()
                ->where('ride_id', $locked->id)
                ->where('status', TaxiRideOffer::STATUS_PENDING)
                ->update(['status' => TaxiRideOffer::STATUS_EXPIRED]);

            $locked->forceFill([
                'status' => TaxiRide::STATUS_CANCELLED,
                'cancelled_at' => now(),
                'cancelled_by' => TaxiRide::CANCELLED_BY_SYSTEM,
                'cancellation_reason' => 'No driver was available in time.',
                'metadata' => [...($locked->metadata ?? []), 'wallet_held' => 0],
            ])->save();

            $locked->events()->create([
                'type' => 'cancelled',
                'message' => 'No driver available before the search expired.',
                'data' => ['refunded' => $held],
            ]);

            $this->promotions->releaseForRide($locked);

            $this->broadcastSafely(new TaxiRideUpdated($locked));
        });
    }
}
