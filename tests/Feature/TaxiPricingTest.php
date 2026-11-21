<?php

namespace Tests\Feature;

use App\Modules\Settings\Services\SettingsRepository;
use App\Modules\Taxi\Models\TaxiVehicleType;
use App\Modules\Taxi\Services\TaxiPlatformSettings;
use App\Modules\Taxi\Services\TaxiPricingService;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class TaxiPricingTest extends TestCase
{
    use RefreshDatabase;

    private function type(array $overrides = []): TaxiVehicleType
    {
        return TaxiVehicleType::query()->create([
            'code' => 'economy',
            'name' => 'Economy',
            'capacity' => 4,
            'base_fare' => 500,
            'per_km_fare' => 300,
            'per_minute_fare' => 0,
            'minimum_fare' => 0,
            'cancellation_fee' => 0,
            'waiting_per_minute' => 0,
            'currency' => 'ATT',
            'is_active' => true,
            ...$overrides,
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'atutu.taxi.rounding_step' => 1,
            'atutu.taxi.night.enabled' => false,
            'atutu.taxi.peak.enabled' => false,
            'atutu.taxi.weather_surcharge_bps' => 0,
        ]);
    }

    public function test_long_distance_tier_and_fare_cap_are_applied(): void
    {
        $type = $this->type([
            'long_distance_after_km' => 10,
            'long_distance_per_km_fare' => 200,
            'max_fare' => 4000,
        ]);

        $pricing = app(TaxiPricingService::class);
        $fare = $pricing->calculate($type, 15, 0);

        $this->assertSame(4000, $fare['distance_fare']);
        $this->assertSame(500, $fare['fare_cap_adjustment']);
        $this->assertSame(4000, $fare['fare_portion']);
        $this->assertSame(4000, $fare['total_fare']);
        $this->assertSame(5.0, $fare['long_distance_km']);
    }

    public function test_night_and_peak_surcharges_follow_their_windows(): void
    {
        config([
            'atutu.taxi.night.enabled' => true,
            'atutu.taxi.night.starts_at' => '22:00',
            'atutu.taxi.night.ends_at' => '05:00',
            'atutu.taxi.night.surcharge_bps' => 1000,
            'atutu.taxi.peak.enabled' => true,
            'atutu.taxi.peak.starts_at' => '17:00',
            'atutu.taxi.peak.ends_at' => '20:00',
            'atutu.taxi.peak.surcharge_bps' => 500,
        ]);

        $type = $this->type([
            'per_km_fare' => 0,
            'base_fare' => 1000,
        ]);

        $pricing = app(TaxiPricingService::class);

        $peak = $pricing->calculate($type, 1, 0, 'metered', 1.0, null, null, Carbon::parse('2026-11-17 18:00'));
        $this->assertSame(50, $peak['peak_surcharge']);
        $this->assertSame(0, $peak['night_surcharge']);
        $this->assertSame(1050, $peak['total_fare']);

        $night = $pricing->calculate($type, 1, 0, 'metered', 1.0, null, null, Carbon::parse('2026-11-17 23:00'));
        $this->assertSame(100, $night['night_surcharge']);
        $this->assertSame(0, $night['peak_surcharge']);
        $this->assertSame(1100, $night['total_fare']);
    }

    public function test_vehicle_type_can_override_the_peak_rate(): void
    {
        config([
            'atutu.taxi.peak.enabled' => true,
            'atutu.taxi.peak.starts_at' => '17:00',
            'atutu.taxi.peak.ends_at' => '20:00',
            'atutu.taxi.peak.surcharge_bps' => 500,
        ]);

        $type = $this->type([
            'per_km_fare' => 0,
            'base_fare' => 1000,
            'peak_surcharge_bps' => 1200,
        ]);

        $fare = app(TaxiPricingService::class)->calculate(
            $type,
            1,
            0,
            'metered',
            1.0,
            null,
            null,
            Carbon::parse('2026-11-17 18:00'),
        );

        $this->assertSame(120, $fare['peak_surcharge']);
        $this->assertSame(1120, $fare['total_fare']);
    }

    public function test_kilometre_mode_can_use_its_own_per_km_rate(): void
    {
        $type = $this->type(['kilometre_fare' => 450]);
        $pricing = app(TaxiPricingService::class);

        $fare = $pricing->calculate($type, 10, 30, 'kilometre');

        $this->assertSame(4500, $fare['distance_fare']);
        $this->assertSame(4500, $fare['total_fare']);
        $this->assertSame(0, $fare['time_fare']);

        $fallback = $this->type(['code' => 'sedan', 'name' => 'Sedan']);
        $fare = $pricing->calculate($fallback, 10, 30, 'kilometre');

        $this->assertSame(3000, $fare['distance_fare']);
    }

    public function test_saved_platform_settings_override_runtime_config(): void
    {
        app(SettingsRepository::class)->setMany([
            'taxi.rounding_step' => 100,
            'taxi.night.starts_at' => '21:30',
        ], 'taxi');

        app(TaxiPlatformSettings::class)->apply();

        $this->assertSame(100, config('atutu.taxi.rounding_step'));
        $this->assertSame('21:30', config('atutu.taxi.night.starts_at'));
    }

    public function test_admin_pricing_pages_render_and_rules_save(): void
    {
        $type = $this->type();
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->get(route('admin.taxi.vehicle-types'))
            ->assertOk()
            ->assertSee('Long distance')
            ->assertSee('Fare calculator');

        $this->actingAs($admin)
            ->get(route('admin.taxi.pricing-rules'))
            ->assertOk()
            ->assertSee('Pricing engine');

        $this->actingAs($admin)
            ->get(route('admin.taxi.fare-calculator', [
                'vehicle_type_id' => $type->id,
                'distance_km' => 8,
            ]))
            ->assertOk()
            ->assertSee('Fare breakdown');

        $settings = [];

        foreach (TaxiPlatformSettings::fields() as $key => $field) {
            $value = app(TaxiPlatformSettings::class)->values()[$key];

            if (($field['type'] ?? 'text') === 'boolean') {
                $value = $value ? '1' : '0';
            }

            data_set($settings, $key, $value);
        }

        data_set($settings, 'rounding_step', 100);

        $this->actingAs($admin)
            ->put(route('admin.taxi.pricing-rules.update'), ['settings' => $settings])
            ->assertRedirect(route('admin.taxi.pricing-rules'));

        $this->assertSame(100, (int) app(SettingsRepository::class)->get('taxi.rounding_step'));
    }
}
