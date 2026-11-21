<?php

namespace Tests\Feature;

use App\Modules\Taxi\Models\TaxiSavedPlace;
use App\Modules\Users\Models\User;
use Database\Seeders\TaxiSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TaxiPlacesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(TaxiSeeder::class);
        config([
            'atutu.taxi.map.geocoding.enabled' => true,
            'atutu.taxi.map.geocoding.country_codes' => 'mm',
        ]);
    }

    private function rider(): User
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        return $user;
    }

    public function test_search_returns_saved_places_landmarks_and_remote_results(): void
    {
        $user = $this->rider();

        TaxiSavedPlace::query()->create([
            'user_id' => $user->id,
            'label' => 'Shwedagon Home',
            'type' => TaxiSavedPlace::TYPE_CUSTOM,
            'address' => 'Shwedagon Pagoda Road, Yangon',
            'latitude' => 16.7983,
            'longitude' => 96.1497,
        ]);

        Http::fake([
            'nominatim.openstreetmap.org/search*' => Http::response([
                [
                    'display_name' => 'Bogyoke Aung San Market, Pabedan, Yangon, Myanmar',
                    'lat' => '16.7796',
                    'lon' => '96.1553',
                    'osm_type' => 'way',
                    'osm_id' => 12345,
                    'name' => 'Bogyoke Aung San Market',
                ],
            ], 200),
        ]);

        $response = $this->getJson('/api/taxi/places?q=yangon&lat=16.8409&lng=96.1735');

        $response->assertOk();
        $places = $response->json('data');
        $this->assertNotEmpty($places);
        $this->assertContains('saved', array_column($places, 'source'));
        $this->assertContains('landmark', array_column($places, 'source'));
        $this->assertContains('geocode', array_column($places, 'source'));

        $saved = collect($places)->firstWhere('source', 'saved');
        $this->assertSame('Shwedagon Home', $saved['label']);
        $this->assertNotNull($saved['distance_km']);

        Http::assertSent(function ($request) {
            return str_contains($request->url(), '/search')
                && $request['countrycodes'] === 'mm'
                && str_contains((string) $request->header('User-Agent')[0], 'Atutu');
        });
    }

    public function test_search_still_works_when_the_geocoder_fails(): void
    {
        $this->rider();

        Http::fake([
            'nominatim.openstreetmap.org/search*' => Http::response('upstream error', 500),
        ]);

        $response = $this->getJson('/api/taxi/places?q=sule');

        $response->assertOk();
        $places = collect($response->json('data'));

        $this->assertTrue($places->contains(fn (array $place) => $place['label'] === 'Sule Pagoda'));
        $this->assertNull($places->firstWhere('source', 'geocode'));
    }

    public function test_reverse_geocoding_returns_the_nearest_saved_place(): void
    {
        $user = $this->rider();

        TaxiSavedPlace::query()->create([
            'user_id' => $user->id,
            'label' => 'Office',
            'type' => TaxiSavedPlace::TYPE_WORK,
            'address' => 'Kabar Aye Pagoda Road, Yangon',
            'latitude' => 16.8200,
            'longitude' => 96.1500,
        ]);

        Http::fake();

        $response = $this->getJson('/api/taxi/places/reverse?lat=16.82003&lng=96.15002');

        $response->assertOk()
            ->assertJsonPath('place.label', 'Office')
            ->assertJsonPath('place.source', 'saved');
    }

    public function test_reverse_geocoding_uses_the_provider_and_caches_the_answer(): void
    {
        $this->rider();

        Http::fake([
            'nominatim.openstreetmap.org/reverse*' => Http::response([
                'display_name' => '19th Street, Latha, Yangon, Myanmar',
                'name' => '19th Street',
                'address' => ['road' => '19th Street'],
            ], 200),
        ]);

        $first = $this->getJson('/api/taxi/places/reverse?lat=16.78000&lng=96.15800');
        $second = $this->getJson('/api/taxi/places/reverse?lat=16.78000&lng=96.15800');

        $first->assertOk()->assertJsonPath('place.label', '19th Street');
        $second->assertOk()->assertJsonPath('place.label', '19th Street');

        Http::assertSentCount(1);
    }

    public function test_reverse_geocoding_falls_back_to_coordinates(): void
    {
        $this->rider();

        Http::fake([
            'nominatim.openstreetmap.org/reverse*' => Http::response('down', 503),
        ]);

        $response = $this->getJson('/api/taxi/places/reverse?lat=16.90000&lng=96.20000');

        $response->assertOk()
            ->assertJsonPath('place.label', 'Dropped pin')
            ->assertJsonPath('place.source', 'pin')
            ->assertJsonPath('place.address', '16.90000, 96.20000');
    }

    public function test_place_search_validates_the_query(): void
    {
        $this->rider();

        $this->getJson('/api/taxi/places?q=a')->assertStatus(422);
        $this->getJson('/api/taxi/places/reverse?lat=95&lng=96')->assertStatus(422);
    }

    public function test_guest_cannot_use_place_lookup(): void
    {
        $this->getJson('/api/taxi/places?q=yangon')->assertUnauthorized();
        $this->getJson('/api/taxi/places/reverse?lat=16.8&lng=96.1')->assertUnauthorized();
    }
}
