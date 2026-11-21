<?php

namespace Tests\Feature;

use App\Modules\Awards\Models\AwardCategory;
use App\Modules\Awards\Models\AwardEdition;
use App\Modules\Awards\Models\AwardNominee;
use App\Modules\Awards\Models\AwardRound;
use App\Modules\Awards\Models\AwardVote;
use App\Modules\Awards\Services\ResultService;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The reading side of the show: an artist page, the envelope wall, the archive, the
 * crowd's nominations and the supporters board. Each of these answers a question a
 * fan asks out loud, and two of them answer it differently for a member than for a
 * stranger — which is exactly where a leak would come from.
 */
class AwardsFeedTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_nominee_page_publishes_the_standing_only_when_the_count_is_public(): void
    {
        config(['atutu.awards.tally.live_counts' => false]);

        $edition = $this->edition(['status' => AwardEdition::STATUS_VOTING]);
        $category = $this->category($edition);
        $leader = $this->nominee($category, ['name' => 'Nine Than', 'votes_count' => 500]);
        $mine = $this->nominee($category, ['name' => 'Sayar Win', 'votes_count' => 100]);
        $suggestion = $this->nominee($category, [
            'name' => 'Not Shortlisted Yet',
            'status' => AwardNominee::STATUS_NOMINATED,
        ]);

        $sealed = $this->getJson('/api/awards/nominees/'.$mine->id)->assertOk();
        $sealed->assertJsonPath('data.nominee.name', 'Sayar Win')
            ->assertJsonPath('data.nominee.votes', null)
            ->assertJsonPath('data.standing.known', false)
            ->assertJsonPath('data.standing.votes', null)
            ->assertJsonPath('data.edition.phase.voting_open', true);

        config(['atutu.awards.tally.live_counts' => true]);

        $open = $this->getJson('/api/awards/nominees/'.$mine->id)->assertOk();
        $open->assertJsonPath('data.standing.known', true)
            ->assertJsonPath('data.standing.votes', 100)
            ->assertJsonPath('data.standing.rank', 2)
            ->assertJsonPath('data.standing.behind_leader', 400)
            ->assertJsonPath('data.field.0.nominee_id', $leader->id);

        // A suggestion the committee has not shortlisted is not a public profile, and
        // it stays off the ballot of the award it was proposed for. Note the category
        // endpoint answers as the resource itself, with no `data` wrapper.
        $this->getJson('/api/awards/nominees/'.$suggestion->id)->assertNotFound();
        $this->getJson('/api/awards/categories/'.$category->id)
            ->assertOk()
            ->assertJsonCount(2, 'nominees');
    }

    public function test_the_envelope_wall_describes_a_sealed_ceremony_without_naming_a_winner(): void
    {
        config(['atutu.awards.tally.live_counts' => false]);

        $operator = $this->user();
        $fan = $this->user();

        $edition = $this->edition(['status' => AwardEdition::STATUS_VOTING]);
        $category = $this->category($edition, ['name' => 'Song of the Year']);
        $winner = $this->nominee($category, ['name' => 'Nine Than']);
        $runner = $this->nominee($category, ['name' => 'Sayar Win']);

        $round = $this->round($edition, $category, ['status' => AwardRound::STATUS_CLOSED]);
        $this->vote($winner, $fan, 9, $round);
        $this->vote($runner, $fan, 4, $round);

        app(ResultService::class)->seal($category, $round, $operator);

        $wall = $this->getJson('/api/awards/'.$edition->slug.'/results')->assertOk();
        $wall->assertJsonPath('data.sealed', true)
            ->assertJsonPath('data.envelopes.total', 1)
            ->assertJsonPath('data.envelopes.open', 0)
            ->assertJsonPath('data.categories.0.revealed', false)
            ->assertJsonPath('data.categories.0.winner', null);

        app(ResultService::class)->revealEdition($edition->refresh(), $operator);

        $opened = $this->getJson('/api/awards/'.$edition->slug.'/results')->assertOk();
        $opened->assertJsonPath('data.sealed', false)
            ->assertJsonPath('data.envelopes.open', 1)
            ->assertJsonPath('data.categories.0.winner.name', 'Nine Than')
            ->assertJsonPath('data.categories.0.winner.votes_total', 9)
            ->assertJsonPath('data.categories.0.runners_up.0.name', 'Sayar Win');
    }

    public function test_the_wall_resolves_a_ceremony_by_id_as_well_as_by_slug(): void
    {
        $edition = $this->edition(['status' => AwardEdition::STATUS_VOTING]);
        $this->category($edition);

        // A notification only carries an id, so the wall has to answer to it.
        $this->getJson('/api/awards/'.$edition->id.'/results')
            ->assertOk()
            ->assertJsonPath('data.edition.slug', $edition->slug);

        $this->getJson('/api/awards/season-does-not-exist/results')->assertNotFound();
    }

    public function test_the_hall_keeps_only_opened_ceremonies_and_names_the_current_one(): void
    {
        config(['atutu.awards.tally.live_counts' => false]);

        $operator = $this->user();
        $fan = $this->user();

        $past = $this->edition([
            'title' => 'MDMA 2025',
            'year' => 2025,
            'status' => AwardEdition::STATUS_VOTING,
        ]);
        $category = $this->category($past, ['name' => 'Artist of the Year']);
        $champion = $this->nominee($category, ['name' => 'Shwe Waing']);
        $round = $this->round($past, $category, ['status' => AwardRound::STATUS_CLOSED]);
        $this->vote($champion, $fan, 12, $round);

        app(ResultService::class)->seal($category, $round, $operator);
        app(ResultService::class)->revealEdition($past->refresh(), $operator);

        // Still counting: belongs in the hall only as the ceremony to vote in.
        $current = $this->edition(['title' => 'MDMA 2026', 'year' => 2026, 'status' => AwardEdition::STATUS_VOTING]);
        $this->category($current);
        $this->edition(['title' => 'Never Published', 'year' => 2024]);

        $hall = $this->getJson('/api/awards/hall')->assertOk();
        $hall->assertJsonCount(1, 'data.editions')
            ->assertJsonPath('data.editions.0.year', 2025)
            ->assertJsonPath('data.editions.0.winners.0.name', 'Shwe Waing')
            ->assertJsonPath('data.editions.0.winners.0.category', 'Artist of the Year')
            ->assertJsonPath('data.total_winners', 1)
            ->assertJsonPath('data.current.slug', $current->slug);

        $this->getJson('/api/awards/hall?year=2030')
            ->assertOk()
            ->assertJsonCount(0, 'data.editions');
    }

    public function test_a_filed_away_ceremony_stays_readable_from_the_hall(): void
    {
        $operator = $this->user();
        $fan = $this->user();

        $past = $this->edition([
            'title' => 'MDMA 2024',
            'year' => 2024,
            'status' => AwardEdition::STATUS_VOTING,
        ]);
        $category = $this->category($past, ['name' => 'Artist of the Year']);
        $champion = $this->nominee($category, ['name' => 'Tharaphi']);
        $round = $this->round($past, $category, ['status' => AwardRound::STATUS_CLOSED]);
        $this->vote($champion, $fan, 30, $round);

        app(ResultService::class)->seal($category, $round, $operator);
        app(ResultService::class)->revealEdition($past->refresh(), $operator);

        // Filing the night away is a catalogue decision, not a secrecy one: the winners were
        // announced on stage, so the hall keeps linking to its wall and to each artist.
        $past->forceFill(['status' => AwardEdition::STATUS_ARCHIVED])->save();

        $this->getJson('/api/awards/'.$past->slug.'/results')
            ->assertOk()
            ->assertJsonPath('data.envelopes.open', 1)
            ->assertJsonPath('data.categories.0.winner.name', 'Tharaphi');

        $this->getJson('/api/awards/nominees/'.$champion->id)
            ->assertOk()
            ->assertJsonPath('data.nominee.is_winner', true);

        $draft = $this->edition(['title' => 'Never Announced', 'year' => 2030]);
        $this->category($draft);

        $this->getJson('/api/awards/'.$draft->slug.'/results')->assertNotFound();
    }

    public function test_the_nomination_feed_shows_the_crowd_and_marks_my_own(): void
    {

        $me = $this->user();
        $rival = $this->user();

        $edition = $this->edition([
            'status' => AwardEdition::STATUS_NOMINATING,
            'allow_member_nominations' => true,
            'max_nominations_per_member' => 3,
            'nomination_ends_at' => now()->addDays(10),
        ]);
        $category = $this->category($edition, ['name' => 'Song of the Year']);

        $mine = $this->nominee($category, [
            'name' => 'My Pick',
            'status' => AwardNominee::STATUS_NOMINATED,
            'user_id' => $me->id,
            'nominations_count' => 2,
            'bio' => 'Best chorus this year.',
        ]);
        $this->nominee($category, [
            'name' => 'Crowd Favourite',
            'status' => AwardNominee::STATUS_NOMINATED,
            'user_id' => $rival->id,
            'nominations_count' => 11,
        ]);
        $this->nominee($category, ['name' => 'Already Shortlisted']);

        Sanctum::actingAs($me);

        $feed = $this->getJson('/api/awards/'.$edition->slug.'/nominations')->assertOk();
        $feed->assertJsonCount(2, 'data.rows')
            ->assertJsonPath('data.rows.0.name', 'Crowd Favourite')
            ->assertJsonPath('data.rows.1.name', 'My Pick')
            ->assertJsonPath('data.rows.1.is_mine', true)
            ->assertJsonPath('data.rows.1.reason', 'Best chorus this year.')
            ->assertJsonPath('data.window.open', true)
            ->assertJsonPath('data.me.used', 1)
            ->assertJsonPath('data.me.limit', 3)
            ->assertJsonPath('data.totals.mentions', 13);

        $this->assertNotSame($mine->id, $feed->json('data.rows.0.nominee_id'));

        // A ceremony that does not take suggestions has no feed to read.
        $closed = $this->edition(['allow_member_nominations' => false]);
        $this->getJson('/api/awards/'.$closed->slug.'/nominations')->assertNotFound();
    }

    public function test_the_supporters_board_ranks_fans_without_printing_their_phone_numbers(): void
    {
        $me = $this->user(['name' => 'Su']);
        $loud = $this->user(['name' => 'Nine']);
        $quiet = $this->user(['name' => 'Sayar']);

        $edition = $this->edition(['status' => AwardEdition::STATUS_VOTING]);
        $category = $this->category($edition);
        $first = $this->nominee($category, ['name' => 'Shwe Waing']);
        $second = $this->nominee($category, ['name' => 'Thiri May']);
        $round = $this->round($edition, $category);

        $this->vote($first, $loud, 40, $round, AwardVote::SOURCE_BOOST, 20);
        $this->vote($second, $loud, 5, $round);
        $this->vote($first, $quiet, 12, $round);
        $this->vote($second, $me, 7, $round);

        Sanctum::actingAs($me);

        $board = $this->getJson('/api/awards/'.$edition->slug.'/supporters?limit=2')->assertOk();
        $board->assertJsonPath('data.board.0.name', 'Nine')
            ->assertJsonPath('data.board.0.votes', 45)
            ->assertJsonPath('data.board.0.spent', 20)
            ->assertJsonPath('data.board.0.supported', 2)
            ->assertJsonPath('data.board.0.is_me', false)
            ->assertJsonPath('data.board.1.name', 'Sayar')
            ->assertJsonPath('data.me.rank', 3)
            ->assertJsonPath('data.me.votes', 7)
            ->assertJsonPath('data.me.on_board', false)
            ->assertJsonPath('data.totals.votes', 64)
            ->assertJsonPath('data.totals.supporters', 3)
            ->assertJsonPath('data.totals.boosted', 20);

        // The board is a public page: an identity field must never ride along.
        $this->assertStringNotContainsString('phone', json_encode($board->json('data')));
        $this->assertStringNotContainsString((string) $me->phone, json_encode($board->json('data')));

        config(['atutu.awards.supporters.enabled' => false]);
        $this->getJson('/api/awards/'.$edition->slug.'/supporters')->assertNotFound();
    }

    /**
     * The catalogue answers a ceremony by slug, and every slug is a legal word, so a
     * member's own read has to sit one segment deeper. Registered any shallower, the
     * router hands it to a ceremony page that was never published and the fan sees an
     * empty screen instead of their own ballots.
     */
    public function test_a_members_own_reads_are_not_swallowed_by_the_ceremony_slug_route(): void
    {
        $this->getJson('/api/awards/my/votes')->assertUnauthorized();
        $this->getJson('/api/awards/my/impact')->assertUnauthorized();
    }

    /**
     * A boosted vote is money the fan spent, so the receipt has to add up: what was
     * cast, what it cost, how long the run has been, and where the picks it moved
     * actually stand. Only ever this member's own rows.
     */
    public function test_a_member_gets_a_receipt_of_their_own_supporting(): void
    {
        config(['atutu.awards.tally.live_counts' => true]);

        $fan = $this->user(['name' => 'Thiri']);
        $rival = $this->user();

        $edition = $this->edition(['status' => AwardEdition::STATUS_VOTING]);
        $category = $this->category($edition, ['name' => 'Song of the Year']);
        $leader = $this->nominee($category, ['name' => 'Nine Than', 'votes_count' => 500]);
        $mine = $this->nominee($category, ['name' => 'Sayar Win', 'votes_count' => 100]);
        $round = $this->round($edition, $category);

        $this->vote($mine, $fan, 1, $round);
        $this->vote($mine, $fan, 20, $round, AwardVote::SOURCE_BOOST, 100);
        $this->vote($mine, $fan, 1, $round, day: now()->subDay()->toDateString());
        $this->vote($leader, $fan, 1, $round, day: now()->subDays(3)->toDateString());
        $this->vote($leader, $rival, 5, $round);

        $elsewhere = $this->edition(['status' => AwardEdition::STATUS_VOTING, 'year' => 2025]);
        $other = $this->nominee($this->category($elsewhere, ['name' => 'Best Album']), ['name' => 'Shwe Waing', 'votes_count' => 40]);
        $this->vote($other, $fan, 2, $this->round($elsewhere, $other->category), day: now()->subDays(10)->toDateString());

        $this->getJson('/api/awards/my/impact')->assertUnauthorized();
        Sanctum::actingAs($fan);

        $whole = $this->getJson('/api/awards/my/impact')->assertOk();
        $whole->assertJsonPath('meta.scope', 'all')
            ->assertJsonPath('data.member.name', 'Thiri')
            ->assertJsonPath('data.totals.votes', 25)
            ->assertJsonPath('data.totals.free_votes', 5)
            ->assertJsonPath('data.totals.boost_votes', 20)
            ->assertJsonPath('data.totals.spent', 100)
            ->assertJsonPath('data.totals.currency', 'ATT')
            ->assertJsonPath('data.totals.days', 4)
            ->assertJsonPath('data.totals.streak', 2)
            ->assertJsonPath('data.totals.nominees', 3)
            ->assertJsonPath('data.totals.categories', 2)
            ->assertJsonPath('data.totals.editions', 2);

        // Somebody else's ballots are not on this page: no identity field at all, and
        // not one row that belongs to the fan who shared the ballot.
        $this->assertArrayNotHasKey('user_id', $whole->json('data'));
        $this->assertStringNotContainsString((string) $rival->email, (string) $whole->getContent());

        $season = $this->getJson('/api/awards/my/impact?edition='.$edition->slug)->assertOk();
        $season->assertJsonPath('meta.scope', 'edition')
            ->assertJsonPath('data.edition.id', $edition->id)
            ->assertJsonPath('data.totals.votes', 23)
            ->assertJsonPath('data.totals.days', 3)
            ->assertJsonPath('data.totals.nominees', 2)
            ->assertJsonPath('data.totals.editions', 1)
            ->assertJsonPath('data.picks.0.nominee_id', $mine->id)
            ->assertJsonPath('data.picks.0.my_votes', 22)
            ->assertJsonPath('data.picks.0.category', 'Song of the Year')
            // The scope chips are named, not derived from a slug.
            ->assertJsonPath('data.picks.0.edition_title', 'Myanmar Digital Music Awards')
            ->assertJsonPath('data.picks.0.votes', 100)
            ->assertJsonPath('data.picks.0.rank', 2)
            ->assertJsonPath('data.picks.0.total_votes', 600)
            ->assertJsonPath('data.picks.0.influence_bps', 2200)
            ->assertJsonPath('data.picks.1.nominee_id', $leader->id);

        // Hide the running count and the money is still the member's own truth.
        config(['atutu.awards.tally.live_counts' => false]);

        $sealed = $this->getJson('/api/awards/my/impact?edition='.$edition->slug)->assertOk();
        $sealed->assertJsonPath('data.totals.spent', 100)
            ->assertJsonPath('data.picks.0.votes', null)
            ->assertJsonPath('data.picks.0.rank', null)
            ->assertJsonPath('data.picks.0.influence_bps', null);

        $this->getJson('/api/awards/my/impact?edition='.Str::random(8))->assertNotFound();
    }

    /**
     * A filed-away night keeps the receipts its voters paid for.
     */
    public function test_a_finished_ceremony_still_answers_for_what_a_member_spent(): void
    {
        config(['atutu.awards.tally.live_counts' => true]);

        $fan = $this->user();
        $edition = $this->edition(['status' => AwardEdition::STATUS_REVEALED]);
        $category = $this->category($edition);
        $winner = $this->nominee($category, ['name' => 'Nine Than', 'votes_count' => 60, 'status' => AwardNominee::STATUS_WINNER]);
        $round = $this->round($edition, $category, ['status' => AwardRound::STATUS_CLOSED]);
        $this->vote($winner, $fan, 30, $round, AwardVote::SOURCE_BOOST, 150);

        Sanctum::actingAs($fan);

        $this->getJson('/api/awards/my/impact?edition='.$edition->slug)
            ->assertOk()
            ->assertJsonPath('data.picks.0.is_winner', true)
            ->assertJsonPath('data.picks.0.influence_bps', 5000)
            ->assertJsonPath('data.totals.spent', 150);

        $this->getJson('/api/awards/my/impact?edition='.$this->edition()->slug)->assertNotFound();
    }

    /**
     * A season can open one vote window for the whole ceremony instead of a round per
     * award. Nothing about that is allowed to go quiet on a fan: the price of a vote
     * and the daily free ballot have to appear on the rules page and on the ballot
     * itself, because that is the money the member is about to spend.
     */
    public function test_a_season_wide_vote_window_is_named_on_the_awards_reads(): void
    {
        config(['atutu.awards.boost.enabled' => true]);

        $fan = $this->user();
        $edition = $this->edition(['status' => AwardEdition::STATUS_VOTING]);
        $own = $this->category($edition, ['name' => 'Song of the Year', 'position' => 0]);
        $borrowed = $this->category($edition, ['name' => 'Best New Artist', 'position' => 1]);
        $this->nominee($own);
        $this->nominee($borrowed);

        $this->round($edition, $own, [
            'free_votes_per_member' => 5,
            'free_votes_per_day' => 2,
            'votes_per_att' => 3,
        ]);
        $season = $this->round($edition, $borrowed, [
            'award_category_id' => null,
            'free_votes_per_member' => 4,
            'free_votes_per_day' => 1,
            'votes_per_att' => 2,
        ]);

        Sanctum::actingAs($fan);

        $detail = $this->getJson('/api/awards/'.$edition->slug)->assertOk();
        $detail->assertJsonPath('data.round.id', $season->id)
            ->assertJsonPath('data.round.free_votes', 1)
            ->assertJsonPath('data.round.votes_per_att', 2)
            ->assertJsonPath('data.round.boost_allowed', true)
            ->assertJsonPath('data.categories.0.round.free_votes', 2)
            ->assertJsonPath('data.categories.0.round.votes_per_att', 3)
            // The award with no round of its own is not given a made-up one; the client
            // reads the season window instead, so the catalogue stays honest about which
            // round is whose.
            ->assertJsonPath('data.categories.1.round', null);

        $ballot = $this->getJson('/api/awards/'.$edition->slug.'/ballot')->assertOk();
        $ballot->assertJsonPath('data.0.round.free_votes', 2)
            ->assertJsonPath('data.0.round.votes_per_att', 3)
            ->assertJsonPath('data.1.round.free_votes', 1)
            ->assertJsonPath('data.1.round.votes_per_att', 2)
            ->assertJsonPath('data.1.accepts_votes', true);
    }

    private function vote(
        AwardNominee $nominee,
        User $user,
        int $weight,
        AwardRound $round,
        string $source = AwardVote::SOURCE_FREE,
        int $paid = 0,
        ?string $day = null,
    ): void {
        AwardVote::query()->create([
            'award_round_id' => $round->id,
            'award_nominee_id' => $nominee->id,
            'user_id' => $user->id,
            'source' => $source,
            'weight' => $weight,
            'amount_paid' => $paid,
            'vote_day' => $day ?? ($source === AwardVote::SOURCE_FREE ? now()->toDateString() : null),
            'idempotency_key' => 'feed-'.Str::lower(Str::random(16)),
        ]);
    }

    private function user(array $attributes = []): User
    {
        return User::factory()->create(array_merge([
            'email' => 'awards-feed-'.Str::lower(Str::random(8)).'@example.com',
        ], $attributes));
    }

    private function edition(array $attributes = []): AwardEdition
    {
        return AwardEdition::query()->create(array_merge([
            'slug' => 'feed-'.Str::lower(Str::random(8)),
            'title' => 'Myanmar Digital Music Awards',
            'year' => 2026,
            'timezone' => 'Asia/Yangon',
            'status' => AwardEdition::STATUS_DRAFT,
            'allow_member_nominations' => false,
            'max_nominations_per_member' => 5,
        ], $attributes));
    }

    private function category(AwardEdition $edition, array $attributes = []): AwardCategory
    {
        return AwardCategory::query()->create(array_merge([
            'award_edition_id' => $edition->id,
            'slug' => 'award-'.Str::lower(Str::random(6)),
            'name' => 'Best Artist',
            'judging_mode' => AwardCategory::JUDGE_FAN,
            'status' => AwardCategory::STATUS_PUBLISHED,
        ], $attributes));
    }

    private function nominee(AwardCategory $category, array $attributes = []): AwardNominee
    {
        return AwardNominee::query()->create(array_merge([
            'award_category_id' => $category->id,
            'name' => 'Artist '.Str::random(4),
            'status' => AwardNominee::STATUS_SHORTLISTED,
        ], $attributes));
    }

    private function round(AwardEdition $edition, AwardCategory $category, array $attributes = []): AwardRound
    {
        return AwardRound::query()->create(array_merge([
            'award_edition_id' => $edition->id,
            'award_category_id' => $category->id,
            'name' => 'Fan vote',
            'kind' => AwardRound::KIND_VOTE,
            'status' => AwardRound::STATUS_OPEN,
            'starts_at' => now()->subHour(),
            'free_votes_per_member' => 1,
            'votes_per_att' => 1,
            'weight_multiplier' => 1,
            'boost_allowed' => true,
        ], $attributes));
    }
}
