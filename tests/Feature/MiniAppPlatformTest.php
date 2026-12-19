<?php

namespace Tests\Feature;

use App\Modules\Memberships\Models\LoyaltyTransaction;
use App\Modules\MiniApps\Models\Area;
use App\Modules\MiniApps\Models\MiniAppConnection;
use App\Modules\MiniApps\Models\MiniAppIntent;
use App\Modules\MiniApps\Platform\CapabilityBroker;
use App\Modules\MiniApps\Support\Manifest\ManifestRegistry;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The mini app platform seen through HTTP.
 *
 * These requests are what makes the interconnection claim testable: a manifest is
 * only a description until the broker answers for it, so each test drives one rule
 * the broker documents — declared edges, payload validation, the idempotency lease,
 * the operator's switch and the member boundary.
 */
class MiniAppPlatformTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_manifest_endpoint_publishes_a_sound_graph(): void
    {
        $this->actingAsMember();

        $response = $this->getJson('/api/v1/mini-apps/manifest')->assertOk();

        // The same registry the launcher draws from, so this number is the count
        // `MiniAppManifestTest::test_registry_discovers_every_mini_app_without_problems()`
        // pins at 70: adding a tile moves both, and only this one had stayed behind.
        $response->assertJsonCount(70, 'data');
        $this->assertSame([], $response->json('meta.problems'));

        $shop = collect($response->json('data'))->firstWhere('slug', 'shop');

        $this->assertContains('wallet.charge', $shop['consumes']);
        $this->assertNotEmpty($shop['links']);
    }

    public function test_one_manifest_is_readable_by_slug_and_unknown_slugs_404(): void
    {
        $this->actingAsMember();

        $this->getJson('/api/v1/mini-apps/manifest/wallet')
            ->assertOk()
            ->assertJsonPath('data.slug', 'wallet')
            ->assertJsonPath('data.financial', true);

        $this->getJson('/api/v1/mini-apps/manifest/not-an-app')->assertNotFound();
    }

    public function test_every_capability_a_manifest_publishes_is_answered_by_a_handler(): void
    {
        $this->actingAsMember();

        $rows = $this->getJson('/api/v1/mini-apps/capabilities')
            ->assertOk()
            ->assertJsonPath('meta.limit_per_minute', 60)
            ->json('data');

        $this->assertNotEmpty($rows);

        foreach ($rows as $row) {
            $this->assertTrue(
                $row['handled'],
                "Capability [{$row['capability']}] is published by [{$row['provider']}] but no handler answers it."
            );
        }

        $reported = array_column($rows, 'capability');

        $published = [];

        foreach (array_values($this->app->make(ManifestRegistry::class)->all()) as $manifest) {
            $published = array_merge($published, $manifest->provides());
        }

        sort($published);
        sort($reported);

        $this->assertSame($published, $reported);
    }

    public function test_a_member_asks_another_app_to_act_through_the_declared_edge(): void
    {
        $this->actingAsMember();

        $response = $this->postJson('/api/v1/mini-apps/shop/intents', [
            'capability' => 'membership.check',
            'payload' => [],
        ])->assertOk();

        $response->assertJsonPath('data.status', 'succeeded');
        $this->assertArrayHasKey('active', $response->json('data.data'));
    }

    public function test_the_broker_refuses_a_capability_the_caller_never_declared(): void
    {
        $this->actingAsMember();

        // Shop spends through the wallet but never reads a balance through the
        // platform, so the manifest gives the broker no licence for it.
        $response = $this->postJson('/api/v1/mini-apps/shop/intents', [
            'capability' => 'wallet.balance',
        ]);

        $response->assertForbidden()->assertJsonPath('error.details.status', 'denied');

        $this->assertStringContainsString('does not declare', (string) $response->json('error.message'));

        $this->assertDatabaseHas('mini_app_intents', [
            'capability' => 'wallet.balance',
            'consumer_slug' => 'shop',
            'status' => 'denied',
        ]);
    }

    public function test_an_invalid_payload_never_reaches_the_provider(): void
    {
        $this->actingAsMember();

        $response = $this->postJson('/api/v1/mini-apps/shop/intents', [
            'capability' => 'rewards.award',
            'payload' => ['points' => 0],
        ]);

        $response->assertStatus(422)->assertJsonPath('error.details.status', 'failed');

        $this->assertArrayHasKey(
            'points',
            (array) $response->json('error.details.fields'),
            'The provider rejects the payload with its own field names.'
        );

        $this->assertSame(
            0,
            LoyaltyTransaction::query()->where('user_id', $this->member()->id)->count(),
            'A rejected payload must not touch the provider.'
        );
    }

    public function test_an_idempotency_key_awards_points_once_however_often_it_is_retried(): void
    {
        $this->actingAsMember();

        $key = 'test-'.Str::uuid()->toString();

        $first = $this->postJson('/api/v1/mini-apps/shop/intents', [
            'capability' => 'rewards.award',
            'payload' => ['points' => 40],
        ], ['Idempotency-Key' => $key]);

        $first->assertOk()->assertJsonPath('data.status', 'succeeded');

        // The HTTP layer replays the stored response verbatim, so a phone that
        // retries after a timeout sees the answer it already got.
        $this->postJson('/api/v1/mini-apps/shop/intents', [
            'capability' => 'rewards.award',
            'payload' => ['points' => 40],
        ], ['Idempotency-Key' => $key])
            ->assertOk()
            ->assertJsonPath('data.status', 'succeeded')
            ->assertHeader('Idempotency-Replayed', 'true');

        $this->assertSame(1, LoyaltyTransaction::query()->where('user_id', $this->member()->id)->count());
    }

    public function test_the_broker_itself_replays_a_key_and_refuses_a_key_that_means_another_operation(): void
    {
        $this->actingAsMember();
        $member = $this->member();

        $broker = $this->app->make(CapabilityBroker::class);
        $key = 'direct-'.Str::uuid()->toString();

        $award = ['capability' => 'rewards.award', 'points' => 30];

        $this->assertSame('succeeded', $broker->invoke($award['capability'], ['points' => $award['points']], $member, 'shop', $key)->status);
        $this->assertSame('duplicate', $broker->invoke($award['capability'], ['points' => $award['points']], $member, 'shop', $key)->status);
        $this->assertSame(
            'duplicate',
            $broker->invoke($award['capability'], ['points' => $award['points']], $member, 'shop', $key)->status,
            'A third retry must still replay the single award.'
        );

        $this->assertSame(1, LoyaltyTransaction::query()->where('user_id', $member->id)->count());

        // Reusing the key for a different operation is refused rather than honoured,
        // and the refusal is logged without rewriting the original intent.
        $conflict = $broker->invoke('membership.check', [], $member, 'shop', $key);

        $this->assertSame('denied', $conflict->status);
        $this->assertSame(409, $conflict->httpStatus);

        // Four attempts, four rows: the award, two replays and the refusal. Nothing
        // was overwritten, which is the point of the ledger being append-only.
        $this->assertSame(4, MiniAppIntent::query()->where('idempotency_key', $key)->count());

        $original = MiniAppIntent::query()
            ->where('idempotency_key', $key)
            ->where('status', 'succeeded')
            ->firstOrFail();

        $this->assertSame('rewards.award', $original->capability);
    }

    public function test_a_member_cannot_run_a_capability_as_someone_else(): void
    {
        $this->actingAsMember();

        $other = User::factory()->create();

        $this->postJson('/api/v1/mini-apps/shop/intents', [
            'capability' => 'rewards.award',
            'payload' => ['points' => 500, 'user_id' => $other->id],
        ])->assertForbidden();

        $this->assertSame(0, LoyaltyTransaction::query()->where('user_id', $other->id)->count());
    }

    public function test_an_operator_can_pause_one_edge_without_a_deploy(): void
    {
        Artisan::call('mini-apps:discover', ['--sync' => true]);

        $this->actingAsMember();

        $edge = MiniAppConnection::query()
            ->where('capability', 'rewards.award')
            ->where('consumer_slug', 'shop')
            ->firstOrFail();

        $this->postJson('/api/v1/mini-apps/shop/intents', [
            'capability' => 'rewards.award',
            'payload' => ['points' => 10],
        ])->assertOk();

        $edge->forceFill(['status' => MiniAppConnection::STATUS_PAUSED, 'note' => 'provider degraded'])->save();

        // A re-sync must not lift the switch: it is the operator's, not the code's.
        Artisan::call('mini-apps:discover', ['--sync' => true]);

        $this->postJson('/api/v1/mini-apps/shop/intents', [
            'capability' => 'rewards.award',
            'payload' => ['points' => 10],
        ])
            ->assertStatus(409)
            ->assertJsonPath('error.details.status', 'denied');

        $edge->refresh()->forceFill(['status' => MiniAppConnection::STATUS_ACTIVE])->save();

        $this->postJson('/api/v1/mini-apps/shop/intents', [
            'capability' => 'rewards.award',
            'payload' => ['points' => 10],
        ])->assertOk();
    }

    public function test_the_switch_board_is_admin_only(): void
    {
        $this->actingAsMember();

        $this->getJson('/api/v1/mini-apps/connections')->assertForbidden();

        $admin = User::factory()->create(['is_admin' => true]);
        Sanctum::actingAs($admin);

        $this->getJson('/api/v1/mini-apps/connections')->assertOk();
    }

    public function test_the_pause_and_resume_endpoints_drive_the_board(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        Sanctum::actingAs($admin);

        $edge = MiniAppConnection::query()->create([
            'consumer_slug' => 'shop',
            'provider_slug' => 'rewards',
            'capability' => 'rewards.award',
            'status' => MiniAppConnection::STATUS_ACTIVE,
        ]);

        $this->postJson("/api/v1/mini-apps/connections/{$edge->id}/pause", ['note' => 'degraded'])
            ->assertOk()
            ->assertJsonPath('data.status', 'paused')
            ->assertJsonPath('data.note', 'degraded');

        $this->assertSame($admin->id, $edge->refresh()->paused_by);

        $this->postJson("/api/v1/mini-apps/connections/{$edge->id}/resume")
            ->assertOk()
            ->assertJsonPath('data.status', 'active');

        $this->assertNull($edge->refresh()->paused_at);
    }

    public function test_unified_search_only_answers_for_apps_that_declared_a_catalogue(): void
    {
        $this->actingAsMember();

        $response = $this->getJson('/api/v1/mini-apps/search?q=tea')->assertOk();

        $this->assertSame('tea', $response->json('data.term'));
        $this->assertIsArray($response->json('data.groups'));

        $this->getJson('/api/v1/mini-apps/search?q=tea&apps=nonsense')
            ->assertStatus(422)
            ->assertJsonPath('error.message', 'Unknown mini app: nonsense.');
    }

    public function test_unified_search_answers_from_the_catalogues_a_manifest_declared(): void
    {
        Area::query()->create([
            'name' => 'Bahan Township',
            'slug' => 'bahan-township',
            'city' => 'Yangon',
            'latitude' => 16.78,
            'longitude' => 96.15,
            'is_active' => true,
        ]);

        $this->actingAsMember();

        $groups = collect($this->getJson('/api/v1/mini-apps/search?q=Bahan')
            ->assertOk()
            ->json('data.groups'));

        $group = $groups->firstWhere('app', 'locations');

        $this->assertNotNull($group, 'The locations manifest declares an areas catalogue.');
        $this->assertSame('Bahan Township', $group['items'][0]['title']);
        $this->assertSame('Yangon', $group['items'][0]['subtitle']);
        $this->assertSame('locations', $group['items'][0]['target']['screen']);

        // The apps filter keeps the answer to the catalogues the member asked for.
        $this->assertSame(['locations'], array_column(
            $this->getJson('/api/v1/mini-apps/search?q=Bahan&apps=locations')->assertOk()->json('data.groups'),
            'app'
        ));

        Area::query()->where('slug', 'bahan-township')->update(['is_active' => false]);

        $this->assertSame(0, $this->getJson('/api/v1/mini-apps/search?q=Bahan')->assertOk()->json('data.total'));
    }

    public function test_the_catalogues_are_declared_across_the_board_not_just_one_app(): void
    {
        $declared = collect($this->app->make(ManifestRegistry::class)->all())
            ->filter(static fn ($manifest): bool => $manifest->searches() !== [])
            ->keys()
            ->sort()
            ->values()
            ->all();

        $this->assertGreaterThanOrEqual(20, count($declared), 'Public catalogues should be searchable super-app-wide.');

        foreach (['dictionary', 'jobs', 'learning', 'marketplace', 'public-services'] as $slug) {
            $this->assertContains($slug, $declared);
        }
    }

    public function test_related_cards_and_entitlement_answer_for_the_member(): void
    {
        $this->actingAsMember();

        $this->getJson('/api/v1/mini-apps/entitlement')
            ->assertOk()
            ->assertJsonStructure(['data' => ['source', 'key', 'label', 'rank']]);

        $this->getJson('/api/v1/mini-apps/related?entity=not.a&id=1')
            ->assertStatus(422);
    }

    private ?User $member = null;

    private function actingAsMember(): void
    {
        Sanctum::actingAs($this->member());
    }

    private function member(): User
    {
        return $this->member ??= User::factory()->create();
    }
}
