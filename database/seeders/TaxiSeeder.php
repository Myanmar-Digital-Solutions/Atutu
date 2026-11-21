<?php

namespace Database\Seeders;

use App\Modules\Taxi\Models\TaxiDriver;
use App\Modules\Taxi\Models\TaxiFixedRoute;
use App\Modules\Taxi\Models\TaxiSavedPlace;
use App\Modules\Taxi\Models\TaxiVehicleType;
use App\Modules\Users\Models\User;
use Illuminate\Database\Seeder;

class TaxiSeeder extends Seeder
{
    public function run(): void
    {
        $types = [
            [
                'code' => 'bike',
                'name' => 'Bike',
                'description' => 'Fastest way through traffic for one rider.',
                'icon' => 'two_wheeler',
                'capacity' => 1,
                'base_fare' => 1000,
                'per_km_fare' => 500,
                'per_minute_fare' => 50,
                'minimum_fare' => 1500,
                'cancellation_fee' => 500,
                'waiting_per_minute' => 100,
                'sort_order' => 1,
            ],
            [
                'code' => 'economy',
                'name' => 'Economy',
                'description' => 'Affordable everyday car rides.',
                'icon' => 'local_taxi',
                'capacity' => 4,
                'base_fare' => 2500,
                'per_km_fare' => 900,
                'per_minute_fare' => 100,
                'minimum_fare' => 3500,
                'cancellation_fee' => 1000,
                'waiting_per_minute' => 150,
                'sort_order' => 2,
            ],
            [
                'code' => 'comfort',
                'name' => 'Comfort',
                'description' => 'Newer cars with extra legroom.',
                'icon' => 'directions_car',
                'capacity' => 4,
                'base_fare' => 3500,
                'per_km_fare' => 1200,
                'per_minute_fare' => 150,
                'minimum_fare' => 5000,
                'cancellation_fee' => 1500,
                'waiting_per_minute' => 200,
                'sort_order' => 3,
            ],
            [
                'code' => 'xl',
                'name' => 'XL',
                'description' => 'Six seats for groups and luggage.',
                'icon' => 'airport_shuttle',
                'capacity' => 6,
                'base_fare' => 5000,
                'per_km_fare' => 1600,
                'per_minute_fare' => 200,
                'minimum_fare' => 7000,
                'cancellation_fee' => 2000,
                'waiting_per_minute' => 250,
                'sort_order' => 4,
            ],
            [
                'code' => 'premium',
                'name' => 'Premium',
                'description' => 'Executive cars and top-rated drivers.',
                'icon' => 'workspace_premium',
                'capacity' => 4,
                'base_fare' => 8000,
                'per_km_fare' => 2200,
                'per_minute_fare' => 300,
                'minimum_fare' => 10000,
                'cancellation_fee' => 3000,
                'waiting_per_minute' => 300,
                'sort_order' => 5,
            ],
        ];

        $luggageFees = [
            'bike' => 0,
            'economy' => 1000,
            'comfort' => 1500,
            'xl' => 3000,
            'premium' => 3000,
        ];

        foreach ($types as $type) {
            TaxiVehicleType::query()->updateOrCreate(
                ['code' => $type['code']],
                $type + [
                    'fare_modes' => TaxiVehicleType::FARE_MODES,
                    'default_fare_mode' => TaxiVehicleType::MODE_METERED,
                    'luggage_fee' => $luggageFees[$type['code']] ?? 0,
                    'currency' => (string) config('atutu.taxi.currency', 'MMK'),
                    'platform_fee_bps' => null,
                    'is_active' => true,
                ],
            );
        }

        $this->seedFixedRoutes();

        if (app()->environment('local')) {
            $this->seedDemoDrivers();
        }
    }

    private function seedFixedRoutes(): void
    {
        $currency = (string) config('atutu.taxi.currency', 'MMK');

        $routes = [
            [
                'code' => 'YGN-AIRPORT-SULE',
                'name' => 'Yangon Airport ↔ Sule',
                'pickup_lat' => 16.7746,
                'pickup_lng' => 96.1594,
                'pickup_address' => 'Sule Pagoda, Yangon',
                'pickup_radius_m' => 3000,
                'dropoff_lat' => 16.9073,
                'dropoff_lng' => 96.1332,
                'dropoff_address' => 'Yangon International Airport',
                'dropoff_radius_m' => 1500,
                'fare' => 15000,
                'sort_order' => 1,
            ],
            [
                'code' => 'YGN-SULE-SHWEDAGON',
                'name' => 'Sule ↔ Shwedagon',
                'pickup_lat' => 16.7746,
                'pickup_lng' => 96.1594,
                'pickup_address' => 'Sule Pagoda, Yangon',
                'pickup_radius_m' => 2000,
                'dropoff_lat' => 16.8667,
                'dropoff_lng' => 96.1950,
                'dropoff_address' => 'Shwedagon Pagoda, Yangon',
                'dropoff_radius_m' => 1500,
                'fare' => 5000,
                'sort_order' => 2,
            ],
            [
                'code' => 'YGN-SULE-HLAING',
                'name' => 'Sule ↔ Hlaing',
                'pickup_lat' => 16.7746,
                'pickup_lng' => 96.1594,
                'pickup_address' => 'Sule Pagoda, Yangon',
                'pickup_radius_m' => 3000,
                'dropoff_lat' => 16.8499,
                'dropoff_lng' => 96.1278,
                'dropoff_address' => 'Hlaing Township, Yangon',
                'dropoff_radius_m' => 2000,
                'fare' => 7000,
                'sort_order' => 3,
            ],
        ];

        foreach ($routes as $route) {
            TaxiFixedRoute::query()->updateOrCreate(
                ['code' => $route['code']],
                $route + [
                    'vehicle_type_id' => null,
                    'currency' => $currency,
                    'bidirectional' => true,
                    'is_active' => true,
                ],
            );
        }
    }

    private function seedDemoDrivers(): void
    {
        $drivers = [
            ['phone' => '+959100000003', 'name' => 'Ko Min', 'type' => 'economy', 'plate' => 'YGN 2A-1234', 'make' => 'Toyota', 'model' => 'Corolla', 'color' => 'White', 'lat' => 16.7805, 'lng' => 96.1605],
            ['phone' => '+959100000004', 'name' => 'Ko Zaw', 'type' => 'comfort', 'plate' => 'YGN 3B-5678', 'make' => 'Honda', 'model' => 'Civic', 'color' => 'Silver', 'lat' => 16.7714, 'lng' => 96.1540],
            ['phone' => '+959100000005', 'name' => 'Ma Thiri', 'type' => 'bike', 'plate' => 'YGN 9C-9012', 'make' => 'Honda', 'model' => 'Wave', 'color' => 'Black', 'lat' => 16.7748, 'lng' => 96.1508],
        ];

        foreach ($drivers as $demo) {
            $user = User::query()->byPhone($demo['phone'])->first();

            if ($user === null) {
                $user = User::query()->create([
                    'phone' => $demo['phone'],
                    'name' => $demo['name'],
                ]);
            }

            $type = TaxiVehicleType::query()->where('code', $demo['type'])->firstOrFail();

            TaxiDriver::query()->updateOrCreate(
                ['user_id' => $user->id],
                [
                    'status' => TaxiDriver::STATUS_APPROVED,
                    'online' => true,
                    'vehicle_type_id' => $type->id,
                    'vehicle_make' => $demo['make'],
                    'vehicle_model' => $demo['model'],
                    'vehicle_color' => $demo['color'],
                    'vehicle_year' => 2020,
                    'plate_number' => $demo['plate'],
                    'license_number' => 'LIC-'.str_pad((string) $user->id, 6, '0', STR_PAD_LEFT),
                    'service_area' => 'Yangon',
                    'current_lat' => $demo['lat'],
                    'current_lng' => $demo['lng'],
                    'location_updated_at' => now(),
                    'last_online_at' => now(),
                    'approved_at' => now(),
                ],
            );
        }

        $rider = User::query()->byPhone('+959100000001')->first();

        if ($rider !== null) {
            TaxiSavedPlace::query()->updateOrCreate(
                ['user_id' => $rider->id, 'type' => TaxiSavedPlace::TYPE_HOME],
                [
                    'label' => 'Home',
                    'address' => 'Sule, Yangon',
                    'latitude' => 16.7746,
                    'longitude' => 96.1594,
                ],
            );

            TaxiSavedPlace::query()->updateOrCreate(
                ['user_id' => $rider->id, 'type' => TaxiSavedPlace::TYPE_WORK],
                [
                    'label' => 'Work',
                    'address' => 'Hlaing Township, Yangon',
                    'latitude' => 16.8499,
                    'longitude' => 96.1278,
                ],
            );
        }
    }
}
