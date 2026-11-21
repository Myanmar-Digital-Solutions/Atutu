<?php

namespace Tests\Feature;

use App\Modules\Taxi\Models\TaxiVehicleType;
use App\Modules\Taxi\Services\TaxiPlatformSettings;
use App\Modules\Users\Models\User;
use Database\Seeders\TaxiSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Tests\TestCase;

class AdminTaxiPricingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(TaxiSeeder::class);
    }

    private function admin(): User
    {
        return User::factory()->admin()->create();
    }

    private function type(string $code = 'economy'): TaxiVehicleType
    {
        return TaxiVehicleType::query()->where('code', $code)->firstOrFail();
    }

    /**
     * @return array{settings: array<string, mixed>}
     */
    private function rulesPayload(): array
    {
        $values = app(TaxiPlatformSettings::class)->values();
        $payload = ['settings' => []];

        foreach (TaxiPlatformSettings::fields() as $key => $field) {
            Arr::set($payload['settings'], $key, $values[$key] ?? null);
        }

        return $payload;
    }

    public function test_guests_and_non_admins_cannot_open_pricing_tools(): void
    {
        $this->get(route('admin.taxi.pricing-rules'))->assertRedirect(route('admin.login'));
        $this->get(route('admin.taxi.fare-calculator'))->assertRedirect(route('admin.login'));
        $this->get(route('admin.taxi.vehicle-types'))->assertRedirect(route('admin.login'));

        $user = User::factory()->create();

        $this->actingAs($user)->get(route('admin.taxi.pricing-rules'))->assertForbidden();
        $this->actingAs($user)->get(route('admin.taxi.fare-calculator'))->assertForbidden();
        $this->actingAs($user)->get(route('admin.taxi.vehicle-types'))->assertForbidden();
    }

    public function test_admin_can_review_pricing_rules_and_vehicle_fares(): void
    {
        $this->actingAs($this->admin());

        $this->get(route('admin.taxi.pricing-rules'))
            ->assertOk()
            ->assertSee('Pricing engine')
            ->assertSee('Rates &amp; rounding', false)
            ->assertSee('Road distance factor')
            ->assertSee('Night, peak and weather surcharges')
            ->assertSee('Save pricing rules');

        $this->get(route('admin.taxi.vehicle-types'))
            ->assertOk()
            ->assertSee('>5 km<', false)
            ->assertSee('>10 km<', false)
            ->assertSee('Pricing rules')
            ->assertSee('Fare calculator');
    }

    public function test_fare_calculator_prices_a_distance_with_the_saved_rules(): void
    {
        $type = $this->type();

        $this->actingAs($this->admin())
            ->get(route('admin.taxi.fare-calculator', [
                'vehicle_type_id' => $type->id,
                'distance_km' => 10,
                'duration_minutes' => 20,
                'fare_mode' => TaxiVehicleType::MODE_METERED,
                'surge' => 1,
                'at' => '2026-11-17 08:00',
            ]))
            ->assertOk()
            ->assertSee('Fare breakdown')
            ->assertSee('Distance fare')
            ->assertSee('Rider pays')
            ->assertSee('Platform commission')
            // 2500 base + 10 x 900 km + 20 x 100 minutes, rounded up to 50.
            ->assertSee('13,500');
    }

    public function test_admin_can_save_pricing_rules_that_override_config(): void
    {
        $payload = $this->rulesPayload();
        Arr::set($payload['settings'], 'rounding_step', 100);
        Arr::set($payload['settings'], 'night.starts_at', '21:30');
        Arr::set($payload['settings'], 'surge_enabled', false);

        $this->actingAs($this->admin())
            ->put(route('admin.taxi.pricing-rules.update'), $payload)
            ->assertRedirect(route('admin.taxi.pricing-rules'))
            ->assertSessionHasNoErrors();

        $settings = app(TaxiPlatformSettings::class);

        $this->assertSame(100, $settings->values()['rounding_step']);

        $settings->apply();

        $this->assertSame(100, config('atutu.taxi.rounding_step'));
        $this->assertSame('21:30', config('atutu.taxi.night.starts_at'));
        $this->assertFalse(config('atutu.taxi.surge_enabled'));
    }

    public function test_pricing_rules_reject_a_maximum_surge_below_the_minimum(): void
    {
        $payload = $this->rulesPayload();
        Arr::set($payload['settings'], 'surge_min_multiplier', 2.0);
        Arr::set($payload['settings'], 'surge_max_multiplier', 1.5);

        $this->actingAs($this->admin())
            ->put(route('admin.taxi.pricing-rules.update'), $payload)
            ->assertSessionHasErrors('settings.surge_max_multiplier');
    }

    public function test_admin_can_set_long_distance_tiers_and_a_fare_cap(): void
    {
        $type = $this->type();

        $this->actingAs($this->admin())
            ->put(route('admin.taxi.vehicle-types.update', $type), [
                'name' => 'Economy',
                'capacity' => 4,
                'base_fare' => 2500,
                'per_km_fare' => 900,
                'kilometre_fare' => 1200,
                'per_minute_fare' => 100,
                'minimum_fare' => 3500,
                'cancellation_fee' => 1000,
                'waiting_per_minute' => 150,
                'long_distance_after_km' => 15,
                'long_distance_per_km_fare' => 700,
                'max_fare' => 60000,
                'peak_surcharge_bps' => 500,
                'fare_modes' => [TaxiVehicleType::MODE_METERED, TaxiVehicleType::MODE_KILOMETRE],
                'default_fare_mode' => TaxiVehicleType::MODE_KILOMETRE,
                'luggage_fee' => 500,
                'is_active' => 1,
            ])
            ->assertRedirect(route('admin.taxi.vehicle-types'))
            ->assertSessionHasNoErrors();

        $type->refresh();

        $this->assertSame(15.0, (float) $type->long_distance_after_km);
        $this->assertSame(700, (int) $type->long_distance_per_km_fare);
        $this->assertSame(1200, $type->kilometreFare());
        $this->assertSame(60000, (int) $type->max_fare);
        $this->assertSame(500, $type->peakSurchargeBps());
        $this->assertSame(500, (int) $type->luggage_fee);
        $this->assertSame([TaxiVehicleType::MODE_METERED, TaxiVehicleType::MODE_KILOMETRE], $type->fareModes());
        $this->assertSame(TaxiVehicleType::MODE_KILOMETRE, $type->defaultFareMode());
    }

    public function test_fare_cap_cannot_drop_below_the_minimum_fare(): void
    {
        $type = $this->type();

        $this->actingAs($this->admin())
            ->put(route('admin.taxi.vehicle-types.update', $type), [
                'name' => 'Economy',
                'capacity' => 4,
                'base_fare' => 2500,
                'per_km_fare' => 900,
                'per_minute_fare' => 100,
                'minimum_fare' => 3500,
                'cancellation_fee' => 1000,
                'waiting_per_minute' => 150,
                'max_fare' => 1000,
                'is_active' => 1,
            ])
            ->assertSessionHasErrors('max_fare');
    }
}
