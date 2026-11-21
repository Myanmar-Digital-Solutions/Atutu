<?php

namespace Tests\Feature;

use App\Modules\Devices\Models\Device;
use App\Modules\Devices\Models\DeviceLocation;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DeviceTrackingTest extends TestCase
{
    use RefreshDatabase;

    public function test_installing_the_app_creates_a_device_with_a_secret(): void
    {
        $response = $this->postJson('/api/devices/install', [
            'install_id' => 'install-abc12345',
            'platform' => 'android',
            'device_name' => 'Pixel 8',
            'device_model' => 'Pixel 8 Pro',
            'manufacturer' => 'Google',
            'os_version' => '15',
            'app_version' => '1.2.0',
            'push_token' => 'push-token-1',
        ]);

        $response->assertCreated()
            ->assertJsonPath('install_id', 'install-abc12345')
            ->assertJsonPath('platform', 'android')
            ->assertJsonPath('claimed', false)
            ->assertJsonPath('has_push_token', true)
            ->assertJsonStructure(['uninstall_secret']);

        $this->assertDatabaseHas('devices', [
            'install_id' => 'install-abc12345',
            'platform' => 'android',
        ]);

        $this->assertDatabaseHas('device_events', [
            'name' => 'install',
        ]);
    }

    public function test_reinstalling_the_same_id_refreshes_without_leaking_the_secret(): void
    {
        $this->postJson('/api/devices/install', [
            'install_id' => 'install-abc12345',
            'platform' => 'android',
        ])->assertCreated();

        $this->postJson('/api/devices/install', [
            'install_id' => 'install-abc12345',
            'platform' => 'android',
            'app_version' => '2.0.0',
        ])
            ->assertOk()
            ->assertJsonMissingPath('uninstall_secret')
            ->assertJsonPath('app_version', '2.0.0');

        $this->assertSame(1, Device::query()->count());
    }

    public function test_a_logged_in_user_can_claim_heartbeat_and_batch_events(): void
    {
        $this->postJson('/api/devices/install', [
            'install_id' => 'install-abc12345',
            'platform' => 'ios',
        ])->assertCreated();

        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->postJson('/api/devices/claim', [
            'install_id' => 'install-abc12345',
        ])
            ->assertOk()
            ->assertJsonPath('claimed', true);

        $this->postJson('/api/devices/heartbeat', [
            'install_id' => 'install-abc12345',
            'app_version' => '1.3.0',
            'push_token' => 'push-token-2',
        ])
            ->assertOk()
            ->assertJsonPath('app_version', '1.3.0');

        $this->postJson('/api/devices/events', [
            'install_id' => 'install-abc12345',
            'events' => [
                ['name' => 'screen_view', 'properties' => ['screen' => 'chats']],
                ['name' => 'notification_open'],
            ],
        ])
            ->assertOk()
            ->assertJsonPath('accepted', 2);

        $this->getJson('/api/devices')
            ->assertOk()
            ->assertJsonPath('data.0.install_id', 'install-abc12345');

        $this->assertDatabaseHas('device_events', [
            'user_id' => $user->id,
            'name' => 'screen_view',
        ]);
    }

    public function test_install_records_a_profile_snapshot_and_the_first_location(): void
    {
        $this->postJson('/api/devices/install', [
            'install_id' => 'install-abc12345',
            'platform' => 'android',
            'device_model' => 'Pixel 8 Pro',
            'manufacturer' => 'Google',
            'app_version' => '1.4.0',
            'timezone' => 'Asia/Yangon',
            'latitude' => 16.8409,
            'longitude' => 96.1735,
            'accuracy' => 14,
        ])->assertCreated();

        $device = Device::query()->where('install_id', 'install-abc12345')->firstOrFail();

        $this->assertDatabaseHas('device_locations', [
            'device_id' => $device->id,
            'screen' => 'install',
            'latitude' => 16.8409,
            'longitude' => 96.1735,
        ]);

        $event = $device->events()->where('name', 'install')->firstOrFail();

        $this->assertSame('Pixel 8 Pro', $event->properties['device_model']);
        $this->assertSame('1.4.0', $event->properties['app_version']);
        $this->assertSame(16.8409, $event->properties['latitude']);
    }

    public function test_an_install_location_needs_both_coordinates(): void
    {
        $this->postJson('/api/devices/install', [
            'install_id' => 'install-xyz98765',
            'platform' => 'android',
            'latitude' => 16.8409,
        ])->assertUnprocessable();

        $this->assertSame(0, Device::query()->where('install_id', 'install-xyz98765')->count());
    }

    public function test_an_uninstall_then_reinstall_is_recorded_again(): void
    {
        $secret = $this->postJson('/api/devices/install', [
            'install_id' => 'install-abc12345',
            'platform' => 'android',
            'app_version' => '1.0.0',
            'latitude' => 16.8409,
            'longitude' => 96.1735,
        ])->json('uninstall_secret');

        $this->postJson('/api/devices/uninstall', [
            'install_id' => 'install-abc12345',
            'uninstall_secret' => $secret,
        ])->assertNoContent();

        $this->postJson('/api/devices/install', [
            'install_id' => 'install-abc12345',
            'platform' => 'android',
            'app_version' => '1.5.0',
            'latitude' => 21.9749,
            'longitude' => 96.0835,
        ])->assertOk();

        $device = Device::query()->where('install_id', 'install-abc12345')->firstOrFail();

        $this->assertDatabaseHas('device_events', [
            'device_id' => $device->id,
            'name' => 'reinstall',
        ]);

        $this->assertSame(2, $device->locations()->where('screen', 'install')->count());
    }

    public function test_claim_unclaim_and_version_changes_are_all_recorded(): void
    {
        $this->postJson('/api/devices/install', [
            'install_id' => 'install-abc12345',
            'platform' => 'android',
            'app_version' => '1.0.0',
        ])->assertCreated();

        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->postJson('/api/devices/claim', ['install_id' => 'install-abc12345'])->assertOk();

        // The same build should not produce a second app_updated event.
        $this->postJson('/api/devices/heartbeat', [
            'install_id' => 'install-abc12345',
            'app_version' => '1.0.0',
        ])->assertOk();

        $this->postJson('/api/devices/heartbeat', [
            'install_id' => 'install-abc12345',
            'app_version' => '1.6.0',
        ])->assertOk();

        $device = Device::query()->where('install_id', 'install-abc12345')->firstOrFail();

        $this->deleteJson('/api/devices/'.$device->id)->assertNoContent();

        $names = $device->events()->pluck('name')->all();

        $this->assertContains('install', $names);
        $this->assertContains('login', $names);
        $this->assertContains('app_updated', $names);
        $this->assertContains('unclaim', $names);
        $this->assertSame(1, $device->events()->where('name', 'app_updated')->count());

        $updated = $device->events()->where('name', 'app_updated')->firstOrFail();

        $this->assertSame('1.0.0', $updated->properties['changes']['app_version']['from']);
        $this->assertSame('1.6.0', $updated->properties['changes']['app_version']['to']);
        $this->assertSame(0, DeviceLocation::query()->count());
    }

    public function test_the_documented_install_example_is_accepted_verbatim(): void
    {
        // Keep the payload published in docs/openapi.yaml working against the route.
        $payload = [
            'install_id' => 'f3a1c9d2-7b4e-4a16-9c05-2df1a7e6b880',
            'platform' => 'android',
            'device_name' => "Aung's Pixel 8",
            'device_model' => 'Pixel 8',
            'manufacturer' => 'Google',
            'os_version' => 'Android 15',
            'app_version' => '1.4.0',
            'app_build' => '1402',
            'locale' => 'my_MM',
            'timezone' => 'Asia/Yangon',
            'is_tablet' => false,
            'push_token' => 'fuEnx8QmTq2cExampleFcmToken123456',
            'latitude' => 16.8409,
            'longitude' => 96.1735,
            'accuracy' => 14,
        ];

        $this->postJson('/api/devices/install', $payload)->assertCreated();

        $device = Device::query()->where('install_id', $payload['install_id'])->firstOrFail();
        $event = $device->events()->where('name', 'install')->firstOrFail();
        $ping = $device->installLocation;

        $this->assertSame(16.8409, (float) $ping->latitude);
        $this->assertSame(14.0, (float) $ping->accuracy);
        $this->assertSame($payload['app_build'], $event->properties['app_build']);
        $this->assertFalse($event->properties['is_tablet']);
        $this->assertArrayNotHasKey('push_token', $event->properties);
        $this->assertArrayNotHasKey('uninstall_secret', $event->properties);
    }

    public function test_uninstalling_requires_the_secret_and_is_idempotent(): void
    {
        $secret = $this->postJson('/api/devices/install', [
            'install_id' => 'install-abc12345',
            'platform' => 'android',
        ])->json('uninstall_secret');

        $this->postJson('/api/devices/uninstall', [
            'install_id' => 'install-abc12345',
            'uninstall_secret' => 'wrong-secret',
        ])->assertForbidden();

        $this->postJson('/api/devices/uninstall', [
            'install_id' => 'install-abc12345',
            'uninstall_secret' => $secret,
        ])->assertNoContent();

        $device = Device::query()->where('install_id', 'install-abc12345')->firstOrFail();

        $this->assertNotNull($device->uninstalled_at);
        $this->assertNull($device->user_id);
        $this->assertDatabaseHas('device_events', ['name' => 'uninstall']);

        $this->postJson('/api/devices/uninstall', [
            'install_id' => 'install-abc12345',
            'uninstall_secret' => $secret,
        ])->assertNoContent();
    }
}
