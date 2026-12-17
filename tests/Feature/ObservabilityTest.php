<?php

namespace Tests\Feature;

use App\Modules\Integrations\Webhooks\Models\WebhookDelivery;
use App\Modules\Security\Models\AuditLog;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ObservabilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_health_reports_integration_readiness(): void
    {
        $this->getJson('/api/health')
            ->assertOk()
            ->assertJsonPath('status', 'ok')
            ->assertJsonPath('checks.database', true)
            ->assertJsonPath('checks.queue', true)
            ->assertJsonPath('checks.storage', true)
            ->assertJsonPath('checks.broadcast', true)
            ->assertJsonPath('checks.sms', true)
            ->assertJsonPath('checks.push', true)
            ->assertJsonPath('services.sms', 'log')
            ->assertJsonPath('services.push', 'log');
    }

    public function test_health_reports_firebase_sms_ready_when_configured(): void
    {
        config([
            'services.sms.driver' => 'firebase',
            'services.firebase.project_id' => 'atutu-test',
            'services.firebase.api_key' => 'test-api-key',
        ]);

        $this->getJson('/api/health')
            ->assertOk()
            ->assertJsonPath('checks.sms', true)
            ->assertJsonPath('services.sms', 'firebase');
    }

    public function test_health_degrades_when_firebase_credentials_are_missing(): void
    {
        config([
            'services.sms.driver' => 'firebase',
            'services.firebase.project_id' => '',
            'services.firebase.api_key' => '',
        ]);

        $this->getJson('/api/health')
            ->assertStatus(503)
            ->assertJsonPath('status', 'degraded')
            ->assertJsonPath('checks.sms', false);
    }

    public function test_health_degrades_when_an_enabled_wave_gateway_is_misconfigured(): void
    {
        config([
            'atutu.payments.hosted.driver' => 'wave',
            'atutu.payments.hosted.wave.enabled' => true,
            'atutu.payments.hosted.wave.merchant_id' => null,
            'atutu.payments.hosted.wave.secret' => null,
            'atutu.payments.hosted.wave.frontend_result_url' => null,
            'atutu.payments.hosted.wave.backend_result_url' => null,
        ]);

        $this->getJson('/api/health')
            ->assertStatus(503)
            ->assertJsonPath('status', 'degraded')
            ->assertJsonPath('checks.payments', false);
    }

    public function test_health_accepts_a_fully_configured_wave_gateway(): void
    {
        config([
            'atutu.payments.hosted.driver' => 'wave',
            'atutu.payments.hosted.wave.enabled' => true,
            'atutu.payments.hosted.wave.merchant_id' => 'merchant-test',
            'atutu.payments.hosted.wave.secret' => 'secret-test',
            'atutu.payments.hosted.wave.frontend_result_url' => 'https://example.test/payments/frontend',
            'atutu.payments.hosted.wave.backend_result_url' => 'https://example.test/api/v1/payments/wave/callback',
        ]);

        $this->getJson('/api/health')
            ->assertOk()
            ->assertJsonPath('checks.payments', true);
    }

    public function test_health_degrades_when_push_credentials_are_missing(): void
    {
        config([
            'services.push.driver' => 'fcm',
            'services.push.fcm.credentials_json' => null,
            'services.push.fcm.credentials_path' => null,
        ]);

        $this->getJson('/api/health')
            ->assertStatus(503)
            ->assertJsonPath('status', 'degraded')
            ->assertJsonPath('checks.push', false);
    }

    public function test_versioned_health_keeps_diagnostics_when_degraded(): void
    {
        config([
            'services.push.driver' => 'fcm',
            'services.push.fcm.credentials_json' => null,
            'services.push.fcm.credentials_path' => null,
        ]);

        $this->getJson('/api/v1/health')
            ->assertStatus(503)
            ->assertJsonPath('status', 'degraded')
            ->assertJsonPath('checks.push', false)
            ->assertJsonPath('services.payments', (string) config('atutu.payments.driver'));
    }

    public function test_scheduler_heartbeat_gates_readiness_when_enabled(): void
    {
        config(['atutu.health.scheduler_check' => true]);
        Cache::forget('atutu.health.scheduler');

        $this->getJson('/api/health')
            ->assertStatus(503)
            ->assertJsonPath('checks.scheduler', false);

        $this->artisan('health:heartbeat')->assertSuccessful();

        $this->getJson('/api/health')
            ->assertOk()
            ->assertJsonPath('checks.scheduler', true);
    }

    public function test_failed_webhooks_are_retried_on_the_scheduled_command(): void
    {
        config([
            'services.webhooks.endpoints' => [[
                'url' => 'https://hooks.example.test/atutu',
                'secret' => 'top-secret',
                'events' => ['message.created'],
            ]],
        ]);

        Http::fake([
            'hooks.example.test/*' => Http::response(['ok' => true], 200),
        ]);

        $delivery = WebhookDelivery::create([
            'event' => 'message.created',
            'url' => 'https://hooks.example.test/atutu',
            'status' => 'failed',
            'attempts' => 3,
            'error' => 'Connection refused',
            'payload' => ['event' => 'message.created', 'id' => 'retry-me'],
        ]);

        $this->artisan('webhooks:retry-failed')->assertSuccessful();

        $delivery->refresh();

        $this->assertSame('delivered', $delivery->status);
        $this->assertSame(200, $delivery->response_status);
        $this->assertSame(1, $delivery->attempts);
        $this->assertSame(1, WebhookDelivery::count());
    }

    public function test_admin_can_review_and_retry_webhook_deliveries(): void
    {
        $admin = User::factory()->admin()->create();

        config([
            'services.webhooks.endpoints' => [[
                'url' => 'https://hooks.example.test/atutu',
                'secret' => 'top-secret',
                'events' => ['message.created'],
            ]],
        ]);

        $delivery = WebhookDelivery::create([
            'event' => 'message.created',
            'url' => 'https://hooks.example.test/atutu',
            'status' => 'failed',
            'attempts' => 1,
            'error' => 'Connection refused',
            'payload' => [
                'event' => 'message.created',
                'id' => '01HZZZZZZZZZZZZZZZZZZZZZZZ',
                'message_id' => 7,
            ],
        ]);

        Http::fake([
            'hooks.example.test/*' => Http::response(['ok' => true], 200),
        ]);

        $this->actingAs($admin)
            ->get(route('admin.webhooks.index'))
            ->assertOk()
            ->assertSee('message.created')
            ->assertSee('https://hooks.example.test/atutu');

        $this->actingAs($admin)
            ->post(route('admin.webhooks.retry', $delivery))
            ->assertRedirect()
            ->assertSessionHas('status');

        $this->assertDatabaseHas('webhook_deliveries', [
            'event' => 'message.created',
            'url' => 'https://hooks.example.test/atutu',
            'status' => 'delivered',
            'response_status' => 200,
        ], 'business');

        $this->assertTrue(AuditLog::query()
            ->where('action', 'admin.webhook_retried')
            ->exists());
    }

    public function test_retry_is_refused_when_the_endpoint_is_no_longer_configured(): void
    {
        $admin = User::factory()->admin()->create();

        config(['services.webhooks.endpoints' => []]);

        $delivery = WebhookDelivery::create([
            'event' => 'message.created',
            'url' => 'https://hooks.example.test/atutu',
            'status' => 'failed',
            'attempts' => 1,
            'payload' => ['event' => 'message.created', 'id' => 'test'],
        ]);

        Http::fake();

        $this->actingAs($admin)
            ->post(route('admin.webhooks.retry', $delivery))
            ->assertRedirect()
            ->assertSessionHas('status');

        $this->assertSame(1, WebhookDelivery::count());
        Http::assertNothingSent();
    }
}
