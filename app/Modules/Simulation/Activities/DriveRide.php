<?php

namespace App\Modules\Simulation\Activities;

use App\Modules\Simulation\Activities\Concerns\Townsquare;
use App\Modules\Simulation\Models\SimAction;
use App\Modules\Simulation\Models\SimCitizen;
use App\Modules\Simulation\Support\ActivityOutcome;
use App\Modules\Simulation\Support\Needs;
use App\Modules\Simulation\Support\PersonaCatalog;
use App\Modules\Simulation\Support\SimContext;
use App\Modules\Taxi\Models\TaxiDriver;
use App\Modules\Taxi\Models\TaxiQuote;
use App\Modules\Taxi\Models\TaxiRide;
use App\Modules\Taxi\Services\TaxiDriverService;
use App\Modules\Taxi\Services\TaxiRideService;

/**
 * A taxi driver picks a neighbour up and runs one trip end to end: quote, book,
 * accept the dispatch offer, arrive, start the meter, complete and get paid.
 *
 * The fare itself moves inside the ride service — rider debited, driver credited
 * through the real wallet ledger — so this activity never reports an amount of
 * its own; the journal only records the trip that produced it.
 */
class DriveRide extends SimActivity
{
    use Townsquare;

    public function __construct(
        private readonly TaxiDriverService $drivers,
        private readonly TaxiRideService $rides,
    ) {}

    public function key(): string
    {
        return 'work.taxi.drive';
    }

    public function title(): string
    {
        return 'drive a fare';
    }

    public function category(): string
    {
        return SimAction::CATEGORY_WORK;
    }

    public function module(): ?string
    {
        return 'taxi';
    }

    /**
     * @return list<string>
     */
    public function professions(): array
    {
        return ['ride hailing driver', 'chauffeur'];
    }

    public function earns(): bool
    {
        return true;
    }

    public function minutes(): int
    {
        return 45;
    }

    /**
     * @return array<string, float>
     */
    public function satisfies(): array
    {
        return [Needs::MONEY => 14, Needs::SOCIAL => 4];
    }

    /**
     * @return array<string, float>
     */
    public function traits(): array
    {
        return ['industrious' => .9, 'social' => .5];
    }

    public function hours(): array
    {
        return [[6, 22]];
    }

    public function estimateGain(SimCitizen $citizen, SimContext $ctx): int
    {
        return max(6000, intdiv((int) $citizen->personaValue('salary', 300000), 16));
    }

    public function blocked(SimCitizen $citizen, SimContext $ctx): ?string
    {
        if ($this->usedToday($citizen, $ctx) >= 2) {
            return 'Enough fares for one day.';
        }

        if ($this->friend($citizen, $ctx)?->user === null) {
            return 'No neighbour needs a lift.';
        }

        $driver = $this->driver($citizen);

        if ($driver === null || ! $driver->isApproved()) {
            return 'No approved taxi profile yet.';
        }

        return null;
    }

    public function perform(SimCitizen $citizen, SimContext $ctx): ActivityOutcome
    {
        $rider = $this->friend($citizen, $ctx);
        $driver = $this->driver($citizen);

        if ($rider?->user === null || $citizen->user === null || $driver === null) {
            return ActivityOutcome::skipped($this->title(), 'No ride to run.');
        }

        $run = $this->usedToday($citizen, $ctx);

        // Dispatch only offers to drivers whose app pinged a location recently,
        // and the simulated clock is not the wall clock, so every run pings home
        // before asking for offers.
        $this->drivers->updateLocation($citizen->user, [
            'latitude' => (float) $citizen->personaValue('home_lat', 16.80),
            'longitude' => (float) $citizen->personaValue('home_lng', 96.15),
        ]);

        if (! $driver->isOnline()) {
            $this->drivers->setOnline($citizen->user, true);
        }

        $pickupArea = (string) $citizen->personaValue('home_area', 'Yangon');
        $dropArea = (string) PersonaCatalog::HOME_AREAS[$ctx->rng->between('droparea:'.$run, 0, count(PersonaCatalog::HOME_AREAS) - 1)];
        [$dropLat, $dropLng] = PersonaCatalog::coordinatesFor($dropArea, $ctx->rng->drift('drop_lat:'.$run) * 0.01, $ctx->rng->drift('drop_lng:'.$run) * 0.01);

        $quote = $this->rides->quote($rider->user, [
            'vehicle_type_id' => (int) $driver->vehicle_type_id,
            'payment_method' => TaxiQuote::PAYMENT_WALLET,
            'pickup_address' => $pickupArea.', Yangon',
            'pickup_lat' => (float) $citizen->personaValue('home_lat', 16.80),
            'pickup_lng' => (float) $citizen->personaValue('home_lng', 96.15),
            'dropoff_address' => $dropArea.', Yangon',
            'dropoff_lat' => $dropLat,
            'dropoff_lng' => $dropLng,
            'has_luggage' => $ctx->rng->chance('luggage:'.$run, 0.3),
        ]);

        $ride = $this->rides->book($rider->user, $quote);

        $offer = $this->drivers->offers($citizen->user)->firstWhere('ride_id', $ride->id);

        if ($offer === null) {
            $this->rides->cancelByRider($rider->user, $ride, 'No driver came.');

            return ActivityOutcome::skipped($this->title(), 'Dispatch offered the ride to someone else.');
        }

        $ride = $this->rides->acceptOffer($citizen->user, $offer);
        $ride = $this->rides->arrive($citizen->user, $ride);
        // Rider and driver are both simulated here, so the rider simply tells
        // the driver the pickup PIN they see on their screen.
        $ride = $this->rides->start($citizen->user, $ride, (string) $ride->pickup_pin);
        $ride = $this->rides->complete($citizen->user, $ride);

        return ActivityOutcome::acted(
            title: 'drove '.$rider->user->displayName().' to '.$dropArea,
            entityType: TaxiRide::class,
            entityId: $ride->id,
            counterpartyUserId: $rider->user_id,
            durationMinutes: $this->minutes(),
            satisfied: $this->satisfies(),
            metadata: [
                'fare' => (int) $ride->final_fare,
                'driver_share' => (int) $ride->driver_earnings,
                'distance_km' => (float) $ride->actual_distance_km,
                'payment' => (string) $ride->payment_method,
                'code' => $ride->code,
            ],
        );
    }

    private function driver(SimCitizen $citizen): ?TaxiDriver
    {
        if ($citizen->user === null) {
            return null;
        }

        return TaxiDriver::query()->where('user_id', $citizen->user->id)->first();
    }
}
