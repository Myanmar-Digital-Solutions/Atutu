<?php

namespace Tests\Feature;

use App\Modules\Chat\Models\Conversation;
use App\Modules\Chat\Models\Message;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ApiV1Test extends TestCase
{
    use RefreshDatabase;

    public function test_success_responses_are_enveloped_and_keep_the_request_id(): void
    {
        $me = User::factory()->create();

        Sanctum::actingAs($me);

        $response = $this->getJson('/api/v1/me', ['X-Request-Id' => 'client-request-123']);

        $response
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.id', $me->id)
            ->assertJsonPath('meta.request_id', 'client-request-123')
            ->assertHeader('X-Request-Id', 'client-request-123');

        $this->assertArrayNotHasKey('id', $response->json());
    }

    public function test_list_responses_expose_pagination_metadata(): void
    {
        $me = User::factory()->create();
        $peer = User::factory()->create();

        $conversation = Conversation::create([
            'type' => 'direct',
            'direct_key' => Conversation::directKeyFor($me->id, $peer->id),
            'created_by' => $me->id,
        ]);
        $conversation->participants()->attach([$me->id, $peer->id]);

        foreach (['one', 'two'] as $body) {
            Message::create([
                'conversation_id' => $conversation->id,
                'user_id' => $me->id,
                'type' => 'text',
                'body' => $body,
            ]);
        }

        Sanctum::actingAs($me);

        $response = $this->getJson("/api/v1/conversations/{$conversation->id}/messages?limit=1");

        $response
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.has_more', true)
            ->assertJsonStructure(['success', 'data', 'meta' => ['has_more', 'request_id']]);
    }

    public function test_unauthenticated_requests_return_an_error_envelope(): void
    {
        $this->getJson('/api/v1/me')
            ->assertUnauthorized()
            ->assertJsonPath('success', false)
            ->assertJsonPath('error.code', 'unauthenticated')
            ->assertJsonStructure(['success', 'error' => ['code', 'message', 'details']]);
    }

    public function test_unauthenticated_api_requests_do_not_redirect_without_a_json_accept_header(): void
    {
        $this->get('/api/v1/app/config')
            ->assertUnauthorized()
            ->assertJsonPath('success', false)
            ->assertJsonPath('error.code', 'unauthenticated');
    }

    public function test_validation_errors_expose_field_details(): void
    {
        $me = User::factory()->create();

        Sanctum::actingAs($me);

        $this->postJson('/api/v1/conversations', ['type' => 'direct'])
            ->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('error.code', 'validation_error')
            ->assertJsonPath('error.details.user_id.0', 'The user id field is required.');
    }

    public function test_missing_resources_return_not_found_envelopes(): void
    {
        $me = User::factory()->create();

        Sanctum::actingAs($me);

        $this->getJson('/api/v1/users/definitely-missing')
            ->assertNotFound()
            ->assertJsonPath('success', false)
            ->assertJsonPath('error.code', 'not_found');
    }

    public function test_forbidden_requests_return_forbidden_envelopes(): void
    {
        $me = User::factory()->create();
        $peer = User::factory()->create();
        $other = User::factory()->create();

        $conversation = Conversation::create([
            'type' => 'direct',
            'direct_key' => Conversation::directKeyFor($peer->id, $other->id),
            'created_by' => $peer->id,
        ]);
        $conversation->participants()->attach([$peer->id, $other->id]);

        Sanctum::actingAs($me);

        $this->getJson("/api/v1/conversations/{$conversation->id}/messages")
            ->assertForbidden()
            ->assertJsonPath('success', false)
            ->assertJsonPath('error.code', 'forbidden');
    }

    public function test_no_content_responses_are_left_empty(): void
    {
        $me = User::factory()->create();

        Sanctum::actingAs($me);

        $response = $this->deleteJson('/api/v1/contacts');

        $response->assertNoContent();
        $this->assertSame('', $response->getContent());
    }

    public function test_api_root_returns_service_metadata(): void
    {
        $this->getJson('/api/v1')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.version', 'v1')
            ->assertJsonPath('data.status', 'ok')
            ->assertJsonStructure([
                'success',
                'data' => ['service', 'version', 'status', 'health', 'time'],
                'meta' => ['request_id'],
            ]);
    }

    public function test_legacy_api_responses_stay_unwrapped(): void
    {
        $me = User::factory()->create();

        Sanctum::actingAs($me);

        $response = $this->getJson('/api/me');

        $response
            ->assertOk()
            ->assertJsonPath('id', $me->id);

        $this->assertArrayNotHasKey('success', $response->json());
    }

    public function test_v1_routes_expose_the_same_endpoints_as_legacy_api(): void
    {
        $me = User::factory()->create();

        Sanctum::actingAs($me);

        $this->getJson('/api/v1/calls/history')->assertOk();
        $this->getJson('/api/v1/reports/mine')->assertOk();
        $this->getJson('/api/v1/health')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.status', 'ok')
            ->assertJsonPath('data.checks.database', true);
    }
}
