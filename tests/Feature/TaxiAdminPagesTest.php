<?php

namespace Tests\Feature;

use App\Modules\Taxi\Models\TaxiDriver;
use App\Modules\Taxi\Models\TaxiRide;
use App\Modules\Taxi\Models\TaxiVehicleType;
use App\Modules\Users\Models\User;
use Database\Seeders\TaxiSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TaxiAdminPagesTest extends TestCase
{
    use RefreshDatabase;

    public function test_taxi_admin_pages_render_with_data(): void
    {
        $this->seed(TaxiSeeder::class);

        $admin = User::factory()->admin()->create();
        $rider = User::factory()->create(['name' => 'Ko Aung']);
        $driverUser = User::factory()->create(['name' => 'U Kyaw']);
        $type = TaxiVehicleType::query()->firstOrFail();

        $driver = TaxiDriver::query()->create([
            'user_id' => $driverUser->id,
            'status' => TaxiDriver::STATUS_APPROVED,
            'online' => true,
            'vehicle_type_id' => $type->id,
            'vehicle_make' => 'Toyota',
            'vehicle_model' => 'Prius',
            'vehicle_color' => 'White',
            'plate_number' => 'YGN 1234',
            'license_number' => 'LIC-123456',
            'current_lat' => 16.8409,
            'current_lng' => 96.1735,
            'location_updated_at' => now(),
            'approved_at' => now(),
        ]);

        $completed = TaxiRide::query()->create([
            'code' => 'TXI-COMPLETE',
            'rider_id' => $rider->id,
            'driver_id' => $driver->id,
            'vehicle_type_id' => $type->id,
            'status' => TaxiRide::STATUS_COMPLETED,
            'pickup_lat' => 16.8409,
            'pickup_lng' => 96.1735,
            'pickup_address' => 'Sule Pagoda',
            'dropoff_lat' => 16.8667,
            'dropoff_lng' => 96.1950,
            'dropoff_address' => 'Shwedagon Pagoda',
            'distance_km' => 5.2,
            'duration_minutes' => 18,
            'estimated_fare' => 5000,
            'final_fare' => 5200,
            'platform_fee' => 520,
            'driver_earnings' => 4680,
            'completed_at' => now(),
        ]);

        TaxiRide::query()->create([
            'code' => 'TXI-SEARCH',
            'rider_id' => $rider->id,
            'vehicle_type_id' => $type->id,
            'status' => TaxiRide::STATUS_SEARCHING,
            'pickup_lat' => 16.8409,
            'pickup_lng' => 96.1735,
            'pickup_address' => 'Sule Pagoda',
            'dropoff_lat' => 16.8667,
            'dropoff_lng' => 96.1950,
            'dropoff_address' => 'Shwedagon Pagoda',
            'distance_km' => 5.2,
            'duration_minutes' => 18,
            'estimated_fare' => 5000,
        ]);

        $this->actingAs($admin);

        $this->get(route('admin.taxi.index'))->assertOk()->assertSee('Ko Aung');
        $this->get(route('admin.taxi.drivers.index'))->assertOk()->assertSee('U Kyaw');
        $this->get(route('admin.taxi.riders.index'))->assertOk()->assertSee('Ko Aung');
        $this->get(route('admin.taxi.live'))->assertOk()->assertSee('TXI-SEARCH');
        $this->get(route('admin.taxi.rides.index'))->assertOk()->assertSee('TXI-COMPLETE');
        $this->get(route('admin.taxi.invoices.index'))->assertOk()->assertSee('INV-TXI-COMPLETE');
        $this->get(route('admin.taxi.invoices.show', $completed))->assertOk()->assertSee('INV-TXI-COMPLETE');
        $this->get(route('admin.taxi.reports'))->assertOk()->assertSee('Gross fares');
    }
}
