<?php

namespace App\Modules\Games\Services;

use App\Modules\Games\Models\Game;
use App\Modules\Games\Models\GameScore;
use App\Modules\Games\Models\GameSession;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;

/**
 * The read side of the games shelf.
 *
 * Two kinds of row live here and they must not be confused on screen: a playable one
 * has an address to send a member to, and a heritage one has rules to read. Everything
 * a client needs to tell them apart — rails, labels, the door, the board — is shaped
 * once in this class so no renderer invents its own `kind` check.
 */
final class GamesCatalog
{
    public function __construct(private readonly GamesScoring $scoring) {}

    /**
     * @return array<string, mixed>
     */
    public function shelf(?User $viewer, ?string $genre = null, int $limit = 20, ?Carbon $at = null): array
    {
        $base = fn () => Game::query()->published()->forGenre($genre);

        return [
            'genres' => $this->genres(),
            'featured' => $this->rows($base()->featured()->orderBy('sort_order')->limit(5)->get(), $at),
            'new' => $this->rows($base()->orderByDesc('created_at')->limit($limit)->get(), $at),
            'most_played' => $this->rows($base()->orderByDesc('plays_count')->limit($limit)->get(), $at),
            'heritage' => $this->rows(
                Game::query()->published()->where('kind', Game::KIND_PHYSICAL)->inOrder()->limit($limit)->get(),
                $at,
            ),
            'resume' => $viewer === null ? [] : $this->resume($viewer, $at),
            'my_claims' => $viewer === null ? [] : $this->claims($viewer),
            'totals' => [
                'games' => Game::query()->published()->count(),
                'playable' => Game::query()->published()->where('kind', Game::KIND_PLAYABLE)->count(),
                'heritage' => Game::query()->published()->where('kind', Game::KIND_PHYSICAL)->count(),
                'plays' => (int) Game::query()->published()->sum('plays_count'),
            ],
        ];
    }

    /**
     * One game page: the shelf card, the door, and whatever this member's own history
     * says about it.
     *
     * @return array<string, mixed>
     */
    public function viewFor(Game $game, ?User $viewer, ?Carbon $at = null): array
    {
        $at ??= now();

        return $this->row($game, $at) + [
            'description' => $game->description,
            'description_myanmar' => $game->description_myanmar,
            'attribution' => $game->attribution,
            'terms_url' => $game->terms_url,
            'publisher_url' => $game->publisher_url,
            'released_year' => $game->released_year,
            'origin_country' => $game->origin_country,
            'age_rating' => $game->age_rating,
            'controls' => $game->controls,
            'languages' => $game->languageList(),
            'language_line' => $game->languageLabels(),
            'board' => $game->hasBoard() ? $this->scoring->leaderboard($game, null, $at) : [],
            'board_label' => $game->bestScoreLine(),
            'my_best' => $viewer === null || ! $game->hasBoard()
                ? null
                : $this->line($this->scoring->bestFor($game, $viewer)),
            'my_claims' => $viewer === null || ! $game->hasBoard()
                ? []
                : array_map(fn (GameScore $score): array => $this->line($score), $this->scoring->recent($game, $viewer)),
            'last_opened_at' => $viewer === null
                ? null
                : $this->lastOpened($game, $viewer)?->toIso8601String(),
        ];
    }

    /**
     * @return list<array{key: string, label: string}>
     */
    public function genres(): array
    {
        return array_map(fn (string $genre): array => [
            'key' => $genre,
            'label' => $this->genreLabel($genre),
        ], Game::GENRES);
    }

    public function genreLabel(string $genre): string
    {
        return match ($genre) {
            Game::GENRE_ARCADE => 'Arcade',
            Game::GENRE_BOARD => 'Board game',
            Game::GENRE_CASUAL => 'Casual',
            Game::GENRE_DRIVING => 'Driving',
            Game::GENRE_MMO => 'Online world',
            Game::GENRE_PUZZLE => 'Puzzle',
            Game::GENRE_RACING => 'Racing',
            Game::GENRE_SIMULATION => 'Simulation',
            Game::GENRE_SPORTS => 'Sport',
            Game::GENRE_STRATEGY => 'Strategy',
            Game::GENRE_TRADITIONAL => 'Traditional',
            Game::GENRE_TRIVIA => 'Quiz',
            default => 'Game',
        };
    }

    /**
     * How a row is played, in one phrase a card can print.
     */
    public function kindLabel(Game $game): string
    {
        if ($game->kind === Game::KIND_PHYSICAL) {
            return 'Played off a screen';
        }

        return $game->isPlayable() ? 'Plays on '.$this->platformLine($game) : 'No feed listed yet';
    }

    public function platformLabel(string $platform): string
    {
        return match ($platform) {
            'web' => 'Browser',
            'android' => 'Android',
            'ios' => 'iPhone',
            'desktop' => 'Desktop',
            'offline' => 'In person',
            default => ucfirst($platform),
        };
    }

    public function platformLine(Game $game): string
    {
        return implode(' · ', array_map(fn (string $p): string => $this->platformLabel($p), $game->platformList()));
    }

    /**
     * Heads in the game right now, counted from the ledger — not from a client that
     * would like the number to be bigger.
     */
    public function playingNow(Game $game, ?Carbon $at = null): int
    {
        $since = ($at ?? now())->subMinutes(max(1, (int) config('atutu.games.playing_window_minutes', 15)));

        $signedIn = GameSession::query()
            ->where('game_id', $game->id)
            ->where('created_at', '>=', $since)
            ->whereNotNull('user_id')
            ->distinct()
            ->count('user_id');

        $anonymous = GameSession::query()
            ->where('game_id', $game->id)
            ->where('created_at', '>=', $since)
            ->whereNull('user_id')
            ->count();

        return $signedIn + $anonymous;
    }

    /**
     * Heads in every published game right now, keyed by game id. The launcher tile
     * and the `games.playing` capability read this instead of visiting each row, so
     * a busy shelf costs one query.
     *
     * @return array<int, int>
     */
    public function headsByGame(?Carbon $at = null): array
    {
        $since = ($at ?? now())->subMinutes(max(1, (int) config('atutu.games.playing_window_minutes', 15)));

        $rows = GameSession::query()
            ->where('created_at', '>=', $since)
            ->groupBy('game_id')
            ->selectRaw('game_id, COUNT(DISTINCT user_id) AS members, SUM(CASE WHEN user_id IS NULL THEN 1 ELSE 0 END) AS guests')
            ->get();

        $heads = [];

        foreach ($rows as $row) {
            $heads[(int) $row->game_id] = (int) $row->members + (int) $row->guests;
        }

        return $heads;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rows(Collection $games, ?Carbon $at): array
    {
        return $games->map(fn (Game $game): array => $this->row($game, $at))->all();
    }

    /**
     * The shelf card. Deliberately no playback address: a card is drawn for everybody
     * and cached, and the door is opened through /games/{slug}/play.
     *
     * @return array<string, mixed>
     */
    private function row(Game $game, ?Carbon $at): array
    {
        return [
            'id' => (int) $game->id,
            'slug' => $game->slug,
            'name' => $game->name,
            'name_myanmar' => $game->name_myanmar,
            'tagline' => $game->tagline,
            'tagline_myanmar' => $game->tagline_myanmar,
            'kind' => $game->kind,
            'genre' => $game->genre,
            'genre_label' => $this->genreLabel((string) $game->genre),
            'kind_label' => $this->kindLabel($game),
            'publisher' => $game->publisher,
            'cover_image_url' => $game->cover_image_url,
            'platforms' => $game->platformList(),
            'platform_line' => $this->platformLine($game),
            'languages' => $game->languageList(),
            'is_multiplayer' => (bool) $game->is_multiplayer,
            'is_featured' => (bool) $game->is_featured,
            'can_play' => $game->isPlayable(),
            'has_board' => $game->hasBoard(),
            'board_label' => $game->bestScoreLine(),
            'score_metric' => $game->score_metric,
            'higher_is_better' => (bool) $game->higher_is_better,
            'plays_count' => (int) $game->plays_count,
            'playing_now' => $this->playingNow($game, $at),
        ];
    }

    /**
     * Games this member opened recently, so the shelf can offer "back to it" instead
     * of making them find the row again.
     *
     * @return list<array<string, mixed>>
     */
    private function resume(User $viewer, ?Carbon $at): array
    {
        $opened = GameSession::query()
            ->where('user_id', $viewer->id)
            ->where('created_at', '>=', ($at ?? now())->subDays(7))
            ->groupBy('game_id')
            ->selectRaw('game_id, MAX(created_at) AS opened_at')
            ->pluck('opened_at', 'game_id');

        $games = Game::query()
            ->published()
            ->whereIn('id', $opened->keys())
            ->inOrder()
            ->limit(8)
            ->get();

        return $games
            ->map(fn (Game $game): array => $this->row($game, $at) + [
                'last_opened_at' => Carbon::parse($opened[$game->id])?->toIso8601String(),
            ])
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function claims(User $viewer): array
    {
        return collect($this->scoring->queueFor($viewer, 6))
            ->map(fn (GameScore $score): array => $this->line($score) + [
                'game_id' => (int) $score->game_id,
                'game_slug' => $score->game?->slug,
                'game_name' => $score->game?->name,
            ])
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function line(?GameScore $score): array
    {
        if ($score === null) {
            return [];
        }

        return [
            'id' => (int) $score->id,
            'metric' => $score->metric,
            'value' => (float) $score->value,
            'value_text' => $score->valueText(),
            'line' => $score->line(),
            'status' => $score->status,
            'reward_points' => (int) $score->reward_points,
            'claimed_at' => $score->created_at?->toIso8601String(),
        ];
    }

    private function lastOpened(Game $game, User $viewer): ?Carbon
    {
        $at = GameSession::query()
            ->where('game_id', $game->id)
            ->where('user_id', $viewer->id)
            ->max('created_at');

        return $at === null ? null : Carbon::parse($at);
    }
}
