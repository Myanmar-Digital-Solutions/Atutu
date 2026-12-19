<?php

namespace Tests\Feature;

use App\Modules\Chat\Models\Conversation;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PrivacyTest extends TestCase
{
    use RefreshDatabase;

    public function test_users_can_block_and_unblock_another_user(): void
    {
        $me = User::factory()->create();
        $peer = User::factory()->create();

        Sanctum::actingAs($me);

        $this->postJson('/api/blocks', ['user_id' => $peer->id])
            ->assertCreated()
            ->assertJsonPath('id', $peer->id);

        $this->getJson('/api/blocks')
            ->assertOk()
            ->assertJsonPath('data.0.id', $peer->id);

        $this->assertDatabaseHas('user_blocks', [
            'blocker_id' => $me->id,
            'blocked_id' => $peer->id,
        ]);

        $this->deleteJson('/api/blocks/'.$peer->id)->assertOk();

        $this->assertDatabaseMissing('user_blocks', [
            'blocker_id' => $me->id,
            'blocked_id' => $peer->id,
        ]);
    }

    public function test_blocked_users_are_hidden_from_search_and_cannot_start_chats(): void
    {
        $me = User::factory()->create();
        $peer = User::factory()->create(['phone' => '+959100000002', 'username' => 'peer']);

        Sanctum::actingAs($me);

        $this->postJson('/api/blocks', ['user_id' => $peer->id])->assertCreated();

        $this->getJson('/api/users/search?q=@peer')->assertNotFound();
        $this->postJson('/api/conversations', ['user_id' => $peer->id])->assertForbidden();
    }

    public function test_a_block_also_stops_the_blocked_user_from_messaging(): void
    {
        $me = User::factory()->create();
        $peer = User::factory()->create();

        $conversation = Conversation::create([
            'type' => 'direct',
            'direct_key' => Conversation::directKeyFor($me->id, $peer->id),
            'created_by' => $me->id,
        ]);
        $conversation->participants()->attach([$me->id, $peer->id]);

        Sanctum::actingAs($peer);
        $this->postJson('/api/blocks', ['user_id' => $me->id])->assertCreated();

        $this->postJson("/api/conversations/{$conversation->id}/messages", ['body' => 'Hello'])
            ->assertForbidden();
    }

    public function test_message_privacy_nobody_blocks_new_conversations_but_keeps_existing_ones(): void
    {
        $me = User::factory()->create();
        $peer = User::factory()->create([
            'message_privacy' => User::PRIVACY_NOBODY,
        ]);

        Sanctum::actingAs($me);

        $this->postJson('/api/conversations', ['user_id' => $peer->id])->assertForbidden();

        $existing = Conversation::create([
            'type' => 'direct',
            'direct_key' => Conversation::directKeyFor($me->id, $peer->id),
            'created_by' => $peer->id,
        ]);
        $existing->participants()->attach([$me->id, $peer->id]);

        $this->postJson('/api/conversations', ['user_id' => $peer->id])
            ->assertOk()
            ->assertJsonPath('id', $existing->id);
    }

    public function test_privacy_contacts_only_allows_people_in_the_address_book(): void
    {
        $me = User::factory()->create();
        $peer = User::factory()->create([
            'phone' => '+959100000002',
            'message_privacy' => User::PRIVACY_CONTACTS,
        ]);

        Sanctum::actingAs($me);
        $this->postJson('/api/conversations', ['user_id' => $peer->id])->assertForbidden();

        $peer->contacts()->create([
            'name' => 'Me',
            'phone' => $me->phone,
            'matched_user_id' => $me->id,
            'last_synced_at' => now(),
        ]);

        $this->postJson('/api/conversations', ['user_id' => $peer->id])->assertCreated();
    }

    public function test_profiles_include_privacy_settings_only_for_the_owner(): void
    {
        $me = User::factory()->create(['phone' => '+959100000001']);
        $peer = User::factory()->create(['phone' => '+959100000002']);

        Sanctum::actingAs($me);

        $this->getJson('/api/me')
            ->assertOk()
            ->assertJsonPath('phone', $me->phone)
            ->assertJsonPath('message_privacy', User::PRIVACY_EVERYONE)
            ->assertJsonPath('discoverable', true)
            ->assertJsonStructure(['call_privacy', 'last_seen_visibility']);

        $this->getJson('/api/users/search?q='.urlencode($peer->phone))
            ->assertOk()
            ->assertJsonMissingPath('phone')
            ->assertJsonMissingPath('message_privacy');
    }

    public function test_discoverability_can_be_disabled(): void
    {
        $me = User::factory()->create();
        $peer = User::factory()->create(['phone' => '+959100000002']);

        Sanctum::actingAs($peer);
        $this->patchJson('/api/me', ['discoverable' => false])
            ->assertOk()
            ->assertJsonPath('discoverable', false);

        Sanctum::actingAs($me);

        $this->getJson('/api/users/search?q='.urlencode($peer->phone))->assertNotFound();
    }

    public function test_last_seen_respects_visibility(): void
    {
        $me = User::factory()->create();
        $peer = User::factory()->create([
            'phone' => '+959100000002',
            'username' => 'secretive',
            'last_seen_visibility' => User::PRIVACY_NOBODY,
        ]);

        Sanctum::actingAs($me);

        $this->getJson('/api/users/search?q=@secretive')
            ->assertOk()
            ->assertJsonPath('last_seen_at', null);
    }

    public function test_privacy_updates_are_validated(): void
    {
        $me = User::factory()->create();

        Sanctum::actingAs($me);

        $this->patchJson('/api/me', ['message_privacy' => 'friends'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('message_privacy');
    }

    public function test_ringtone_style_is_stored_and_validated(): void
    {
        $me = User::factory()->create();

        Sanctum::actingAs($me);

        $this->getJson('/api/me')
            ->assertOk()
            ->assertJsonPath('ringtone_style', User::RINGTONE_CLASSIC);

        $this->patchJson('/api/me', ['ringtone_style' => User::RINGTONE_MODERN])
            ->assertOk()
            ->assertJsonPath('ringtone_style', User::RINGTONE_MODERN);

        $this->assertDatabaseHas('users', [
            'id' => $me->id,
            'ringtone_style' => User::RINGTONE_MODERN,
        ]);

        $this->patchJson('/api/me', ['ringtone_style' => 'fax-machine'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('ringtone_style');
    }

    public function test_caller_identity_is_stored_and_validated(): void
    {
        $me = User::factory()->create();

        Sanctum::actingAs($me);

        $this->getJson('/api/me')
            ->assertOk()
            ->assertJsonPath('caller_identity', User::CALLER_IDENTITY_FULL);

        $this->patchJson('/api/me', ['caller_identity' => User::CALLER_IDENTITY_HIDDEN])
            ->assertOk()
            ->assertJsonPath('caller_identity', User::CALLER_IDENTITY_HIDDEN);

        $this->assertDatabaseHas('users', [
            'id' => $me->id,
            'caller_identity' => User::CALLER_IDENTITY_HIDDEN,
        ]);

        $this->patchJson('/api/me', ['caller_identity' => 'ghost'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('caller_identity');
    }

    public function test_public_profile_exposes_details_but_keeps_phone_and_settings_private(): void
    {
        $me = User::factory()->create();
        $peer = User::factory()->verified()->create([
            'phone' => '+959100000002',
            'about' => 'Hello from Mandalay',
            'date_of_birth' => '1990-01-02',
            'gender' => User::GENDER_MALE,
            'location' => 'Mandalay',
            'website' => 'https://peer.example.com',
        ]);

        Sanctum::actingAs($me);

        $this->getJson('/api/users/'.$peer->id)
            ->assertOk()
            ->assertJsonPath('id', $peer->id)
            ->assertJsonPath('about', 'Hello from Mandalay')
            ->assertJsonPath('date_of_birth', '1990-01-02')
            ->assertJsonPath('gender', User::GENDER_MALE)
            ->assertJsonPath('location', 'Mandalay')
            ->assertJsonPath('website', 'https://peer.example.com')
            ->assertJsonPath('is_verified', true)
            ->assertJsonPath('is_blocked', false)
            ->assertJsonPath('is_blocked_by', false)
            ->assertJsonPath('can_message', true)
            ->assertJsonPath('can_call', true)
            ->assertJsonMissingPath('phone')
            ->assertJsonMissingPath('read_receipts')
            ->assertJsonMissingPath('profile_photo_visibility');
    }

    public function test_public_profile_reports_blocks_in_both_directions(): void
    {
        $me = User::factory()->create();
        $peer = User::factory()->create();

        Sanctum::actingAs($me);
        $this->postJson('/api/blocks', ['user_id' => $peer->id])->assertCreated();

        $this->getJson('/api/users/'.$peer->id)
            ->assertOk()
            ->assertJsonPath('is_blocked', true)
            ->assertJsonPath('is_blocked_by', false)
            ->assertJsonPath('can_message', false)
            ->assertJsonPath('can_call', false);

        $viewer = User::factory()->create();
        Sanctum::actingAs($me);
        $this->postJson('/api/blocks', ['user_id' => $viewer->id])->assertCreated();

        Sanctum::actingAs($viewer);

        $this->getJson('/api/users/'.$me->id)
            ->assertOk()
            ->assertJsonPath('is_blocked', false)
            ->assertJsonPath('is_blocked_by', true)
            ->assertJsonPath('can_message', false);
    }

    public function test_profile_photo_visibility_controls_the_avatar_for_other_users(): void
    {
        $me = User::factory()->create();
        $peer = User::factory()->create([
            'avatar_url' => 'https://cdn.atutu.test/peer.png',
            'profile_photo_visibility' => User::PRIVACY_NOBODY,
        ]);

        Sanctum::actingAs($me);

        $this->getJson('/api/users/'.$peer->id)
            ->assertOk()
            ->assertJsonPath('avatar_url', null);

        $peer->forceFill(['profile_photo_visibility' => User::PRIVACY_CONTACTS])->save();

        $this->getJson('/api/users/'.$peer->id)
            ->assertOk()
            ->assertJsonPath('avatar_url', null);

        $peer->contacts()->create([
            'name' => 'Me',
            'phone' => $me->phone,
            'matched_user_id' => $me->id,
            'last_synced_at' => now(),
        ]);

        $this->getJson('/api/users/'.$peer->id)
            ->assertOk()
            ->assertJsonPath('avatar_url', 'https://cdn.atutu.test/peer.png');

        Sanctum::actingAs($peer);
        $this->getJson('/api/me')
            ->assertOk()
            ->assertJsonPath('avatar_url', 'https://cdn.atutu.test/peer.png')
            ->assertJsonPath('read_receipts', true)
            ->assertJsonPath('profile_photo_visibility', User::PRIVACY_CONTACTS);
    }

    public function test_deactivated_accounts_are_not_reachable_by_profile_endpoint(): void
    {
        $me = User::factory()->create();
        $peer = User::factory()->create(['deactivated_at' => now()]);

        Sanctum::actingAs($me);

        $this->getJson('/api/users/'.$peer->id)->assertNotFound();
    }

    public function test_avatar_upload_replaces_the_stored_image(): void
    {
        \Illuminate\Support\Facades\Storage::fake('public');
        \Illuminate\Support\Facades\Storage::fake('local');
        $me = User::factory()->create();

        Sanctum::actingAs($me);

        $this->postJson('/api/me/avatar', [
            'avatar' => \Illuminate\Http\UploadedFile::fake()->image('me.jpg', 200, 200),
        ])->assertOk()->assertJsonPath('id', $me->id);

        $first = $me->fresh()->avatar_url;

        $this->assertNotNull($first);
        \Illuminate\Support\Facades\Storage::disk('local')->assertExists($first);
        $this->assertSame([], \Illuminate\Support\Facades\Storage::disk('public')->files('avatars'));

        $this->postJson('/api/me/avatar', [
            'avatar' => \Illuminate\Http\UploadedFile::fake()->image('new.jpg', 200, 200),
        ])->assertOk();

        $second = $me->fresh()->avatar_url;

        $this->assertNotSame($first, $second);
        \Illuminate\Support\Facades\Storage::disk('local')->assertMissing($first);

        $this->deleteJson('/api/me/avatar')->assertOk();
        $this->assertNull($me->fresh()->avatar_url);
        \Illuminate\Support\Facades\Storage::disk('local')->assertMissing($second);
    }

    public function test_password_hashes_are_never_exposed(): void
    {
        $me = User::factory()->create(['email' => 'admin@example.com', 'password' => 'secret']);

        $this->assertTrue(Hash::check('secret', $me->password));

        Sanctum::actingAs($me);

        $this->getJson('/api/me')->assertOk()->assertJsonMissingPath('password');
    }
}
