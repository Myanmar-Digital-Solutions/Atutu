<?php

namespace Tests\Feature;

use App\Modules\Games\Models\Game;
use App\Modules\Games\Models\GameScore;
use App\Modules\Games\Models\GameSession;
use App\Modules\Games\Services\GamesScoring;
use App\Modules\Memberships\Models\LoyaltyTransaction;
use App\Modules\MiniApps\Platform\DeepLinkResolver;
use App\Modules\Users\Models\User;
use Database\Seeders\GamesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The member-facing half of the games shelf: what a client may read without a token,
 * what a Play button actually hands back, and what a typed-in number is allowed to
 * become.
 *
 * Two promises are being tested here. The first belongs to the makers whose games sit
 * on this shelf: their bytes are never copied, so the shelf carries a description and
 * the door carries their address — nothing else may leak a playable URL. The second
 * belongs to members: Atutu cannot watch a game it does not host, so a score arrives as
 * a claim that is checked against a real play receipt and stays unpaid until a named
 * person reads it. The console side of that order lives in AdminGamesTest; this file is
 * the half a member can reach with a token.
 */
class GamesTest extends TestCase
{
    use RefreshDatabase;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();

        // A shelf walk opens and claims several times inside one test; the throttle
        // is for a busy client, not for this.
        config([
            'atutu.limits.catalog_read' => 5000,
            'atutu.limits.games_play' => 500,
            'atutu.limits.games_claims' => 500,
        ]);

        $this->member = User::factory()->create(['name' => 'Player One']);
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
        ]);
    }

    private function opened(Game $game, ?User $member = null, ?\DateTimeInterface $at = null): GameSession
    {
        $session = GameSession::query()->create([
            'game_id' => $game->id,
            'user_id' => $member?->id,
            'source' => GameSession::SOURCE_WEB,
        ]);

        if ($at !== null) {
            $session->forceFill(['created_at' => $at])->save();
        }

        $game->increment('plays_count');

        return $session;
    }

    public function test_the_shelf_is_readable_without_a_token_and_never_carries_the_door(): void
    {
        $taxi = $this->shelf(['slug' => 'opentaxi', 'name' => 'OpenTaxi', 'is_featured' => true]);
        $this->shelf([
            'slug' => 'chinlone',
            'name' => 'Chinlone',
            'kind' => Game::KIND_PHYSICAL,
            'genre' => Game::GENRE_TRADITIONAL,
            'play_url' => null,
            'score_metric' => null,
            'score_label' => null,
        ]);
        $this->shelf(['slug' => 'unopened-draft', 'name' => 'Unlisted Prototype', 'status' => Game::STATUS_DRAFT]);
        $this->opened($taxi, $this->member);

        $shelf = $this->getJson('/api/games')
            ->assertOk()
            ->assertJsonPath('data.totals.games', 2)
            ->assertJsonPath('data.totals.playable', 1)
            ->assertJsonPath('data.totals.heritage', 1)
            ->assertJsonPath('data.totals.plays', 1);

        $cards = array_column($shelf->json('data.new'), 'slug');
        $this->assertNotContains('unopened-draft', $cards);
        $this->assertCount(count(Game::GENRES), $shelf->json('data.genres'));

        foreach ($shelf->json('data.new') as $card) {
            $this->assertArrayNotHasKey('play_url', $card, 'a cached card must not leak the maker\'s address');
            $this->assertArrayNotHasKey('android_url', $card);
            $this->assertArrayNotHasKey('url', $card);
        }

        $playable = collect($shelf->json('data.new'))->firstWhere('slug', 'opentaxi');
        $this->assertTrue($playable['can_play']);
        $this->assertTrue($playable['has_board']);
        $this->assertSame(1, $playable['playing_now'], 'the window over the play ledger is the only source of this number');
        $this->assertStringContainsString('Distance driven', $playable['board_label']);

        $heritage = collect($shelf->json('data.heritage'))->firstWhere('slug', 'chinlone');
        $this->assertFalse($heritage['can_play'], 'a lawn has no address to send anybody to');
        $this->assertFalse($heritage['has_board']);
        $this->assertSame('Played off a screen', $heritage['kind_label']);

        // A guest has no history, so these rails are empty rather than invented.
        $this->assertSame([], $shelf->json('data.resume'));
        $this->assertSame([], $shelf->json('data.my_claims'));
    }

    public function test_the_shelf_remembers_what_this_member_opened_and_what_is_waiting(): void
    {
        $game = $this->shelf(['slug' => 'inya-cruise', 'name' => 'Inya Cruise']);
        $this->shelf(['slug' => 'never-touched', 'name' => 'Never Touched']);
        $this->opened($game, $this->member);
        Sanctum::actingAs($this->member);

        $this->postJson('/api/games/inya-cruise/scores', ['value' => 12.5, 'note' => 'Two loops of the lake'])
            ->assertAccepted();

        $shelf = $this->getJson('/api/games')->assertOk();

        $this->assertSame(['inya-cruise'], array_column($shelf->json('data.resume'), 'slug'));
        $this->assertNotEmpty($shelf->json('data.resume.0.last_opened_at'));
        $this->assertSame('Pending', ucfirst($shelf->json('data.my_claims.0.status')));
        $this->assertSame('inya-cruise', $shelf->json('data.my_claims.0.game_slug'));
        $this->assertStringContainsString('12.5 km', $shelf->json('data.my_claims.0.line'));
    }

    public function test_the_genre_filter_narrows_the_shelf_and_an_unknown_filter_is_ignored(): void
    {
        $this->shelf(['slug' => 'opentaxi', 'genre' => Game::GENRE_DRIVING]);
        $this->shelf(['slug' => 'chinlone', 'genre' => Game::GENRE_TRADITIONAL, 'kind' => Game::KIND_PHYSICAL, 'play_url' => null]);

        $this->assertSame(['chinlone'], array_column($this->getJson('/api/games?genre=traditional')->json('data.new'), 'slug'));
        $this->assertSame(['opentaxi'], array_column($this->getJson('/api/games?genre=driving')->json('data.new'), 'slug'));

        $wide = $this->getJson('/api/games?genre=something-nobody-made')->assertOk();
        $this->assertCount(2, $wide->json('data.new'));
    }

    public function test_one_games_page_carries_the_credit_the_maker_asked_for(): void
    {
        $this->shelf([
            'slug' => 'opentaxi',
            'name' => 'OpenTaxi',
            'attribution' => 'Streets from OpenStreetMap, ODbL.',
            'terms_url' => 'https://maker.example/terms.html',
            'languages' => ['my', 'en'],
            'origin_country' => 'MM',
            'min_play_seconds' => 120,
        ]);

        $page = $this->getJson('/api/games/opentaxi')
            ->assertOk()
            ->assertJsonPath('data.attribution', 'Streets from OpenStreetMap, ODbL.')
            ->assertJsonPath('data.terms_url', 'https://maker.example/terms.html')
            ->assertJsonPath('data.language_line', 'Myanmar · English')
            ->assertJsonPath('data.can_play', true)
            ->assertJsonPath('data.score_metric', 'km');

        $this->assertArrayNotHasKey('play_url', $page->json('data'));
        $this->assertSame([], $page->json('data.board'));
        $this->assertNull($page->json('data.my_best'), 'a guest has no record of their own');
        $this->assertSame([], $page->json('data.my_claims'));
    }

    public function test_an_unpublished_or_missing_game_page_is_not_readable(): void
    {
        $this->shelf(['slug' => 'in-prototype', 'status' => Game::STATUS_DRAFT]);

        $this->getJson('/api/games/in-prototype')->assertNotFound();
        $this->getJson('/api/games/no-such-game')->assertNotFound();
        $this->postJson('/api/games/in-prototype/play')->assertNotFound();
    }

    public function test_opening_a_game_hands_back_the_makers_address_and_counts_one_play(): void
    {
        $game = $this->shelf([
            'slug' => 'opentaxi',
            'attribution' => 'Streets from OpenStreetMap, ODbL.',
            'terms_url' => 'https://maker.example/terms.html',
        ]);
        Sanctum::actingAs($this->member);

        $door = $this->postJson('/api/games/opentaxi/play')
            ->assertOk()
            ->assertJsonPath('data.url', 'https://maker.example/game/')
            ->assertJsonPath('data.host', 'maker.example')
            ->assertJsonPath('data.opens', 'new_tab')
            ->assertJsonPath('data.counted', true)
            ->assertJsonPath('data.plays_count', 1)
            ->assertJsonPath('data.claimable', true)
            ->assertJsonPath('data.attribution', 'Streets from OpenStreetMap, ODbL.');

        $this->assertStringContainsString('the maker\'s own page', $door->json('data.message'));
        $this->assertStringContainsString('person reads every claim', $door->json('data.note'));
        $this->assertSame(1, GameSession::query()->where('game_id', $game->id)->count());

        // The same player, twice in a row, is one opening: the number goes to a maker.
        $this->postJson('/api/games/opentaxi/play')
            ->assertOk()
            ->assertJsonPath('data.counted', false)
            ->assertJsonPath('data.plays_count', 1);
        $this->assertSame(1, $game->fresh()->plays_count);
        $this->assertSame(1, GameSession::query()->where('game_id', $game->id)->count());
    }

    public function test_a_phone_opening_a_game_gets_the_store_address_a_phone_can_open(): void
    {
        $this->shelf([
            'slug' => 'opentaxi',
            'android_url' => 'https://play.google.com/store/apps/details?id=world.opentaxi.app',
        ]);

        $this->postJson('/api/games/opentaxi/play', ['source' => 'android'])
            ->assertOk()
            ->assertJsonPath('data.url', 'https://play.google.com/store/apps/details?id=world.opentaxi.app')
            ->assertJsonPath('data.host', 'play.google.com');

        $this->postJson('/api/games/opentaxi/play', ['source' => 'ios'])
            ->assertOk()
            ->assertJsonPath('data.url', 'https://maker.example/game/', 'no store address means the web door, not a broken button');
    }

    public function test_a_guest_can_open_a_door_without_a_receipt_being_invented(): void
    {
        $this->shelf(['slug' => 'opentaxi']);

        $this->postJson('/api/games/opentaxi/play')
            ->assertOk()
            ->assertJsonPath('data.counted', true)
            ->assertJsonPath('data.claimable', false, 'a claim has to belong to somebody who can be checked');

        $this->assertNull(GameSession::query()->sole()->user_id);
        $this->assertNotNull(GameSession::query()->sole()->ip_hash, 'the dedupe key is a hash, not the address itself');

        $this->postJson('/api/games/opentaxi/play')
            ->assertOk()
            ->assertJsonPath('data.counted', false);
        $this->assertSame(1, GameSession::query()->count());
    }

    public function test_a_game_with_no_verified_door_refuses_to_open(): void
    {
        $this->shelf(['slug' => 'unlisted', 'play_url' => null]);
        Sanctum::actingAs($this->member);

        $this->postJson('/api/games/unlisted/play')->assertStatus(422)->assertJsonValidationErrors('game');
        $this->assertSame(0, GameSession::query()->count());
    }

    public function test_a_heritage_page_opens_nothing_and_counts_nothing(): void
    {
        $game = $this->shelf([
            'slug' => 'chinlone',
            'kind' => Game::KIND_PHYSICAL,
            'genre' => Game::GENRE_TRADITIONAL,
            'play_url' => null,
            'score_metric' => null,
            'score_label' => null,
        ]);

        $door = $this->postJson('/api/games/chinlone/play')
            ->assertOk()
            ->assertJsonPath('data.url', null)
            ->assertJsonPath('data.counted', false)
            ->assertJsonPath('data.playing_now', 0);

        $this->assertStringContainsString('played off a screen', $door->json('data.message'));
        $this->assertSame(0, GameSession::query()->count());
        $this->assertSame(0, $game->fresh()->plays_count, 'reading rules is not a person playing a game');
    }

    public function test_a_score_without_a_play_behind_it_is_refused(): void
    {
        $this->shelf(['slug' => 'opentaxi']);
        Sanctum::actingAs($this->member);

        $refused = $this->postJson('/api/games/opentaxi/scores', ['value' => 999, 'note' => 'Best I have ever driven'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('value');

        $this->assertStringContainsString('Open the game through Atutu first', $refused->json('errors.value.0'));
        $this->assertSame(0, GameScore::query()->count());
    }

    public function test_a_claim_the_same_minute_as_the_opening_is_refused(): void
    {
        $game = $this->shelf(['slug' => 'opentaxi', 'min_play_seconds' => 120]);
        $this->opened($game, $this->member);
        Sanctum::actingAs($this->member);

        $refused = $this->postJson('/api/games/opentaxi/scores', ['value' => 42.5])->assertStatus(422);

        $this->assertStringContainsString('2 minutes', $refused->json('errors.value.0'));
        $this->assertSame(0, GameScore::query()->count());
    }

    public function test_a_score_after_the_play_is_filed_as_a_claim_and_pays_nothing(): void
    {
        $game = $this->shelf(['slug' => 'opentaxi', 'min_play_seconds' => 120]);
        $this->opened($game, $this->member, now()->subMinutes(10));
        Sanctum::actingAs($this->member);

        $filed = $this->postJson('/api/games/opentaxi/scores', [
            'value' => 42.5,
            'display' => '42.5 km around Inya Lake',
            'evidence_url' => 'https://maker.example/lobby',
            'note' => 'Downtown to Mayangon thagi',
        ])
            ->assertAccepted()
            ->assertJsonPath('data.status', GameScore::STATUS_PENDING)
            ->assertJsonPath('data.line', '42.5 km around Inya Lake')
            ->assertJsonPath('data.quota.left', 4);

        $this->assertStringContainsString('reviewer', $filed->json('data.message'));

        $score = GameScore::query()->sole();
        $this->assertSame(0, (int) $score->reward_points);
        $this->assertNull($score->reviewed_by);
        $this->assertSame($game->score_metric, $score->metric);
        $this->assertCount(0, app(GamesScoring::class)->leaderboard($game->fresh()), 'a board is made of verified numbers only');
        $this->assertFalse(
            LoyaltyTransaction::query()->where('source', LoyaltyTransaction::SOURCE_GAMES_SCORE)->exists(),
            'nothing pays ATT before a person has read the claim',
        );
    }

    public function test_the_same_waiting_number_is_not_filed_twice(): void
    {
        $game = $this->shelf(['slug' => 'opentaxi', 'min_play_seconds' => 120]);
        $this->opened($game, $this->member, now()->subMinutes(10));
        Sanctum::actingAs($this->member);

        $first = $this->postJson('/api/games/opentaxi/scores', ['value' => 42.5])->assertAccepted()->json('data.id');
        $again = $this->postJson('/api/games/opentaxi/scores', ['value' => 42.5])->assertAccepted()->json('data.id');

        $this->assertSame($first, $again);
        $this->assertSame(1, GameScore::query()->count());
    }

    public function test_a_member_cannot_file_more_claims_than_the_day_allows(): void
    {
        config(['atutu.games.claims_per_day' => 2]);

        $game = $this->shelf(['slug' => 'opentaxi', 'min_play_seconds' => 120]);
        $this->opened($game, $this->member, now()->subMinutes(10));
        Sanctum::actingAs($this->member);

        $this->postJson('/api/games/opentaxi/scores', ['value' => 10])->assertAccepted();
        $this->postJson('/api/games/opentaxi/scores', ['value' => 20])->assertAccepted();

        $this->getJson('/api/games/scores/mine')->assertOk()->assertJsonPath('data.quota.left', 0);
        $overLimit = $this->postJson('/api/games/opentaxi/scores', ['value' => 30])->assertStatus(422);

        $this->assertStringContainsString('2 score claims a day', $overLimit->json('errors.value.0'));
        $this->assertSame(2, GameScore::query()->count());
    }

    public function test_a_claim_cannot_rename_the_games_own_metric(): void
    {
        $game = $this->shelf(['slug' => 'opentaxi', 'min_play_seconds' => 120]);
        $this->opened($game, $this->member, now()->subMinutes(10));
        Sanctum::actingAs($this->member);

        $this->postJson('/api/games/opentaxi/scores', ['value' => 10, 'metric' => 'fps'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('metric');

        // Evidence that is not a link a reviewer can open is refused before it is filed.
        $this->postJson('/api/games/opentaxi/scores', ['value' => 11, 'evidence_url' => 'http://maker.example/shot.png'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('evidence_url');
        $this->assertSame(0, GameScore::query()->count());
    }

    public function test_the_board_ranks_verified_numbers_one_line_per_player(): void
    {
        $game = $this->shelf(['slug' => 'opentaxi']);
        $second = User::factory()->create(['name' => 'Player Two']);
        $reviewer = User::factory()->admin()->create();

        foreach ([[$this->member, [10, 42.5]], [$second, [30]]] as [$who, $values]) {
            foreach ($values as $value) {
                $session = $this->opened($game, $who);
                $score = GameScore::query()->create([
                    'game_id' => $game->id,
                    'user_id' => $who->id,
                    'game_session_id' => $session->id,
                    'metric' => 'km',
                    'value' => $value,
                    'status' => GameScore::STATUS_PENDING,
                ]);
                app(GamesScoring::class)->review($score, $reviewer, true, 'Route matches the opening.', 0);
            }
        }

        // Still waiting on a reader, so it must not appear anywhere.
        $waiting = $this->opened($game, $second);
        GameScore::query()->create([
            'game_id' => $game->id,
            'user_id' => $second->id,
            'game_session_id' => $waiting->id,
            'metric' => 'km',
            'value' => 9999,
            'status' => GameScore::STATUS_PENDING,
        ]);

        $board = $this->getJson('/api/games/opentaxi/leaderboard')
            ->assertOk()
            ->assertJsonPath('data.rows.0.name', 'Player One')
            ->assertJsonPath('data.rows.0.best_text', '42.5 km')
            ->assertJsonPath('data.rows.0.claims', 2)
            ->assertJsonPath('data.rows.1.name', 'Player Two')
            ->assertJsonPath('data.mine', null);

        $this->assertCount(2, $board->json('data.rows'), 'one line per player, not one per claim');
        $this->assertNotContains(9999, array_column($board->json('data.rows'), 'best'));

        Sanctum::actingAs($second);
        $mine = $this->getJson('/api/games/opentaxi/leaderboard')->assertOk();
        $this->assertSame(30.0, (float) $mine->json('data.mine.value'));
        $this->assertSame('30 km', $mine->json('data.mine.text'));
    }

    public function test_a_lower_number_wins_when_the_game_says_so(): void
    {
        $game = $this->shelf(['slug' => 'fastlap', 'score_metric' => 'lap', 'score_label' => 'Fastest lap', 'score_unit' => 's', 'higher_is_better' => false]);
        $reviewer = User::factory()->admin()->create();
        $slow = User::factory()->create(['name' => 'Slow Hands']);

        foreach ([[$this->member, 75], [$slow, 61]] as [$who, $value]) {
            $session = $this->opened($game, $who);
            $score = GameScore::query()->create([
                'game_id' => $game->id,
                'user_id' => $who->id,
                'game_session_id' => $session->id,
                'metric' => 'lap',
                'value' => $value,
                'status' => GameScore::STATUS_PENDING,
            ]);
            app(GamesScoring::class)->review($score, $reviewer, true, 'Watched the timer.', 0);
        }

        $this->getJson('/api/games/fastlap/leaderboard')
            ->assertOk()
            ->assertJsonPath('data.rows.0.name', 'Slow Hands')
            ->assertJsonPath('data.rows.0.best_text', '61 s');
    }

    public function test_a_games_page_shows_this_players_own_record_and_recent_claims(): void
    {
        $game = $this->shelf(['slug' => 'opentaxi', 'min_play_seconds' => 120]);
        $session = $this->opened($game, $this->member, now()->subMinutes(10));
        app(GamesScoring::class)->claim($game, $this->member, ['value' => 42.5]);
        $this->getJson('/api/games/opentaxi')->assertOk()->assertJsonPath('data.my_best', null);

        Sanctum::actingAs($this->member);
        $page = $this->getJson('/api/games/opentaxi')->assertOk();
        $this->assertSame(GameScore::STATUS_PENDING, $page->json('data.my_claims.0.status'));
        $this->assertNotEmpty($page->json('data.last_opened_at'));
        $this->assertSame(1, $page->json('data.playing_now'));

        app(GamesScoring::class)->review(
            $session->game->scores()->sole(),
            User::factory()->admin()->create(),
            true,
            'Checked against the opening.',
            0,
        );

        $verified = $this->getJson('/api/games/opentaxi')->assertOk();
        $this->assertSame('42.5 km', $verified->json('data.my_best.line'));
        $this->assertSame('42.5 km', $verified->json('data.board.0.best_text'));
    }

    public function test_claims_mine_needs_a_member_and_returns_their_own_queue(): void
    {
        $game = $this->shelf(['slug' => 'opentaxi', 'min_play_seconds' => 120]);
        $this->opened($game, $this->member, now()->subMinutes(10));
        app(GamesScoring::class)->claim($game, $this->member, ['value' => 42.5, 'note' => 'Downtown traffic']);

        $this->getJson('/api/games/scores/mine')->assertUnauthorized();

        Sanctum::actingAs($this->member);
        $mine = $this->getJson('/api/games/scores/mine')
            ->assertOk()
            ->assertJsonPath('data.quota.limit', 5)
            ->assertJsonPath('data.quota.used', 1)
            ->assertJsonPath('data.claims.0.game_slug', 'opentaxi')
            ->assertJsonPath('data.claims.0.reward_points', 0)
            ->assertJsonPath('data.claims.0.status', GameScore::STATUS_PENDING);

        $this->assertSame('Downtown traffic', $mine->json('data.claims.0.note'), 'the words the member filed the claim with come back to them');
        $this->assertArrayNotHasKey('game_session_id', $mine->json('data.claims.0'), 'the receipt a claim was checked against stays server-side');
    }

    public function test_a_scored_claim_sends_the_member_to_the_game_page_not_the_shelf(): void
    {
        $resolver = app(DeepLinkResolver::class);

        $this->assertSame(
            ['screen' => 'game-detail', 'params' => ['slug' => 'opentaxi', 'game_id' => 7]],
            $resolver->notificationTarget('game.score_reviewed', ['slug' => 'opentaxi', 'game_id' => 7, 'status' => 'verified']),
            'the slug travels with the id because the client addresses a game by the makers own name',
        );

        $leaderboards = $resolver->to('games', 'leaderboard');
        $this->assertSame('games', $leaderboards->screen);
        $this->assertSame(['rail' => 'most_played'], $leaderboards->params);
    }

    public function test_the_shelf_closes_when_the_module_is_switched_off(): void
    {
        config(['atutu.games.enabled' => false]);
        $this->shelf(['slug' => 'opentaxi']);

        $this->getJson('/api/games')->assertNotFound();
        $this->getJson('/api/games/opentaxi')->assertNotFound();
        $this->postJson('/api/games/opentaxi/play')->assertNotFound();
    }

    public function test_the_seeded_catalogue_only_opens_the_makers_own_pages(): void
    {
        $this->seed(GamesSeeder::class);

        $host = parse_url((string) config('app.url'), PHP_URL_HOST);

        foreach (Game::query()->published()->get() as $game) {
            foreach ([$game->play_url, $game->android_url, $game->ios_url, $game->terms_url, $game->publisher_url, $game->cover_image_url] as $address) {
                if (filled($address)) {
                    $this->assertStringStartsWith('https://', $address, "{$game->slug} ships an insecure door");
                    $this->assertNotSame($host, parse_url($address, PHP_URL_HOST), "{$game->slug} points back at Atutu, which would be re-hosting");
                }
            }

            if ($game->kind === Game::KIND_PHYSICAL) {
                $this->assertFalse($game->isPlayable(), $game->slug.' is a page of rules, not a door');
            }
        }

        $shelf = $this->getJson('/api/games')
            ->assertOk()
            ->assertJsonPath('data.totals.games', Game::query()->published()->count());

        $this->assertNotEmpty($shelf->json('data.featured'));
        $this->assertGreaterThan(0, GameScore::query()->verified()->count(), 'the shelf opens with boards that already have lines on them');

        // Money honesty: the seeded board is readable demo data, and nobody was paid for it.
        $this->assertSame(
            0,
            (int) GameScore::query()->sum('reward_points'),
            'a seeded verified claim is not a payout — points exist only after a named reviewer acts',
        );
        $this->assertFalse(LoyaltyTransaction::query()->where('source', LoyaltyTransaction::SOURCE_GAMES_SCORE)->exists());
    }
}
