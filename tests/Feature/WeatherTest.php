<?php

namespace Tests\Feature;

use App\Modules\Weather\Console\Commands\MonitorHazards;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WeatherTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Http::fake(['*' => Http::response(['error' => true], 500)]);
    }

    public function test_it_falls_back_to_a_labelled_sample_forecast(): void
    {
        $response = $this->getJson('/api/weather?city=yangon')->assertOk();

        $response
            ->assertJsonPath('source', 'sample')
            ->assertJsonPath('location.key', 'yangon');

        $this->assertNotEmpty($response->json('notice'));
        $this->assertCount(7, $response->json('daily'));
        $this->assertCount(24, $response->json('hourly'));
        $this->assertNotEmpty($response->json('cities'));
    }

    public function test_it_returns_503_when_the_fallback_is_disabled(): void
    {
        config(['weather.sample_fallback' => false]);

        $this->getJson('/api/weather?city=yangon')->assertStatus(503);
    }

    public function test_it_validates_coordinate_pairs(): void
    {
        $this->getJson('/api/weather?latitude=16.8')->assertStatus(422);
    }

    public function test_it_accepts_live_coordinates(): void
    {
        $response = $this->getJson('/api/weather?latitude=16.84&longitude=96.17')->assertOk();

        $this->assertSame(16.84, (float) $response->json('location.latitude'));
    }

    public function test_the_scheduled_monitor_leaves_a_summary_for_every_city(): void
    {
        $this->artisan('weather:monitor')->assertSuccessful();

        $snapshot = Cache::get(MonitorHazards::CACHE_KEY);

        $this->assertIsArray($snapshot);
        $this->assertCount(count(config('weather.cities')), $snapshot['cities']);
        $this->assertArrayHasKey('yangon', $snapshot['cities']);
        $this->assertArrayHasKey('total', $snapshot['cities']['yangon']['alerts']);
    }
}
