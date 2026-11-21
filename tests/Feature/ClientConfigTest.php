<?php

namespace Tests\Feature;

use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ClientConfigTest extends TestCase
{
    use RefreshDatabase;

    public function test_authenticated_clients_receive_call_and_messaging_configuration(): void
    {
        config([
            'atutu.calls.video_enabled' => true,
            'atutu.calls.force_relay' => true,
            'atutu.calls.stun_urls' => ['stun:stun.example.test:3478'],
            'atutu.calls.turn_url' => 'turn:turn.example.test:3478',
            'atutu.calls.turn_username' => 'atutu',
            'atutu.calls.turn_password' => 'secret',
        ]);

        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/app/config')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.calls.enabled', true)
            ->assertJsonPath('data.calls.video_enabled', true)
            ->assertJsonPath('data.calls.ice_transport_policy', 'relay')
            ->assertJsonPath('data.calls.ice_servers.0.urls.0', 'stun:stun.example.test:3478')
            ->assertJsonPath('data.calls.ice_servers.1.urls.0', 'turn:turn.example.test:3478')
            ->assertJsonPath('data.calls.ice_servers.1.username', 'atutu')
            ->assertJsonPath('data.calls.ice_servers.1.credential', 'secret')
            ->assertJsonPath('data.messaging.message_max_length', config('atutu.conversations.message_max_length'));
    }

    public function test_config_advertises_the_reverb_endpoint_to_clients(): void
    {
        config([
            'atutu.realtime.enabled' => true,
            'atutu.realtime.key' => 'public-key',
            'atutu.realtime.url' => 'wss://rt.example.test',
        ]);

        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/app/config')
            ->assertOk()
            ->assertJsonPath('data.realtime.enabled', true)
            ->assertJsonPath('data.realtime.key', 'public-key')
            ->assertJsonPath('data.realtime.url', 'wss://rt.example.test');
    }

    public function test_config_hides_realtime_when_broadcasting_is_disabled(): void
    {
        config([
            'atutu.realtime.enabled' => false,
            'atutu.realtime.key' => 'public-key',
        ]);

        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/app/config')
            ->assertOk()
            ->assertJsonPath('data.realtime.enabled', false)
            ->assertJsonPath('data.realtime.key', null)
            ->assertJsonPath('data.realtime.url', null);
    }

    public function test_config_derives_the_realtime_url_when_none_is_configured(): void
    {
        config([
            'atutu.realtime.enabled' => true,
            'atutu.realtime.key' => 'public-key',
            'atutu.realtime.url' => null,
            'reverb.servers.reverb.port' => 8080,
        ]);

        Sanctum::actingAs(User::factory()->create());

        $url = $this->getJson('/api/v1/app/config')->json('data.realtime.url');

        $this->assertSame('ws://localhost:8080', $url);
    }

    public function test_config_uses_the_default_port_for_secure_requests(): void
    {
        config([
            'atutu.realtime.enabled' => true,
            'atutu.realtime.key' => 'public-key',
            'atutu.realtime.url' => null,
        ]);

        Sanctum::actingAs(User::factory()->create());

        $url = $this->getJson('https://localhost/api/v1/app/config')->json('data.realtime.url');

        $this->assertSame('wss://localhost', $url);
    }

    public function test_config_endpoint_requires_authentication(): void
    {
        $this->getJson('/api/v1/app/config')
            ->assertUnauthorized()
            ->assertJsonPath('success', false);
    }

    public function test_public_config_exposes_the_google_analytics_measurement_id(): void
    {
        config([
            'atutu.analytics.enabled' => true,
            'atutu.analytics.google_analytics_id' => 'G-TEST12345',
        ]);

        $this->getJson('/api/auth/config')
            ->assertOk()
            ->assertJsonPath('analytics.enabled', true)
            ->assertJsonPath('analytics.google_analytics_id', 'G-TEST12345');

        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/app/config')
            ->assertOk()
            ->assertJsonPath('data.analytics.enabled', true)
            ->assertJsonPath('data.analytics.google_analytics_id', 'G-TEST12345');
    }

    public function test_analytics_stays_disabled_until_a_measurement_id_is_set(): void
    {
        config([
            'atutu.analytics.enabled' => true,
            'atutu.analytics.google_analytics_id' => '',
        ]);

        $this->getJson('/api/auth/config')
            ->assertOk()
            ->assertJsonPath('analytics.enabled', false);
    }
}
