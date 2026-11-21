<?php

namespace Tests\Feature;

use App\Modules\Live\Events\LiveMatchScorePublished;
use App\Modules\Live\Models\LiveMatch;
use App\Modules\Live\Models\LiveViewEvent;
use App\Modules\Memberships\Models\MembershipPlan;
use App\Modules\Memberships\Models\MembershipSubscription;
use App\Modules\MiniApps\Platform\CapabilityBroker;
use App\Modules\Users\Models\User;
use Database\Seeders\LiveSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The sports hub does not own the camera: it owns the schedule, the door in front of
 * somebody else's feed, and the number of heads in the room. Every test here is about
 * one of those three.
 */
class LiveSportsHubTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->operator = User::factory()->admin()->create();
    }

    private User $operator;

    public function test_the_schedule_lists_a_match_without_handing_out_its_feed(): void
    {
        $match = $this->match(['is_featured' => true]);

        $page = $this->getJson('/api/live')
            ->assertOk()
            ->assertJsonPath('data.live.0.slug', $match->slug)
            ->assertJsonPath('data.featured.0.slug', $match->slug)
            ->assertJsonPath('data.live.0.state', LiveMatch::STATE_LIVE);

        $page->assertJsonMissingPath('data.live.0.playback_url');
        $page->assertJsonMissingPath('data.live.0.feed_url');

        $this->getJson('/api/live?sport=boxing')->assertOk()->assertJsonCount(0, 'data.live');
    }

    public function test_a_free_broadcast_gives_any_viewer_the_playback_address(): void
    {
        $match = $this->match([
            'feed_url' => 'https://www.youtube.com/watch?v=free-to-air',
            'feed_kind' => LiveMatch::FEED_YOUTUBE,
        ]);

        $this->getJson('/api/live/'.$match->slug)
            ->assertOk()
            ->assertJsonPath('data.state', LiveMatch::STATE_LIVE)
            ->assertJsonPath('data.allowed', true)
            ->assertJsonPath('data.playback_url', 'https://www.youtube.com/watch?v=free-to-air')
            ->assertJsonPath('data.realtime_channel', 'live.'.$match->id.'.air');
    }

    public function test_a_members_only_match_keeps_its_score_behind_the_door(): void
    {
        $match = $this->match([
            'feed_url' => 'https://stream.example.test/lethwei.m3u8',
            'feed_kind' => LiveMatch::FEED_HLS,
            'access' => LiveMatch::ACCESS_MEMBERS,
            'sport' => LiveMatch::SPORT_LETHWEI,
            'score_a' => 2,
            'score_b' => 1,
        ]);

        $this->getJson('/api/live/'.$match->slug)
            ->assertOk()
            ->assertJsonPath('data.allowed', false)
            ->assertJsonPath('data.denied_reason', 'login_required')
            ->assertJsonPath('data.playback_url', null)
            ->assertJsonPath('data.score', null);

        $viewer = User::factory()->create();
        Sanctum::actingAs($viewer);

        $this->getJson('/api/live/'.$match->slug)
            ->assertOk()
            ->assertJsonPath('data.denied_reason', 'membership_required')
            ->assertJsonPath('data.playback_url', null);

        $this->subscribe($viewer);

        $this->getJson('/api/live/'.$match->slug)
            ->assertOk()
            ->assertJsonPath('data.allowed', true)
            ->assertJsonPath('data.playback_url', 'https://stream.example.test/lethwei.m3u8')
            ->assertJsonPath('data.score', 'Dan Myint Kyaing 2 – 1 Hnin Wai La');
    }

    public function test_the_result_is_public_even_when_the_gate_is_shut(): void
    {
        $match = $this->match([
            'feed_url' => 'https://www.youtube.com/watch?v=members-final',
            'access' => LiveMatch::ACCESS_MEMBERS,
            'score_a' => 3,
            'score_b' => 2,
            'result_note' => 'Split decision',
            'starts_at' => now()->subHours(6),
            'ends_at' => now()->subHours(3),
        ]);

        $this->assertSame(LiveMatch::STATE_RESULT, $match->state());

        // The card is what a browser draws after the whistle: the scoreboard is public
        // information, the address of the next broadcast is not.
        $this->getJson('/api/live')
            ->assertOk()
            ->assertJsonPath('data.results.0.result', 'Dan Myint Kyaing 3 – 2 Hnin Wai La · Split decision');

        $this->getJson('/api/live/'.$match->slug)
            ->assertOk()
            ->assertJsonPath('data.allowed', false)
            ->assertJsonPath('data.playback_url', null)
            ->assertJsonPath('data.score', 'Dan Myint Kyaing 3 – 2 Hnin Wai La · Split decision');
    }

    public function test_a_replay_address_moves_the_page_off_result(): void
    {
        $match = $this->match([
            'feed_url' => 'https://www.youtube.com/watch?v=tonight',
            'replay_url' => 'https://www.youtube.com/watch?v=last-week',
            'starts_at' => now()->subDays(2),
            'ends_at' => now()->subDays(2)->addHours(3),
        ]);

        $this->getJson('/api/live/'.$match->slug)
            ->assertOk()
            ->assertJsonPath('data.state', LiveMatch::STATE_REPLAY)
            ->assertJsonPath('data.playback_url', 'https://www.youtube.com/watch?v=last-week');
    }

    public function test_a_match_without_a_listed_whistle_stops_broadcasting_on_its_own(): void
    {
        // No ends_at anywhere: the hub assumes a sport-length window, so a football
        // match is off the LIVE rail after two hours and a Lethwei card after four.
        $football = $this->match([
            'feed_url' => 'https://www.youtube.com/watch?v=no-whistle',
            'starts_at' => now()->subHours(3),
            'ends_at' => null,
        ]);

        $this->assertSame(LiveMatch::STATE_RESULT, $football->state());
        $this->getJson('/api/live')->assertOk()->assertJsonCount(0, 'data.live');
    }

    public function test_the_countdown_runs_before_kickoff_and_a_missing_feed_is_said_out_loud(): void
    {
        $scheduled = $this->match([
            'feed_url' => 'https://www.youtube.com/watch?v=soon',
            'starts_at' => now()->addHours(2),
            'ends_at' => now()->addHours(4),
        ]);

        $this->getJson('/api/live/'.$scheduled->slug)
            ->assertOk()
            ->assertJsonPath('data.state', LiveMatch::STATE_SCHEDULED)
            ->assertJsonPath('data.live', false)
            ->assertJsonPath('data.allowed', true);

        $countdown = $this->getJson('/api/live/'.$scheduled->slug)->json('data.seconds_to_kickoff');
        $this->assertGreaterThan(6000, $countdown);

        $noFeed = $this->match(['starts_at' => now()->addHours(5), 'ends_at' => now()->addHours(7), 'feed_url' => null]);

        $this->getJson('/api/live/'.$noFeed->slug)
            ->assertOk()
            ->assertJsonPath('data.allowed', false)
            ->assertJsonPath('data.denied_reason', 'no_feed')
            ->assertJsonPath('data.playback_url', null);
    }

    public function test_a_draft_fixture_is_invisible_to_the_public(): void
    {
        $draft = $this->match([
            'status' => LiveMatch::STATUS_DRAFT,
            'feed_url' => 'https://www.youtube.com/watch?v=rehearsal',
            'slug' => 'rehearsal-feed',
        ]);

        $this->getJson('/api/live/rehearsal-feed')->assertNotFound();
        $this->getJson('/api/live')->assertOk()->assertJsonCount(0, 'data.live');
        $this->postJson('/api/live/'.$draft->slug.'/watch')->assertNotFound();
    }

    public function test_a_viewer_is_counted_once_per_window_and_the_room_is_measured_from_the_ledger(): void
    {
        $match = $this->match();

        $this->postJson('/api/live/'.$match->slug.'/watch')
            ->assertAccepted()
            ->assertJsonPath('data.counted', true)
            ->assertJsonPath('data.views_count', 1)
            ->assertJsonPath('data.watching_now', 1);

        $this->postJson('/api/live/'.$match->slug.'/watch')
            ->assertAccepted()
            ->assertJsonPath('data.counted', false)
            ->assertJsonPath('data.views_count', 1);

        $member = User::factory()->create();
        Sanctum::actingAs($member);

        $this->postJson('/api/live/'.$match->slug.'/watch')
            ->assertAccepted()
            ->assertJsonPath('data.counted', true)
            ->assertJsonPath('data.views_count', 2)
            ->assertJsonPath('data.watching_now', 2);

        $this->assertSame(2, LiveViewEvent::query()->where('live_match_id', $match->id)->count());
    }

    public function test_a_replay_is_counted_as_a_replay(): void
    {
        $match = $this->match([
            'replay_url' => 'https://www.youtube.com/watch?v=encore',
            'starts_at' => now()->subDays(2),
            'ends_at' => now()->subDays(2)->addHours(3),
        ]);

        $this->postJson('/api/live/'.$match->slug.'/watch', ['kind' => LiveViewEvent::KIND_REPLAY])
            ->assertAccepted()
            ->assertJsonPath('data.kind', LiveViewEvent::KIND_REPLAY);

        $this->assertSame(LiveViewEvent::KIND_REPLAY, LiveViewEvent::query()->where('live_match_id', $match->id)->value('kind'));

        $this->postJson('/api/live/'.$match->slug.'/watch', ['kind' => 'rumour'])->assertStatus(422);
    }

    public function test_watch_is_refused_before_the_viewer_clears_the_gate(): void
    {
        $match = $this->match(['access' => LiveMatch::ACCESS_MEMBERS]);

        $this->postJson('/api/live/'.$match->slug.'/watch')
            ->assertForbidden()
            ->assertJsonPath('error.code', 'login_required');

        $this->assertSame(0, (int) $match->fresh()->views_count);
    }

    public function test_the_console_refuses_somebody_who_is_not_admin(): void
    {
        $match = $this->match();
        $this->actingAs(User::factory()->create());

        $this->get(route('admin.live.index'))->assertForbidden();
        $this->get(route('admin.live.matches.show', $match))->assertForbidden();
        $this->post(route('admin.live.matches.status', $match), ['status' => 'draft'])->assertForbidden();
        $this->post(route('admin.live.matches.score', $match), ['score_a' => 1, 'score_b' => 0])->assertForbidden();
    }

    public function test_the_console_publishes_a_fixture_and_writes_the_scoreboard(): void
    {
        Event::fake([LiveMatchScorePublished::class]);

        $this->actingAs($this->operator);

        $this->post(route('admin.live.matches.store'), [
            'title' => 'Mandalay Derby',
            'sport' => LiveMatch::SPORT_FOOTBALL,
            'contestant_a' => 'Yardamanyan United',
            'contestant_b' => 'Hsihsat United',
            'starts_at' => now()->addHours(30)->format('Y-m-d\TH:i:s'),
        ])->assertSessionHasNoErrors()->assertRedirect();

        $match = LiveMatch::query()->where('title', 'Mandalay Derby')->firstOrFail();
        $this->assertSame(LiveMatch::STATUS_DRAFT, $match->status);

        $this->from(route('admin.live.matches.show', $match))
            ->post(route('admin.live.matches.status', $match), ['status' => LiveMatch::STATUS_PUBLISHED])
            ->assertRedirect(route('admin.live.matches.show', $match));

        $this->post(route('admin.live.matches.feed', $match), [
            'feed_url' => 'https://www.youtube.com/watch?v=derby',
            'feed_kind' => LiveMatch::FEED_YOUTUBE,
            'broadcaster_name' => 'SKY NET',
            'access' => LiveMatch::ACCESS_FREE,
        ])->assertSessionHasNoErrors();

        $this->post(route('admin.live.matches.score', $match), [
            'score_a' => 2,
            'score_b' => 1,
            'result_note' => 'After extra time',
            'publish' => 1,
        ])->assertSessionHasNoErrors();

        Event::assertDispatched(LiveMatchScorePublished::class);

        $fresh = $match->fresh();
        $this->assertSame(LiveMatch::STATUS_PUBLISHED, $fresh->status);
        $this->assertSame('Yardamanyan United 2 – 1 Hsihsat United · After extra time', $fresh->scoreLine());
    }

    public function test_a_published_broadcast_cannot_be_left_with_an_empty_player(): void
    {
        $match = $this->match(['feed_url' => 'https://www.youtube.com/watch?v=keep-me']);

        $this->actingAs($this->operator)
            ->from(route('admin.live.matches.show', $match))
            ->post(route('admin.live.matches.feed', $match), [
                'feed_url' => '',
                'replay_url' => '',
                'access' => LiveMatch::ACCESS_FREE,
            ])
            ->assertSessionHasErrors('feed_url');

        $this->assertNotNull($match->fresh()->feed_url);
    }

    public function test_a_goal_count_above_forty_is_treated_as_a_typo(): void
    {
        $football = $this->match(['sport' => LiveMatch::SPORT_FOOTBALL]);

        $this->actingAs($this->operator)
            ->from(route('admin.live.matches.show', $football))
            ->post(route('admin.live.matches.score', $football), ['score_a' => 51, 'score_b' => 0])
            ->assertSessionHasErrors('score_a');

        // A fight card legitimately scores round counts, so the same numbers pass there.
        $lethwei = $this->match(['sport' => LiveMatch::SPORT_LETHWEI]);

        $this->post(route('admin.live.matches.score', $lethwei), [
            'score_a' => 51,
            'score_b' => 0,
            'result_note' => 'Round tally',
        ])->assertSessionHasNoErrors();
    }

    public function test_a_broadcast_people_have_watch_is_archived_not_deleted(): void
    {
        $watched = $this->match();
        $this->postJson('/api/live/'.$watched->slug.'/watch')->assertAccepted();

        $this->actingAs($this->operator)
            ->from(route('admin.live.matches.show', $watched))
            ->delete(route('admin.live.matches.destroy', $watched))
            ->assertSessionHasErrors('match');

        $this->assertNotNull(LiveMatch::query()->find($watched->id));

        $empty = $this->match(['slug' => 'never-watched']);
        $this->delete(route('admin.live.matches.destroy', $empty))
            ->assertRedirect(route('admin.live.index'));

        $this->assertNull(LiveMatch::query()->find($empty->id));
    }

    public function test_the_console_pages_render_the_desk(): void
    {
        $match = $this->match(['title_myanmar' => 'ရန်ကုန် ယူနိုက်တက်', 'access' => LiveMatch::ACCESS_MEMBERS]);

        $this->actingAs($this->operator);

        $this->get(route('admin.live.index'))
            ->assertOk()
            ->assertSee('Live sports')
            ->assertSee($match->slug);

        $this->get(route('admin.live.matches.show', $match))
            ->assertOk()
            ->assertSee($match->title)
            ->assertSee('Scoreboard')
            ->assertSee('Members only');
    }

    public function test_the_platform_answers_what_is_on_air(): void
    {
        $live = $this->match(['feed_url' => 'https://www.youtube.com/watch?v=on-air']);
        $this->match(['title' => 'Later', 'slug' => 'later-kickoff', 'starts_at' => now()->addHours(9), 'ends_at' => null]);
        $this->match(['title' => 'Hidden draft', 'slug' => 'hidden-draft', 'status' => LiveMatch::STATUS_DRAFT]);

        $broker = $this->app->make(CapabilityBroker::class);

        $result = $broker->invoke('live.now', ['sport' => 'football', 'limit' => 5], null, 'live');

        $this->assertTrue($result->succeeded());
        $this->assertSame([$live->slug], array_column($result->data['on_air'], 'slug'));
        $this->assertSame('later-kickoff', $result->data['next']['slug']);
        $this->assertArrayHasKey('seconds_to_kickoff', $result->data['next']);

        // The door is the manifest, not goodwill: an app that has not declared
        // live.now among the capabilities it consumes cannot read the schedule.
        $this->assertSame('denied', $broker->invoke('live.now', [], null, 'shop')->status);
    }

    public function test_the_hub_disappears_when_live_is_switched_off(): void
    {
        $match = $this->match();

        config(['atutu.live_hub.enabled' => false]);

        $this->getJson('/api/live')->assertNotFound();
        $this->getJson('/api/live/'.$match->slug)->assertNotFound();
    }

    public function test_the_demo_seed_gives_the_hub_a_broadcast_week(): void
    {
        User::factory()->times(4)->create();
        $this->seed(LiveSeeder::class);

        $this->assertDatabaseHas('live_matches', ['slug' => 'm2-elite-yangon-united-vs-shan-united']);
        $this->assertDatabaseHas('live_matches', ['slug' => 'ufc-fight-night-main-card']);

        $live = $this->getJson('/api/live')->assertOk()->json('data');
        $onAir = array_column($live['live'], 'slug');

        $this->assertContains('m2-elite-yangon-united-vs-shan-united', $onAir);
        $this->assertNotContains('basketball-pro-am-rehearsal', $onAir);
        $this->assertContains('boxing-national-gloves-result', array_column($live['results'], 'slug'));

        $members = LiveMatch::query()->where('slug', 'lethwei-all-star-brawl-card')->firstOrFail();
        $this->getJson('/api/live/'.$members->slug)
            ->assertOk()
            ->assertJsonPath('data.denied_reason', 'login_required')
            ->assertJsonPath('data.playback_url', null);

        $this->assertGreaterThan(0, LiveViewEvent::query()->count());
    }

    private function subscribe(User $user): void
    {
        $plan = MembershipPlan::query()->create([
            'name' => 'Atutu Sports',
            'slug' => 'atutu-sports-'.Str::lower(Str::random(6)),
            'price' => 15000,
            'currency' => 'ATT',
            'duration_days' => 30,
            'is_active' => true,
        ]);

        MembershipSubscription::query()->create([
            'user_id' => $user->id,
            'membership_plan_id' => $plan->id,
            'status' => MembershipSubscription::STATUS_ACTIVE,
            'price_paid' => $plan->price,
            'currency' => $plan->currency,
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addDays(30),
        ]);
    }

    private function match(array $attributes = []): LiveMatch
    {
        return LiveMatch::query()->create(array_merge([
            'slug' => 'fixture-'.Str::lower(Str::random(8)),
            'title' => 'Yangon United vs Shan United',
            'sport' => LiveMatch::SPORT_FOOTBALL,
            'competition' => 'M2 Elite Therapeutics League',
            'contestant_a' => 'Dan Myint Kyaing',
            'contestant_b' => 'Hnin Wai La',
            'venue' => 'Thuwunna Stadium',
            'city' => 'Yangon',
            'timezone' => 'Asia/Yangon',
            'starts_at' => now()->subMinutes(40),
            'ends_at' => now()->addMinutes(80),
            'feed_url' => 'https://www.youtube.com/watch?v=demo-feed',
            'feed_kind' => LiveMatch::FEED_YOUTUBE,
            'broadcaster_name' => 'SKY NET Free to Air',
            'access' => LiveMatch::ACCESS_FREE,
            'status' => LiveMatch::STATUS_PUBLISHED,
            'created_by' => $this->operator->id,
        ], $attributes));
    }
}
