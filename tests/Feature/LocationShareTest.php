<?php

namespace Tests\Feature;

use App\Modules\Chat\Events\LocationShareEnded;
use App\Modules\Chat\Events\LocationShareStarted;
use App\Modules\Chat\Events\LocationShareUpdated;
use App\Modules\Chat\Events\MessageSent;
use App\Modules\Chat\Models\Conversation;
use App\Modules\Chat\Models\LocationShare;
use App\Modules\Chat\Models\Message;
use App\Modules\Chat\Services\LocationShareService;
use App\Modules\Contacts\Models\Contact;
use App\Modules\Users\Models\User;
use App\Modules\Users\Models\UserBlock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class LocationShareTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @param  list<User>  $users
     */
    private function conversation(array $users, string $type = 'direct'): Conversation
    {
        $conversation = Conversation::create([
            'type' => $type,
            'title' => $type === 'group' ? 'Trip group' : null,
            'direct_key' => $type === 'direct'
                ? Conversation::directKeyFor($users[0]->id, $users[1]->id)
                : null,
            'created_by' => $users[0]->id,
        ]);

        $conversation->participants()->attach(array_map(fn (User $user) => $user->id, $users));

        return $conversation;
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function startPayload(array $overrides = []): array
    {
        return array_merge([
            'latitude' => 16.8409,
            'longitude' => 96.1735,
            'label' => 'Sule Pagoda',
            'is_live' => true,
            'duration_minutes' => 30,
        ], $overrides);
    }

    public function test_owner_shares_live_location_and_participant_can_view_it(): void
    {
        $owner = User::factory()->create();
        $peer = User::factory()->create();
        $conversation = $this->conversation([$owner, $peer]);

        Sanctum::actingAs($owner);

        $response = $this->postJson(
            "/api/conversations/{$conversation->id}/locations",
            $this->startPayload(),
        )->assertCreated();

        $response->assertJsonPath('message.type', 'location')
            ->assertJsonPath('share.is_live', true)
            ->assertJsonPath('share.status', 'active')
            ->assertJsonPath('message.location.id', $response->json('share.id'));

        $this->assertEquals(16.8409, $response->json('share.latitude'));
        $this->assertArrayNotHasKey('latitude', $response->json('message.location'));

        $shareId = $response->json('share.id');

        Sanctum::actingAs($peer);

        $this->getJson("/api/location-shares/{$shareId}")
            ->assertOk()
            ->assertJsonPath('status', 'active')
            ->assertJsonPath('permission.can_view', true);

        $this->assertEquals(16.8409, $this->getJson("/api/location-shares/{$shareId}")->json('latitude'));

        $this->getJson("/api/conversations/{$conversation->id}/messages")
            ->assertOk()
            ->assertJsonPath('data.0.type', 'location')
            ->assertJsonPath('data.0.location.id', $shareId)
            ->assertJsonPath('data.0.location.status', 'active');

        $this->getJson('/api/location-shares')->assertOk()->assertJsonCount(1, 'data');

        $this->getJson("/api/conversations/{$conversation->id}/locations")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $shareId);
    }

    public function test_outsiders_and_removed_participants_cannot_view_the_location(): void
    {
        $owner = User::factory()->create();
        $peer = User::factory()->create();
        $outsider = User::factory()->create();
        $conversation = $this->conversation([$owner, $peer]);

        Sanctum::actingAs($owner);
        $shareId = $this->postJson(
            "/api/conversations/{$conversation->id}/locations",
            $this->startPayload(),
        )->assertCreated()->json('share.id');

        Sanctum::actingAs($outsider);

        $this->getJson("/api/location-shares/{$shareId}")->assertForbidden();
        $this->getJson('/api/location-shares')->assertOk()->assertJsonCount(0, 'data');
        $this->postJson(
            "/api/conversations/{$conversation->id}/locations",
            $this->startPayload(),
        )->assertForbidden();

        $conversation->participants()->detach($peer->id);

        Sanctum::actingAs($peer);
        $this->getJson("/api/location-shares/{$shareId}")->assertForbidden();
    }

    public function test_selected_audience_excludes_other_group_members(): void
    {
        $owner = User::factory()->create();
        $allowed = User::factory()->create();
        $excluded = User::factory()->create();
        $conversation = $this->conversation([$owner, $allowed, $excluded], 'group');

        Sanctum::actingAs($owner);

        $shareId = $this->postJson(
            "/api/conversations/{$conversation->id}/locations",
            $this->startPayload([
                'audience' => 'selected',
                'visible_to' => [$allowed->id],
            ]),
        )->assertCreated()->json('share.id');

        Sanctum::actingAs($allowed);
        $this->getJson("/api/location-shares/{$shareId}")->assertOk();
        $this->getJson("/api/conversations/{$conversation->id}/locations")
            ->assertOk()
            ->assertJsonCount(1, 'data');

        Sanctum::actingAs($excluded);
        $this->getJson("/api/location-shares/{$shareId}")->assertForbidden();
        $this->getJson("/api/conversations/{$conversation->id}/locations")
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $message = $this->getJson("/api/conversations/{$conversation->id}/messages")
            ->assertOk()
            ->json('data.0');

        $this->assertSame('Shared live location', $message['body']);
        $this->assertFalse($message['location']['permission']['can_view']);
        $this->assertArrayNotHasKey('label', $message['location']);
        $this->assertArrayNotHasKey('latitude', $message['location']);
    }

    public function test_contacts_only_privacy_restricts_who_can_view(): void
    {
        $owner = User::factory()->create(['location_privacy' => User::PRIVACY_CONTACTS]);
        $peer = User::factory()->create();
        $conversation = $this->conversation([$owner, $peer]);

        Sanctum::actingAs($owner);
        $shareId = $this->postJson(
            "/api/conversations/{$conversation->id}/locations",
            $this->startPayload(),
        )->assertCreated()->json('share.id');

        Sanctum::actingAs($peer);
        $this->getJson("/api/location-shares/{$shareId}")->assertForbidden();

        Contact::create([
            'user_id' => $owner->id,
            'name' => 'Peer',
            'phone' => $peer->phone,
            'matched_user_id' => $peer->id,
        ]);

        $this->getJson("/api/location-shares/{$shareId}")
            ->assertOk()
            ->assertJsonPath('latitude', 16.8409);
    }

    public function test_nobody_privacy_disables_sharing_and_is_configurable_from_the_profile(): void
    {
        $owner = User::factory()->create();
        $peer = User::factory()->create();
        $conversation = $this->conversation([$owner, $peer]);

        Sanctum::actingAs($owner);

        $this->patchJson('/api/me', ['location_privacy' => User::PRIVACY_NOBODY])
            ->assertOk()
            ->assertJsonPath('location_privacy', User::PRIVACY_NOBODY);

        $this->postJson(
            "/api/conversations/{$conversation->id}/locations",
            $this->startPayload(),
        )->assertForbidden();
    }

    public function test_blocked_users_cannot_be_audience_and_cannot_view(): void
    {
        $owner = User::factory()->create();
        $peer = User::factory()->create();
        $conversation = $this->conversation([$owner, $peer]);

        UserBlock::create(['blocker_id' => $peer->id, 'blocked_id' => $owner->id]);

        Sanctum::actingAs($owner);

        $this->postJson('/api/location-shares', $this->startPayload([
            'visible_to' => [$peer->id],
        ]))->assertStatus(422)->assertJsonValidationErrors('visible_to');

        $shareId = $this->postJson(
            "/api/conversations/{$conversation->id}/locations",
            $this->startPayload(),
        )->assertCreated()->json('share.id');

        Sanctum::actingAs($peer);
        $this->getJson("/api/location-shares/{$shareId}")->assertForbidden();
    }

    public function test_only_the_owner_can_push_live_updates_and_viewers_see_the_new_position(): void
    {
        $owner = User::factory()->create();
        $peer = User::factory()->create();
        $conversation = $this->conversation([$owner, $peer]);

        Sanctum::actingAs($owner);
        $shareId = $this->postJson(
            "/api/conversations/{$conversation->id}/locations",
            $this->startPayload(),
        )->assertCreated()->json('share.id');

        Sanctum::actingAs($peer);
        $this->postJson("/api/location-shares/{$shareId}/updates", [
            'latitude' => 16.0,
            'longitude' => 96.0,
        ])->assertForbidden();

        Sanctum::actingAs($owner);
        $this->postJson("/api/location-shares/{$shareId}/updates", [
            'latitude' => 16.85,
            'longitude' => 96.18,
            'accuracy_m' => 8,
            'heading' => 90,
        ])->assertOk()->assertJsonPath('latitude', 16.85);

        $share = LocationShare::query()->findOrFail($shareId);
        $this->assertEquals(16.85, $share->latitude);
        $this->assertSame(2, $share->updates()->count());

        Sanctum::actingAs($peer);
        $this->assertEquals(
            16.85,
            $this->getJson("/api/location-shares/{$shareId}")->assertOk()->json('latitude'),
        );

        $this->getJson("/api/location-shares/{$shareId}")
            ->assertJsonCount(2, 'trail')
            ->assertJsonPath('trail.1.latitude', 16.85);
    }

    public function test_static_location_cannot_be_updated_and_stays_viewable(): void
    {
        $owner = User::factory()->create();
        $peer = User::factory()->create();
        $conversation = $this->conversation([$owner, $peer]);

        Sanctum::actingAs($owner);
        $response = $this->postJson(
            "/api/conversations/{$conversation->id}/locations",
            $this->startPayload(['is_live' => false]),
        )->assertCreated();

        $shareId = $response->json('share.id');
        $this->assertNull($response->json('share.expires_at'));

        $this->postJson("/api/location-shares/{$shareId}/updates", [
            'latitude' => 16.0,
            'longitude' => 96.0,
        ])->assertStatus(422)->assertJsonValidationErrors('is_live');

        Sanctum::actingAs($peer);
        $this->getJson("/api/location-shares/{$shareId}")
            ->assertOk()
            ->assertJsonPath('is_live', false)
            ->assertJsonPath('status', 'active');
    }

    public function test_stopping_a_share_revokes_viewer_access(): void
    {
        $owner = User::factory()->create();
        $peer = User::factory()->create();
        $conversation = $this->conversation([$owner, $peer]);

        Sanctum::actingAs($owner);
        $shareId = $this->postJson(
            "/api/conversations/{$conversation->id}/locations",
            $this->startPayload(),
        )->assertCreated()->json('share.id');

        $this->postJson("/api/location-shares/{$shareId}/stop")
            ->assertOk()
            ->assertJsonPath('status', 'stopped');

        Sanctum::actingAs($peer);
        $this->getJson("/api/location-shares/{$shareId}")->assertForbidden();
        $this->getJson('/api/location-shares')->assertOk()->assertJsonCount(0, 'data');

        Sanctum::actingAs($owner);
        $this->getJson("/api/location-shares/{$shareId}")
            ->assertOk()
            ->assertJsonPath('status', 'stopped');
    }

    public function test_expired_live_share_is_hidden_and_the_command_closes_it(): void
    {
        $owner = User::factory()->create();
        $peer = User::factory()->create();
        $conversation = $this->conversation([$owner, $peer]);

        Sanctum::actingAs($owner);
        $shareId = $this->postJson(
            "/api/conversations/{$conversation->id}/locations",
            $this->startPayload(),
        )->assertCreated()->json('share.id');

        LocationShare::query()->whereKey($shareId)->update([
            'expires_at' => now()->subMinute(),
        ]);

        Sanctum::actingAs($peer);
        $this->getJson("/api/location-shares/{$shareId}")->assertForbidden();

        $this->artisan('locations:expire')->assertSuccessful();

        $this->assertSame(
            LocationShare::STATUS_EXPIRED,
            LocationShare::query()->findOrFail($shareId)->status,
        );

        Sanctum::actingAs($owner);
        $this->getJson("/api/location-shares/{$shareId}")
            ->assertOk()
            ->assertJsonPath('status', 'expired');
    }

    public function test_location_messages_cannot_be_edited_or_forwarded_and_deleting_them_stops_sharing(): void
    {
        $owner = User::factory()->create();
        $peer = User::factory()->create();
        $other = User::factory()->create();
        $conversation = $this->conversation([$owner, $peer]);
        $target = $this->conversation([$owner, $other]);

        Sanctum::actingAs($owner);
        $response = $this->postJson(
            "/api/conversations/{$conversation->id}/locations",
            $this->startPayload(),
        )->assertCreated();

        $shareId = $response->json('share.id');
        $messageId = $response->json('message.id');

        $this->patchJson("/api/conversations/{$conversation->id}/messages/{$messageId}", [
            'body' => 'Somewhere else',
        ])->assertStatus(422);

        $this->postJson("/api/conversations/{$conversation->id}/messages/{$messageId}/forward", [
            'conversation_ids' => [$target->id],
        ])->assertStatus(422);

        $this->deleteJson("/api/conversations/{$conversation->id}/messages/{$messageId}")
            ->assertNoContent();

        $this->assertSame(
            LocationShare::STATUS_STOPPED,
            LocationShare::query()->findOrFail($shareId)->status,
        );

        Sanctum::actingAs($peer);
        $this->getJson("/api/location-shares/{$shareId}")->assertForbidden();
    }

    public function test_other_modules_can_share_with_an_explicit_audience_without_a_conversation(): void
    {
        $owner = User::factory()->create();
        $peer = User::factory()->create();
        $outsider = User::factory()->create();

        Sanctum::actingAs($owner);

        $this->postJson('/api/location-shares', $this->startPayload())
            ->assertStatus(422)
            ->assertJsonValidationErrors('visible_to');

        $response = $this->postJson('/api/location-shares', $this->startPayload([
            'visible_to' => [$peer->id],
            'source_type' => 'taxi_ride',
            'source_id' => 99,
        ]))->assertCreated();

        $shareId = $response->json('share.id');
        $this->assertNull($response->json('message'));
        $this->assertNull($response->json('share.conversation_id'));
        $this->assertSame('taxi_ride', $response->json('share.source_type'));

        Sanctum::actingAs($peer);
        $this->getJson('/api/location-shares')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $shareId);
        $this->getJson("/api/location-shares/{$shareId}")->assertOk();

        Sanctum::actingAs($outsider);
        $this->getJson("/api/location-shares/{$shareId}")->assertForbidden();
        $this->getJson('/api/location-shares')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_client_id_makes_starting_a_share_idempotent(): void
    {
        $owner = User::factory()->create();
        $peer = User::factory()->create();
        $conversation = $this->conversation([$owner, $peer]);

        Sanctum::actingAs($owner);

        $payload = $this->startPayload(['client_id' => 'loc-1']);

        $first = $this->postJson("/api/conversations/{$conversation->id}/locations", $payload)
            ->assertCreated()
            ->json();

        $second = $this->postJson("/api/conversations/{$conversation->id}/locations", $payload)
            ->assertOk()
            ->json();

        $this->assertSame($first['share']['id'], $second['share']['id']);
        $this->assertSame($first['message']['id'], $second['message']['id']);
        $this->assertSame(1, LocationShare::query()->count());
        $this->assertSame(1, Message::query()->where('type', 'location')->count());
    }

    public function test_realtime_events_target_only_authorised_viewer_channels(): void
    {
        $owner = User::factory()->create();
        $allowed = User::factory()->create();
        $excluded = User::factory()->create();
        $conversation = $this->conversation([$owner, $allowed, $excluded], 'group');

        Sanctum::actingAs($owner);
        $response = $this->postJson(
            "/api/conversations/{$conversation->id}/locations",
            $this->startPayload([
                'audience' => 'selected',
                'visible_to' => [$allowed->id],
            ]),
        )->assertCreated();

        $share = LocationShare::query()->with('user')->findOrFail($response->json('share.id'));
        $service = app(LocationShareService::class);
        $viewerIds = $service->viewerIds($share);

        sort($viewerIds);
        $expected = [$owner->id, $allowed->id];
        sort($expected);
        $this->assertSame($expected, $viewerIds);

        $started = new LocationShareStarted($share, $viewerIds);
        $channels = array_map(fn ($channel) => $channel->name, $started->broadcastOn());
        sort($channels);
        $expectedChannels = [
            'private-user.'.$allowed->id,
            'private-user.'.$owner->id,
        ];
        sort($expectedChannels);
        $this->assertSame($expectedChannels, $channels);
        $this->assertSame(16.8409, $started->broadcastWith()['share']['latitude']);
        $this->assertTrue($started->broadcastWith()['share']['is_live']);

        $share->forceFill([
            'latitude' => 16.9,
            'longitude' => 96.2,
            'last_updated_at' => now(),
        ])->save();

        $update = $share->updates()->create([
            'user_id' => $owner->id,
            'latitude' => 16.9,
            'longitude' => 96.2,
            'recorded_at' => now(),
        ]);

        $updated = new LocationShareUpdated($share->fresh('user'), $update, $viewerIds);
        $this->assertSame('location.updated', $updated->broadcastAs());
        $this->assertSame(16.9, $updated->broadcastWith()['share']['latitude']);

        $ended = new LocationShareEnded($share->fresh('user'), $viewerIds);
        $this->assertSame('location.ended', $ended->broadcastAs());
        $this->assertArrayNotHasKey('latitude', $ended->broadcastWith()['share']);

        $message = Message::query()->with(['sender', 'reference'])->findOrFail($response->json('message.id'));
        $messageEvent = new MessageSent($message);
        $messageLocation = $messageEvent->broadcastWith()['message']['location'];
        $this->assertArrayNotHasKey('latitude', $messageLocation);
        $this->assertArrayNotHasKey('longitude', $messageLocation);
    }
}
