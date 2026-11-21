<?php

namespace Tests\Feature;

use App\Modules\Devices\Models\Device;
use App\Modules\Devices\Models\DeviceLocation;
use App\Modules\Shared\Support\GeoService;
use App\Modules\Shared\Support\LocationContext;
use App\Modules\Shared\Support\LocationResolver;
use App\Modules\Users\Http\Resources\UserResource;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SharedLocationTest extends TestCase
{
    use RefreshDatabase;

    public function test_geo_service_measures_distance_and_bounds_a_radius(): void
    {
        $geo = app(GeoService::class);

        $yangonToMandalay = $geo->distanceKm(16.8409, 96.1735, 21.9588, 96.0891);

        $this->assertGreaterThan(550, $yangonToMandalay);
        $this->assertLessThan(600, $yangonToMandalay);

        $box = $geo->boundingBox(16.8409, 96.1735, 10);

        $this->assertLessThan(16.8409, $box['min_lat']);
        $this->assertGreaterThan(16.8409, $box['max_lat']);
        $this->assertLessThan(96.1735, $box['min_lng']);
        $this->assertGreaterThan(96.1735, $box['max_lng']);
    }

    public function test_profile_location_accepts_coordinates_and_city(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->patchJson('/api/v1/me', [
            'latitude' => 16.7746,
            'longitude' => 96.1594,
            'city' => 'Yangon',
        ])->assertOk()
            ->assertJsonPath('data.location_city', 'Yangon');

        $fresh = $user->fresh();

        $this->assertEqualsWithDelta(16.7746, (float) $fresh->location_lat, 1e-6);
        $this->assertEqualsWithDelta(96.1594, (float) $fresh->location_lng, 1e-6);
        $this->assertSame('Yangon', $fresh->location_city);
        $this->assertNotNull($fresh->location_updated_at);

        $stored = DB::table('users')->where('id', $user->id)->value('location_lat');

        $this->assertNotSame('16.7746', $stored);
        $this->assertStringStartsWith('enc:v1:', (string) $stored);
    }

    public function test_profile_location_requires_both_coordinates(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $response = $this->patchJson('/api/v1/me', ['latitude' => 16.7746])
            ->assertUnprocessable();

        $this->assertArrayHasKey('longitude', (array) $response->json('error.details'));
    }

    public function test_coordinates_are_only_exposed_to_the_profile_owner(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->patchJson('/api/v1/me', [
            'latitude' => 16.7746,
            'longitude' => 96.1594,
            'city' => 'Yangon',
        ])->assertOk()
            ->assertJsonPath('data.location_city', 'Yangon')
            ->assertJsonPath('data.location_lat', 16.7746);

        $request = Request::create('/api/v1/users/'.$user->id);
        $request->setUserResolver(fn () => User::factory()->create());

        $public = (new UserResource($user->fresh()))->resolve($request);

        $this->assertSame('Yangon', $public['location_city']);
        $this->assertArrayNotHasKey('location_lat', $public);
        $this->assertArrayNotHasKey('location_lng', $public);
    }

    public function test_resolver_prefers_request_then_profile_then_device_then_default(): void
    {
        $resolver = app(LocationResolver::class);

        $default = $resolver->resolve($this->requestFor(null));
        $this->assertSame(LocationContext::SOURCE_DEFAULT, $default->source);
        $this->assertTrue($default->hasCoordinates());
        $this->assertFalse($default->isUserDerived());

        $profile = User::factory()->create(['location_city' => 'Mandalay']);
        $this->assertSame('Mandalay', $resolver->resolve($this->requestFor($profile))->city);

        $requested = $resolver->resolve($this->requestFor($profile, [
            'latitude' => 16.7746,
            'longitude' => 96.1594,
        ]));
        $this->assertSame(LocationContext::SOURCE_REQUEST, $requested->source);
        $this->assertEqualsWithDelta(16.7746, $requested->latitude, 1e-6);
        $this->assertSame('Yangon', $requested->city);

        $deviceUser = User::factory()->create();
        $device = Device::query()->create([
            'user_id' => $deviceUser->id,
            'install_id' => 'install-'.$deviceUser->id,
            'uninstall_secret' => 'secret-'.$deviceUser->id,
            'platform' => 'android',
            'first_seen_at' => now()->subHour(),
            'last_seen_at' => now()->subMinute(),
        ]);

        DeviceLocation::query()->create([
            'device_id' => $device->id,
            'user_id' => $deviceUser->id,
            'latitude' => 16.7830,
            'longitude' => 96.1650,
            'accuracy' => 25,
            'captured_at' => now()->subMinutes(5),
        ]);

        $fromDevice = $resolver->resolve($this->requestFor($deviceUser));
        $this->assertSame(LocationContext::SOURCE_DEVICE, $fromDevice->source);
        $this->assertEqualsWithDelta(16.7830, $fromDevice->latitude, 1e-6);
        $this->assertSame('Yangon', $fromDevice->city);
    }

    public function test_stale_or_inaccurate_device_pings_are_ignored(): void
    {
        $resolver = app(LocationResolver::class);
        $user = User::factory()->create();
        $device = Device::query()->create([
            'user_id' => $user->id,
            'install_id' => 'install-'.$user->id,
            'uninstall_secret' => 'secret-'.$user->id,
            'platform' => 'android',
            'first_seen_at' => now()->subDay(),
            'last_seen_at' => now()->subMinute(),
        ]);

        DeviceLocation::query()->create([
            'device_id' => $device->id,
            'user_id' => $user->id,
            'latitude' => 16.7830,
            'longitude' => 96.1650,
            'accuracy' => 25,
            'captured_at' => now()->subHours(6),
        ]);

        $this->assertFalse($resolver->forUser($user)->hasCoordinates());

        DeviceLocation::query()->create([
            'device_id' => $device->id,
            'user_id' => $user->id,
            'latitude' => 16.7830,
            'longitude' => 96.1650,
            'accuracy' => 5000,
            'captured_at' => now(),
        ]);

        $this->assertFalse($resolver->forUser($user)->hasCoordinates());
    }

    private function requestFor(?User $user, array $input = []): Request
    {
        $request = Request::create('/test', 'GET', $input);
        $request->setUserResolver(fn () => $user);

        return $request;
    }
}
