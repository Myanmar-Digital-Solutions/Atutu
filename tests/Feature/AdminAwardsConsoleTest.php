<?php

namespace Tests\Feature;

use App\Modules\Awards\Models\AwardCategory;
use App\Modules\Awards\Models\AwardEdition;
use App\Modules\Awards\Models\AwardJuryScore;
use App\Modules\Awards\Models\AwardNominee;
use App\Modules\Awards\Models\AwardResult;
use App\Modules\Awards\Models\AwardRound;
use App\Modules\Awards\Models\AwardVote;
use App\Modules\Bookings\Models\BookingEvent;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Services\WalletService;
use Database\Seeders\AwardsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The console is where a ceremony is actually run, so these tests walk the operator's
 * order of work: build the shortlist, price the ballot, mark the jury scores, seal the
 * envelope, publish it, pay the organizer — and look for the farm on the way.
 *
 * The one promise worth testing hard is that nothing here publishes a winner by editing
 * a row: a result only exists after a seal and only becomes public through a reveal.
 */
class AdminAwardsConsoleTest extends TestCase
{
    use RefreshDatabase;

    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();

        // The demo show pays its organizer, so the admin running the console is also the
        // organizer the seeder picks up.
        $this->operator = User::factory()->admin()->create();
    }

    private function demoEdition(): AwardEdition
    {
        User::factory()->times(2)->create();
        $this->seed(AwardsSeeder::class);

        return AwardEdition::query()->where('slug', 'mdma-2026')->firstOrFail();
    }

    private function draftEdition(array $attributes = []): AwardEdition
    {
        return AwardEdition::query()->create($attributes + [
            'slug' => 'test-ceremony-'.fake()->unique()->randomNumber(5),
            'title' => 'Test Ceremony',
            'year' => 2027,
            'status' => AwardEdition::STATUS_DRAFT,
            'created_by' => $this->operator->id,
        ]);
    }

    public function test_the_console_refuses_somebody_who_is_not_admin(): void
    {
        $edition = $this->demoEdition();
        $this->actingAs(User::factory()->create());

        $this->get(route('admin.awards.index'))->assertForbidden();
        $this->get(route('admin.awards.editions.show', $edition))->assertForbidden();
        $this->get(route('admin.awards.editions.fraud', $edition))->assertForbidden();
        $this->post(route('admin.awards.editions.settle', $edition))->assertForbidden();
    }

    public function test_the_ceremony_desk_lists_the_demo_ballot(): void
    {
        $this->actingAs($this->operator);
        $this->demoEdition();

        $this->get(route('admin.awards.index'))
            ->assertOk()
            ->assertSee('Myanmar Digital Music Awards 2026')
            ->assertSee('Myanmar Digital Music Awards 2027')
            ->assertSee('Boost revenue');
    }

    public function test_the_edition_console_shows_the_shortlist_the_round_and_the_money(): void
    {
        $edition = $this->demoEdition();
        $this->actingAs($this->operator);

        $this->get(route('admin.awards.editions.show', $edition))
            ->assertOk()
            ->assertSee('Song of the Year')
            ->assertSee('Fan vote week one')
            ->assertSee('Open the ballot')
            ->assertSee('Sealed envelope')
            ->assertSee('Vote audit', false);
    }

    public function test_a_new_ceremony_and_its_first_award_can_be_built_from_the_console(): void
    {
        $this->actingAs($this->operator);

        $this->post(route('admin.awards.editions.store'), [
            'slug' => 'mdma-2028',
            'title' => 'Myanmar Digital Music Awards 2028',
            'title_myanmar' => 'မြန်မာ့ဒစ်ဂျစ်တယ်ဂီတဆုပေးပွဲ ၂၀၂၈',
            'year' => 2028,
            'edition_of' => 'MDMA',
            'city' => 'Yangon',
        ])->assertRedirect();

        $edition = AwardEdition::query()->where('slug', 'mdma-2028')->firstOrFail();

        $this->assertSame(AwardEdition::STATUS_DRAFT, $edition->status);
        $this->assertSame($this->operator->id, $edition->created_by);

        $this->post(route('admin.awards.categories.store', $edition), [
            'slug' => 'song-of-the-year',
            'name' => 'Song of the Year',
            'judging_mode' => AwardCategory::JUDGE_FAN,
        ])->assertRedirect();

        $category = AwardCategory::query()->where('award_edition_id', $edition->id)->firstOrFail();

        $this->assertSame(AwardCategory::STATUS_PUBLISHED, $category->status);
        $this->assertSame(0, (int) $category->jury_weight_bps, 'A fan vote must not carry jury weight by default.');

        $this->post(route('admin.awards.nominees.store', $category), [
            'name' => 'Shwe Waing',
            'work_title' => 'Monsoon Letters',
            'status' => AwardNominee::STATUS_SHORTLISTED,
        ])->assertRedirect();

        $this->assertDatabaseHas('award_nominees', [
            'award_category_id' => $category->id,
            'name' => 'Shwe Waing',
            'status' => AwardNominee::STATUS_SHORTLISTED,
        ]);
    }

    public function test_opening_the_ballot_from_the_console_creates_the_round_fans_vote_in(): void
    {
        $edition = $this->draftEdition(['title' => 'Ballot Setup']);
        $this->actingAs($this->operator);

        $this->post(route('admin.awards.editions.voting', $edition), [
            'name' => 'Round one',
            'starts_at' => now()->subMinute()->format('Y-m-d H:i:s'),
            'ends_at' => now()->addDays(3)->format('Y-m-d H:i:s'),
            'free_votes_per_member' => 2,
            'free_votes_per_day' => 2,
            'boost_allowed' => 1,
            'max_boost_per_member' => 150,
            'votes_per_att' => 5,
        ])->assertRedirect();

        $round = AwardRound::query()->where('award_edition_id', $edition->id)->firstOrFail();

        $this->assertSame(AwardRound::STATUS_OPEN, $round->status);
        $this->assertSame(2, $round->freeAllowance());
        $this->assertTrue($round->pricesBoosts());
        $this->assertTrue($edition->fresh()->votingOpen(), 'Opening the ballot must also open the ceremony.');
        $this->assertSame(
            $round->ends_at?->toDateTimeString(),
            $edition->fresh()->voting_ends_at?->toDateTimeString(),
            'The round window and the ceremony countdown must agree.',
        );
    }

    public function test_the_status_dropdown_refuses_to_pretend_it_opened_a_ballot(): void
    {
        $edition = $this->draftEdition(['title' => 'No Round Yet']);
        $this->actingAs($this->operator);

        $this->from(route('admin.awards.editions.show', $edition))
            ->post(route('admin.awards.editions.status', $edition), ['status' => AwardEdition::STATUS_VOTING])
            ->assertRedirect(route('admin.awards.editions.show', $edition))
            ->assertSessionHas('status');

        $this->assertSame(AwardEdition::STATUS_DRAFT, $edition->fresh()->status);
        $this->assertSame(
            0,
            AwardRound::query()->where('award_edition_id', $edition->id)->count(),
            'A status change must not silently invent a priced round.',
        );
    }

    public function test_sealing_keeps_the_winner_off_the_public_standings_until_reveal(): void
    {
        $edition = $this->demoEdition();
        $category = $edition->categories()->where('judging_mode', AwardCategory::JUDGE_FAN)->firstOrFail();
        $this->actingAs($this->operator);

        $this->post(route('admin.awards.categories.seal', $category))->assertRedirect();

        $winner = AwardResult::query()->where('award_category_id', $category->id)->where('is_winner', true)->firstOrFail();

        $this->assertSame(AwardResult::STATUS_SEALED, $winner->status);
        $this->assertNull($winner->revealed_at);
        $this->assertSame($this->operator->id, $winner->sealed_by);
        $this->assertNotSame(AwardNominee::STATUS_WINNER, $winner->nominee->status, 'Sealing must not announce anything.');

        $sealed = $this->getJson('/api/v1/awards/categories/'.$category->id.'/standings')
            ->assertOk()
            ->assertJsonPath('meta.revealed', false);

        foreach ($sealed->json('data') as $row) {
            $this->assertFalse($row['is_winner'], 'A sealed envelope leaked a winner to the public standings.');
        }

        $this->post(route('admin.awards.results.reveal', $winner))->assertRedirect();

        $this->assertSame(AwardResult::STATUS_REVEALED, $winner->fresh()->status);
        $this->assertSame(AwardNominee::STATUS_WINNER, $winner->nominee->fresh()->status);
        $this->assertSame(AwardEdition::STATUS_REVEALED, $edition->fresh()->status);

        $revealed = $this->getJson('/api/v1/awards/categories/'.$category->id.'/standings')
            ->assertOk()
            ->assertJsonPath('meta.revealed', true)
            ->json('data');

        $this->assertSame(
            1,
            count(array_filter(array_column($revealed, 'is_winner'))),
            'Exactly one published winner should read as the winner.',
        );
    }

    public function test_reveal_all_publishes_every_sealed_envelope_of_the_ceremony(): void
    {
        $edition = $this->demoEdition();
        $this->actingAs($this->operator);

        foreach ($edition->categories()->where('judging_mode', AwardCategory::JUDGE_FAN)->get() as $category) {
            $this->post(route('admin.awards.categories.seal', $category));
        }

        $sealed = AwardResult::query()->where('award_edition_id', $edition->id)->where('status', AwardResult::STATUS_SEALED)->count();

        $this->assertGreaterThan(0, $sealed);

        $this->from(route('admin.awards.editions.show', $edition))
            ->post(route('admin.awards.editions.reveal', $edition))
            ->assertRedirect()
            ->assertSessionHas('status');

        $this->assertSame(
            0,
            AwardResult::query()->where('award_edition_id', $edition->id)->where('status', AwardResult::STATUS_SEALED)->count(),
        );
        $this->assertSame(AwardEdition::STATUS_REVEALED, $edition->fresh()->status);
    }

    public function test_a_winner_cannot_be_hand_set_before_its_envelope_is_revealed(): void
    {
        $edition = $this->demoEdition();
        $nominee = AwardNominee::query()
            ->whereHas('category', fn ($query) => $query->where('award_edition_id', $edition->id))
            ->firstOrFail();
        $this->actingAs($this->operator);

        $this->from(route('admin.awards.editions.show', $edition))
            ->patch(route('admin.awards.nominees.update', $nominee), [
                'name' => $nominee->name,
                'status' => AwardNominee::STATUS_WINNER,
            ])
            ->assertRedirect()
            ->assertSessionHasErrors('nominee');

        $this->assertNotSame(AwardNominee::STATUS_WINNER, $nominee->fresh()->status);
    }

    public function test_a_published_ceremony_cannot_be_pushed_back_to_an_earlier_phase(): void
    {
        $edition = $this->demoEdition();
        $this->actingAs($this->operator);

        $edition->forceFill(['status' => AwardEdition::STATUS_REVEALED])->save();

        $this->from(route('admin.awards.editions.show', $edition))
            ->post(route('admin.awards.editions.status', $edition), ['status' => AwardEdition::STATUS_VOTING])
            ->assertSessionHasErrors('status');

        $this->assertSame(AwardEdition::STATUS_REVEALED, $edition->fresh()->status);

        $this->post(route('admin.awards.editions.status', $edition), ['status' => AwardEdition::STATUS_ARCHIVED])
            ->assertRedirect();

        $this->assertSame(AwardEdition::STATUS_ARCHIVED, $edition->fresh()->status);
    }

    public function test_jury_marks_are_one_row_per_juror_and_average_into_the_nominee(): void
    {
        $edition = $this->demoEdition();
        $round = AwardRound::query()->where('award_edition_id', $edition->id)->firstOrFail();
        $nominee = AwardNominee::query()
            ->whereHas('category', fn ($query) => $query->where('award_edition_id', $edition->id))
            ->firstOrFail();
        $second = User::factory()->admin()->create();
        $this->actingAs($this->operator);

        $this->post(route('admin.awards.nominees.jury', $nominee), [
            'award_round_id' => $round->id,
            'juror_id' => $this->operator->id,
            'score' => '80',
        ])->assertRedirect()->assertSessionHas('status');

        // The same juror correcting their mark is an edit, not a second ballot.
        $this->post(route('admin.awards.nominees.jury', $nominee), [
            'award_round_id' => $round->id,
            'juror_id' => $this->operator->id,
            'score' => '90',
        ])->assertRedirect();

        $this->post(route('admin.awards.nominees.jury', $nominee), [
            'award_round_id' => $round->id,
            'juror_id' => $second->id,
            'score' => '70',
        ])->assertRedirect();

        $this->assertSame(2, AwardJuryScore::query()->where('award_nominee_id', $nominee->id)->count());
        $this->assertSame(80.0, round((float) $nominee->fresh()->jury_score, 2));
    }

    public function test_a_jury_mark_for_another_ceremony_is_refused(): void
    {
        $edition = $this->demoEdition();
        $other = $this->draftEdition(['title' => 'Elsewhere']);
        $otherRound = AwardRound::query()->create([
            'award_edition_id' => $other->id,
            'name' => 'Elsewhere vote',
            'kind' => AwardRound::KIND_VOTE,
            'starts_at' => now()->subMinute(),
            'ends_at' => now()->addDay(),
            'status' => AwardRound::STATUS_OPEN,
        ]);
        $nominee = AwardNominee::query()
            ->whereHas('category', fn ($query) => $query->where('award_edition_id', $edition->id))
            ->firstOrFail();
        $this->actingAs($this->operator);

        $this->from(route('admin.awards.editions.show', $edition))
            ->post(route('admin.awards.nominees.jury', $nominee), [
                'award_round_id' => $otherRound->id,
                'juror_id' => $this->operator->id,
                'score' => '55',
            ])
            ->assertSessionHasErrors('award_round_id');

        $this->assertSame(0, AwardJuryScore::query()->where('award_nominee_id', $nominee->id)->count());
    }

    public function test_settlement_pays_the_organizer_their_share_and_keeps_the_fee(): void
    {
        $edition = $this->demoEdition();
        $event = BookingEvent::query()->findOrFail($edition->booking_event_id);
        $organizer = $this->operator;
        $this->assertSame($organizer->id, (int) $event->organizer_user_id, 'The demo show must have someone to pay.');

        $collected = (int) AwardVote::query()
            ->whereIn('award_nominee_id', $edition->nominees()->pluck('award_nominees.id'))
            ->sum('amount_paid');

        $this->assertGreaterThan(0, $collected, 'The demo ballot needs paid boosts to settle.');

        $this->actingAs($organizer);
        $wallets = app(WalletService::class);
        $before = (int) $wallets->wallet($organizer)->balance;

        $this->from(route('admin.awards.editions.show', $edition))
            ->post(route('admin.awards.editions.settle', $edition))
            ->assertRedirect()
            ->assertSessionHas('status');

        $edition->refresh();
        $share = (int) config('atutu.awards.organizer_share_bps', 7000);
        $expected = (int) floor($collected * $share / 10_000);

        $this->assertSame($collected, (int) $edition->boost_revenue);
        $this->assertNotNull($edition->settled_at);
        $this->assertSame($expected, (int) $wallets->wallet($organizer)->fresh()->balance - $before);
        $this->assertGreaterThan(0, $expected);

        $this->assertDatabaseHas('wallet_transactions', [
            'user_id' => $organizer->id,
            'amount' => $expected,
            'reason' => 'award_earning',
        ]);
    }

    public function test_the_audit_page_groups_accounts_that_share_an_address(): void
    {
        $edition = $this->demoEdition();
        $nominee = AwardNominee::query()
            ->whereHas('category', fn ($query) => $query->where('award_edition_id', $edition->id))
            ->firstOrFail();
        $round = AwardRound::query()->where('award_edition_id', $edition->id)->firstOrFail();

        $crowd = User::factory()->times(3)->create();
        $hash = 'same-network-hash';

        foreach ($crowd as $member) {
            AwardVote::query()->create([
                'award_round_id' => $round->id,
                'award_nominee_id' => $nominee->id,
                'user_id' => $member->id,
                'source' => AwardVote::SOURCE_FREE,
                'weight' => 1,
                'amount_paid' => 0,
                'ip_hash' => $hash,
                'device_label' => 'identical-farm-phone',
                'vote_day' => today(),
            ]);
        }

        $this->actingAs($this->operator);

        $this->get(route('admin.awards.editions.fraud', $edition))
            ->assertOk()
            ->assertSee('3 accounts')
            ->assertSee('identical-farm-phone')
            ->assertSee('Members');
    }

    public function test_a_nominee_that_already_collects_votes_is_not_deleted(): void
    {
        $edition = $this->demoEdition();
        $voted = AwardNominee::query()
            ->whereHas('votes')
            ->firstOrFail();
        $this->actingAs($this->operator);

        $this->from(route('admin.awards.editions.show', $edition))
            ->delete(route('admin.awards.nominees.destroy', $voted))
            ->assertSessionHasErrors('nominee');

        $this->assertDatabaseHas('award_nominees', ['id' => $voted->id]);
    }

    public function test_an_award_with_sealed_results_survives_a_delete_attempt(): void
    {
        $edition = $this->demoEdition();
        $category = $edition->categories()->where('judging_mode', AwardCategory::JUDGE_FAN)->firstOrFail();
        $this->actingAs($this->operator);

        $this->post(route('admin.awards.categories.seal', $category));

        $this->from(route('admin.awards.editions.show', $edition))
            ->delete(route('admin.awards.categories.destroy', $category))
            ->assertSessionHasErrors('category');

        $this->assertDatabaseHas('award_categories', ['id' => $category->id]);
    }

    public function test_locking_a_round_from_the_console_stamps_the_seal_time(): void
    {
        $edition = $this->demoEdition();
        $round = AwardRound::query()->where('award_edition_id', $edition->id)->firstOrFail();
        $this->actingAs($this->operator);

        $this->post(route('admin.awards.rounds.status', $round), ['status' => AwardRound::STATUS_LOCKED])
            ->assertRedirect()
            ->assertSessionHas('status');

        $round->refresh();

        $this->assertSame(AwardRound::STATUS_LOCKED, $round->status);
        $this->assertNotNull($round->results_locked_at);
    }

    public function test_the_ceremony_details_form_keeps_the_show_and_the_rules_linked(): void
    {
        $edition = $this->draftEdition(['title' => 'Detail Pass']);
        $event = BookingEvent::query()->findOrFail($this->demoEdition()->booking_event_id);
        $this->actingAs($this->operator);

        $this->patch(route('admin.awards.editions.update', $edition), [
            'title' => 'Renamed Ceremony',
            'year' => 2029,
            'booking_event_id' => $event->id,
            'rules' => 'One free ballot per artist every day.',
            'allow_member_nominations' => 1,
            'max_nominations_per_member' => 7,
        ])->assertRedirect();

        $edition->refresh();

        $this->assertSame('Renamed Ceremony', $edition->title);
        $this->assertSame($event->id, (int) $edition->booking_event_id);
        $this->assertTrue($edition->allow_member_nominations);
        $this->assertSame(7, $edition->max_nominations_per_member);
    }
}
