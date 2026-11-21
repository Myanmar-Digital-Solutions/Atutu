<?php

namespace Tests\Feature;

use App\Modules\Shared\Models\City;
use App\Modules\Shared\Models\Country;
use App\Modules\Users\Models\User;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\MarketsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MarketsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(CurrencySeeder::class);
        $this->seed(MarketsSeeder::class);
    }

    public function test_markets_directory_lists_the_four_launch_markets_with_cities(): void
    {
        $this->getJson('/api/v1/markets')
            ->assertOk()
            ->assertJsonCount(4, 'data.countries')
            ->assertJsonPath('data.countries.0.code', 'MM')
            ->assertJsonPath('data.countries.0.currency', 'MMK')
            ->assertJsonPath('data.countries.1.code', 'TH')
            ->assertJsonPath('data.countries.1.currency', 'THB')
            ->assertJsonPath('data.countries.2.currency', 'SGD')
            ->assertJsonPath('data.countries.3.currency', 'MYR')
            ->assertJsonFragment(['slug' => 'yangon'])
            ->assertJsonFragment(['slug' => 'chiang-mai'])
            ->assertJsonFragment(['slug' => 'kuala-lumpur']);
    }

    public function test_legacy_api_prefix_serves_the_same_directory(): void
    {
        $this->getJson('/api/markets')
            ->assertOk()
            ->assertJsonCount(4, 'countries');
    }

    public function test_country_header_resolves_the_market_and_module_currency(): void
    {
        $this->getJson('/api/v1/market', ['X-Atutu-Country' => 'TH'])
            ->assertOk()
            ->assertJsonPath('data.country_code', 'TH')
            ->assertJsonPath('data.currency', 'THB')
            ->assertJsonPath('data.city_slug', 'bangkok')
            ->assertJsonPath('data.source', 'header');

        // Prices follow the market; the money the platform holds stays ATT.
        $this->assertSame('ATT', config('atutu.wallet.currency'));
        $this->assertSame('ATT', config('atutu.payments.currency'));
        $this->assertSame('THB', config('atutu.shop.currency'));
        $this->assertSame('THB', config('atutu.taxi.currency'));

        // A later request without headers must fall back to the default market.
        $this->getJson('/api/v1/market')
            ->assertOk()
            ->assertJsonPath('data.country_code', 'MM')
            ->assertJsonPath('data.currency', 'MMK');

        $this->assertSame('MMK', config('atutu.shop.currency'));
    }

    public function test_city_header_picks_a_city_in_the_selected_country(): void
    {
        $this->getJson('/api/v1/market', [
            'X-Atutu-Country' => 'TH',
            'X-Atutu-City' => 'chiang-mai',
        ])
            ->assertOk()
            ->assertJsonPath('data.city_slug', 'chiang-mai')
            ->assertJsonPath('data.city_name', 'Chiang Mai')
            ->assertJsonPath('data.timezone', 'Asia/Bangkok');
    }

    public function test_accept_language_picks_a_supported_locale(): void
    {
        $this->getJson('/api/v1/market', [
            'X-Atutu-Country' => 'TH',
            'Accept-Language' => 'en-US,en;q=0.9',
        ])
            ->assertOk()
            ->assertJsonPath('data.locale', 'en');
    }

    public function test_unknown_country_header_is_rejected(): void
    {
        $this->getJson('/api/v1/market', ['X-Atutu-Country' => 'ZZ'])
            ->assertStatus(422);
    }

    public function test_city_outside_the_selected_country_is_rejected(): void
    {
        $this->getJson('/api/v1/market', [
            'X-Atutu-Country' => 'TH',
            'X-Atutu-City' => 'yangon',
        ])
            ->assertStatus(422);
    }

    public function test_profile_country_and_city_resolve_without_headers(): void
    {
        $user = User::factory()->create();
        $user->forceFill([
            'country_code' => 'SG',
            'city_id' => City::query()->where('slug', 'singapore')->value('id'),
        ])->save();

        Sanctum::actingAs($user);

        $this->getJson('/api/v1/market')
            ->assertOk()
            ->assertJsonPath('data.country_code', 'SG')
            ->assertJsonPath('data.currency', 'SGD')
            ->assertJsonPath('data.city_slug', 'singapore')
            ->assertJsonPath('data.source', 'profile');
    }

    public function test_header_overrides_the_profile_market(): void
    {
        $user = User::factory()->create();
        $user->forceFill(['country_code' => 'SG'])->save();

        Sanctum::actingAs($user);

        $this->getJson('/api/v1/market', ['X-Atutu-Country' => 'MY'])
            ->assertOk()
            ->assertJsonPath('data.country_code', 'MY')
            ->assertJsonPath('data.currency', 'MYR')
            ->assertJsonPath('data.source', 'header');
    }

    public function test_phone_dial_code_infers_the_market_when_no_country_is_saved(): void
    {
        $user = User::factory()->create(['phone' => '+66812345678']);
        $user->forceFill(['country_code' => null, 'city_id' => null])->save();

        Sanctum::actingAs($user);

        $this->getJson('/api/v1/market')
            ->assertOk()
            ->assertJsonPath('data.country_code', 'TH')
            ->assertJsonPath('data.currency', 'THB')
            ->assertJsonPath('data.source', 'profile');
    }

    public function test_without_a_market_directory_the_platform_default_is_used(): void
    {
        City::query()->delete();
        Country::query()->delete();

        $this->getJson('/api/v1/market')
            ->assertOk()
            ->assertJsonPath('data.country_code', 'MM')
            ->assertJsonPath('data.currency', 'MMK')
            ->assertJsonPath('data.source', 'default');
    }
}
