<?php

namespace Tests\Feature;

use App\Modules\Taxi\Models\TaxiFixedRoute;
use App\Modules\Taxi\Models\TaxiVehicleType;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The rider-facing route table is edited from two places. The admin console sends
 * the whole record, which is what its PUT means; a JSON client on the API PATCHES
 * the two or three columns it touched. Reading the flags straight off the request
 * turned that second shape into a route that is silently switched off, stripped of
 * its vehicle type and back to the default pickup circles.
 */
class TaxiFixedRoutePatchTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_partial_patch_keeps_the_columns_it_never_mentions(): void
    {
        $this->admin();
        $type = $this->vehicleType();

        $id = $this->postJson('/api/admin/taxi/fixed-routes', $this->payload() + [
            'vehicle_type_id' => $type->id,
            'pickup_radius_m' => 900,
            'dropoff_radius_m' => 1200,
            'sort_order' => 7,
            'is_active' => true,
            'bidirectional' => true,
        ])->assertCreated()->json('route.id');

        $this->patchJson('/api/admin/taxi/fixed-routes/'.$id, [
            'name' => 'Sule to Shwe Yangon',
            'fare' => 6400,
            'pickup_lat' => 16.8752,
            'pickup_lng' => 96.1545,
            'pickup_address' => 'Sule Pagoda',
            'dropoff_lat' => 16.8563,
            'dropoff_lng' => 96.1541,
            'dropoff_address' => 'Shwe Yaungnang',
        ])->assertOk();

        $route = TaxiFixedRoute::query()->findOrFail($id);

        $this->assertSame('Sule to Shwe Yangon', $route->name);
        $this->assertSame(6400, (int) $route->fare);
        $this->assertTrue((bool) $route->is_active, 'an omitted flag must not hide a live route');
        $this->assertTrue((bool) $route->bidirectional);
        $this->assertSame($type->id, (int) $route->vehicle_type_id);
        $this->assertSame(900, (int) $route->pickup_radius_m);
        $this->assertSame(1200, (int) $route->dropoff_radius_m);
        $this->assertSame(7, (int) $route->sort_order);
    }

    public function test_a_patch_can_still_switch_a_route_off_and_clear_its_vehicle_type(): void
    {
        $this->admin();
        $type = $this->vehicleType();

        $id = $this->postJson('/api/admin/taxi/fixed-routes', $this->payload() + [
            'vehicle_type_id' => $type->id,
            'is_active' => true,
        ])->assertCreated()->json('route.id');

        $this->patchJson('/api/admin/taxi/fixed-routes/'.$id, [
            'name' => 'Airport to Sule',
            'fare' => 8000,
            'pickup_lat' => 16.855,
            'pickup_lng' => 96.1,
            'pickup_address' => 'Yangon Airport',
            'dropoff_lat' => 16.8752,
            'dropoff_lng' => 96.1545,
            'dropoff_address' => 'Sule Pagoda',
            'is_active' => false,
            'bidirectional' => false,
            'vehicle_type_id' => null,
        ])->assertOk();

        $route = TaxiFixedRoute::query()->findOrFail($id);

        $this->assertFalse((bool) $route->is_active);
        $this->assertFalse((bool) $route->bidirectional);
        $this->assertNull($route->vehicle_type_id, 'a sent null still clears the column');
    }

    public function test_a_flag_that_is_not_a_flag_is_refused(): void
    {
        $this->admin();

        $id = $this->postJson('/api/admin/taxi/fixed-routes', $this->payload())
            ->assertCreated()
            ->json('route.id');

        $this->patchJson('/api/admin/taxi/fixed-routes/'.$id, [
            'name' => 'Airport to Sule',
            'fare' => 8000,
            'pickup_lat' => 16.855,
            'pickup_lng' => 96.1,
            'pickup_address' => 'Yangon Airport',
            'dropoff_lat' => 16.8752,
            'dropoff_lng' => 96.1545,
            'dropoff_address' => 'Sule Pagoda',
            'is_active' => 'banana',
        ])->assertStatus(422)->assertJsonValidationErrors('is_active');
    }

    private function admin(): User
    {
        $admin = User::factory()->admin()->create();
        Sanctum::actingAs($admin);

        return $admin;
    }

    private function vehicleType(): TaxiVehicleType
    {
        return TaxiVehicleType::query()->create([
            'code' => 'economy-'.uniqid(),
            'name' => 'Economy',
            'capacity' => 4,
            'base_fare' => 8000,
            'per_km_fare' => 2200,
            'per_minute_fare' => 300,
            'minimum_fare' => 10000,
            'cancellation_fee' => 3000,
            'waiting_per_minute' => 300,
            'fare_modes' => TaxiVehicleType::FARE_MODES,
            'default_fare_mode' => TaxiVehicleType::MODE_METERED,
            'is_active' => true,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(): array
    {
        return [
            'name' => 'Sule to Shwedagon',
            'pickup_lat' => 16.8752,
            'pickup_lng' => 96.1545,
            'pickup_address' => 'Sule Pagoda',
            'dropoff_lat' => 16.8711,
            'dropoff_lng' => 96.1499,
            'dropoff_address' => 'Shwedagon Pagoda',
            'fare' => 5000,
        ];
    }
}
