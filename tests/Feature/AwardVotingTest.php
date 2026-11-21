<?php

namespace Tests\Feature;

use App\Modules\Awards\Models\AwardCategory;
use App\Modules\Awards\Models\AwardEdition;
use App\Modules\Awards\Models\AwardNominee;
use App\Modules\Awards\Models\AwardResult;
use App\Modules\Awards\Models\AwardRound;
use App\Modules\Awards\Models\AwardVote;
use App\Modules\Awards\Services\ResultService;
use App\Modules\Bookings\Models\BookingEvent;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\Wallet;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The vote is the one part of Atutu that prints a public fact about real people for
 * money, so these tests are mostly about what must NOT happen: no double ballot, no
 * charge without a counted vote, no winner before the envelope opens.
 */
class AwardVotingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // The fraud limiter is its own subject; these tests are not about bursts.
        config(['atutu.awards.fraud.votes_per_minute' => 500]);
    }

    public function test_the_catalogue_lists_seasons_and_hides_sealed_numbers(): void
    {
        config(['atutu.awards.tally.live_counts' => false]);

        $edition = $this->edition(['status' => AwardEdition::STATUS_VOTING]);
        $category = $this->category($edition);
        $this->nominee($category, ['name' => 'Nine Than', 'votes_count' => 4100]);
        $this->nominee($category, ['name' => 'Sayar Win', 'votes_count' => 900]);

        $this->edition(['title' => 'Hidden Season', 'status' => AwardEdition::STATUS_DRAFT]);

        $list = $this->getJson('/api/awards')->assertOk();
        $this->assertCount(1, $list->json('data'));

        $page = $this->getJson('/api/awards/'.$edition->slug)->assertOk();
        $page->assertJsonPath('data.categories.0.nominees.0.name', 'Nine Than')
            ->assertJsonPath('data.categories.0.nominees.0.votes', null)
            ->assertJsonPath('meta.voting_open', true);

        $this->getJson('/api/awards/categories/'.$category->id.'/standings')
            ->assertForbidden();
    }

    public function test_the_first_ballot_is_free_and_the_rest_are_bought(): void
    {
        $voter = $this->user();
        $this->fund($voter, 1000);

        $edition = $this->edition(['status' => AwardEdition::STATUS_VOTING]);
        $category = $this->category($edition);
        $nominee = $this->nominee($category);
        $this->round($edition, $category, ['free_votes_per_member' => 1]);

        Sanctum::actingAs($voter);

        $first = $this->postJson('/api/awards/vote', ['nominee_id' => $nominee->id, 'votes' => 1])
            ->assertCreated()
            ->assertJsonPath('data.free_used', 1)
            ->assertJsonPath('data.boost_used', 0)
            ->assertJsonPath('data.amount_paid', 0)
            ->assertJsonPath('data.nominee_total', 1);

        $this->assertSame(1000, $this->balance($voter));

        $second = $this->postJson('/api/awards/vote', [
            'nominee_id' => $nominee->id,
            'votes' => 5,
        ], ['Idempotency-Key' => 'boost-'.Str::lower(Str::random(12))])
            ->assertCreated()
            ->assertJsonPath('data.free_used', 0)
            ->assertJsonPath('data.boost_used', 5)
            ->assertJsonPath('data.amount_paid', 5);

        $this->assertSame(995, $this->balance($voter));
        $this->assertSame(5, $this->systemBalance(WalletService::ACCOUNT_AWARD_CLEARING));
        $this->assertSame(6, (int) $nominee->refresh()->votes_count);

        // The allowance is spent, not moved: a member who voted gets nothing free today.
        $first->assertJsonPath('data.allowance.free_remaining', 0);
        $second->assertJsonPath('data.allowance.free_remaining', 0);
    }

    public function test_a_vote_that_cannot_be_paid_leaves_no_trace(): void
    {
        $voter = $this->user();

        $edition = $this->edition(['status' => AwardEdition::STATUS_VOTING]);
        $category = $this->category($edition);
        $nominee = $this->nominee($category);
        $this->round($edition, $category, ['free_votes_per_member' => 1]);

        Sanctum::actingAs($voter);

        $this->postJson('/api/awards/vote', ['nominee_id' => $nominee->id, 'votes' => 10])
            ->assertStatus(422)
            ->assertJsonPath('errors.wallet.0', 'Insufficient wallet balance.');

        $this->assertSame(0, AwardVote::query()->count());
        $this->assertSame(0, (int) $nominee->refresh()->votes_count);
        $this->assertSame(0, $this->systemBalance(WalletService::ACCOUNT_AWARD_CLEARING));
    }

    public function test_a_retried_request_counts_once(): void
    {
        $voter = $this->user();

        $edition = $this->edition(['status' => AwardEdition::STATUS_VOTING]);
        $category = $this->category($edition);
        $nominee = $this->nominee($category);
        $this->round($edition, $category, ['free_votes_per_member' => 2]);

        Sanctum::actingAs($voter);

        $key = 'retry-'.Str::lower(Str::random(12));
        $body = ['nominee_id' => $nominee->id, 'votes' => 1];

        $this->postJson('/api/awards/vote', $body, ['Idempotency-Key' => $key])->assertCreated();
        $this->postJson('/api/awards/vote', $body, ['Idempotency-Key' => $key])
            ->assertCreated()
            ->assertHeader('Idempotency-Replayed', 'true');

        $this->assertSame(1, AwardVote::query()->count());
        $this->assertSame(1, (int) $nominee->refresh()->votes_count);
    }

    public function test_voting_is_refused_when_the_poll_is_closed(): void
    {
        $voter = $this->user();

        $edition = $this->edition(['status' => AwardEdition::STATUS_VOTING, 'voting_ends_at' => now()->subHour()]);
        $category = $this->category($edition);
        $nominee = $this->nominee($category);
        $this->round($edition, $category, ['ends_at' => now()->subHour()]);

        Sanctum::actingAs($voter);

        $this->postJson('/api/awards/vote', ['nominee_id' => $nominee->id])
            ->assertStatus(422)
            ->assertJsonValidationErrors('vote');
    }

    public function test_a_winner_stays_sealed_until_an_operator_opens_it(): void
    {
        config(['atutu.awards.tally.live_counts' => false]);

        $fan = $this->user();
        $operator = $this->user();

        $edition = $this->edition(['status' => AwardEdition::STATUS_VOTING]);
        $category = $this->category($edition);
        $winner = $this->nominee($category, ['name' => 'Nine Than']);
        $runner = $this->nominee($category, ['name' => 'Sayar Win']);

        $this->round($edition, $category, ['status' => AwardRound::STATUS_CLOSED]);

        $this->vote($winner, $fan, 7);
        $this->vote($runner, $fan, 3);

        $results = app(ResultService::class)->seal($category, null, $operator);

        $this->assertSame(2, $results->count());
        $this->assertSame(AwardResult::STATUS_SEALED, $results->first()->status);
        $this->assertTrue($results->first()->is_winner);

        $this->getJson('/api/awards/'.$edition->slug)
            ->assertOk()
            ->assertJsonPath('data.categories.0.nominees.0.is_winner', false)
            ->assertJsonPath('data.categories.0.nominees.0.votes', null);

        $this->getJson('/api/awards/categories/'.$category->id.'/standings')->assertForbidden();

        $sealed = AwardResult::query()->where('is_winner', true)->sole();
        app(ResultService::class)->reveal($sealed, $operator);

        $page = $this->getJson('/api/awards/'.$edition->slug)->assertOk();
        $page->assertJsonPath('data.categories.0.nominees.0.is_winner', true)
            ->assertJsonPath('data.categories.0.nominees.0.votes', 7)
            ->assertJsonPath('meta.revealed', true);

        $this->getJson('/api/awards/categories/'.$category->id.'/standings')
            ->assertOk()
            ->assertJsonPath('data.0.nominee_id', $winner->id)
            ->assertJsonPath('data.0.is_winner', true);
    }

    public function test_boost_revenue_splits_between_the_organizer_and_the_platform(): void
    {
        $organizer = $this->user();
        $fan = $this->user();
        $this->fund($fan, 1000);

        $event = $this->event($organizer);
        $edition = $this->edition([
            'status' => AwardEdition::STATUS_VOTING,
            'booking_event_id' => $event->id,
        ]);
        $category = $this->category($edition);
        $nominee = $this->nominee($category);
        $this->round($edition, $category, ['free_votes_per_member' => 0]);

        Sanctum::actingAs($fan);

        $this->postJson('/api/awards/vote', ['nominee_id' => $nominee->id, 'votes' => 10], [
            'Idempotency-Key' => 'settle-'.Str::lower(Str::random(12)),
        ])->assertCreated()->assertJsonPath('data.amount_paid', 10);

        $settlement = app(ResultService::class)->settle($edition, $organizer);

        $this->assertSame(10, $settlement['collected']);
        $this->assertSame(7, $settlement['organizer']);
        $this->assertSame(3, $settlement['platform']);

        $this->assertSame(7, $this->balance($organizer));
        $this->assertSame(0, $this->systemBalance(WalletService::ACCOUNT_AWARD_CLEARING));
        $this->assertSame(3, $this->systemBalance(WalletService::ACCOUNT_PLATFORM_REVENUE));

        // Settling twice must not pay twice.
        $again = app(ResultService::class)->settle($edition->refresh(), $organizer);
        $this->assertSame(0, $again['organizer']);
        $this->assertSame(7, $this->balance($organizer->refresh()));
    }

    private function vote(AwardNominee $nominee, User $user, int $votes): void
    {
        AwardVote::query()->create([
            'award_round_id' => AwardRound::query()->sole()->id,
            'award_nominee_id' => $nominee->id,
            'user_id' => $user->id,
            'source' => AwardVote::SOURCE_FREE,
            'weight' => $votes,
            'vote_day' => now()->toDateString(),
        ]);
    }

    private function user(array $attributes = []): User
    {
        return User::factory()->create(array_merge([
            'email' => 'awards-'.Str::lower(Str::random(8)).'@example.com',
        ], $attributes));
    }

    private function event(User $organizer): BookingEvent
    {
        return BookingEvent::query()->create([
            'slug' => 'mdma-'.Str::lower(Str::random(8)),
            'title' => 'MDMA 2026 Ceremony',
            'category' => BookingEvent::CATEGORY_MUSIC,
            'venue_name' => 'Wedhani Theatre',
            'city' => 'Yangon',
            'timezone' => 'Asia/Yangon',
            'starts_at' => now()->addDays(30),
            'ends_at' => now()->addDays(30)->addHours(3),
            'organizer_name' => 'YTV',
            'organizer_user_id' => $organizer->id,
            'status' => BookingEvent::STATUS_PUBLISHED,
            'currency' => 'ATT',
        ]);
    }

    private function edition(array $attributes = []): AwardEdition
    {
        return AwardEdition::query()->create(array_merge([
            'slug' => 'season-'.Str::lower(Str::random(8)),
            'title' => 'Myanmar Digital Music Awards 2026',
            'year' => 2026,
            'timezone' => 'Asia/Yangon',
            'status' => AwardEdition::STATUS_DRAFT,
            'allow_member_nominations' => true,
            'max_nominations_per_member' => 3,
        ], $attributes));
    }

    private function category(AwardEdition $edition, array $attributes = []): AwardCategory
    {
        return AwardCategory::query()->create(array_merge([
            'award_edition_id' => $edition->id,
            'slug' => 'artist-of-the-year-'.Str::lower(Str::random(6)),
            'name' => 'Artist of the Year',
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

    private function fund(User $user, int $amount): void
    {
        app(WalletService::class)->credit(
            $user,
            $amount,
            WalletTransaction::REASON_TOPUP,
            null,
            'Test wallet funding',
        );
    }

    private function balance(User $user): int
    {
        return (int) Wallet::query()->where('user_id', $user->id)->value('balance');
    }

    private function systemBalance(string $account): int
    {
        return (int) Wallet::query()
            ->where('type', Wallet::TYPE_SYSTEM)
            ->where('code', $account)
            ->value('balance');
    }
}
