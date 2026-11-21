<?php

namespace Tests\Feature;

use App\Modules\Devices\Models\Device;
use App\Modules\Devices\Models\DeviceLocation;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DeviceLocationTrackingTest extends TestCase
{
    use RefreshDatabase;

    private function claimedDevice(User $user, string $installId = 'install-abc12345'): Device
    {
        $this->postJson('/api/devices/install', [
            'install_id' => $installId,
            'platform' => 'android',
        ])->assertCreated();

        Sanctum::actingAs($user);

        $this->postJson('/api/devices/claim', [
            'install_id' => $installId,
        ])->assertOk();

        return Device::query()->where('install_id', $installId)->firstOrFail();
    }

    public function test_a_claimed_device_can_upload_screen_locations(): void
    {
        $user = User::factory()->create();
        $device = $this->claimedDevice($user);

        $this->postJson('/api/devices/locations', [
            'install_id' => $device->install_id,
            'locations' => [
                [
                    'screen' => 'nearby',
                    'latitude' => 16.8409,
                    'longitude' => 96.1735,
                    'accuracy' => 12.5,
                    'captured_at' => now()->subMinute()->toIso8601String(),
                ],
                [
                    'screen' => 'chat',
                    'latitude' => 16.8410,
                    'longitude' => 96.1736,
                ],
            ],
        ])
            ->assertOk()
            ->assertJsonPath('accepted', 2);

        $this->assertSame(2, DeviceLocation::query()->count());

        $this->assertDatabaseHas('device_locations', [
            'device_id' => $device->id,
            'user_id' => $user->id,
            'screen' => 'nearby',
            'ip_address' => '127.0.0.1',
        ]);
    }

    public function test_location_coordinates_are_validated(): void
    {
        $user = User::factory()->create();
        $device = $this->claimedDevice($user);

        $this->postJson('/api/devices/locations', [
            'install_id' => $device->install_id,
            'locations' => [
                ['screen' => 'chats', 'latitude' => 120, 'longitude' => 96.17],
            ],
        ])->assertUnprocessable();

        $this->postJson('/api/devices/locations', [
            'install_id' => $device->install_id,
            'locations' => [
                ['screen' => 'chats', 'latitude' => 16.84, 'longitude' => 200],
            ],
        ])->assertUnprocessable();

        $this->assertSame(0, DeviceLocation::query()->count());
    }

    public function test_locations_cannot_be_written_to_another_users_device(): void
    {
        $owner = User::factory()->create();
        $device = $this->claimedDevice($owner, 'install-owner12345');

        $intruder = User::factory()->create();
        Sanctum::actingAs($intruder);

        $this->postJson('/api/devices/locations', [
            'install_id' => $device->install_id,
            'locations' => [
                ['screen' => 'chats', 'latitude' => 16.84, 'longitude' => 96.17],
            ],
        ])->assertNotFound();

        $this->assertSame(0, DeviceLocation::query()->count());
    }

    public function test_old_location_pings_are_pruned(): void
    {
        $user = User::factory()->create();
        $device = $this->claimedDevice($user);

        DeviceLocation::query()->create([
            'device_id' => $device->id,
            'user_id' => $user->id,
            'screen' => 'old',
            'latitude' => 16.84,
            'longitude' => 96.17,
            'captured_at' => now()->subDays(120),
            'created_at' => now()->subDays(120),
        ]);

        DeviceLocation::query()->create([
            'device_id' => $device->id,
            'user_id' => $user->id,
            'screen' => 'recent',
            'latitude' => 16.84,
            'longitude' => 96.17,
            'captured_at' => now(),
            'created_at' => now(),
        ]);

        $this->artisan('devices:prune-locations')->assertExitCode(0);

        $this->assertSame(1, DeviceLocation::query()->count());
        $this->assertDatabaseHas('device_locations', ['screen' => 'recent']);
    }
}
