<?php

namespace Tests\Feature;

use App\Modules\Mindfulness\Models\MeditationSession;
use App\Modules\Mindfulness\Models\MindfulnessItem;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MindfulnessMeditationTest extends TestCase
{
    use RefreshDatabase;

    public function test_meditation_endpoints_require_authentication(): void
    {
        $this->getJson('/api/mindfulness/meditation/sessions')->assertUnauthorized();
        $this->postJson('/api/mindfulness/meditation/sessions', [])->assertUnauthorized();
        $this->getJson('/api/mindfulness/meditation/stats')->assertUnauthorized();
    }

    public function test_meditation_sync_upserts_sessions_and_reports_stats(): void
    {
        $user = $this->actAsUser();
        $clientUuid = (string) Str::uuid();
        $guided = MindfulnessItem::query()->create([
            'type' => MindfulnessItem::TYPE_PRACTICE,
            'slug' => 'mindfulness-of-breathing',
            'title' => 'Mindfulness of Breathing',
            'topic' => 'meditation',
            'language' => 'en',
            'duration_seconds' => 900,
            'is_published' => true,
            'published_at' => now(),
        ]);

        $payload = [
            'sessions' => [[
                'client_uuid' => $clientUuid,
                'meditation_type' => MeditationSession::TYPE_BREATHING,
                'item_id' => $guided->id,
                'duration_seconds' => 900,
                'is_completed' => true,
                'mood_note' => 'Feeling calm',
                'started_at' => now()->toIso8601String(),
                'ended_at' => now()->toIso8601String(),
            ]],
        ];

        $response = $this->postJson('/api/mindfulness/meditation/sessions', $payload)
            ->assertOk()
            ->assertJsonPath('synced', 1)
            ->assertJsonPath('stats.sessions', 1)
            ->assertJsonPath('stats.minutes', 15)
            ->assertJsonPath('stats.today.minutes', 15)
            ->assertJsonPath('stats.streak_days', 1)
            ->assertJsonPath('stats.best_streak_days', 1);

        $this->assertSame(1, MeditationSession::query()->where('user_id', $user->id)->count());
        $this->assertSame($clientUuid, $response->json('sessions.0.client_uuid'));
        $this->assertSame('Mindfulness of Breathing', $response->json('sessions.0.item.title'));

        $payload['sessions'][0]['duration_seconds'] = 600;
        $payload['sessions'][0]['is_completed'] = false;

        $this->postJson('/api/mindfulness/meditation/sessions', $payload)
            ->assertOk()
            ->assertJsonPath('synced', 1)
            ->assertJsonPath('stats.minutes', 10);

        $this->assertSame(1, MeditationSession::query()->where('user_id', $user->id)->count());
    }

    public function test_meditation_stats_compute_streak_by_type_and_best_streak(): void
    {
        $user = $this->actAsUser();

        $this->meditationSession($user, MeditationSession::TYPE_MINDFULNESS, now());
        $this->meditationSession($user, MeditationSession::TYPE_BREATHING, now());
        $this->meditationSession($user, MeditationSession::TYPE_MINDFULNESS, now()->subDay());
        $this->meditationSession($user, MeditationSession::TYPE_LOVING_KINDNESS, now()->subDays(2));

        $response = $this->getJson('/api/mindfulness/meditation/stats')
            ->assertOk()
            ->assertJsonPath('sessions', 4)
            ->assertJsonPath('today.sessions', 2)
            ->assertJsonPath('streak_days', 3);

        $byType = collect($response->json('by_type'))->keyBy('meditation_type');
        $this->assertSame(2, $byType['mindfulness']['sessions']);
        $this->assertSame(1, $byType['breathing']['sessions']);
        $this->assertSame(1, $byType['loving_kindness']['sessions']);
        $this->assertSame(0, $byType['stress_relief']['sessions']);
        $this->assertSame(3, $response->json('best_streak_days'));
    }

    public function test_meditation_history_filters_by_type(): void
    {
        $user = $this->actAsUser();

        $this->meditationSession($user, MeditationSession::TYPE_MINDFULNESS, now());
        $this->meditationSession($user, MeditationSession::TYPE_BREATHING, now());

        $this->getJson('/api/mindfulness/meditation/sessions?type=mindfulness')
            ->assertOk()
            ->assertJsonPath('meta', null)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.meditation_type', 'mindfulness');
    }

    public function test_meditation_sync_rejects_unknown_type(): void
    {
        $this->actAsUser();

        $this->postJson('/api/mindfulness/meditation/sessions', [
            'sessions' => [[
                'client_uuid' => (string) Str::uuid(),
                'meditation_type' => 'transcendental',
                'duration_seconds' => 60,
                'is_completed' => false,
                'started_at' => now()->toIso8601String(),
            ]],
        ])->assertUnprocessable()->assertJsonValidationErrors(['sessions.0.meditation_type']);
    }

    public function test_meta_includes_meditation_types(): void
    {
        $this->actAsUser();

        $response = $this->getJson('/api/mindfulness/meta')->assertOk();

        $types = collect($response->json('meditation.types'))->keyBy('type');
        $this->assertSame('သတိပဋ္ဌာန်တရား', $types['mindfulness']['label_myanmar']);
        $this->assertSame('မေတ္တာဘာဝနာ', $types['loving_kindness']['label_myanmar']);
        $this->assertSame('စိတ်ဖိစီးမှုလျှော့ချခြင်း', $types['stress_relief']['label_myanmar']);
        $this->assertSame('အသက်ရှူလေ့ကျင့်ခြင်း', $types['breathing']['label_myanmar']);
    }

    private function actAsUser(): User
    {
        $user = User::factory()->create();

        Sanctum::actingAs($user);

        return $user;
    }

    private function meditationSession(User $user, string $type, \DateTimeInterface $startedAt): MeditationSession
    {
        return MeditationSession::query()->create([
            'user_id' => $user->id,
            'client_uuid' => (string) Str::uuid(),
            'meditation_type' => $type,
            'duration_seconds' => 600,
            'is_completed' => true,
            'started_at' => $startedAt,
            'ended_at' => $startedAt,
        ]);
    }
}
