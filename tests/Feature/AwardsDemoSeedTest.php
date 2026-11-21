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
use Database\Seeders\AwardsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The demo ceremony is what a reviewer clicks first, so it has to be worth clicking:
 * a vote that is open, a nomination window, and a broadcast the second screen can find.
 */
class AwardsDemoSeedTest extends TestCase
{
    use RefreshDatabase;

    private function seedTwice(): void
    {
        $this->seed(AwardsSeeder::class);
        $this->seed(AwardsSeeder::class);
    }

    public function test_the_demo_ceremony_is_open_for_voting_with_a_real_ballot(): void
    {
        User::factory()->times(2)->create();
        $this->seedTwice();

        $edition = AwardEdition::query()->where('slug', 'mdma-2026')->firstOrFail();

        $this->assertSame(AwardEdition::STATUS_VOTING, $edition->status);
        $this->assertTrue($edition->votingOpen(), 'The seeded vote window must be open right now.');
        $this->assertFalse($edition->isRevealed(), 'A demo must not pre-announce its winners.');

        $categories = $edition->categories()->get();

        $this->assertGreaterThanOrEqual(4, $categories->count());
        $this->assertSame(
            $categories->pluck('slug')->all(),
            $categories->sortBy(['position', 'id'])->pluck('slug')->all(),
            'Seeded categories must be ordered the way the rail shows them.',
        );

        $fanVote = $categories->firstWhere('judging_mode', AwardCategory::JUDGE_FAN);

        $this->assertNotNull($fanVote);
        $this->assertGreaterThanOrEqual(3, $fanVote->nominees()->where('status', AwardNominee::STATUS_SHORTLISTED)->count());

        // Every fan-vote category needs a published nominee or the ballot renders empty.
        $categories->where('judging_mode', AwardCategory::JUDGE_FAN)
            ->each(fn (AwardCategory $category) => $this->assertGreaterThan(
                0,
                $category->nominees()->where('status', AwardNominee::STATUS_SHORTLISTED)->count(),
                "Category [{$category->slug}] has nobody to vote for.",
            ));

        $round = AwardRound::query()
            ->where('award_edition_id', $edition->id)
            ->where('award_category_id', null)
            ->where('kind', AwardRound::KIND_VOTE)
            ->firstOrFail();

        $this->assertTrue($round->isOpen());
        $this->assertSame(1, $round->freeAllowance(), 'The demo promise is one free vote a day.');
        $this->assertTrue($round->pricesBoosts());
    }

    public function test_seeded_ballots_reach_the_tally_and_the_paid_path(): void
    {
        User::factory()->times(2)->create();
        $this->seedTwice();

        $votes = AwardVote::query()->get();

        $this->assertGreaterThan(0, $votes->count());
        $this->assertGreaterThan(0, $votes->where('source', AwardVote::SOURCE_BOOST)->count(), 'No demo boost means the wallet path never renders.');

        // The denormalised counter is what the API reads, so it has to match the ledger.
        AwardNominee::query()->each(function (AwardNominee $nominee): void {
            $this->assertSame(
                (int) AwardVote::query()->where('award_nominee_id', $nominee->id)->sum('weight'),
                (int) $nominee->votes_count,
            );
        });
    }

    public function test_the_ceremony_carries_a_scheduled_broadcast_and_a_ticketed_hall(): void
    {
        User::factory()->times(2)->create();
        $this->seedTwice();

        $event = BookingEvent::query()->where('slug', 'mdma-2026-awards-night')->firstOrFail();

        $this->assertSame(BookingEvent::STATUS_PUBLISHED, $event->status);
        $this->assertSame(BookingEvent::LIVE_STATE_SCHEDULED, $event->liveState());
        $this->assertSame('YTV Free to Air Channel', $event->broadcaster_name);
        $this->assertTrue($event->salesOpen());

        $edition = AwardEdition::query()->where('slug', 'mdma-2026')->firstOrFail();

        $this->assertSame($event->id, (int) $edition->event?->id, 'The award must point at its own show.');
    }

    public function test_the_next_edition_is_open_for_member_nominations(): void
    {
        User::factory()->times(2)->create();
        $this->seedTwice();

        $edition = AwardEdition::query()->where('slug', 'mdma-2027')->firstOrFail();

        $this->assertTrue($edition->nominationsOpen());
        $this->assertTrue($edition->allow_member_nominations);
        $this->assertGreaterThan(0, $edition->categories()->count(), 'The nomination form needs a category to aim at.');
    }

    public function test_the_archive_holds_an_opened_ceremony_and_the_crowd_has_nominated(): void
    {
        User::factory()->times(4)->create();
        $this->seedTwice();

        // The hall of fame, the envelope wall and a winner's page all read the finished
        // season, so a fresh install has to carry one.
        $past = AwardEdition::query()->where('slug', 'mdma-2025')->firstOrFail();

        $this->assertTrue($past->isRevealed());

        $winners = $past->results()->where('is_winner', true)->where('status', AwardResult::STATUS_REVEALED)->get();

        $this->assertSame($past->categories()->count(), $winners->count(), 'Every archived award needs a published winner.');
        $this->assertNotEmpty($winners->first()->nominee->name);

        // Four awards that all closed on the same tally read like a template, and the hall
        // of fame is exactly the screen where a fan notices.
        $this->assertGreaterThan(1, $winners->pluck('votes_total')->unique()->count());

        // A jury-weighted award must carry its panel, or the wall shows a score of nil.
        $this->assertGreaterThan(
            0,
            AwardJuryScore::query()->whereIn('award_round_id', $past->rounds()->pluck('id'))->count(),
        );

        $nominating = AwardEdition::query()->where('slug', 'mdma-2027')->firstOrFail();

        $crowd = $nominating->categories()->firstOrFail()->nominees()
            ->where('status', AwardNominee::STATUS_NOMINATED)
            ->get();

        $this->assertNotEmpty($crowd, 'The nomination feed has nothing to rank without suggestions.');
        $this->assertTrue($crowd->contains(fn (AwardNominee $nominee) => $nominee->user_id !== null));
        $this->assertSame(0, $crowd->sum('votes_count'), 'A suggestion is not a ballot line.');

        // The supporters board ranks fans, which needs more than one fan in the ledger.
        $this->assertGreaterThanOrEqual(
            3,
            AwardVote::query()->where('source', AwardVote::SOURCE_BOOST)->distinct()->count('user_id'),
        );
    }

    public function test_seeding_twice_changes_nothing(): void
    {
        User::factory()->times(2)->create();

        $this->seed(AwardsSeeder::class);
        $before = $this->snapshot();

        $this->seed(AwardsSeeder::class);

        $this->assertSame($before, $this->snapshot(), 'The demo seeder must be safe to re-run.');
    }

    /**
     * @return array<string, int>
     */
    private function snapshot(): array
    {
        return [
            'editions' => AwardEdition::query()->count(),
            'events' => BookingEvent::query()->count(),
            'categories' => AwardCategory::query()->count(),
            'nominees' => AwardNominee::query()->count(),
            'rounds' => AwardRound::query()->count(),
            'votes' => AwardVote::query()->count(),
        ];
    }
}
