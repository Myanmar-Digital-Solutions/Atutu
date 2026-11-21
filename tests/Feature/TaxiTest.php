<?php

namespace Tests\Feature;

use App\Modules\Memberships\Models\LoyaltyAccount;
use App\Modules\Taxi\Models\TaxiDriver;
use App\Modules\Taxi\Models\TaxiQuote;
use App\Modules\Taxi\Models\TaxiRide;
use App\Modules\Taxi\Models\TaxiRideOffer;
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

class TaxiTest extends TestCase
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
    private function quotePayload(array $overrides = []): array
    {
        return [
            'vehicle_type_id' => $this->type()->id,
            'payment_method' => TaxiQuote::PAYMENT_CASH,
            'pickup_lat' => self::PICKUP['lat'],
            'pickup_lng' => self::PICKUP['lng'],
            'pickup_address' => self::PICKUP['address'],
            'dropoff_lat' => self::DROPOFF['lat'],
            'dropoff_lng' => self::DROPOFF['lng'],
            'dropoff_address' => self::DROPOFF['address'],
            ...$overrides,
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function requestQuote(User $rider, array $overrides = []): array
    {
        Sanctum::actingAs($rider);

        return $this->postJson('/api/taxi/quotes', $this->quotePayload($overrides))
            ->assertCreated()
            ->json('quote');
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

    public function test_quote_prices_kilometres_and_booking_holds_the_wallet_fare(): void
    {
        $rider = User::factory()->create();
        $this->fund($rider, 100000);

        $quote = $this->requestQuote($rider, ['payment_method' => TaxiQuote::PAYMENT_WALLET]);

        $this->assertGreaterThan(2, $quote['distance_km']);
        $this->assertGreaterThan(0, $quote['fare']['distance']);
        $this->assertSame(1.0, (float) $quote['surge_multiplier']);
        $this->assertSame(TaxiQuote::PAYMENT_WALLET, $quote['payment_method']);

        $ride = $this->postJson('/api/taxi/rides', ['quote_id' => $quote['id']])
            ->assertCreated()
            ->assertJsonPath('ride.status', TaxiRide::STATUS_SEARCHING)
            ->assertJsonPath('ride.pickup.address', self::PICKUP['address'])
            ->json('ride');

        $this->assertSame($quote['fare']['total'], $ride['fare']['estimated']);
        $this->assertSame(100000 - $quote['fare']['total'], $this->balance($rider));

        $this->assertDatabaseHas('wallet_transactions', [
            'user_id' => $rider->id,
            'reason' => WalletTransaction::REASON_TAXI_FARE,
            'amount' => $quote['fare']['total'],
            'type' => WalletTransaction::TYPE_DEBIT,
        ]);
    }

    public function test_the_quote_prices_the_same_trip_for_every_active_ride_type(): void
    {
        $rider = User::factory()->create();
        $this->type('premium')->forceFill(['is_active' => false])->save();

        Sanctum::actingAs($rider);
        $response = $this->postJson('/api/taxi/quotes', $this->quotePayload())->assertCreated();

        $comparison = collect($response->json('fare_comparison'));
        $activeIds = TaxiVehicleType::query()->active()->orderBy('sort_order')->orderBy('id')->pluck('id')->all();

        $this->assertSame($activeIds, $comparison->pluck('vehicle_type_id')->all());
        $this->assertSame(1, TaxiQuote::query()->count(), 'Comparing fares must not persist extra quotes.');

        $economy = $comparison->firstWhere('vehicle_type_id', $this->type()->id);
        $bike = $comparison->firstWhere('vehicle_type_id', $this->type('bike')->id);

        $this->assertSame($response->json('quote.fare.total'), $economy['total_fare']);
        $this->assertLessThan($economy['total_fare'], $bike['total_fare']);
    }

    public function test_driver_is_offered_accepts_and_completes_a_wallet_ride(): void
    {
        $rider = User::factory()->create();
        $this->fund($rider, 100000);
        [$driverUser, $driver] = $this->makeDriver();

        // Book before the driver comes online so the initial dispatch finds nobody.
        $driver->forceFill(['online' => false])->save();
        $ride = $this->bookRide($rider, ['payment_method' => TaxiQuote::PAYMENT_WALLET]);

        Sanctum::actingAs($driverUser);
        $this->postJson('/api/taxi/driver/status', ['online' => true])->assertOk();
        $this->postJson('/api/taxi/driver/location', [
            'latitude' => $driver->current_lat,
            'longitude' => $driver->current_lng,
        ])->assertOk();

        $offers = $this->getJson('/api/taxi/driver/offers')->assertOk()->json('data');
        $this->assertCount(1, $offers);
        $offer = $offers[0];
        $this->assertSame($ride['id'], $offer['ride']['id']);

        $this->postJson('/api/taxi/driver/offers/'.$offer['id'].'/accept')
            ->assertOk()
            ->assertJsonPath('ride.status', TaxiRide::STATUS_ASSIGNED)
            ->assertJsonPath('ride.driver.vehicle.plate_number', 'YGN 1234');

        $this->postJson('/api/taxi/driver/rides/'.$ride['id'].'/arrive')
            ->assertOk()
            ->assertJsonPath('ride.status', TaxiRide::STATUS_ARRIVED);

        $this->postJson('/api/taxi/driver/rides/'.$ride['id'].'/start', [
            'pin' => TaxiRide::query()->findOrFail($ride['id'])->pickup_pin,
        ])
            ->assertOk()
            ->assertJsonPath('ride.status', TaxiRide::STATUS_IN_PROGRESS);

        $completed = $this->postJson('/api/taxi/driver/rides/'.$ride['id'].'/complete')
            ->assertOk()
            ->assertJsonPath('ride.status', TaxiRide::STATUS_COMPLETED)
            ->json('ride');

        $final = $completed['fare']['final'];
        $fee = $completed['fare']['platform_fee'];
        $earnings = $completed['fare']['driver_earnings'];

        $this->assertSame($completed['fare']['estimated'], $final);
        $this->assertGreaterThan(0, $fee);
        $this->assertSame($final - $fee, $earnings);
        $this->assertSame($earnings, $this->balance($driverUser));

        $loyalty = LoyaltyAccount::query()->where('user_id', $rider->id)->firstOrFail();
        $this->assertSame(intdiv((int) $final, 1000), (int) $loyalty->points_balance);
        $this->assertSame((int) $final, (int) $loyalty->lifetime_spend);
        $this->assertSame(0, (int) LoyaltyAccount::query()->where('user_id', $driverUser->id)->value('points_balance'));

        $this->assertDatabaseHas('wallet_transactions', [
            'user_id' => $driverUser->id,
            'reason' => WalletTransaction::REASON_TAXI_EARNING,
            'amount' => $earnings,
        ]);

        // The rider only sees the driver's public details.
        Sanctum::actingAs($rider);
        $this->getJson('/api/taxi/rides/'.$ride['id'])
            ->assertOk()
            ->assertJsonPath('ride.driver.id', $driver->id)
            ->assertJsonMissingPath('ride.driver.private');

        $this->postJson('/api/taxi/rides/'.$ride['id'].'/rate', [
            'rating' => 5,
            'review' => 'Smooth trip!',
        ])->assertOk()
            ->assertJsonPath('ride.ratings.rider', 5)
            ->assertJsonPath('ride.can_rate', false);

        $this->assertSame(1, $driver->fresh()->ratings_count);
        $this->assertSame(5.0, (float) $driver->fresh()->rating_avg);
    }

    public function test_cash_ride_charges_the_driver_commission_from_the_wallet(): void
    {
        $rider = User::factory()->create();
        [$driverUser] = $this->makeDriver();

        $ride = $this->bookRide($rider, ['payment_method' => TaxiQuote::PAYMENT_CASH]);

        Sanctum::actingAs($driverUser);
        $offer = $this->getJson('/api/taxi/driver/offers')->json('data.0');
        $this->postJson('/api/taxi/driver/offers/'.$offer['id'].'/accept')->assertOk();
        $this->postJson('/api/taxi/driver/rides/'.$ride['id'].'/arrive')->assertOk();
        $this->postJson('/api/taxi/driver/rides/'.$ride['id'].'/start', [
            'pin' => TaxiRide::query()->findOrFail($ride['id'])->pickup_pin,
        ])->assertOk();
        $completed = $this->postJson('/api/taxi/driver/rides/'.$ride['id'].'/complete')->assertOk()->json('ride');

        $fee = $completed['fare']['platform_fee'];

        $this->assertGreaterThan(0, $fee);
        $this->assertSame(-$fee, $this->balance($driverUser));

        $this->assertDatabaseHas('wallet_transactions', [
            'user_id' => $driverUser->id,
            'reason' => WalletTransaction::REASON_TAXI_COMMISSION,
            'amount' => $fee,
        ]);
    }

    public function test_cancelling_before_assignment_refunds_the_hold_in_full(): void
    {
        $rider = User::factory()->create();
        $this->fund($rider, 100000);
        $ride = $this->bookRide($rider, ['payment_method' => TaxiQuote::PAYMENT_WALLET]);

        $this->postJson('/api/taxi/rides/'.$ride['id'].'/cancel', ['reason' => 'Changed my mind'])
            ->assertOk()
            ->assertJsonPath('ride.status', TaxiRide::STATUS_CANCELLED)
            ->assertJsonPath('ride.fare.cancellation', 0);

        $this->assertSame(100000, $this->balance($rider));

        $this->assertDatabaseHas('wallet_transactions', [
            'user_id' => $rider->id,
            'reason' => WalletTransaction::REASON_TAXI_REFUND,
            'amount' => $ride['fare']['estimated'],
        ]);
    }

    public function test_late_cancellation_charges_a_fee_and_compensates_the_driver(): void
    {
        $rider = User::factory()->create();
        $this->fund($rider, 100000);
        [$driverUser, $driver] = $this->makeDriver();
        $ride = $this->bookRide($rider, ['payment_method' => TaxiQuote::PAYMENT_WALLET]);

        Sanctum::actingAs($driverUser);
        $offer = $this->getJson('/api/taxi/driver/offers')->json('data.0');
        $this->postJson('/api/taxi/driver/offers/'.$offer['id'].'/accept')->assertOk();

        TaxiRide::query()->whereKey($ride['id'])->update(['assigned_at' => now()->subMinutes(10)]);

        Sanctum::actingAs($rider);
        $cancelled = $this->postJson('/api/taxi/rides/'.$ride['id'].'/cancel')
            ->assertOk()
            ->assertJsonPath('ride.status', TaxiRide::STATUS_CANCELLED)
            ->json('ride');

        $fee = $cancelled['fare']['cancellation'];
        $this->assertGreaterThan(0, $fee);
        $this->assertSame($this->type()->cancellation_fee, $fee);
        $this->assertSame(100000 - $fee, $this->balance($rider));

        $expectedCompensation = (int) round($fee * 0.7);
        $this->assertSame($expectedCompensation, $this->balance($driverUser));
        $this->assertDatabaseHas('wallet_transactions', [
            'user_id' => $driverUser->id,
            'reason' => WalletTransaction::REASON_TAXI_COMPENSATION,
            'amount' => $expectedCompensation,
        ]);
    }

    public function test_sweep_refunds_unanswered_rides_and_offlines_stale_drivers(): void
    {
        $rider = User::factory()->create();
        $this->fund($rider, 100000);
        $ride = $this->bookRide($rider, ['payment_method' => TaxiQuote::PAYMENT_WALLET]);

        TaxiRide::query()->whereKey($ride['id'])->update([
            'search_expires_at' => now()->subMinute(),
        ]);

        $this->makeDriver([
            'current_lat' => 17.0,
            'current_lng' => 96.5,
            'location_updated_at' => now()->subMinutes(30),
        ]);

        $this->artisan('taxi:sweep')->assertSuccessful();

        $fresh = TaxiRide::query()->findOrFail($ride['id']);
        $this->assertSame(TaxiRide::STATUS_CANCELLED, $fresh->status);
        $this->assertSame(TaxiRide::CANCELLED_BY_SYSTEM, $fresh->cancelled_by);
        $this->assertSame(100000, $this->balance($rider));
        $this->assertSame(0, TaxiDriver::query()->where('online', true)->count());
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

    public function test_gps_meter_bills_actual_kilometres_from_pickup_to_dropoff(): void
    {
        $rider = User::factory()->create();
        $this->fund($rider, 200000);
        [$driverUser, $driver] = $this->makeDriver();
        $ride = $this->bookRide($rider, ['payment_method' => TaxiQuote::PAYMENT_WALLET]);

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

        $ping = $this->postJson('/api/taxi/driver/rides/'.$ride['id'].'/ping', [
            'points' => $points,
        ])->assertOk()->json();

        $this->assertSame(5, $ping['accepted']);
        $this->assertSame(0, $ping['ignored']);
        $this->assertGreaterThan(4.9, $ping['meter']['distance_km']);
        $this->assertLessThan(5.2, $ping['meter']['distance_km']);

        $this->travel(15)->minutes();

        $completed = $this->postJson('/api/taxi/driver/rides/'.$ride['id'].'/complete')
            ->assertOk()
            ->json('ride');

        $type = $this->type();
        $actual = (float) $completed['actual_distance_km'];

        $this->assertSame('metered', $completed['fare_basis']);
        $this->assertGreaterThan(4.9, $actual);
        $this->assertSame(15, $completed['actual_duration_minutes']);
        $this->assertSame((int) round($actual * $type->per_km_fare), $completed['meter']['fare']['distance']);
        $this->assertSame($completed['fare']['final'], $completed['meter']['fare']['total']);
        $this->assertSame($completed['fare']['final'], $completed['meter']['billed_total']);

        $fee = $completed['fare']['platform_fee'];
        $this->assertSame($completed['fare']['final'] - $fee, $this->balance($driverUser));
        $this->assertSame(200000 - $completed['fare']['final'], $this->balance($rider));

        $driverStats = $this->getJson('/api/taxi/driver/stats')
            ->assertOk()
            ->json('stats.lifetime');

        $this->assertSame(1, $driverStats['gps_metered_rides']);
        $this->assertEqualsWithDelta(round($actual, 2), $driverStats['distance_km'], 0.01);

        // The rider can replay the full recorded route and meter.
        Sanctum::actingAs($rider);
        $track = $this->getJson('/api/taxi/rides/'.$ride['id'].'/track')
            ->assertOk()
            ->assertJsonPath('fare_basis', 'metered')
            ->json();

        $this->assertCount(6, $track['points']);
        $this->assertSame('gps', $completed['meter']['distance_source']);
        $this->assertGreaterThan(0, $track['meter']['distance_km']);

        $this->getJson('/api/taxi/rides/'.$ride['id'])
            ->assertOk()
            ->assertJsonCount(6, 'ride.route')
            ->assertJsonPath('ride.fare_basis', 'metered');

        // The rider's km record follows the same measured distance.
        $stats = $this->getJson('/api/taxi/stats')->assertOk()->json('stats.lifetime');
        $this->assertSame(1, $stats['rides']);
        $this->assertSame(1, $stats['gps_metered_rides']);
        $this->assertGreaterThan(4.9, $stats['gps_distance_km']);
        $this->assertSame($completed['fare']['final'], $stats['spend']);
    }

    public function test_meter_ignores_jitter_and_poor_accuracy_then_falls_back_to_the_quote(): void
    {
        $rider = User::factory()->create();
        $this->fund($rider, 100000);
        [$driverUser] = $this->makeDriver();
        $ride = $this->bookRide($rider, ['payment_method' => TaxiQuote::PAYMENT_WALLET]);

        $this->startTrip($driverUser, $ride);

        $start = TaxiRideTrackPoint::query()
            ->where('ride_id', $ride['id'])
            ->firstOrFail();

        $jitter = $this->postJson('/api/taxi/driver/rides/'.$ride['id'].'/ping', [
            'points' => [
                ['latitude' => $start->latitude, 'longitude' => $start->longitude, 'accuracy' => 5],
                ['latitude' => $start->latitude + 0.00005, 'longitude' => $start->longitude, 'accuracy' => 5],
                ['latitude' => $start->latitude + 0.001, 'longitude' => $start->longitude, 'accuracy' => 500],
            ],
        ])->assertOk()->json();

        $this->assertSame(0, $jitter['accepted']);
        $this->assertSame(3, $jitter['ignored']);
        $this->assertSame(0.0, (float) $jitter['meter']['distance_km']);

        $completed = $this->postJson('/api/taxi/driver/rides/'.$ride['id'].'/complete')
            ->assertOk()
            ->json('ride');

        $this->assertSame('estimate', $completed['fare_basis']);
        $this->assertSame($completed['fare']['estimated'], $completed['fare']['final']);
        $this->assertSame(1, $completed['meter']['tracked_points']);
        $this->assertSame($completed['fare']['final'], $completed['meter']['billed_total']);

        // A rejected track must not be counted as a metered ride or lose km.
        Sanctum::actingAs($rider);
        $stats = $this->getJson('/api/taxi/stats')->assertOk()->json('stats.lifetime');
        $this->assertSame(0, $stats['gps_metered_rides']);
        $this->assertSame(0.0, (float) $stats['gps_distance_km']);
        $this->assertSame((float) $completed['distance_km'], (float) $stats['distance_km']);
        $this->assertSame($completed['fare']['final'], $stats['spend']);
    }

    public function test_rider_stats_are_empty_before_the_first_trip_and_count_cancellations(): void
    {
        $rider = User::factory()->create();

        Sanctum::actingAs($rider);
        $this->getJson('/api/taxi/stats')
            ->assertOk()
            ->assertJsonPath('stats.lifetime.rides', 0)
            ->assertJsonPath('stats.lifetime.spend', 0)
            ->assertJsonPath('stats.active', 0)
            ->assertJsonPath('stats.cancelled', 0);

        $ride = $this->bookRide($rider);
        $this->postJson('/api/taxi/rides/'.$ride['id'].'/cancel')->assertOk();

        $this->getJson('/api/taxi/stats')
            ->assertOk()
            ->assertJsonPath('stats.cancelled', 1)
            ->assertJsonPath('stats.lifetime.rides', 0)
            ->assertJsonPath('stats.active', 0);
    }

    public function test_driver_location_updates_feed_the_running_meter(): void
    {
        $rider = User::factory()->create();
        $this->fund($rider, 100000);
        [$driverUser, $driver] = $this->makeDriver();
        $ride = $this->bookRide($rider, ['payment_method' => TaxiQuote::PAYMENT_WALLET]);

        $this->startTrip($driverUser, $ride);

        $response = $this->postJson('/api/taxi/driver/location', [
            'latitude' => (float) $driver->current_lat + 0.009,
            'longitude' => (float) $driver->current_lng,
            'heading' => 0,
            'accuracy' => 10,
        ])->assertOk()->json();

        $this->assertNotNull($response['active_ride']);
        $this->assertSame(TaxiRide::STATUS_IN_PROGRESS, $response['active_ride']['status']);
        $this->assertGreaterThan(0.9, $response['meter']['distance_km']);
        $this->assertGreaterThan(0, $response['meter']['fare']['total']);
    }

    public function test_track_is_private_to_the_rider_and_assigned_driver(): void
    {
        $rider = User::factory()->create();
        [$driverUser] = $this->makeDriver();
        $stranger = User::factory()->create();
        $ride = $this->bookRide($rider);

        Sanctum::actingAs($driverUser);
        $this->getJson('/api/taxi/driver/offers')->assertOk();

        Sanctum::actingAs($stranger);
        $this->getJson('/api/taxi/rides/'.$ride['id'].'/track')->assertNotFound();

        Sanctum::actingAs($rider);
        $this->getJson('/api/taxi/rides/'.$ride['id'].'/track')
            ->assertOk()
            ->assertJsonPath('ride_id', $ride['id']);
    }

    public function test_pings_are_rejected_before_the_trip_starts(): void
    {
        $rider = User::factory()->create();
        [$driverUser] = $this->makeDriver();
        $ride = $this->bookRide($rider);

        Sanctum::actingAs($driverUser);
        $offer = $this->getJson('/api/taxi/driver/offers')->json('data.0');
        $this->postJson('/api/taxi/driver/offers/'.$offer['id'].'/accept')->assertOk();

        $this->postJson('/api/taxi/driver/rides/'.$ride['id'].'/ping', [
            'latitude' => self::PICKUP['lat'],
            'longitude' => self::PICKUP['lng'],
        ])->assertStatus(422);

        $this->assertSame(0, TaxiRideTrackPoint::query()->where('ride_id', $ride['id'])->count());
    }

    public function test_driver_application_stays_pending_until_an_admin_approves_it(): void
    {
        $applicant = User::factory()->create();

        Sanctum::actingAs($applicant);
        $this->postJson('/api/taxi/driver', [
            'vehicle_type_id' => $this->type('comfort')->id,
            'vehicle_make' => 'Honda',
            'vehicle_model' => 'Civic',
            'vehicle_color' => 'Black',
            'plate_number' => 'ygn 9988',
            'license_number' => 'LIC-9988',
        ])->assertCreated()
            ->assertJsonPath('driver.status', TaxiDriver::STATUS_PENDING)
            ->assertJsonPath('driver.vehicle.plate_number', 'YGN 9988');

        $this->postJson('/api/taxi/driver/status', ['online' => true])->assertStatus(422);

        $admin = User::factory()->admin()->create();
        $driver = TaxiDriver::query()->where('user_id', $applicant->id)->firstOrFail();

        $this->actingAs($admin)->post(route('admin.taxi.drivers.approve', $driver))
            ->assertRedirect();

        $this->assertSame(TaxiDriver::STATUS_APPROVED, $driver->fresh()->status);

        Sanctum::actingAs($applicant);
        $this->postJson('/api/taxi/driver/status', ['online' => true])
            ->assertOk()
            ->assertJsonPath('driver.online', true);
    }

    public function test_meta_saved_places_and_nearby_drivers_are_available_to_riders(): void
    {
        $rider = User::factory()->create();
        [$driverUser] = $this->makeDriver();

        Sanctum::actingAs($rider);
        $this->getJson('/api/taxi/meta')
            ->assertOk()
            ->assertJsonCount(5, 'vehicle_types')
            ->assertJsonPath('config.auto_approve_drivers', false);

        $this->postJson('/api/taxi/saved-places', [
            'label' => 'Home',
            'type' => 'home',
            'address' => 'Kamayut, Yangon',
            'latitude' => 16.8255,
            'longitude' => 96.1330,
        ])->assertCreated()->assertJsonPath('place.type', 'home');

        $this->getJson('/api/taxi/saved-places')
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $this->getJson('/api/taxi/nearby?latitude='.self::PICKUP['lat'].'&longitude='.self::PICKUP['lng'])
            ->assertOk()
            ->assertJsonCount(1, 'drivers')
            ->assertJsonStructure(['drivers' => [['id', 'vehicle_type', 'latitude', 'longitude', 'distance_km']]]);

        // Nearby drivers are anonymised: never expose the driver's identity.
        $nearby = $this->getJson('/api/taxi/nearby?latitude='.self::PICKUP['lat'].'&longitude='.self::PICKUP['lng'])
            ->json('drivers.0');
        $this->assertArrayNotHasKey('user', $nearby);
        $this->assertArrayNotHasKey('plate_number', $nearby);
    }

    public function test_nearby_drivers_only_include_live_available_cars(): void
    {
        $rider = User::factory()->create();
        [, $fresh] = $this->makeDriver([
            'current_lat' => self::PICKUP['lat'] + 0.001,
            'current_lng' => self::PICKUP['lng'] + 0.001,
            'location_updated_at' => now()->subSeconds(20),
        ]);

        // Heartbeat older than the nearby freshness window.
        $this->makeDriver([
            'current_lat' => self::PICKUP['lat'] + 0.002,
            'current_lng' => self::PICKUP['lng'] + 0.002,
            'location_updated_at' => now()->subMinutes(5),
        ]);

        // Online and fresh, but already carrying a rider.
        [, $busy] = $this->makeDriver([
            'current_lat' => self::PICKUP['lat'] + 0.003,
            'current_lng' => self::PICKUP['lng'] + 0.003,
        ]);

        TaxiRide::query()->create([
            'code' => 'TXI-BUSY',
            'rider_id' => $rider->id,
            'driver_id' => $busy->id,
            'vehicle_type_id' => $busy->vehicle_type_id,
            'status' => TaxiRide::STATUS_ASSIGNED,
            'pickup_lat' => self::PICKUP['lat'],
            'pickup_lng' => self::PICKUP['lng'],
            'pickup_address' => self::PICKUP['address'],
            'dropoff_lat' => self::DROPOFF['lat'],
            'dropoff_lng' => self::DROPOFF['lng'],
            'dropoff_address' => self::DROPOFF['address'],
            'distance_km' => 5.2,
            'duration_minutes' => 18,
            'estimated_fare' => 5000,
            'assigned_at' => now(),
        ]);

        Sanctum::actingAs($rider);
        $response = $this->getJson('/api/taxi/nearby?latitude='.self::PICKUP['lat'].'&longitude='.self::PICKUP['lng'])
            ->assertOk()
            ->assertJsonPath('count', 1)
            ->assertJsonCount(1, 'drivers')
            ->assertJsonPath('drivers.0.id', $fresh->id)
            ->assertJsonStructure(['drivers' => [['id', 'updated_at', 'age_seconds']]]);

        $this->assertNotNull($response->json('updated_at'));
        $this->assertNotNull($response->json('server_time'));
        $this->assertGreaterThanOrEqual(5, $response->json('refresh_seconds'));
    }

    public function test_expired_quotes_cannot_be_booked(): void
    {
        $rider = User::factory()->create();
        $this->fund($rider, 100000);
        $quote = $this->requestQuote($rider, ['payment_method' => TaxiQuote::PAYMENT_WALLET]);

        TaxiQuote::query()->whereKey($quote['id'])->update(['expires_at' => now()->subMinute()]);

        $this->postJson('/api/taxi/rides', ['quote_id' => $quote['id']])
            ->assertStatus(422)
            ->assertJsonValidationErrors('quote_id');

        $this->assertSame(0, TaxiRide::query()->count());
    }

    public function test_driver_offer_expiry_and_first_accept_wins(): void
    {
        $rider = User::factory()->create();
        $this->fund($rider, 100000);
        [$firstUser] = $this->makeDriver();
        [$secondUser] = $this->makeDriver(['plate_number' => 'YGN 5678']);

        $ride = $this->bookRide($rider, ['payment_method' => TaxiQuote::PAYMENT_WALLET]);
        $this->assertSame(2, TaxiRideOffer::query()->where('ride_id', $ride['id'])->count());

        Sanctum::actingAs($firstUser);
        $firstOffer = $this->getJson('/api/taxi/driver/offers')->json('data.0');
        $this->postJson('/api/taxi/driver/offers/'.$firstOffer['id'].'/accept')->assertOk();

        Sanctum::actingAs($secondUser);
        $this->postJson('/api/taxi/driver/offers/'.$firstOffer['id'].'/accept')
            ->assertStatus(422);

        $this->assertSame(1, TaxiRideOffer::query()
            ->where('ride_id', $ride['id'])
            ->where('status', TaxiRideOffer::STATUS_ACCEPTED)
            ->count());

        $this->assertSame(TaxiRide::STATUS_ASSIGNED, TaxiRide::query()->findOrFail($ride['id'])->status);
    }

    public function test_expired_offer_is_reissued_while_the_search_is_open(): void
    {
        $rider = User::factory()->create();
        $this->fund($rider, 100000);
        [$driverUser] = $this->makeDriver();

        $ride = $this->bookRide($rider, ['payment_method' => TaxiQuote::PAYMENT_WALLET]);

        $offer = TaxiRideOffer::query()->where('ride_id', $ride['id'])->firstOrFail();
        $offer->forceFill([
            'status' => TaxiRideOffer::STATUS_EXPIRED,
            'expires_at' => now()->subSecond(),
        ])->save();

        Sanctum::actingAs($driverUser);

        $offers = $this->getJson('/api/taxi/driver/offers')->assertOk()->json('data');

        $this->assertCount(1, $offers);
        $this->assertSame($offer->id, $offers[0]['id']);

        $fresh = $offer->fresh();
        $this->assertSame(TaxiRideOffer::STATUS_PENDING, $fresh->status);
        $this->assertTrue($fresh->expires_at->isFuture());
    }

    public function test_declined_offer_is_not_reissued(): void
    {
        $rider = User::factory()->create();
        $this->fund($rider, 100000);
        [$driverUser] = $this->makeDriver();

        $ride = $this->bookRide($rider, ['payment_method' => TaxiQuote::PAYMENT_WALLET]);

        $offer = TaxiRideOffer::query()->where('ride_id', $ride['id'])->firstOrFail();
        $offer->forceFill([
            'status' => TaxiRideOffer::STATUS_DECLINED,
            'responded_at' => now(),
        ])->save();

        Sanctum::actingAs($driverUser);

        $this->getJson('/api/taxi/driver/offers')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->assertSame(TaxiRideOffer::STATUS_DECLINED, $offer->fresh()->status);
    }

    public function test_rider_poll_cancels_a_search_that_outlived_its_window(): void
    {
        $rider = User::factory()->create();
        $this->fund($rider, 100000);
        $this->makeDriver();

        $ride = $this->bookRide($rider, ['payment_method' => TaxiQuote::PAYMENT_WALLET]);

        TaxiRide::query()->whereKey($ride['id'])->update([
            'search_expires_at' => now()->subMinute(),
        ]);

        Sanctum::actingAs($rider);

        $this->getJson('/api/taxi/rides/'.$ride['id'])
            ->assertOk()
            ->assertJsonPath('ride.status', TaxiRide::STATUS_CANCELLED);
    }
}
