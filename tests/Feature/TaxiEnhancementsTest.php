<?php

namespace Tests\Feature;

use App\Modules\Taxi\Models\TaxiDriver;
use App\Modules\Taxi\Models\TaxiFixedRoute;
use App\Modules\Taxi\Models\TaxiQuote;
use App\Modules\Taxi\Models\TaxiRide;
use App\Modules\Taxi\Models\TaxiRideCounter;
use App\Modules\Taxi\Models\TaxiRideOffer;
use App\Modules\Taxi\Models\TaxiRideStop;
use App\Modules\Taxi\Models\TaxiRideTrackPoint;
use App\Modules\Taxi\Models\TaxiVehicleType;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\Wallet;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use Database\Seeders\TaxiSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TaxiEnhancementsTest extends TestCase
{
    use RefreshDatabase;

    private const PICKUP = [
        'lat' => 16.8409,
        'lng' => 96.1735,
        'address' => 'Sule Pagoda, Yangon',
    ];

    private const DROPOFF = [
        'lat' => 16.8667,
        'lng' => 96.1950,
        'address' => 'Shwedagon Pagoda, Yangon',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(TaxiSeeder::class);
        $this->travelTo(Carbon::parse('2026-11-17 08:00:00'));
        config([
            'atutu.taxi.surge_enabled' => false,
            'atutu.taxi.auto_approve_drivers' => false,
            'atutu.taxi.weather_surcharge_bps' => 0,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function type(string $code = 'economy'): TaxiVehicleType
    {
        return TaxiVehicleType::query()->where('code', $code)->firstOrFail();
    }

    private function fund(User $user, int $amount): void
    {
        app(WalletService::class)->credit(
            $user,
            $amount,
            WalletTransaction::REASON_ADJUSTMENT,
            null,
            'Test funding',
        );
    }

    private function balance(User $user): int
    {
        return (int) Wallet::query()->where('user_id', $user->id)->value('balance');
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array{0: User, 1: TaxiDriver}
     */
    private function makeDriver(array $overrides = []): array
    {
        $user = User::factory()->create();

        $driver = TaxiDriver::query()->create([
            'user_id' => $user->id,
            'status' => TaxiDriver::STATUS_APPROVED,
            'online' => true,
            'vehicle_type_id' => $this->type()->id,
            'vehicle_make' => 'Toyota',
            'vehicle_model' => 'Prius',
            'vehicle_color' => 'White',
            'vehicle_year' => 2020,
            'plate_number' => 'YGN 1234',
            'license_number' => 'LIC-123456',
            'current_lat' => self::PICKUP['lat'] + 0.001,
            'current_lng' => self::PICKUP['lng'] + 0.001,
            'location_updated_at' => now(),
            'approved_at' => now(),
            ...$overrides,
        ]);

        return [$user, $driver];
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function requestQuote(User $rider, array $overrides = []): array
    {
        Sanctum::actingAs($rider);

        return $this->postJson('/api/taxi/quotes', [
            'vehicle_type_id' => $this->type()->id,
            'payment_method' => TaxiQuote::PAYMENT_CASH,
            'pickup_lat' => self::PICKUP['lat'],
            'pickup_lng' => self::PICKUP['lng'],
            'pickup_address' => self::PICKUP['address'],
            'dropoff_lat' => self::DROPOFF['lat'],
            'dropoff_lng' => self::DROPOFF['lng'],
            'dropoff_address' => self::DROPOFF['address'],
            ...$overrides,
        ])->assertCreated()->json('quote');
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function bookRide(User $rider, array $overrides = []): array
    {
        $quote = $this->requestQuote($rider, $overrides);

        return $this->postJson('/api/taxi/rides', ['quote_id' => $quote['id']])
            ->assertCreated()
            ->json('ride');
    }

    private function startTrip(User $driverUser, array $ride): void
    {
        Sanctum::actingAs($driverUser);
        $offer = $this->getJson('/api/taxi/driver/offers')->json('data.0');
        $this->postJson('/api/taxi/driver/offers/'.$offer['id'].'/accept')->assertOk();
        $this->postJson('/api/taxi/driver/rides/'.$ride['id'].'/arrive')->assertOk();
        $this->postJson('/api/taxi/driver/rides/'.$ride['id'].'/start', [
            'pin' => TaxiRide::query()->findOrFail($ride['id'])->pickup_pin,
        ])->assertOk();
    }

    public function test_fixed_fare_is_locked_and_reports_a_single_price(): void
    {
        $rider = User::factory()->create();
        [$driverUser] = $this->makeDriver();

        $quote = $this->requestQuote($rider, ['fare_mode' => TaxiVehicleType::MODE_FIXED]);

        $this->assertSame(TaxiVehicleType::MODE_FIXED, $quote['fare_mode']);
        $this->assertSame($quote['fare']['total'], $quote['fare_min']);
        $this->assertSame($quote['fare']['total'], $quote['fare_max']);

        $ride = $this->postJson('/api/taxi/rides', ['quote_id' => $quote['id']])
            ->assertCreated()
            ->assertJsonPath('ride.fare_mode', TaxiVehicleType::MODE_FIXED)
            ->assertJsonPath('ride.fare.range.min', $quote['fare']['total'])
            ->json('ride');

        $this->startTrip($driverUser, $ride);

        $completed = $this->postJson('/api/taxi/driver/rides/'.$ride['id'].'/complete')
            ->assertOk()
            ->assertJsonPath('ride.fare_basis', 'fixed')
            ->json('ride');

        $this->assertSame($quote['fare']['total'], $completed['fare']['final']);
    }

    public function test_metered_quotes_expose_a_fare_range(): void
    {
        $rider = User::factory()->create();

        $quote = $this->requestQuote($rider);

        $this->assertSame(TaxiVehicleType::MODE_METERED, $quote['fare_mode']);
        $this->assertLessThan($quote['fare']['total'], $quote['fare_min']);
        $this->assertGreaterThan($quote['fare']['total'], $quote['fare_max']);
    }

    public function test_kilometre_mode_bills_distance_only(): void
    {
        $rider = User::factory()->create();
        [$driverUser] = $this->makeDriver();

        $metered = $this->requestQuote($rider);
        $quote = $this->requestQuote($rider, ['fare_mode' => TaxiVehicleType::MODE_KILOMETRE]);

        $this->assertSame(TaxiVehicleType::MODE_KILOMETRE, $quote['fare_mode']);
        $this->assertSame(0, $quote['fare']['time']);
        $this->assertGreaterThan(0, $quote['fare']['distance']);
        $this->assertLessThan($metered['fare']['total'], $quote['fare']['total']);

        $ride = $this->postJson('/api/taxi/rides', ['quote_id' => $quote['id']])
            ->assertCreated()
            ->json('ride');

        $this->startTrip($driverUser, $ride);

        $start = TaxiRideTrackPoint::query()
            ->where('ride_id', $ride['id'])
            ->orderBy('sequence')
            ->firstOrFail();

        $points = [];
        for ($i = 1; $i <= 5; $i++) {
            $points[] = [
                'latitude' => round((float) $start->latitude + 0.009 * $i, 7),
                'longitude' => (float) $start->longitude,
                'accuracy' => 8,
            ];
        }

        $this->postJson('/api/taxi/driver/rides/'.$ride['id'].'/ping', ['points' => $points])
            ->assertOk();

        $completed = $this->postJson('/api/taxi/driver/rides/'.$ride['id'].'/complete')
            ->assertOk()
            ->assertJsonPath('ride.fare_basis', 'kilometre')
            ->json('ride');

        $this->assertSame(0, $completed['meter']['fare']['time']);
        $this->assertGreaterThan(0, $completed['meter']['fare']['distance']);
        $this->assertSame($completed['meter']['fare']['total'], $completed['fare']['final']);
    }

    public function test_route_mode_uses_the_seeded_flat_fare(): void
    {
        $rider = User::factory()->create();
        [$driverUser] = $this->makeDriver();

        $route = TaxiFixedRoute::query()->where('code', 'YGN-SULE-SHWEDAGON')->firstOrFail();

        $quote = $this->requestQuote($rider, [
            'fare_mode' => TaxiVehicleType::MODE_ROUTE,
            'pickup_lat' => (float) $route->pickup_lat,
            'pickup_lng' => (float) $route->pickup_lng,
            'pickup_address' => (string) $route->pickup_address,
        ]);

        $this->assertSame(TaxiVehicleType::MODE_ROUTE, $quote['fare_mode']);
        $this->assertSame($route->code, $quote['fixed_route']['code']);
        $this->assertSame((int) $route->fare, $quote['fare']['total']);
        $this->assertSame($quote['fare']['total'], $quote['fare_min']);

        $ride = $this->postJson('/api/taxi/rides', ['quote_id' => $quote['id']])
            ->assertCreated()
            ->json('ride');

        $this->startTrip($driverUser, $ride);

        $this->postJson('/api/taxi/driver/rides/'.$ride['id'].'/complete')
            ->assertOk()
            ->assertJsonPath('ride.fare_basis', 'route')
            ->assertJsonPath('ride.fare.final', (int) $route->fare);
    }

    public function test_route_mode_requires_a_covering_fixed_route(): void
    {
        $rider = User::factory()->create();

        Sanctum::actingAs($rider);
        $this->postJson('/api/taxi/quotes', [
            'vehicle_type_id' => $this->type()->id,
            'payment_method' => TaxiQuote::PAYMENT_CASH,
            'fare_mode' => TaxiVehicleType::MODE_ROUTE,
            'pickup_lat' => 16.5,
            'pickup_lng' => 96.5,
            'pickup_address' => 'Nowhere',
            'dropoff_lat' => 16.6,
            'dropoff_lng' => 96.6,
            'dropoff_address' => 'Nowhere else',
        ])->assertStatus(422)->assertJsonValidationErrors('fare_mode');
    }

    public function test_negotiated_fare_can_be_countered_and_accepted(): void
    {
        $rider = User::factory()->create();
        [$driverUser, $driver] = $this->makeDriver();

        $quote = $this->requestQuote($rider, [
            'fare_mode' => TaxiVehicleType::MODE_NEGOTIATED,
            'offered_fare' => 5000,
        ]);

        $this->assertSame(TaxiVehicleType::MODE_NEGOTIATED, $quote['fare_mode']);
        $this->assertSame(5000, $quote['offered_fare']);
        $this->assertSame(5000, $quote['fare']['total']);

        $ride = $this->postJson('/api/taxi/rides', ['quote_id' => $quote['id']])
            ->assertCreated()
            ->assertJsonPath('ride.status', TaxiRide::STATUS_SEARCHING)
            ->assertJsonPath('ride.fare.agreed', 5000)
            ->assertJsonPath('ride.can_negotiate', true)
            ->json('ride');

        Sanctum::actingAs($rider);
        $this->postJson('/api/taxi/rides/'.$ride['id'].'/offer', ['offered_fare' => 5200])
            ->assertOk()
            ->assertJsonPath('ride.fare.offered', 5200);

        Sanctum::actingAs($driverUser);
        $counter = $this->postJson('/api/taxi/driver/rides/'.$ride['id'].'/counter', ['amount' => 5500])
            ->assertCreated()
            ->assertJsonPath('counter.status', TaxiRideCounter::STATUS_PENDING)
            ->json('counter');

        $this->assertSame($driver->id, TaxiRideCounter::query()->findOrFail($counter['id'])->driver_id);

        Sanctum::actingAs($rider);
        $accepted = $this->postJson('/api/taxi/counters/'.$counter['id'].'/accept')
            ->assertOk()
            ->assertJsonPath('ride.status', TaxiRide::STATUS_ASSIGNED)
            ->assertJsonPath('ride.fare.agreed', 5500)
            ->json('ride');

        $this->assertSame($driver->id, $accepted['driver']['id']);

        Sanctum::actingAs($driverUser);
        $this->postJson('/api/taxi/driver/rides/'.$ride['id'].'/arrive')->assertOk();
        $this->postJson('/api/taxi/driver/rides/'.$ride['id'].'/start', [
            'pin' => TaxiRide::query()->findOrFail($ride['id'])->pickup_pin,
        ])->assertOk();
        $this->postJson('/api/taxi/driver/rides/'.$ride['id'].'/complete')
            ->assertOk()
            ->assertJsonPath('ride.fare_basis', 'negotiated')
            ->assertJsonPath('ride.fare.final', 5500);
    }

    public function test_negotiated_offer_outside_bounds_is_rejected(): void
    {
        $rider = User::factory()->create();

        Sanctum::actingAs($rider);
        $this->postJson('/api/taxi/quotes', [
            'vehicle_type_id' => $this->type()->id,
            'payment_method' => TaxiQuote::PAYMENT_CASH,
            'fare_mode' => TaxiVehicleType::MODE_NEGOTIATED,
            'offered_fare' => 1,
            'pickup_lat' => self::PICKUP['lat'],
            'pickup_lng' => self::PICKUP['lng'],
            'pickup_address' => self::PICKUP['address'],
            'dropoff_lat' => self::DROPOFF['lat'],
            'dropoff_lng' => self::DROPOFF['lng'],
            'dropoff_address' => self::DROPOFF['address'],
        ])->assertStatus(422)->assertJsonValidationErrors('offered_fare');
    }

    public function test_scheduled_ride_waits_then_activates_and_holds_the_wallet(): void
    {
        $rider = User::factory()->create();
        $this->fund($rider, 100000);

        $ride = $this->bookRide($rider, [
            'payment_method' => TaxiQuote::PAYMENT_WALLET,
            'scheduled_at' => now()->addMinutes(40)->toIso8601String(),
        ]);

        $this->assertSame(TaxiRide::STATUS_SCHEDULED, $ride['status']);
        $this->assertNotNull($ride['timeline']['scheduled_dispatch_at']);
        $this->assertTrue($ride['can_cancel']);
        $this->assertSame(100000, $this->balance($rider));
        $this->assertSame(0, TaxiRideOffer::query()->where('ride_id', $ride['id'])->count());

        $this->travel(31)->minutes();
        $this->artisan('taxi:sweep')->assertSuccessful();

        $fresh = TaxiRide::query()->findOrFail($ride['id']);
        $this->assertSame(TaxiRide::STATUS_SEARCHING, $fresh->status);
        $this->assertSame(100000 - (int) $fresh->estimated_fare, $this->balance($rider));

        $this->assertDatabaseHas('wallet_transactions', [
            'user_id' => $rider->id,
            'reason' => WalletTransaction::REASON_TAXI_FARE,
            'amount' => (int) $fresh->estimated_fare,
        ]);
    }

    public function test_scheduled_ride_is_cancelled_when_the_wallet_is_short(): void
    {
        $rider = User::factory()->create();
        $this->fund($rider, 1000);

        $ride = $this->bookRide($rider, [
            'payment_method' => TaxiQuote::PAYMENT_WALLET,
            'scheduled_at' => now()->addMinutes(40)->toIso8601String(),
        ]);

        $this->assertSame(TaxiRide::STATUS_SCHEDULED, $ride['status']);

        $this->travel(31)->minutes();
        $this->artisan('taxi:sweep')->assertSuccessful();

        $fresh = TaxiRide::query()->findOrFail($ride['id']);
        $this->assertSame(TaxiRide::STATUS_CANCELLED, $fresh->status);
        $this->assertSame(TaxiRide::CANCELLED_BY_SYSTEM, $fresh->cancelled_by);
        $this->assertSame(1000, $this->balance($rider));
    }

    public function test_multi_stop_rides_price_and_track_each_leg(): void
    {
        $rider = User::factory()->create();
        [$driverUser] = $this->makeDriver();

        $direct = $this->requestQuote($rider);
        $quote = $this->requestQuote($rider, [
            'stops' => [[
                'latitude' => 16.8500,
                'longitude' => 96.1900,
                'address' => 'Bogyoke Aung San Market',
            ]],
        ]);

        $this->assertCount(1, $quote['stops']);
        $this->assertSame('Bogyoke Aung San Market', $quote['stops'][0]['address']);
        $this->assertGreaterThan($direct['distance_km'], $quote['distance_km']);

        $ride = $this->postJson('/api/taxi/rides', ['quote_id' => $quote['id']])
            ->assertCreated()
            ->assertJsonCount(1, 'ride.stops')
            ->json('ride');

        $this->startTrip($driverUser, $ride);

        $stopId = $ride['stops'][0]['id'];

        $this->postJson('/api/taxi/driver/rides/'.$ride['id'].'/stops/'.$stopId, ['status' => 'arrived'])
            ->assertOk()
            ->assertJsonPath('stop.status', TaxiRideStop::STATUS_ARRIVED);

        $this->postJson('/api/taxi/driver/rides/'.$ride['id'].'/stops/'.$stopId, ['status' => 'completed'])
            ->assertOk()
            ->assertJsonPath('stop.status', TaxiRideStop::STATUS_COMPLETED);

        $this->assertNotNull(TaxiRideStop::query()->findOrFail($stopId)->completed_at);
    }

    public function test_mobile_money_rides_require_and_store_a_payment_reference(): void
    {
        config(['atutu.taxi.require_payment_reference' => true]);

        $rider = User::factory()->create();
        [$driverUser] = $this->makeDriver();

        $ride = $this->bookRide($rider, ['payment_method' => TaxiQuote::PAYMENT_KPAY]);

        $this->startTrip($driverUser, $ride);

        $this->postJson('/api/taxi/driver/rides/'.$ride['id'].'/complete')
            ->assertStatus(422)
            ->assertJsonValidationErrors('payment_reference');

        $completed = $this->postJson('/api/taxi/driver/rides/'.$ride['id'].'/complete', [
            'payment_reference' => 'KPZ-778812',
        ])->assertOk()
            ->assertJsonPath('ride.payment.method', TaxiQuote::PAYMENT_KPAY)
            ->assertJsonPath('ride.payment.reference', 'KPZ-778812')
            ->json('ride');

        $this->assertNotNull($completed['payment']['confirmed_at']);
        $this->assertSame(-(int) $completed['fare']['platform_fee'], $this->balance($driverUser));

        $this->assertDatabaseHas('wallet_transactions', [
            'user_id' => $driverUser->id,
            'reason' => WalletTransaction::REASON_TAXI_COMMISSION,
            'amount' => (int) $completed['fare']['platform_fee'],
        ]);
    }

    public function test_completion_adds_luggage_toll_and_parking_extras(): void
    {
        $rider = User::factory()->create();
        $this->fund($rider, 100000);
        [$driverUser] = $this->makeDriver();

        $ride = $this->bookRide($rider, [
            'payment_method' => TaxiQuote::PAYMENT_WALLET,
            'has_luggage' => true,
        ]);

        $this->assertSame($this->type()->luggage_fee, $ride['fare']['luggage_fee']);

        $this->startTrip($driverUser, $ride);

        $completed = $this->postJson('/api/taxi/driver/rides/'.$ride['id'].'/complete', [
            'toll_fee' => 1200,
            'parking_fee' => 800,
        ])->assertOk()
            ->assertJsonPath('ride.fare.toll_fee', 1200)
            ->assertJsonPath('ride.fare.parking_fee', 800)
            ->assertJsonPath('ride.fare.luggage_fee', $this->type()->luggage_fee)
            ->json('ride');

        $expected = (int) $ride['fare']['estimated'] + 2000;

        $this->assertSame($expected, $completed['fare']['final']);
        $this->assertSame(
            (int) $this->type()->luggage_fee + 2000,
            $completed['fare']['surcharge_total'],
        );
        $this->assertSame(100000 - $expected, $this->balance($rider));
    }

    public function test_rider_can_tip_the_driver_once_after_the_trip(): void
    {
        $rider = User::factory()->create();
        $this->fund($rider, 100000);
        [$driverUser] = $this->makeDriver();

        $ride = $this->bookRide($rider, ['payment_method' => TaxiQuote::PAYMENT_WALLET]);
        $this->startTrip($driverUser, $ride);

        $completed = $this->postJson('/api/taxi/driver/rides/'.$ride['id'].'/complete')
            ->assertOk()
            ->json('ride');

        $earnings = $this->balance($driverUser);
        $this->assertSame((int) $completed['fare']['driver_earnings'], $earnings);

        Sanctum::actingAs($rider);
        $tipped = $this->postJson('/api/taxi/rides/'.$ride['id'].'/tip', ['amount' => 2000])
            ->assertOk()
            ->assertJsonPath('ride.fare.tip', 2000)
            ->assertJsonPath('ride.can_tip', false)
            ->json('ride');

        $this->assertSame(2000, (int) $tipped['fare']['tip']);
        $this->assertSame($earnings + 2000, $this->balance($driverUser));
        $this->assertSame(100000 - (int) $completed['fare']['final'] - 2000, $this->balance($rider));

        $this->assertDatabaseHas('wallet_transactions', [
            'user_id' => $driverUser->id,
            'reason' => WalletTransaction::REASON_TAXI_TIP,
            'amount' => 2000,
        ]);

        $this->postJson('/api/taxi/rides/'.$ride['id'].'/tip', ['amount' => 1000])
            ->assertStatus(422)
            ->assertJsonValidationErrors('amount');
    }

    public function test_driver_no_show_charges_the_fee_and_compensates_the_driver(): void
    {
        $rider = User::factory()->create();
        $this->fund($rider, 100000);
        [$driverUser] = $this->makeDriver();

        $ride = $this->bookRide($rider, ['payment_method' => TaxiQuote::PAYMENT_WALLET]);

        Sanctum::actingAs($driverUser);
        $offer = $this->getJson('/api/taxi/driver/offers')->json('data.0');
        $this->postJson('/api/taxi/driver/offers/'.$offer['id'].'/accept')->assertOk();

        $this->travel(6)->minutes();

        $cancelled = $this->postJson('/api/taxi/driver/rides/'.$ride['id'].'/no-show')
            ->assertOk()
            ->assertJsonPath('ride.status', TaxiRide::STATUS_CANCELLED)
            ->json('ride');

        $fee = (int) $this->type()->cancellation_fee;
        $held = (int) $ride['fare']['estimated'];

        $this->assertSame($fee, (int) $cancelled['fare']['cancellation']);
        $this->assertSame('Rider did not show up at the pickup point.', $cancelled['cancellation_reason']);
        $this->assertSame(100000 - $fee, $this->balance($rider));
        $this->assertSame((int) round($fee * 0.7), $this->balance($driverUser));
    }

    public function test_destination_filter_hides_rides_that_end_far_away(): void
    {
        $rider = User::factory()->create();
        [$filteredUser, $filteredDriver] = $this->makeDriver();
        [$openUser] = $this->makeDriver(['plate_number' => 'YGN 5678']);

        Sanctum::actingAs($filteredUser);
        $this->postJson('/api/taxi/driver/destination', [
            'latitude' => 16.9073,
            'longitude' => 96.1332,
            'address' => 'Yangon International Airport',
        ])->assertOk()
            ->assertJsonPath('driver.destination.address', 'Yangon International Airport');

        $this->assertTrue($filteredDriver->fresh()->hasActiveDestination());

        $ride = $this->bookRide($rider, [
            'fare_mode' => TaxiVehicleType::MODE_NEGOTIATED,
            'offered_fare' => 5000,
        ]);

        Sanctum::actingAs($filteredUser);
        $this->getJson('/api/taxi/driver/offers')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        Sanctum::actingAs($openUser);
        $offers = $this->getJson('/api/taxi/driver/offers')
            ->assertOk()
            ->json('data');

        $this->assertCount(1, $offers);
        $this->assertSame($ride['id'], $offers[0]['ride']['id']);

        Sanctum::actingAs($filteredUser);
        $this->postJson('/api/taxi/driver/rides/'.$ride['id'].'/counter', ['amount' => 5000])
            ->assertStatus(422);

        $this->deleteJson('/api/taxi/driver/destination')
            ->assertOk()
            ->assertJsonPath('driver.destination', null);
    }
}
