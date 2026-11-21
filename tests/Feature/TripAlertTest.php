<?php

namespace Tests\Feature;

use App\Modules\Devices\Models\Device;
use App\Modules\Taxi\Models\TaxiDriver;
use App\Modules\Taxi\Models\TaxiRide;
use App\Modules\Taxi\Models\TaxiVehicleType;
use App\Modules\TripAlerts\Models\TripAlert;
use App\Modules\TripAlerts\Services\TripAlertService;
use App\Modules\Users\Models\User;
use Database\Seeders\TaxiSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TripAlertTest extends TestCase
{
    use RefreshDatabase;

    private const DESTINATION = [
        'lat' => 16.8667,
        'lng' => 96.1950,
        'label' => 'Shwedagon Pagoda',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(TaxiSeeder::class);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function alertPayload(array $overrides = []): array
    {
        return array_merge([
            'transport' => TripAlert::TRANSPORT_BUS,
            'destination_label' => self::DESTINATION['label'],
            'destination_lat' => self::DESTINATION['lat'],
            'destination_lng' => self::DESTINATION['lng'],
            'radius_m' => 500,
            'lead_m' => 1500,
            'expires_in_minutes' => 120,
        ], $overrides);
    }

    /**
     * @return array{0: User, 1: TaxiDriver}
     */
    private function driver(): array
    {
        $user = User::factory()->create();

        $driver = TaxiDriver::query()->create([
            'user_id' => $user->id,
            'status' => TaxiDriver::STATUS_APPROVED,
            'online' => true,
            'vehicle_type_id' => TaxiVehicleType::query()->where('code', 'economy')->value('id'),
            'vehicle_make' => 'Toyota',
            'vehicle_model' => 'Prius',
            'vehicle_color' => 'White',
            'plate_number' => 'YGN '.Str::upper(Str::random(4)),
            'license_number' => 'LIC-'.Str::upper(Str::random(6)),
            'approved_at' => now(),
        ]);

        return [$user, $driver];
    }

    private function activeRide(User $rider, TaxiDriver $driver): TaxiRide
    {
        return TaxiRide::query()->create([
            'code' => 'TXI-'.Str::upper(Str::random(6)),
            'rider_id' => $rider->id,
            'driver_id' => $driver->id,
            'vehicle_type_id' => $driver->vehicle_type_id,
            'status' => TaxiRide::STATUS_IN_PROGRESS,
            'pickup_lat' => 16.8409,
            'pickup_lng' => 96.1735,
            'pickup_address' => 'Sule Pagoda',
            'dropoff_lat' => self::DESTINATION['lat'],
            'dropoff_lng' => self::DESTINATION['lng'],
            'dropoff_address' => self::DESTINATION['label'],
            'distance_km' => 5.2,
            'duration_minutes' => 18,
            'estimated_fare' => 5000,
            'currency' => 'ATT',
            'started_at' => now()->subMinutes(10),
        ]);
    }

    public function test_member_can_create_list_and_cancel_an_alert(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $created = $this->postJson('/api/trip-alerts', $this->alertPayload())
            ->assertCreated()
            ->assertJsonPath('alert.transport', TripAlert::TRANSPORT_BUS)
            ->assertJsonPath('alert.destination_label', self::DESTINATION['label'])
            ->assertJsonPath('alert.is_active', true)
            ->json('alert');

        $this->getJson('/api/trip-alerts')
            ->assertOk()
            ->assertJsonPath('count', 1)
            ->assertJsonPath('active_count', 1)
            ->assertJsonPath('data.0.id', $created['id']);

        $this->deleteJson('/api/trip-alerts/'.$created['id'])
            ->assertOk()
            ->assertJsonPath('message', 'Arrival alert cancelled.');

        $this->assertDatabaseHas('trip_alerts', [
            'id' => $created['id'],
            'status' => TripAlert::STATUS_CANCELLED,
        ]);
    }

    public function test_alert_notifies_once_when_approaching_and_arriving(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $alert = $this->postJson('/api/trip-alerts', $this->alertPayload())->json('alert');

        // About 750 m from the destination: inside the advance warning.
        $this->postJson('/api/trip-alerts/ping', [
            'latitude' => 16.8600,
            'longitude' => self::DESTINATION['lng'],
        ])
            ->assertOk()
            ->assertJsonCount(1, 'approaching')
            ->assertJsonCount(0, 'arrived');

        // A second ping in the same band must not repeat the notification.
        $this->postJson('/api/trip-alerts/ping', [
            'latitude' => 16.8601,
            'longitude' => self::DESTINATION['lng'],
        ])
            ->assertOk()
            ->assertJsonCount(0, 'approaching');

        $this->assertSame(1, DB::table('user_notifications')
            ->where('user_id', $user->id)
            ->where('type', 'trip.approaching')
            ->count());

        $this->postJson('/api/trip-alerts/ping', [
            'latitude' => self::DESTINATION['lat'],
            'longitude' => self::DESTINATION['lng'],
        ])
            ->assertOk()
            ->assertJsonCount(1, 'arrived')
            ->assertJsonPath('arrived.0.id', $alert['id'])
            ->assertJsonPath('active_count', 0);

        $this->assertDatabaseHas('trip_alerts', [
            'id' => $alert['id'],
            'status' => TripAlert::STATUS_ARRIVED,
        ]);

        $this->assertSame(1, DB::table('user_notifications')
            ->where('user_id', $user->id)
            ->where('type', 'trip.arrived')
            ->count());
    }

    public function test_taxi_driver_ping_triggers_a_ride_arrival_alert(): void
    {
        $rider = User::factory()->create();
        [$driverUser, $driver] = $this->driver();
        $ride = $this->activeRide($rider, $driver);

        Sanctum::actingAs($rider);

        $alert = $this->postJson('/api/trip-alerts', $this->alertPayload([
            'transport' => TripAlert::TRANSPORT_TAXI,
            'ride_id' => $ride->id,
        ]))->assertCreated()->json('alert');

        Sanctum::actingAs($driverUser);

        $this->postJson('/api/taxi/driver/rides/'.$ride->id.'/ping', [
            'latitude' => self::DESTINATION['lat'],
            'longitude' => self::DESTINATION['lng'],
            'accuracy' => 10,
        ])
            ->assertOk()
            ->assertJsonPath('accepted', 1);

        $this->assertDatabaseHas('trip_alerts', [
            'id' => $alert['id'],
            'status' => TripAlert::STATUS_ARRIVED,
        ]);

        $this->assertSame(1, DB::table('user_notifications')
            ->where('user_id', $rider->id)
            ->where('type', 'trip.arrived')
            ->count());
    }

    public function test_device_location_upload_checks_bus_alerts(): void
    {
        $user = User::factory()->create();

        $this->postJson('/api/devices/install', [
            'install_id' => 'install-trip-alert',
            'platform' => 'android',
        ])->assertCreated();

        Sanctum::actingAs($user);

        $this->postJson('/api/devices/claim', ['install_id' => 'install-trip-alert'])->assertOk();
        $device = Device::query()->where('install_id', 'install-trip-alert')->firstOrFail();

        $this->postJson('/api/trip-alerts', $this->alertPayload())->assertCreated();

        $this->postJson('/api/devices/locations', [
            'install_id' => $device->install_id,
            'locations' => [[
                'screen' => 'trip-alerts',
                'latitude' => self::DESTINATION['lat'],
                'longitude' => self::DESTINATION['lng'],
                'accuracy' => 15,
            ]],
        ])->assertOk()->assertJsonPath('accepted', 1);

        $this->assertSame(1, DB::table('user_notifications')
            ->where('user_id', $user->id)
            ->where('type', 'trip.arrived')
            ->count());
    }

    public function test_completed_ride_resolves_a_remaining_alert(): void
    {
        $rider = User::factory()->create();
        [, $driver] = $this->driver();
        $ride = $this->activeRide($rider, $driver);

        $alert = TripAlert::query()->create([
            'user_id' => $rider->id,
            'ride_id' => $ride->id,
            'transport' => TripAlert::TRANSPORT_TAXI,
            'title' => 'Taxi to '.self::DESTINATION['label'],
            'destination_label' => self::DESTINATION['label'],
            'destination_lat' => self::DESTINATION['lat'],
            'destination_lng' => self::DESTINATION['lng'],
            'radius_m' => 500,
            'lead_m' => 1500,
            'status' => TripAlert::STATUS_ACTIVE,
            'expires_at' => now()->addHours(2),
        ]);

        $resolved = app(TripAlertService::class)->arriveRide($ride);

        $this->assertSame(1, $resolved);
        $this->assertSame(TripAlert::STATUS_ARRIVED, $alert->fresh()->status);
    }

    public function test_taxi_alerts_require_an_active_owned_ride(): void
    {
        $rider = User::factory()->create();
        [$otherDriverUser, $otherDriver] = $this->driver();
        $ride = $this->activeRide(User::factory()->create(), $otherDriver);

        Sanctum::actingAs($rider);

        $this->postJson('/api/trip-alerts', $this->alertPayload([
            'transport' => TripAlert::TRANSPORT_TAXI,
            'ride_id' => $ride->id,
        ]))->assertUnprocessable()->assertJsonValidationErrors('ride_id');

        Sanctum::actingAs($otherDriverUser);

        $this->postJson('/api/trip-alerts', $this->alertPayload([
            'transport' => TripAlert::TRANSPORT_TAXI,
            'ride_id' => $ride->id,
        ]))->assertUnprocessable()->assertJsonValidationErrors('ride_id');
    }

    public function test_another_members_alert_cannot_be_cancelled(): void
    {
        $owner = User::factory()->create();
        Sanctum::actingAs($owner);
        $alert = $this->postJson('/api/trip-alerts', $this->alertPayload())->json('alert');

        Sanctum::actingAs(User::factory()->create());

        $this->deleteJson('/api/trip-alerts/'.$alert['id'])->assertNotFound();

        $this->assertDatabaseHas('trip_alerts', [
            'id' => $alert['id'],
            'status' => TripAlert::STATUS_ACTIVE,
        ]);
    }

    public function test_expiry_command_closes_stale_alerts(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $alert = $this->postJson('/api/trip-alerts', $this->alertPayload())->json('alert');

        TripAlert::query()->whereKey($alert['id'])->update([
            'expires_at' => now()->subMinute(),
        ]);

        $this->artisan('trip-alerts:expire')->assertExitCode(0);

        $this->assertSame(TripAlert::STATUS_EXPIRED, TripAlert::query()->findOrFail($alert['id'])->status);
    }

    public function test_alert_writes_are_rate_limited_per_member(): void
    {
        config(['atutu.limits.trip_alert_writes' => 2]);

        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->postJson('/api/trip-alerts', $this->alertPayload())->assertCreated();
        $this->postJson('/api/trip-alerts', $this->alertPayload())->assertCreated();
        $this->postJson('/api/trip-alerts', $this->alertPayload())->assertTooManyRequests();

        $this->assertSame(2, TripAlert::query()->where('user_id', $user->id)->count());
    }

    public function test_alert_pings_are_rate_limited_per_member(): void
    {
        config(['atutu.limits.trip_alert_pings' => 1]);

        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->postJson('/api/trip-alerts', $this->alertPayload())->assertCreated();

        $this->postJson('/api/trip-alerts/ping', [
            'latitude' => 16.8600,
            'longitude' => self::DESTINATION['lng'],
        ])->assertOk();

        $this->postJson('/api/trip-alerts/ping', [
            'latitude' => 16.8601,
            'longitude' => self::DESTINATION['lng'],
        ])->assertTooManyRequests();
    }

    public function test_unknown_and_unowned_rides_are_indistinguishable(): void
    {
        $rider = User::factory()->create();
        [, $otherDriver] = $this->driver();
        $ride = $this->activeRide(User::factory()->create(), $otherDriver);

        Sanctum::actingAs($rider);

        $unowned = $this->postJson('/api/trip-alerts', $this->alertPayload([
            'transport' => TripAlert::TRANSPORT_TAXI,
            'ride_id' => $ride->id,
        ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('ride_id')
            ->json('errors.ride_id.0');

        $missing = $this->postJson('/api/trip-alerts', $this->alertPayload([
            'transport' => TripAlert::TRANSPORT_TAXI,
            'ride_id' => 999999999,
        ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('ride_id')
            ->json('errors.ride_id.0');

        $this->assertSame($unowned, $missing);
    }
}
