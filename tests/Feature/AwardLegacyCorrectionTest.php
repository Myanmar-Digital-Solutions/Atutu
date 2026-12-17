<?php

namespace Tests\Feature;

use App\Modules\Awards\Models\AwardCategory;
use App\Modules\Awards\Models\AwardEdition;
use App\Modules\Awards\Models\AwardNominee;
use App\Modules\Awards\Models\AwardResult;
use App\Modules\Awards\Models\AwardRound;
use App\Modules\Awards\Models\AwardVote;
use App\Modules\Awards\Services\BallotService;
use App\Modules\Awards\Services\NominationService;
use App\Modules\Awards\Services\ResultService;
use App\Modules\Notifications\Models\UserNotification;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Each test here locks a wound that the audit of the existing awards code found already open.
 *
 * These are not hypothetical shapes — a winner notification addressed to whoever typed the
 * ballot, a crowd nomination that could be seconded without limit, a boost whose idempotency
 * key collided with its own free half, and a nominee row that walked onto the ballot by
 * default. All four were reachable before this pass, and every one of them reads as fairness
 * to a member who never sees the query behind it, so they stay tested.
 */
class AwardLegacyCorrectionTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Defect #1 — `AwardVote.user_id` is the member who filed the ballot, and the artist is
     * the person the award is about. Congratulating the filer told a fan they had won.
     */
    public function test_the_winner_is_the_artist_and_not_the_fan_who_filed_them(): void
    {
        $artist = $this->user();
        $fan = $this->user();
        $operator = $this->user();

        $edition = $this->edition(['status' => AwardEdition::STATUS_VOTING]);
        $category = $this->category($edition);
        $round = $this->round($edition, $category, ['status' => AwardRound::STATUS_CLOSED]);

        $nominee = AwardNominee::query()->create([
            'award_category_id' => $category->id,
            'name' => 'Nine Than',
            'status' => AwardNominee::STATUS_SHORTLISTED,
            'user_id' => $fan->id,
            'subject_user_id' => $artist->id,
        ]);

        AwardVote::query()->create([
            'award_round_id' => $round->id,
            'award_nominee_id' => $nominee->id,
            'user_id' => $fan->id,
            'source' => AwardVote::SOURCE_FREE,
            'weight' => 9,
            'vote_day' => now()->toDateString(),
        ]);

        app(ResultService::class)->seal($category, $round, $operator);

        $sealed = AwardResult::query()->where('is_winner', true)->sole();
        app(ResultService::class)->reveal($sealed, $operator);

        $this->assertTrue(UserNotification::query()
            ->where('user_id', $artist->id)
            ->where('type', 'award.won')
            ->exists());

        $this->assertFalse(UserNotification::query()
            ->where('user_id', $fan->id)
            ->where('type', 'award.won')
            ->exists());

        // The artist, not the filer, is what the ballot line now says about itself.
        $this->assertSame(AwardNominee::STATUS_WINNER, $nominee->refresh()->status);
    }

    /**
     * Defect #1's fallback — a ballot line filed before subjects existed carries nobody but
     * the filer, so those keep notifying rather than going silent.
     */
    public function test_an_older_winner_with_no_subject_still_hears_about_it(): void
    {
        $fan = $this->user();
        $operator = $this->user();

        $edition = $this->edition(['status' => AwardEdition::STATUS_VOTING]);
        $category = $this->category($edition);
        $round = $this->round($edition, $category, ['status' => AwardRound::STATUS_CLOSED]);

        $nominee = $this->nominee($category, ['user_id' => $fan->id]);

        $this->vote($nominee, $round, $fan, 9);

        app(ResultService::class)->seal($category, $round, $operator);
        app(ResultService::class)->reveal(AwardResult::query()->where('is_winner', true)->sole(), $operator);

        $this->assertTrue(UserNotification::query()
            ->where('user_id', $fan->id)
            ->where('type', 'award.won')
            ->exists());
    }

    /**
     * Defect #2 — supporting somebody else's suggestion used to be free and unlimited, which
     * is the exact direction a campaign pushes. Two halves: it costs the allowance, and a
     * member cannot push the same name twice.
     */
    public function test_a_member_cannot_second_the_same_name_twice(): void
    {
        $fan = $this->user();
        $edition = $this->edition([
            'status' => AwardEdition::STATUS_NOMINATING,
            'max_nominations_per_member' => 5,
        ]);
        $category = $this->category($edition);

        $first = $this->nominations()->nominate($edition, $category, $fan, ['name' => 'Sayar Win']);
        $second = $this->nominations()->nominate($edition, $category, $fan, ['name' => 'sayar win']);

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, AwardNominee::query()->count());

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('You have already nominated Sayar Win for this award.');

        $this->nominations()->nominate($edition, $category, $fan, ['name' => 'Sayar Win']);
    }

    public function test_seconding_a_name_spends_the_allowance_just_like_raising_one(): void
    {
        $fan = $this->user();
        $campaigner = $this->user();

        $edition = $this->edition([
            'status' => AwardEdition::STATUS_NOMINATING,
            'max_nominations_per_member' => 2,
        ]);
        $category = $this->category($edition);

        // The campaigner spends one of two on a new name and the other seconding the fan's.
        $this->nominations()->nominate($edition, $category, $campaigner, ['name' => 'Nine Than']);
        $supported = $this->nominations()->nominate($edition, $category, $campaigner, ['name' => 'Sayar Win']);
        $this->assertSame(1, $supported->refresh()->nominations_count);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('You have used all 2 of your nominations for this award.');

        $this->nominations()->nominate($edition, $category, $campaigner, ['name' => 'Third Artist']);
    }

    public function test_the_allowance_counts_entries_across_the_whole_edition(): void
    {
        $fan = $this->user();
        $edition = $this->edition([
            'status' => AwardEdition::STATUS_NOMINATING,
            'max_nominations_per_member' => 2,
        ]);

        $this->nominations()->nominate($edition, $this->category($edition), $fan, ['name' => 'One']);
        $this->nominations()->nominate($edition, $this->category($edition), $fan, ['name' => 'Two']);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('You have used all 2 of your nominations for this award.');

        // A different category is not a fresh allowance on a per-edition ceiling.
        $this->nominations()->nominate($edition, $this->category($edition), $fan, ['name' => 'Three']);
    }

    /**
     * Defect #3 — one request writes a free row and a bought row. The old key truncated to
     * 80 characters after appending the source, so a long client key put both halves on the
     * same stored value and either replay was refused as a duplicate of the other.
     */
    public function test_a_long_idempotency_key_keeps_a_requests_free_and_bought_rows_apart(): void
    {
        $voter = $this->user();
        $this->fund($voter, 500);

        $edition = $this->edition(['status' => AwardEdition::STATUS_VOTING]);
        $category = $this->category($edition);
        $nominee = $this->nominee($category);
        $this->round($edition, $category, ['free_votes_per_member' => 1, 'votes_per_att' => 1]);

        // 90 characters — past the column's 80, which is where the collision lived.
        $key = Str::lower(Str::random(90));

        $result = app(BallotService::class)->cast($nominee, $voter, 4, Request::create('/api/awards/vote', 'POST'), $key);

        $this->assertSame(1, $result['free_used']);
        $this->assertSame(3, $result['boost_used']);

        $rows = AwardVote::query()->orderBy('id')->get();

        $this->assertSame(2, $rows->count());
        $this->assertSame([AwardVote::SOURCE_FREE, AwardVote::SOURCE_BOOST], $rows->pluck('source')->all());
        $this->assertNotSame($rows[0]->idempotency_key, $rows[1]->idempotency_key);
        $this->assertSame(2, $rows->pluck('idempotency_key')->filter()->unique()->count());

        // Both halves stay short enough for the column they are written into.
        $this->assertTrue($rows->every(fn (AwardVote $row): bool => strlen((string) $row->idempotency_key) <= 80));

        // A replay of the same request is still refused — the key had to survive, not vanish.
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('That ballot was already recorded.');

        app(BallotService::class)->cast($nominee->refresh(), $voter, 4, Request::create('/api/awards/vote', 'POST'), $key);
    }

    public function test_a_short_key_still_reads_as_the_plain_request_key_per_source(): void
    {
        $voter = $this->user();
        $this->fund($voter, 500);

        $edition = $this->edition(['status' => AwardEdition::STATUS_VOTING]);
        $category = $this->category($edition);
        $nominee = $this->nominee($category);
        $this->round($edition, $category, ['free_votes_per_member' => 1, 'votes_per_att' => 1]);

        app(BallotService::class)->cast($nominee, $voter, 3, Request::create('/api/awards/vote', 'POST'), 'night-1');

        $this->assertSame(
            ['night-1:free', 'night-1:boost'],
            AwardVote::query()->orderBy('id')->pluck('idempotency_key')->all(),
        );
    }

    /**
     * Defect #4 — a ballot line was shortlisted by default, so any row created without an
     * explicit status (an admin import, a seeder, a future caller) was on the public vote
     * before anybody had decided it should be.
     */
    public function test_a_nominee_created_without_a_status_starts_off_the_ballot(): void
    {
        $edition = $this->edition(['status' => AwardEdition::STATUS_VOTING]);
        $category = $this->category($edition);

        $nominee = AwardNominee::query()->create([
            'award_category_id' => $category->id,
            'name' => 'Somebody A Suggested',
        ]);

        $this->assertSame(AwardNominee::STATUS_NOMINATED, $nominee->status);
        $this->assertSame(0, (int) $nominee->votes_count);
        $this->assertSame(0, (int) $nominee->supports_count);

        // A vote cannot be sealed around a name nobody shortlisted.
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Seal a category with nominees on it.');

        app(ResultService::class)->seal($category, null, $this->user());
    }

    private function nominations(): NominationService
    {
        return app(NominationService::class);
    }

    private function vote(AwardNominee $nominee, AwardRound $round, User $user, int $weight): AwardVote
    {
        return AwardVote::query()->create([
            'award_round_id' => $round->id,
            'award_nominee_id' => $nominee->id,
            'user_id' => $user->id,
            'source' => AwardVote::SOURCE_FREE,
            'weight' => $weight,
            'vote_day' => now()->toDateString(),
        ]);
    }

    private function user(array $attributes = []): User
    {
        return User::factory()->create(array_merge([
            'email' => 'legacy-'.Str::lower(Str::random(8)).'@example.com',
        ], $attributes));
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
}
