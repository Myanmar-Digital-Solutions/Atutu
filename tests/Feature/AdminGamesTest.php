<?php

namespace Tests\Feature;

use App\Modules\Games\Models\Game;
use App\Modules\Games\Models\GameScore;
use App\Modules\Games\Models\GameSession;
use App\Modules\Memberships\Models\LoyaltyTransaction;
use App\Modules\Users\Models\User;
use Database\Seeders\GamesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The games desk is where two promises are kept, so these tests walk both.
 *
 * The first is the one to the makers: Atutu lists their game and opens their address,
 * and the console has to refuse a door that points back at Atutu's own host, because a
 * hub that quietly re-hosts a browser game is a hub that breaks the terms it links to.
 *
 * The second is the one to members: a typed-in number is not a result until a named
 * person has read it, and no points exist before that reading. Every test of the review
 * desk is really a test of that order.
 */
class AdminGamesTest extends TestCase
{
    use RefreshDatabase;

    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->operator = User::factory()->admin()->create();
    }

    private function shelf(array $attributes = []): Game
    {
        return Game::query()->create($attributes + [
            'slug' => 'test-game-'.fake()->unique()->slug(3),
            'name' => 'Test Game',
            'kind' => Game::KIND_PLAYABLE,
            'genre' => Game::GENRE_DRIVING,
            'publisher' => 'A maker',
            'play_url' => 'https://maker.example/game/',
            'description' => 'A game written down well enough to be published.',
            'score_metric' => 'km',
            'score_label' => 'Distance driven',
            'score_unit' => 'km',
            'status' => Game::STATUS_PUBLISHED,
            'created_by' => $this->operator->id,
        ]);
    }

    private function claimFor(Game $game, User $member, array $attributes = []): GameScore
    {
        $session = GameSession::query()->create([
            'game_id' => $game->id,
            'user_id' => $member->id,
            'source' => 'web',
        ]);

        return GameScore::query()->create($attributes + [
            'game_id' => $game->id,
            'user_id' => $member->id,
            'game_session_id' => $session->id,
            'metric' => $game->score_metric,
            'value' => 42.5,
            'note' => 'Downtown to Mayangon thagi',
            'status' => GameScore::STATUS_PENDING,
        ]);
    }

    public function test_the_console_refuses_somebody_who_is_not_admin(): void
    {
        $game = $this->shelf();
        $this->actingAs(User::factory()->create());

        $this->get(route('admin.games.index'))->assertForbidden();
        $this->get(route('admin.games.show', $game))->assertForbidden();
        $this->get(route('admin.games.scores'))->assertForbidden();
        $this->post(route('admin.games.store'))->assertForbidden();
        $this->post(route('admin.games.door', $game))->assertForbidden();
    }

    public function test_the_shelf_prints_the_door_and_the_board_of_every_entry(): void
    {
        $this->seed(GamesSeeder::class);
        $this->actingAs($this->operator);

        $this->get(route('admin.games.index'))
            ->assertOk()
            ->assertSee('OpenTaxi')
            ->assertSee('Mingalar Town')
            ->assertSee('Chinlone')
            ->assertSee('myanmar.opentaxi.world')
            // A heritage row is not a broken link: it is a door by design.
            ->assertSee('No door by design')
            ->assertSee('Distance driven');
    }

    public function test_an_entry_can_be_written_before_its_maker_is_verified(): void
    {
        $this->actingAs($this->operator);

        $response = $this->post(route('admin.games.store'), [
            'name' => 'Untitled Prototype',
            'kind' => Game::KIND_PLAYABLE,
            'genre' => Game::GENRE_PUZZLE,
            'publisher' => 'Somebody we have not reached yet',
            'description' => 'A puzzle we saw on a jam page and have not confirmed.',
            'platforms' => ['web'],
            'languages' => ['my', 'en'],
        ]);

        $game = Game::query()->where('name', 'Untitled Prototype')->firstOrFail();

        $response->assertRedirect(route('admin.games.show', $game));
        $this->assertSame(Game::STATUS_DRAFT, $game->status);
        $this->assertNotSame('', $game->slug);
        $this->assertTrue($game->slug !== $game->name, 'the slug is generated, not typed from the name');
        $this->assertNull($game->play_url, 'a draft with no door cannot leak an address');
        $this->assertSame([$this->operator->id], Game::query()->where('name', 'Untitled Prototype')->pluck('created_by')->all());
    }

    public function test_a_playable_game_cannot_go_public_without_a_door(): void
    {
        $game = $this->shelf(['play_url' => null]);
        $this->actingAs($this->operator);

        $this->post(route('admin.games.status', $game), ['status' => Game::STATUS_PUBLISHED])
            ->assertSessionHasErrors('status');

        $this->assertSame(Game::STATUS_PUBLISHED, $game->fresh()->status, 'this row was already published, so the refusal is about its door');

        $doorless = $this->shelf(['play_url' => null, 'status' => Game::STATUS_DRAFT]);

        $this->post(route('admin.games.status', $doorless), ['status' => Game::STATUS_PUBLISHED])
            ->assertSessionHasErrors('status');
        $this->assertSame(Game::STATUS_DRAFT, $doorless->fresh()->status);

        // The write-up is the other half of a page: a name alone is not a shelf entry.
        $blank = $this->shelf(['description' => null, 'status' => Game::STATUS_DRAFT]);
        $this->post(route('admin.games.status', $blank), ['status' => Game::STATUS_PUBLISHED])
            ->assertSessionHasErrors('status');
        $this->assertSame(Game::STATUS_DRAFT, $blank->fresh()->status);
    }

    public function test_a_heritage_entry_publishes_on_its_rules_alone(): void
    {
        $game = $this->shelf([
            'kind' => Game::KIND_PHYSICAL,
            'genre' => Game::GENRE_TRADITIONAL,
            'play_url' => null,
            'score_metric' => null,
            'score_label' => null,
            'status' => Game::STATUS_DRAFT,
            'description' => 'A circle of feet and a woven ball, played on a real lawn.',
        ]);
        $this->actingAs($this->operator);

        $this->post(route('admin.games.status', $game), ['status' => Game::STATUS_PUBLISHED])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status');

        $this->assertSame(Game::STATUS_PUBLISHED, $game->fresh()->status);
    }

    public function test_the_door_refuses_an_address_that_points_back_at_atutu(): void
    {
        $game = $this->shelf();
        $this->actingAs($this->operator);

        $this->post(route('admin.games.door', $game), [
            'publisher' => 'A maker',
            'play_url' => 'https://localhost/our-copy/index.html',
        ])->assertSessionHasErrors('play_url');

        $this->assertStringContainsString('maker.example', (string) $game->fresh()->play_url);

        $this->post(route('admin.games.door', $game), [
            'cover_image_url' => 'https://localhost/uploads/stolen-cover.jpg',
        ])->assertSessionHasErrors('play_url');
    }

    public function test_the_door_keeps_the_makers_credit_alongside_their_address(): void
    {
        $game = $this->shelf(['attribution' => null]);
        $this->actingAs($this->operator);

        $this->post(route('admin.games.door', $game), [
            'publisher' => 'Nyein Chan Ko Ko',
            'publisher_url' => 'https://maker.example/about',
            'attribution' => 'Streets from OpenStreetMap, ODbL.',
            'terms_url' => 'https://maker.example/terms.html',
            'play_url' => 'https://maker.example/game/',
            'android_url' => 'https://play.google.com/store/apps/details?id=example.app',
        ])->assertSessionHasNoErrors();

        $game->refresh();
        $this->assertSame('https://maker.example/game/', $game->play_url);
        $this->assertSame('Streets from OpenStreetMap, ODbL.', $game->attribution);
        $this->assertSame('https://maker.example/terms.html', $game->terms_url);
        $this->assertStringContainsString('maker.example', session('status'));
    }

    public function test_clearing_the_metric_turns_a_page_into_a_write_up(): void
    {
        $game = $this->shelf();
        $this->actingAs($this->operator);

        $this->post(route('admin.games.board', $game), ['score_metric' => '', 'higher_is_better' => '1'])
            ->assertSessionHasNoErrors();

        $game->refresh();
        $this->assertNull($game->score_metric);
        $this->assertFalse($game->hasBoard());
        $this->assertFalse($game->acceptsClaims(), 'no metric means no number to rank, so no claim form');
    }

    public function test_a_board_needs_a_name_for_its_number(): void
    {
        $game = $this->shelf(['score_metric' => null, 'score_label' => null]);
        $this->actingAs($this->operator);

        $this->post(route('admin.games.board', $game), ['score_metric' => 'lap', 'score_label' => ''])
            ->assertSessionHasErrors('score_label');

        $this->assertNull($game->fresh()->score_metric);

        $this->post(route('admin.games.board', $game), [
            'score_metric' => 'lap',
            'score_label' => 'Fastest lap',
            'score_unit' => 'seconds',
            'min_play_seconds' => 90,
        ])->assertSessionHasNoErrors();

        $game->refresh();
        $this->assertSame('lap', $game->score_metric);
        $this->assertFalse($game->higher_is_better, 'a lap is won by the smaller number');
        $this->assertSame(90, $game->minPlaySeconds());
    }

    public function test_only_a_claim_a_human_has_read_becomes_a_result_and_spends_points(): void
    {
        $game = $this->shelf();
        $member = User::factory()->create();
        $score = $this->claimFor($game, $member);
        $this->actingAs($this->operator);

        $this->assertSame(0, (int) $score->reward_points);

        $this->post(route('admin.games.scores.review', $score), [
            'decision' => 'approve',
            'note' => 'Opened at 14:02, drove 42.5 km, screenshot matches the route.',
            'points' => 40,
        ])->assertSessionHasNoErrors();

        $score->refresh();
        $this->assertSame(GameScore::STATUS_VERIFIED, $score->status);
        $this->assertSame(40, (int) $score->reward_points);
        $this->assertSame($this->operator->id, (int) $score->reviewed_by);
        $this->assertNotNull($score->reviewed_at);
        $this->assertTrue(
            LoyaltyTransaction::query()
                ->where('source', LoyaltyTransaction::SOURCE_GAMES_SCORE)
                ->where('source_id', $score->id)
                ->where('user_id', $member->id)
                ->exists(),
            'the points moved exactly once, against this claim',
        );

        // A second read of the same claim cannot spend the budget again.
        $this->post(route('admin.games.scores.review', $score), ['decision' => 'approve', 'note' => 'again', 'points' => 5000])
            ->assertSessionHasErrors('decision');
        $this->assertSame(40, (int) $score->fresh()->reward_points);
        $this->assertSame(1, LoyaltyTransaction::query()->where('source', LoyaltyTransaction::SOURCE_GAMES_SCORE)->count());
    }

    public function test_an_approval_needs_a_reason_the_member_can_read(): void
    {
        $game = $this->shelf();
        $score = $this->claimFor($game, User::factory()->create());
        $this->actingAs($this->operator);

        $this->post(route('admin.games.scores.review', $score), ['decision' => 'approve', 'note' => ''])
            ->assertSessionHasErrors('note');

        $score->refresh();
        $this->assertSame(GameScore::STATUS_PENDING, $score->status);
        $this->assertSame(0, (int) $score->reward_points);
    }

    public function test_refusing_a_claim_pays_nothing(): void
    {
        $game = $this->shelf();
        $member = User::factory()->create();
        $score = $this->claimFor($game, $member, ['value' => 999999]);
        $this->actingAs($this->operator);

        $this->post(route('admin.games.scores.review', $score), [
            'decision' => 'reject',
            'note' => 'No opening on the ledger before this number.',
        ])->assertSessionHasNoErrors();

        $score->refresh();
        $this->assertSame(GameScore::STATUS_REJECTED, $score->status);
        $this->assertSame(0, (int) $score->reward_points);
        $this->assertFalse(
            LoyaltyTransaction::query()->where('source', LoyaltyTransaction::SOURCE_GAMES_SCORE)->exists(),
        );
        $this->assertSame(0, $game->scores()->verified()->count());
    }

    public function test_the_desk_lists_the_queue_oldest_first(): void
    {
        $game = $this->shelf();
        $older = $this->claimFor($game, User::factory()->create(), ['note' => 'Older claim']);
        $newer = $this->claimFor($game, User::factory()->create(), ['note' => 'Newer claim']);
        $this->actingAs($this->operator);

        $this->get(route('admin.games.scores'))
            ->assertOk()
            ->assertSee('Older claim')
            ->assertSee('Newer claim')
            ->assertSee('42.5 km')
            ->assertViewHas('scores', fn ($scores) => $scores->total() === 2
                && $scores->first()->id === $older->id
                && $scores->last()->id === $newer->id);

        $this->get(route('admin.games.scores', ['status' => GameScore::STATUS_VERIFIED]))
            ->assertOk()
            ->assertSee('Nothing in this queue');
    }

    public function test_a_game_somebody_has_opened_cannot_be_deleted(): void
    {
        $played = $this->shelf(['slug' => 'already-opened']);
        $this->claimFor($played, User::factory()->create());
        $played->forceFill(['plays_count' => 3])->save();
        $this->actingAs($this->operator);

        $this->delete(route('admin.games.destroy', $played))->assertSessionHasErrors('game');
        $this->assertNotNull(Game::query()->find($played->id));

        $fresh = $this->shelf(['slug' => 'never-opened']);
        $this->delete(route('admin.games.destroy', $fresh))->assertRedirect(route('admin.games.index'));
        $this->assertNull(Game::query()->find($fresh->id));
    }

    public function test_the_entry_page_shows_what_the_desk_needs_to_see(): void
    {
        $game = $this->shelf(['slug' => 'reading-desk', 'min_play_seconds' => 120]);
        $member = User::factory()->create(['name' => 'Reader One']);
        $this->claimFor($game, $member);
        $this->actingAs($this->operator);

        $this->get(route('admin.games.show', $game))
            ->assertOk()
            ->assertSee('Distance driven')
            ->assertSee('Reader One')
            ->assertSee('maker.example')
            ->assertSee('Open the maker')
            ->assertSee('2 minutes');
    }
}
