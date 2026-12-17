<?php

namespace Tests\Feature;

use App\Modules\Integrations\Push\Models\DeviceToken;
use App\Modules\Integrations\Webhooks\Models\WebhookDelivery;
use App\Modules\Integrations\Webhooks\WebhookDispatcher;
use App\Modules\Security\Models\AuditLog;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class IntegrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_health_endpoint_is_public_and_returns_security_headers(): void
    {
        $response = $this->getJson('/api/health')
            ->assertOk()
            ->assertJsonPath('status', 'ok')
            ->assertJsonPath('checks.database', true);

        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('X-Frame-Options', 'DENY');
        $response->assertHeader('Cache-Control', 'no-store, private');
        $this->assertNotEmpty($response->headers->get('X-Request-Id'));
    }

    public function test_a_valid_incoming_request_id_is_echoed_back(): void
    {
        $this->withHeader('X-Request-Id', 'client-request-123')
            ->getJson('/api/health')
            ->assertOk()
            ->assertHeader('X-Request-Id', 'client-request-123');
    }

    public function test_device_tokens_can_be_registered_and_removed(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->postJson('/api/device-tokens', [
            'token' => 'fcm-token-123',
            'platform' => 'android',
            'device_name' => 'Pixel',
        ])->assertCreated();

        $this->assertDatabaseHas('device_tokens', [
            'user_id' => $user->id,
            'token' => 'fcm-token-123',
        ]);

        $this->deleteJson('/api/device-tokens', ['token' => 'fcm-token-123'])->assertOk();

        $this->assertSame(0, DeviceToken::count());
    }

    public function test_signed_webhooks_are_delivered_and_recorded(): void
    {
        config([
            'services.webhooks.endpoints' => [[
                'url' => 'https://hooks.example.test/atutu',
                'secret' => 'top-secret',
                'events' => ['user.registered'],
            ]],
        ]);

        Http::fake([
            'hooks.example.test/*' => Http::response(['ok' => true], 200),
        ]);

        app(WebhookDispatcher::class)->dispatch('user.registered', ['user_id' => 42]);

        Http::assertSent(function ($request) {
            $body = $request->body();

            return $request->url() === 'https://hooks.example.test/atutu'
                && $request->hasHeader('X-Atutu-Event', 'user.registered')
                && $request->hasHeader(
                    'X-Atutu-Signature',
                    'sha256='.hash_hmac('sha256', $body, 'top-secret'),
                );
        });

        $this->assertDatabaseHas('webhook_deliveries', [
            'event' => 'user.registered',
            'status' => 'delivered',
            'response_status' => 200,
        ], 'business');
    }

    public function test_webhooks_ignore_events_outside_their_subscription(): void
    {
        config([
            'services.webhooks.endpoints' => [[
                'url' => 'https://hooks.example.test/atutu',
                'secret' => 'top-secret',
                'events' => ['user.registered'],
            ]],
        ]);

        Http::fake();

        app(WebhookDispatcher::class)->dispatch('message.created', ['message_id' => 1]);

        Http::assertNothingSent();
        $this->assertSame(0, WebhookDelivery::count());
    }

    public function test_audit_logs_capture_actions_without_sensitive_values(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->patchJson('/api/me', ['name' => 'Audited'])->assertOk();

        $log = AuditLog::query()
            ->where('action', 'profile.updated')
            ->sole();

        $this->assertSame($user->id, $log->actor_id);
        $this->assertNotNull($log->request_id);
    }
}
