<?php

namespace Tests\Feature;

use App\Modules\Mindfulness\Models\MindfulnessItem;
use App\Modules\Mindfulness\Models\PadedSession;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MindfulnessTest extends TestCase
{
    use RefreshDatabase;

    public function test_meta_lists_types_topics_and_paded_presets_for_published_items(): void
    {
        $this->actAsUser();
        $this->item(['type' => MindfulnessItem::TYPE_BOOK, 'topic' => 'meditation']);
        $this->item(['type' => MindfulnessItem::TYPE_AUDIO, 'topic' => 'chanting']);
        $this->item(['type' => MindfulnessItem::TYPE_AUDIO, 'topic' => 'chanting', 'is_published' => false]);

        $response = $this->getJson('/api/mindfulness/meta')->assertOk();

        $types = collect($response->json('types'))->keyBy('type');

        $this->assertSame(1, $types['book']['count']);
        $this->assertSame(1, $types['audio']['count']);
        $this->assertSame(0, $types['video']['count']);
        $this->assertSame(0, $types['practice']['count']);
        $this->assertSame(2, collect($response->json('topics'))->sum('count'));
        $this->assertSame(PadedSession::BEADS_PER_ROUND, $response->json('paded.beads_per_round'));
        $this->assertSame(108, $response->json('paded.default_beads_per_round'));
        $this->assertSame(PadedSession::MAX_TARGET_ROUNDS, $response->json('paded.max_target_rounds'));
    }

    public function test_home_groups_latest_items_by_type_and_hides_unpublished(): void
    {
        $this->actAsUser();
        $this->item(['type' => MindfulnessItem::TYPE_BOOK, 'is_featured' => true]);
        $this->item(['type' => MindfulnessItem::TYPE_AUDIO]);
        $this->item(['type' => MindfulnessItem::TYPE_VIDEO, 'is_published' => false]);

        $response = $this->getJson('/api/mindfulness/home')->assertOk();

        $types = collect($response->json('types'))->keyBy('type');

        $this->assertCount(1, $response->json('featured'));
        $this->assertCount(1, $types['book']['items']);
        $this->assertCount(1, $types['audio']['items']);
        $this->assertCount(0, $types['video']['items']);
        $this->assertSame(2, $response->json('total_items'));
    }

    public function test_it_filters_and_paginates_items(): void
    {
        $this->actAsUser();
        $this->item(['slug' => 'breathing-basics', 'type' => MindfulnessItem::TYPE_PRACTICE, 'title' => 'Breathing basics']);
        $this->item(['slug' => 'loving-kindness', 'type' => MindfulnessItem::TYPE_PRACTICE, 'title' => 'Loving kindness']);
        $this->item(['slug' => 'morning-chant', 'type' => MindfulnessItem::TYPE_AUDIO, 'title' => 'Morning chant']);
        $this->item(['slug' => 'hidden-talk', 'type' => MindfulnessItem::TYPE_AUDIO, 'is_published' => false]);

        $practice = $this->getJson('/api/mindfulness/items?type=practice&limit=1')
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('meta.has_more', true)
            ->assertJsonPath('meta.limit', 1);

        $this->assertCount(1, $practice->json('data'));
        $this->assertSame('practice', $practice->json('data.0.type'));

        $search = $this->getJson('/api/mindfulness/items?q=chant')->assertOk();
        $this->assertSame(1, $search->json('meta.total'));
        $this->assertSame('morning-chant', $search->json('data.0.slug'));

        $second = $this->getJson('/api/mindfulness/items?type=practice&limit=1&page=2')->assertOk();
        $this->assertFalse($second->json('meta.has_more'));
    }

    public function test_show_returns_item_with_related_and_hides_unpublished(): void
    {
        $this->actAsUser();
        $item = $this->item(['slug' => 'breathing-basics', 'type' => MindfulnessItem::TYPE_PRACTICE]);
        $this->item(['slug' => 'loving-kindness', 'type' => MindfulnessItem::TYPE_PRACTICE]);
        $this->item(['slug' => 'other-type', 'type' => MindfulnessItem::TYPE_BOOK]);
        $this->item(['slug' => 'hidden-talk', 'type' => MindfulnessItem::TYPE_PRACTICE, 'is_published' => false]);

        $response = $this->getJson('/api/mindfulness/items/breathing-basics')->assertOk();

        $this->assertSame($item->id, $response->json('item.id'));
        $this->assertCount(1, $response->json('related'));
        $this->assertSame('loving-kindness', $response->json('related.0.slug'));

        $this->getJson('/api/mindfulness/items/hidden-talk')->assertNotFound();
    }

    public function test_media_and_cover_stream_for_published_items_only(): void
    {
        $this->actAsUser();
        Storage::fake('local');

        Storage::disk('local')->put('mindfulness/audio/talk.mp3', 'fake-audio');
        Storage::disk('local')->put('mindfulness/covers/cover.jpg', 'fake-image');

        $published = $this->item([
            'type' => MindfulnessItem::TYPE_AUDIO,
            'media_path' => 'mindfulness/audio/talk.mp3',
            'media_mime' => 'audio/mpeg',
            'cover_path' => 'mindfulness/covers/cover.jpg',
        ]);

        $unpublished = $this->item([
            'type' => MindfulnessItem::TYPE_AUDIO,
            'is_published' => false,
            'media_path' => 'mindfulness/audio/talk.mp3',
            'cover_path' => 'mindfulness/covers/cover.jpg',
        ]);

        $this->get('/api/mindfulness/items/'.$published->id.'/media')
            ->assertOk()
            ->assertHeader('Content-Type', 'audio/mpeg');

        $this->get('/api/mindfulness/items/'.$published->id.'/cover')->assertOk();
        $this->get('/api/mindfulness/items/'.$unpublished->id.'/media')->assertNotFound();
        $this->get('/api/mindfulness/items/'.$unpublished->id.'/cover')->assertNotFound();
    }

    public function test_paded_endpoints_require_authentication(): void
    {
        $this->getJson('/api/mindfulness/paded/sessions')->assertUnauthorized();
        $this->postJson('/api/mindfulness/paded/sessions', [])->assertUnauthorized();
        $this->getJson('/api/mindfulness/paded/stats')->assertUnauthorized();
    }

    public function test_paded_sync_upserts_sessions_and_reports_stats(): void
    {
        $user = $this->actAsUser();
        $clientUuid = (string) Str::uuid();

        $payload = [
            'sessions' => [[
                'client_uuid' => $clientUuid,
                'beads_per_round' => 108,
                'target_rounds' => 1,
                'completed_rounds' => 1,
                'bead_count' => 108,
                'duration_seconds' => 600,
                'is_completed' => true,
                'note' => 'Morning sit',
                'started_at' => now()->toIso8601String(),
                'ended_at' => now()->toIso8601String(),
            ]],
        ];

        $response = $this->postJson('/api/mindfulness/paded/sessions', $payload)
            ->assertOk()
            ->assertJsonPath('synced', 1)
            ->assertJsonPath('stats.sessions', 1)
            ->assertJsonPath('stats.beads', 108)
            ->assertJsonPath('stats.rounds', 1)
            ->assertJsonPath('stats.minutes', 10)
            ->assertJsonPath('stats.today.beads', 108)
            ->assertJsonPath('stats.streak_days', 1);

        $this->assertSame(1, PadedSession::query()->where('user_id', $user->id)->count());
        $this->assertSame($clientUuid, $response->json('sessions.0.client_uuid'));

        $payload['sessions'][0]['bead_count'] = 216;
        $payload['sessions'][0]['completed_rounds'] = 2;

        $this->postJson('/api/mindfulness/paded/sessions', $payload)
            ->assertOk()
            ->assertJsonPath('synced', 1)
            ->assertJsonPath('stats.beads', 216);

        $this->assertSame(1, PadedSession::query()->where('user_id', $user->id)->count());
    }

    public function test_paded_stats_count_streak_and_rejects_invalid_presets(): void
    {
        $user = $this->actAsUser();
        $this->padedSession($user, now());
        $this->padedSession($user, now()->subDay());

        $this->getJson('/api/mindfulness/paded/stats')
            ->assertOk()
            ->assertJsonPath('sessions', 2)
            ->assertJsonPath('today.sessions', 1)
            ->assertJsonPath('streak_days', 2)
            ->assertJsonPath('rounds', 2);

        $this->postJson('/api/mindfulness/paded/sessions', [
            'sessions' => [[
                'client_uuid' => (string) Str::uuid(),
                'beads_per_round' => 100,
                'target_rounds' => 1,
                'completed_rounds' => 0,
                'bead_count' => 100,
                'duration_seconds' => 30,
                'is_completed' => false,
                'started_at' => now()->toIso8601String(),
            ]],
        ])->assertUnprocessable()->assertJsonValidationErrors(['sessions.0.beads_per_round']);
    }

    private function actAsUser(): User
    {
        $user = User::factory()->create();

        Sanctum::actingAs($user);

        return $user;
    }

    public function test_admin_pages_render_for_administrators(): void
    {
        $admin = User::factory()->admin()->create();
        $item = $this->item();

        $this->actingAs($admin);

        $this->get('/admin/mindfulness')->assertOk();
        $this->get('/admin/mindfulness/create')->assertOk();
        $this->get('/admin/mindfulness/'.$item->id.'/edit')->assertOk();
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function item(array $overrides = []): MindfulnessItem
    {
        static $sequence = 0;

        $sequence++;

        return MindfulnessItem::query()->create([
            'type' => MindfulnessItem::TYPE_BOOK,
            'slug' => 'item-'.$sequence,
            'title' => 'Dhamma item '.$sequence,
            'topic' => 'general',
            'language' => 'en',
            'is_published' => true,
            'is_featured' => false,
            'published_at' => now(),
            ...$overrides,
        ]);
    }

    private function padedSession(User $user, \DateTimeInterface $startedAt): PadedSession
    {
        return PadedSession::query()->create([
            'user_id' => $user->id,
            'client_uuid' => (string) Str::uuid(),
            'beads_per_round' => 108,
            'target_rounds' => 1,
            'completed_rounds' => 1,
            'bead_count' => 108,
            'duration_seconds' => 600,
            'is_completed' => true,
            'started_at' => $startedAt,
            'ended_at' => $startedAt,
        ]);
    }
}
