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
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Tests\TestCase;

/**
 * The second screen is decoration; the ballot and the envelope are the record.
 *
 * A vote writes the ledger and then pushes the new number at the live show, and a
 * reveal opens the envelope and then applauds it on the socket. When that push cannot
 * leave the building — the broadcaster is down, its port is shut — the member must
 * still be told their vote counted and the operator must still see the envelope open.
 * These tests break the broadcaster on purpose to prove neither happens twice over or
 * not at all.
 */
class AwardsRealtimeFailureTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['atutu.awards.fraud.votes_per_minute' => 500]);
    }

    public function test_a_ballot_still_counts_when_the_live_channel_is_down(): void
    {
        $fan = $this->user();
        $organizer = $this->user();

        $edition = $this->edition(['booking_event_id' => $this->event($organizer)->id]);
        $category = $this->category($edition);
        $nominee = $this->nominee($category);
        $this->round($edition, $category);

        Log::spy();
        $this->breakBroadcaster();

        Sanctum::actingAs($fan);

        $this->postJson('/api/awards/vote', ['nominee_id' => $nominee->id])
            ->assertCreated()
            ->assertJsonPath('data.votes_cast', 1)
            ->assertJsonPath('data.nominee_total', 1);

        $this->assertDatabaseCount('award_votes', 1);
        $this->assertSame(1, (int) $nominee->fresh()->votes_count);

        // The push is lost, so the only honest trace of it is a line in the log.
        Log::shouldHaveReceived('warning')
            ->once()
            ->withArgs(fn (string $message): bool => str_contains($message, 'Awards tally broadcast failed.'));
    }

    public function test_the_envelope_still_opens_when_the_live_channel_is_down(): void
    {
        $operator = $this->user();
        $fan = $this->user();

        $edition = $this->edition(['status' => AwardEdition::STATUS_JUDGING, 'booking_event_id' => $this->event($operator)->id]);
        $category = $this->category($edition);
        $winner = $this->nominee($category, ['name' => 'Nine Than']);
        $runner = $this->nominee($category, ['name' => 'Sayar Win']);
        $round = $this->round($edition, $category, ['status' => AwardRound::STATUS_CLOSED]);

        $this->ballot($winner, $fan, 9, $round);
        $this->ballot($runner, $fan, 4, $round);

        $sealed = app(ResultService::class)->seal($category, $round, $operator);
        $result = $sealed->firstWhere('is_winner', true);

        $this->assertNotNull($result);

        Log::spy();
        $this->breakBroadcaster();

        $revealed = app(ResultService::class)->reveal($result->fresh(), $operator);

        $this->assertSame(AwardResult::STATUS_REVEALED, $revealed->status);
        $this->assertNotNull($revealed->revealed_at);
        $this->assertSame(AwardEdition::STATUS_REVEALED, $edition->fresh()->status);
        $this->assertSame(AwardNominee::STATUS_WINNER, $winner->fresh()->status);

        Log::shouldHaveReceived('warning')
            ->once()
            ->withArgs(fn (string $message): bool => str_contains($message, 'Awards reveal broadcast failed.'));

        // The wall is the fan's proof the stage said it, so it answers even now.
        $this->getJson('/api/awards/'.$edition->slug.'/results')
            ->assertOk()
            ->assertJsonPath('data.categories.0.winner.name', 'Nine Than');
    }

    private function breakBroadcaster(): void
    {
        Broadcast::shouldReceive('connection')
            ->andThrow(new RuntimeException('cURL error 7: Failed to connect to 127.0.0.1 port 8080'));
    }

    private function ballot(AwardNominee $nominee, User $user, int $weight, AwardRound $round): void
    {
        AwardVote::query()->create([
            'award_round_id' => $round->id,
            'award_nominee_id' => $nominee->id,
            'user_id' => $user->id,
            'source' => AwardVote::SOURCE_FREE,
            'weight' => $weight,
            'amount_paid' => 0,
            'vote_day' => now()->toDateString(),
            'idempotency_key' => 'realtime-'.Str::lower(Str::random(16)),
        ]);
    }

    private function user(): User
    {
        return User::factory()->create([
            'email' => 'awards-realtime-'.Str::lower(Str::random(8)).'@example.com',
        ]);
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
            'status' => AwardEdition::STATUS_VOTING,
            'allow_member_nominations' => true,
            'max_nominations_per_member' => 3,
        ], $attributes));
    }

    private function category(AwardEdition $edition): AwardCategory
    {
        return AwardCategory::query()->create([
            'award_edition_id' => $edition->id,
            'slug' => 'artist-of-the-year-'.Str::lower(Str::random(6)),
            'name' => 'Artist of the Year',
            'judging_mode' => AwardCategory::JUDGE_FAN,
            'status' => AwardCategory::STATUS_PUBLISHED,
        ]);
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
