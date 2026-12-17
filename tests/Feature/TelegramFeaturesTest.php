<?php

namespace Tests\Feature;

use App\Modules\Chat\Events\MessageEdited;
use App\Modules\Chat\Events\MessagesRead;
use App\Modules\Chat\Events\TypingUpdated;
use App\Modules\Chat\Models\Conversation;
use App\Modules\Chat\Models\Message;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TelegramFeaturesTest extends TestCase
{
    use RefreshDatabase;

    private function directConversation(User $me, User $peer): Conversation
    {
        $conversation = Conversation::create([
            'type' => 'direct',
            'direct_key' => Conversation::directKeyFor($me->id, $peer->id),
            'created_by' => $me->id,
        ]);

        $conversation->participants()->attach([$me->id, $peer->id]);

        return $conversation;
    }

    public function test_a_sender_can_edit_their_own_message(): void
    {
        Event::fake([MessageEdited::class]);

        $me = User::factory()->create();
        $peer = User::factory()->create();
        $conversation = $this->directConversation($me, $peer);
        $message = $conversation->messages()->create([
            'user_id' => $me->id,
            'body' => 'Typo',
            'type' => 'text',
        ]);

        Sanctum::actingAs($me);

        $this->patchJson("/api/conversations/{$conversation->id}/messages/{$message->id}", [
            'body' => '  Fixed  ',
        ])
            ->assertOk()
            ->assertJsonPath('body', 'Fixed');

        $this->assertNotNull($message->fresh()->edited_at);
        Event::assertDispatched(MessageEdited::class);

        Sanctum::actingAs($peer);

        $this->patchJson("/api/conversations/{$conversation->id}/messages/{$message->id}", [
            'body' => 'Hijacked',
        ])->assertForbidden();
    }

    public function test_messages_can_be_searched_inside_a_conversation(): void
    {
        $me = User::factory()->create();
        $peer = User::factory()->create();
        $conversation = $this->directConversation($me, $peer);

        $conversation->messages()->create(['user_id' => $peer->id, 'body' => 'Mingalaba friend', 'type' => 'text']);
        $conversation->messages()->create(['user_id' => $me->id, 'body' => 'Dinner tonight?', 'type' => 'text']);

        Sanctum::actingAs($me);

        $this->getJson("/api/conversations/{$conversation->id}/messages/search?q=minga")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.body', 'Mingalaba friend');

        $this->getJson("/api/conversations/{$conversation->id}/messages/search?q=%25")
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_global_search_only_returns_messages_from_joined_conversations(): void
    {
        $me = User::factory()->create();
        $peer = User::factory()->create();
        $stranger = User::factory()->create();
        $mine = $this->directConversation($me, $peer);
        $theirs = $this->directConversation($peer, $stranger);

        $mine->messages()->create(['user_id' => $peer->id, 'body' => 'Mingalaba from my chat', 'type' => 'text']);
        $theirs->messages()->create(['user_id' => $stranger->id, 'body' => 'Mingalaba private chat', 'type' => 'text']);

        Sanctum::actingAs($me);

        $this->getJson('/api/messages/search?q=minga')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.body', 'Mingalaba from my chat')
            ->assertJsonPath('data.0.conversation_id', $mine->id);

        $this->getJson('/api/messages/search?q=%25')
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_shared_media_can_be_listed_by_category_and_is_access_protected(): void
    {
        $me = User::factory()->create();
        $peer = User::factory()->create();
        $conversation = $this->directConversation($me, $peer);

        $attributes = [
            ['type' => 'image', 'body' => '', 'attachment_path' => 'chat/1/photo.jpg', 'attachment_name' => 'photo.jpg'],
            ['type' => 'video', 'body' => '', 'attachment_path' => 'chat/1/clip.mp4', 'attachment_name' => 'clip.mp4'],
            ['type' => 'voice', 'body' => '', 'attachment_path' => 'chat/1/voice.m4a', 'attachment_name' => 'voice.m4a'],
            ['type' => 'file', 'body' => '', 'attachment_path' => 'chat/1/doc.pdf', 'attachment_name' => 'doc.pdf'],
            ['type' => 'text', 'body' => 'just text'],
        ];

        foreach ($attributes as $item) {
            $conversation->messages()->create($item + ['user_id' => $me->id]);
        }

        Sanctum::actingAs($me);

        $this->getJson("/api/conversations/{$conversation->id}/media")
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.type', 'video')
            ->assertJsonPath('data.1.type', 'image');

        $this->getJson("/api/conversations/{$conversation->id}/media?type=file")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.type', 'file');

        $this->getJson("/api/conversations/{$conversation->id}/media?type=audio")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.type', 'voice');

        Sanctum::actingAs(User::factory()->create());

        $this->getJson("/api/conversations/{$conversation->id}/media")
            ->assertForbidden();
    }

    public function test_typing_notifications_are_broadcast_to_the_conversation(): void
    {
        Event::fake([TypingUpdated::class]);

        $me = User::factory()->create();
        $peer = User::factory()->create();
        $conversation = $this->directConversation($me, $peer);

        Sanctum::actingAs($me);

        $this->postJson("/api/conversations/{$conversation->id}/typing")->assertNoContent();

        Event::assertDispatched(
            TypingUpdated::class,
            fn (TypingUpdated $event) => $event->conversationId === $conversation->id
                && $event->user->id === $me->id,
        );
    }

    public function test_reading_messages_broadcasts_a_receipt_and_respects_privacy(): void
    {
        Event::fake([MessagesRead::class]);

        $me = User::factory()->create();
        $peer = User::factory()->create();
        $conversation = $this->directConversation($me, $peer);

        $conversation->messages()->create(['user_id' => $me->id, 'body' => 'Hello', 'type' => 'text']);

        Sanctum::actingAs($peer);

        $this->postJson("/api/conversations/{$conversation->id}/read")
            ->assertOk()
            ->assertJsonPath('unread_count', 0);

        Event::assertDispatched(
            MessagesRead::class,
            fn (MessagesRead $event) => $event->userId === $peer->id
                && $event->conversationId === $conversation->id,
        );

        Event::fake([MessagesRead::class]);
        $peer->forceFill(['read_receipts' => false])->save();
        $conversation->messages()->create(['user_id' => $me->id, 'body' => 'Second', 'type' => 'text']);

        $this->postJson("/api/conversations/{$conversation->id}/read")->assertOk();

        Event::assertNotDispatched(MessagesRead::class);
    }

    public function test_media_messages_store_the_file_and_return_attachment_metadata(): void
    {
        Storage::fake('public');

        $me = User::factory()->create();
        $peer = User::factory()->create();
        $conversation = $this->directConversation($me, $peer);

        Sanctum::actingAs($me);

        $response = $this->postJson("/api/conversations/{$conversation->id}/messages/media", [
            'type' => 'image',
            'file' => UploadedFile::fake()->create('photo.jpg', 120, 'image/jpeg'),
            'caption' => 'Look at this',
            'client_id' => 'media-client-id',
        ])->assertCreated();

        $response
            ->assertJsonPath('type', 'image')
            ->assertJsonPath('body', 'Look at this')
            ->assertJsonPath('attachment.name', 'photo.jpg');

        $message = Message::sole();
        $this->assertSame('image', $message->type);
        $this->assertNotNull($message->attachment_path);
        Storage::disk('local')->assertExists($message->attachment_path);

        $url = $response->json('attachment.url');
        $this->assertStringContainsString('/storage/chat/'.$conversation->id, $url);
        $this->assertStringContainsString('signature=', $url);
        $this->get(parse_url($url, PHP_URL_PATH))->assertForbidden();
    }

    public function test_android_style_m4a_voice_notes_are_accepted(): void
    {
        Storage::fake('local');

        $me = User::factory()->create();
        $peer = User::factory()->create();
        $conversation = $this->directConversation($me, $peer);

        Sanctum::actingAs($me);

        // Android's AAC recorder writes an ISO-BMFF container that fileinfo
        // detects as video/mp4 even though the file is audio only.
        $path = tempnam(sys_get_temp_dir(), 'atutu_voice_');
        file_put_contents($path, pack('N', 28).'ftypisom'.pack('N', 512).'isomiso2mp41');
        $file = new UploadedFile($path, 'voice.m4a', 'audio/mp4', null, true);
        $this->assertSame('video/mp4', $file->getMimeType());

        $this->postJson("/api/conversations/{$conversation->id}/messages/media", [
            'type' => 'voice',
            'file' => $file,
            'duration' => 4200,
            'client_id' => 'voice-client-id',
        ])
            ->assertCreated()
            ->assertJsonPath('type', 'voice')
            ->assertJsonPath('attachment.duration_ms', 4200)
            ->assertJsonPath('attachment.mime', 'audio/mp4');

        $message = Message::sole();
        $this->assertSame('audio/mp4', $message->attachment_mime);
        Storage::disk('local')->assertExists($message->attachment_path);
    }

    public function test_browser_recorded_webm_voice_notes_are_accepted(): void
    {
        Storage::fake('local');

        $me = User::factory()->create();
        $peer = User::factory()->create();
        $conversation = $this->directConversation($me, $peer);

        Sanctum::actingAs($me);

        // The browser MediaRecorder writes Opus into a WebM container that
        // fileinfo detects as video/webm, so a recorded note was rejected.
        $path = tempnam(sys_get_temp_dir(), 'atutu_voice_');
        file_put_contents($path, "\x1a\x45\xdf\xa3\x42\x82\x84webm\x42\x87\x81\x02\x18\x53\x80\x67".str_repeat("\x00", 64));
        $file = new UploadedFile($path, 'voice-1.webm', 'audio/webm;codecs=opus', null, true);
        $this->assertSame('video/webm', $file->getMimeType());

        $this->postJson("/api/conversations/{$conversation->id}/messages/media", [
            'type' => 'voice',
            'file' => $file,
            'duration' => 3000,
            'client_id' => 'webm-voice-client-id',
        ])
            ->assertCreated()
            ->assertJsonPath('type', 'voice')
            ->assertJsonPath('attachment.duration_ms', 3000)
            ->assertJsonPath('attachment.mime', 'audio/webm;codecs=opus');

        $message = Message::sole();
        $this->assertSame('audio/webm;codecs=opus', $message->attachment_mime);
        Storage::disk('local')->assertExists($message->attachment_path);
    }

    public function test_per_chat_settings_control_mute_archive_pin_and_draft(): void
    {
        $me = User::factory()->create();
        $peer = User::factory()->create();
        $conversation = $this->directConversation($me, $peer);

        Sanctum::actingAs($me);

        $this->patchJson("/api/conversations/{$conversation->id}/settings", [
            'muted_until' => now()->addWeek()->toIso8601String(),
            'archived' => true,
            'pinned' => true,
            'draft' => 'Unsent thought',
        ])
            ->assertOk()
            ->assertJsonPath('settings.archived', true)
            ->assertJsonPath('settings.pinned', true)
            ->assertJsonPath('settings.draft', 'Unsent thought');

        $row = $conversation->participants()->whereKey($me->id)->first();
        $this->assertNotNull($row->pivot->muted_until);
        $this->assertNotNull($row->pivot->archived_at);
        $this->assertNotNull($row->pivot->pinned_at);

        $this->getJson('/api/conversations')
            ->assertOk()
            ->assertJsonPath('data.0.id', $conversation->id)
            ->assertJsonPath('data.0.archived_at', fn ($value) => $value !== null)
            ->assertJsonPath('data.0.draft', 'Unsent thought');

        $this->patchJson("/api/conversations/{$conversation->id}/settings", [
            'archived' => false,
            'pinned' => false,
            'draft' => null,
            'muted_until' => null,
        ])
            ->assertOk()
            ->assertJsonPath('settings.archived', false)
            ->assertJsonPath('settings.draft', null);
    }

    public function test_sending_a_message_clears_the_sender_draft(): void
    {
        $me = User::factory()->create();
        $peer = User::factory()->create();
        $conversation = $this->directConversation($me, $peer);

        $conversation->participants()->updateExistingPivot($me->id, ['draft' => 'Draft body']);

        Sanctum::actingAs($me);

        $this->postJson("/api/conversations/{$conversation->id}/messages", ['body' => 'Sent'])->assertCreated();

        $this->assertNull(
            $conversation->participants()->whereKey($me->id)->first()->pivot->draft,
        );
    }

    public function test_conversations_show_read_receipts_and_pinned_chats_are_sorted_first(): void
    {
        $me = User::factory()->create();
        $first = User::factory()->create();
        $second = User::factory()->create();
        $older = $this->directConversation($me, $first);
        $newer = $this->directConversation($me, $second);

        $older->messages()->create(['user_id' => $me->id, 'body' => 'Older', 'type' => 'text']);
        $newer->messages()->create(['user_id' => $second->id, 'body' => 'Newer', 'type' => 'text']);

        $older->participants()->updateExistingPivot($first->id, [
            'last_read_message_id' => $older->messages()->max('id'),
        ]);
        $older->participants()->updateExistingPivot($me->id, ['pinned_at' => now()]);

        Sanctum::actingAs($me);

        $this->getJson('/api/conversations')
            ->assertOk()
            ->assertJsonPath('data.0.id', $older->id)
            ->assertJsonPath('data.0.peer_last_read_message_id', fn ($value) => $value > 0);
    }

    public function test_groups_are_created_with_an_owner_system_message_and_members(): void
    {
        $me = User::factory()->create(['name' => 'Aung Aung']);
        $first = User::factory()->create();
        $second = User::factory()->create();

        Sanctum::actingAs($me);

        $response = $this->postJson('/api/conversations', [
            'type' => 'group',
            'title' => 'Weekend plans',
            'description' => 'Where to go',
            'user_ids' => [$first->id, $second->id],
        ])->assertCreated();

        $response
            ->assertJsonPath('type', 'group')
            ->assertJsonPath('title', 'Weekend plans')
            ->assertJsonPath('my_role', 'owner')
            ->assertJsonPath('participant_count', 3);

        $conversation = Conversation::sole();

        $this->assertSame(
            Conversation::ROLE_OWNER,
            $conversation->participants()->whereKey($me->id)->first()->pivot->role,
        );
        $this->assertSame(
            Conversation::ROLE_MEMBER,
            $conversation->participants()->whereKey($first->id)->first()->pivot->role,
        );

        $system = $conversation->messages()->where('type', 'system')->sole();
        $this->assertStringContainsString('Weekend plans', $system->body);
        $this->assertSame($system->id, $conversation->last_message_id);
    }

    public function test_only_admins_can_rename_a_group(): void
    {
        $me = User::factory()->create();
        $member = User::factory()->create();
        $conversation = $this->groupConversation($me, [$member]);

        $conversation->participants()->updateExistingPivot($member->id, [
            'role' => Conversation::ROLE_MEMBER,
        ]);

        Sanctum::actingAs($member);

        $this->patchJson("/api/conversations/{$conversation->id}", ['title' => 'Hijacked'])
            ->assertForbidden();

        Sanctum::actingAs($me);

        $this->patchJson("/api/conversations/{$conversation->id}", ['title' => 'Renamed group'])
            ->assertOk()
            ->assertJsonPath('title', 'Renamed group');

        $system = $conversation->messages()->where('type', 'system')->latest('id')->first();
        $this->assertStringContainsString('Renamed group', $system->body);
    }

    public function test_admins_can_manage_members_and_ownership_transfers_on_leave(): void
    {
        $owner = User::factory()->create();
        $admin = User::factory()->create();
        $member = User::factory()->create();
        $newcomer = User::factory()->create();
        $conversation = $this->groupConversation($owner, [$admin, $member]);

        Sanctum::actingAs($owner);

        $this->postJson("/api/conversations/{$conversation->id}/participants/{$admin->id}/promote")
            ->assertOk()
            ->assertJsonPath('participant_count', 3);

        $this->assertSame(
            Conversation::ROLE_ADMIN,
            $conversation->participants()->whereKey($admin->id)->first()->pivot->role,
        );

        Sanctum::actingAs($admin);

        $this->postJson("/api/conversations/{$conversation->id}/participants", [
            'user_ids' => [$newcomer->id],
        ])
            ->assertOk()
            ->assertJsonPath('participant_count', 4);

        $this->deleteJson("/api/conversations/{$conversation->id}/participants/{$member->id}")
            ->assertNoContent();

        $this->assertNull(
            $conversation->participants()->whereKey($member->id)->first(),
        );

        Sanctum::actingAs($owner);

        $this->deleteJson("/api/conversations/{$conversation->id}/participants/{$owner->id}")
            ->assertNoContent();

        $conversation->refresh();
        $this->assertSame(
            Conversation::ROLE_OWNER,
            $conversation->participants()->whereKey($admin->id)->first()->pivot->role,
        );
        $this->assertStringContainsString(
            'left the group',
            $conversation->messages()->where('type', 'system')->latest('id')->first()->body,
        );
    }

    public function test_shared_media_summary_counts_attachments_links_and_protects_access(): void
    {
        $me = User::factory()->create();
        $peer = User::factory()->create();
        $conversation = $this->directConversation($me, $peer);

        $messages = [
            ['type' => 'image', 'body' => ''],
            ['type' => 'video', 'body' => ''],
            ['type' => 'audio', 'body' => ''],
            ['type' => 'voice', 'body' => ''],
            ['type' => 'file', 'body' => ''],
            ['type' => 'text', 'body' => 'check https://atutu.app'],
            ['type' => 'text', 'body' => 'plain message'],
            ['type' => 'system', 'body' => 'someone joined'],
        ];

        foreach ($messages as $attributes) {
            $conversation->messages()->create($attributes + ['user_id' => $me->id]);
        }

        Sanctum::actingAs($me);

        $this->getJson("/api/conversations/{$conversation->id}/media-summary")
            ->assertOk()
            ->assertJson([
                'images' => 1,
                'videos' => 1,
                'audio' => 2,
                'files' => 1,
                'links' => 1,
                'media' => 2,
                'total' => 5,
            ]);

        Sanctum::actingAs(User::factory()->create());

        $this->getJson("/api/conversations/{$conversation->id}/media-summary")
            ->assertForbidden();
    }

    private function groupConversation(User $owner, array $members): Conversation
    {
        $conversation = Conversation::create([
            'type' => 'group',
            'title' => 'Test group',
            'created_by' => $owner->id,
        ]);

        $conversation->participants()->attach($owner->id, [
            'role' => Conversation::ROLE_OWNER,
        ]);

        foreach ($members as $member) {
            $conversation->participants()->attach($member->id, [
                'role' => Conversation::ROLE_MEMBER,
            ]);
        }

        return $conversation;
    }
}
