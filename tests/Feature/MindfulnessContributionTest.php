<?php

namespace Tests\Feature;

use App\Modules\Memberships\Models\LoyaltyTransaction;
use App\Modules\Mindfulness\Models\MindfulnessItem;
use App\Modules\Mindfulness\Services\MindfulnessContributionService;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The community side of the Mindfulness library: what a member may offer, how it
 * waits for an editor, and what an approval is worth to the contributor.
 */
class MindfulnessContributionTest extends TestCase
{
    use RefreshDatabase;

    public function test_meta_advertises_the_offering_programme(): void
    {
        $this->actAsUser();

        $response = $this->getJson('/api/mindfulness/contributions/meta')->assertOk();

        $response->assertJsonPath('enabled', true)
            ->assertJsonPath('require_approval', true)
            ->assertJsonPath('reward_points', 25)
            ->assertJsonPath('quota.limit', 5)
            ->assertJsonPath('quota.remaining', 5);

        $this->assertContains(MindfulnessItem::TYPE_GUIDE, $response->json('types'));
        $this->assertContains(MindfulnessItem::TYPE_GUIDE, $response->json('written_types'));
        $this->assertContains(MindfulnessItem::TYPE_BOOK, $response->json('linked_types'));
    }

    public function test_a_written_offering_waits_for_review_and_stays_out_of_the_library(): void
    {
        $this->actAsUser();

        $response = $this->postJson('/api/mindfulness/contributions', $this->guidePayload())->assertCreated();

        $itemId = (int) $response->json('item.id');
        $slug = $response->json('item.slug');

        $response->assertJsonPath('item.status', MindfulnessItem::STATUS_PENDING)
            ->assertJsonPath('item.origin', MindfulnessItem::ORIGIN_COMMUNITY)
            ->assertJsonPath('item.is_published', false)
            ->assertJsonPath('quota.remaining', 4);

        $item = MindfulnessItem::query()->findOrFail($itemId);
        $this->assertSame('sutta-walk-guide', $slug);
        $this->assertFalse($item->is_published);
        $this->assertNull($item->published_at);

        $this->getJson('/api/mindfulness/items')->assertOk()->assertJsonPath('meta.total', 0);
        $this->getJson('/api/mindfulness/home')->assertOk()->assertJsonPath('total_items', 0);
        $this->getJson('/api/mindfulness/items/'.$slug)->assertNotFound();
    }

    public function test_books_talks_and_videos_are_offered_as_links(): void
    {
        $this->actAsUser();

        $this->postJson('/api/mindfulness/contributions', [
            'type' => MindfulnessItem::TYPE_AUDIO,
            'title' => 'Morning chanting in Mahasi style',
        ])->assertStatus(422)->assertJsonValidationErrors('source_url');

        $this->postJson('/api/mindfulness/contributions', [
            'type' => MindfulnessItem::TYPE_AUDIO,
            'title' => 'Morning chanting in Mahasi style',
            'source_url' => 'https://example.org/chanting.mp3',
            'duration_seconds' => 1800,
        ])->assertCreated()->assertJsonPath('item.source_url', 'https://example.org/chanting.mp3');
    }

    public function test_a_written_offering_needs_enough_text_to_be_useful(): void
    {
        $this->actAsUser();

        $this->postJson('/api/mindfulness/contributions', $this->guidePayload([
            'description' => 'A short note.',
        ]))->assertStatus(422)->assertJsonValidationErrors('description');
    }

    public function test_the_daily_quota_stops_further_offerings(): void
    {
        config(['atutu.mindfulness.daily_contribution_limit' => 2]);
        $this->actAsUser();

        foreach (['One', 'Two'] as $index => $label) {
            $this->postJson('/api/mindfulness/contributions', $this->guidePayload([
                'title' => $label.' walking guide',
            ]))->assertCreated();
        }

        $this->postJson('/api/mindfulness/contributions', $this->guidePayload([
            'title' => 'Third walking guide',
        ]))->assertStatus(422)->assertJsonValidationErrors('title');
    }

    public function test_the_same_member_cannot_offer_the_same_title_twice(): void
    {
        $this->actAsUser();
        $this->postJson('/api/mindfulness/contributions', $this->guidePayload())->assertCreated();

        $this->postJson('/api/mindfulness/contributions', $this->guidePayload([
            'description' => str_repeat('Different wording for the same offering. ', 2),
        ]))->assertStatus(422)->assertJsonValidationErrors('title');
    }

    public function test_pausing_contributions_answers_with_a_clear_message(): void
    {
        config(['atutu.mindfulness.contributions_enabled' => false]);
        $this->actAsUser();

        $this->postJson('/api/mindfulness/contributions', $this->guidePayload())
            ->assertStatus(422)
            ->assertJsonValidationErrors('type');
    }

    public function test_guests_cannot_offer(): void
    {
        $this->postJson('/api/mindfulness/contributions', $this->guidePayload())->assertUnauthorized();
        $this->getJson('/api/mindfulness/contributions')->assertUnauthorized();
    }

    public function test_approval_publishes_the_offering_and_credits_the_contributor_once(): void
    {
        $contributor = $this->actAsUser();
        $itemId = (int) $this->postJson('/api/mindfulness/contributions', $this->guidePayload())
            ->json('item.id');
        $slug = MindfulnessItem::query()->findOrFail($itemId)->slug;
        $this->app['auth']->forgetGuards();

        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->post(route('admin.mindfulness.contributions.approve', $itemId))
            ->assertRedirect();

        $item = MindfulnessItem::query()->findOrFail($itemId);
        $this->assertSame(MindfulnessItem::STATUS_APPROVED, $item->status);
        $this->assertTrue($item->is_published);
        $this->assertNotNull($item->published_at);
        $this->assertSame($admin->id, $item->reviewed_by);

        $transactions = LoyaltyTransaction::query()
            ->where('source', LoyaltyTransaction::SOURCE_MINDFULNESS_CONTRIBUTION)
            ->where('source_id', $itemId)
            ->get();

        $this->assertCount(1, $transactions);
        $this->assertSame(25, (int) $transactions[0]->points);
        $this->assertSame($contributor->id, (int) $transactions[0]->user_id);

        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $contributor->id,
            'type' => 'mindfulness.contribution_approved',
        ]);

        $this->getJson('/api/mindfulness/items/'.$slug)->assertOk()
            ->assertJsonPath('item.title', 'Sutta walk guide')
            ->assertJsonPath('item.contributor.id', $contributor->id);

        // Approving twice is refused by the reviewer guard rather than the HTTP
        // route, because the admin buttons are deduped for 10 seconds.
        try {
            app(MindfulnessContributionService::class)->approve($item, $admin);
            $this->fail('A reviewed offering must not be approvable a second time.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('item', $exception->errors());
        }

        $this->assertSame(1, LoyaltyTransaction::query()
            ->where('source', LoyaltyTransaction::SOURCE_MINDFULNESS_CONTRIBUTION)
            ->where('source_id', $itemId)
            ->count());
    }

    public function test_declining_keeps_an_offering_private_and_says_why(): void
    {
        $contributor = $this->actAsUser();
        $itemId = (int) $this->postJson('/api/mindfulness/contributions', $this->guidePayload())
            ->json('item.id');
        $this->app['auth']->forgetGuards();

        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->post(route('admin.mindfulness.contributions.reject', $itemId), [
                'note' => 'Please name the teacher so readers can find the source.',
            ])->assertRedirect();

        $item = MindfulnessItem::query()->findOrFail($itemId);
        $this->assertSame(MindfulnessItem::STATUS_REJECTED, $item->status);
        $this->assertFalse($item->is_published);
        $this->assertStringStartsWith('Please name the teacher', (string) $item->review_note);

        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $contributor->id,
            'type' => 'mindfulness.contribution_rejected',
        ]);
        $this->assertSame(0, LoyaltyTransaction::query()
            ->where('source', LoyaltyTransaction::SOURCE_MINDFULNESS_CONTRIBUTION)
            ->count());

        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($contributor);
        $this->getJson('/api/mindfulness/contributions')->assertOk()
            ->assertJsonPath('data.0.status', MindfulnessItem::STATUS_REJECTED)
            ->assertJsonPath('meta.counts.rejected', 1);
    }

    public function test_a_declined_offering_can_return_to_the_queue_and_be_approved_without_double_payment(): void
    {
        $contributor = $this->actAsUser();
        $itemId = (int) $this->postJson('/api/mindfulness/contributions', $this->guidePayload())
            ->json('item.id');
        $this->app['auth']->forgetGuards();

        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->post(route('admin.mindfulness.contributions.reject', $itemId))->assertRedirect();
        $this->actingAs($admin)->post(route('admin.mindfulness.contributions.restore', $itemId))->assertRedirect();
        $this->assertSame(MindfulnessItem::STATUS_PENDING, MindfulnessItem::query()->findOrFail($itemId)->status);

        $this->actingAs($admin)->post(route('admin.mindfulness.contributions.approve', $itemId))->assertRedirect();

        $item = MindfulnessItem::query()->findOrFail($itemId);
        $this->assertTrue($item->is_published);
        $this->assertSame(1, LoyaltyTransaction::query()
            ->where('source', LoyaltyTransaction::SOURCE_MINDFULNESS_CONTRIBUTION)
            ->where('source_id', $itemId)
            ->count());

        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($contributor);
        $this->getJson('/api/mindfulness/contributions')->assertOk()
            ->assertJsonPath('data.0.status', MindfulnessItem::STATUS_APPROVED)
            ->assertJsonPath('data.0.is_published', true);
    }

    public function test_admins_only_review_community_offerings(): void
    {
        $libraryItem = $this->item();
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->post(route('admin.mindfulness.contributions.approve', $libraryItem->id))
            ->assertSessionHasErrors('item');

        $this->assertFalse(MindfulnessItem::query()->findOrFail($libraryItem->id)->is_published);
    }

    public function test_the_review_queue_lists_pending_offerings_for_admins_only(): void
    {
        $contributor = $this->actAsUser();
        $itemId = (int) $this->postJson('/api/mindfulness/contributions', $this->guidePayload())
            ->json('item.id');
        $this->app['auth']->forgetGuards();

        $member = User::factory()->create();
        $this->actingAs($member)->get('/admin/mindfulness/contributions')->assertForbidden();

        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->get('/admin/mindfulness/contributions')
            ->assertOk()
            ->assertSee('Sutta walk guide')
            ->assertSee(route('admin.mindfulness.contributions.approve', $itemId), false);

        $this->actingAs($admin)->get('/admin/mindfulness/contributions?state=rejected')
            ->assertOk()
            ->assertSee('No community offerings in this state.');

        $this->actingAs($admin)->get('/admin/mindfulness')
            ->assertOk()
            ->assertSee('Offerings to review');
    }

    public function test_an_offering_published_without_review_is_live_immediately(): void
    {
        config(['atutu.mindfulness.require_approval' => false]);
        $contributor = $this->actAsUser();

        $itemId = (int) $this->postJson('/api/mindfulness/contributions', $this->guidePayload())
            ->assertCreated()
            ->assertJsonPath('item.status', MindfulnessItem::STATUS_APPROVED)
            ->assertJsonPath('item.is_published', true)
            ->json('item.id');

        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $contributor->id,
            'type' => 'mindfulness.contribution_published',
        ]);

        $this->assertSame(1, LoyaltyTransaction::query()
            ->where('source', LoyaltyTransaction::SOURCE_MINDFULNESS_CONTRIBUTION)
            ->where('source_id', $itemId)
            ->count());
    }

    private function actAsUser(): User
    {
        $user = User::factory()->create();

        Sanctum::actingAs($user);

        return $user;
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function guidePayload(array $overrides = []): array
    {
        return [
            'type' => MindfulnessItem::TYPE_GUIDE,
            'title' => 'Sutta walk guide',
            'title_myanmar' => 'သုတ္တန် လမ်းညွှန်',
            'topic' => 'meditation',
            'language' => 'my',
            'description' => str_repeat('Walk through the sutta one paragraph at a time, noting how each teaching lands in daily life. ', 2),
            ...$overrides,
        ];
    }

    private function item(array $overrides = []): MindfulnessItem
    {
        static $sequence = 0;

        $sequence++;

        return MindfulnessItem::query()->create([
            'type' => MindfulnessItem::TYPE_BOOK,
            'slug' => 'curated-item-'.$sequence,
            'title' => 'Curated item '.$sequence,
            'topic' => 'general',
            'language' => 'en',
            'is_published' => false,
            'is_featured' => false,
            ...$overrides,
        ]);
    }
}
