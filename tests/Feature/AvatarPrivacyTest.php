<?php

namespace Tests\Feature;

use App\Modules\Chat\Models\Conversation;
use App\Modules\Contacts\Models\Contact;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AvatarPrivacyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Storage::fake((string) config('atutu.avatars.disk', 'local'));
    }

    public function test_uploads_are_stored_on_the_private_disk(): void
    {
        $user = User::factory()->create();

        Sanctum::actingAs($user);

        $response = $this->postJson('/api/v1/me/avatar', [
            'avatar' => UploadedFile::fake()->image('me.jpg'),
        ]);

        $response
            ->assertOk()
            ->assertJsonPath('success', true);

        $stored = (string) $user->fresh()->avatar_url;

        $this->assertStringStartsWith('avatars/', $stored);
        Storage::disk('local')->assertExists($stored);
        $this->assertSame([], Storage::disk('public')->allFiles());
        $this->assertStringContainsString('expiration=', (string) $response->json('data.avatar_url'));
    }

    public function test_deleting_an_avatar_removes_the_private_file(): void
    {
        $user = User::factory()->create([
            'avatar_url' => 'avatars/old.jpg',
        ]);
        Storage::disk('local')->put('avatars/old.jpg', 'avatar');

        Sanctum::actingAs($user);

        $this->deleteJson('/api/v1/me/avatar')
            ->assertOk()
            ->assertJsonPath('data.ok', true);

        Storage::disk('local')->assertMissing('avatars/old.jpg');
        $this->assertNull($user->fresh()->avatar_url);
    }

    public function test_profile_photo_privacy_hides_the_avatar_url(): void
    {
        $owner = User::factory()->create([
            'profile_photo_visibility' => User::PRIVACY_NOBODY,
            'avatar_url' => 'avatars/owner.jpg',
        ]);
        Storage::disk('local')->put('avatars/owner.jpg', 'avatar');

        $viewer = User::factory()->create();

        Sanctum::actingAs($viewer);

        $this->getJson("/api/v1/users/{$owner->id}")
            ->assertOk()
            ->assertJsonPath('data.avatar_url', null);

        Sanctum::actingAs($owner);

        $this->getJson("/api/v1/me")
            ->assertOk()
            ->assertJsonPath('data.avatar_url', fn ($url) => is_string($url) && $url !== '');
    }

    public function test_contacts_privacy_only_reveals_the_avatar_to_contacts(): void
    {
        $owner = User::factory()->create([
            'profile_photo_visibility' => User::PRIVACY_CONTACTS,
            'avatar_url' => 'avatars/owner.jpg',
        ]);
        Storage::disk('local')->put('avatars/owner.jpg', 'avatar');

        $viewer = User::factory()->create();

        Sanctum::actingAs($viewer);
        $this->getJson("/api/v1/users/{$owner->id}")
            ->assertOk()
            ->assertJsonPath('data.avatar_url', null);

        Contact::create([
            'user_id' => $owner->id,
            'name' => 'Viewer',
            'phone' => $viewer->phone,
            'matched_user_id' => $viewer->id,
        ]);

        $this->getJson("/api/v1/users/{$owner->id}")
            ->assertOk()
            ->assertJsonPath('data.avatar_url', fn ($url) => is_string($url) && $url !== '');
    }

    public function test_direct_conversations_do_not_expose_a_hidden_peer_avatar(): void
    {
        $owner = User::factory()->create([
            'profile_photo_visibility' => User::PRIVACY_NOBODY,
            'avatar_url' => 'avatars/owner.jpg',
        ]);
        Storage::disk('local')->put('avatars/owner.jpg', 'avatar');

        $viewer = User::factory()->create();

        $conversation = Conversation::create([
            'type' => 'direct',
            'direct_key' => Conversation::directKeyFor($owner->id, $viewer->id),
            'created_by' => $owner->id,
        ]);
        $conversation->participants()->attach([$owner->id, $viewer->id]);

        Sanctum::actingAs($viewer);

        $this->getJson('/api/v1/conversations')
            ->assertOk()
            ->assertJsonPath('data.0.avatar_url', null);
    }

    public function test_legacy_public_avatars_are_moved_to_the_private_disk(): void
    {
        $user = User::factory()->create([
            'avatar_url' => 'https://example.test/storage/avatars/legacy.jpg',
        ]);

        Storage::disk('public')->put('avatars/legacy.jpg', 'avatar');

        $migration = require database_path('migrations/2026_11_04_000010_move_avatars_to_private_storage.php');
        $migration->up();

        $this->assertSame('avatars/legacy.jpg', $user->fresh()->avatar_url);
        Storage::disk('local')->assertExists('avatars/legacy.jpg');
        Storage::disk('public')->assertMissing('avatars/legacy.jpg');
    }
}
