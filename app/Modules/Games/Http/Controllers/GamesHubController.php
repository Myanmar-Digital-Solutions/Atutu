<?php

namespace App\Modules\Games\Http\Controllers;

use App\Modules\Games\Models\Game;
use App\Modules\Games\Models\GameSession;
use App\Modules\Games\Services\GamesCatalog;
use App\Modules\Games\Services\GamesPlay;
use App\Modules\Games\Services\GamesScoring;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Users\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The games front door: the shelf, one game's page, the link out to the maker, and
 * the scoreboard a member can claim onto.
 *
 * The shelf is public and cacheable — a catalogue of games is advertising copy the
 * maker wrote. Opening a game is not cached at all: it writes a play row and returns
 * an address, and both are different for every visitor.
 */
class GamesHubController extends Controller
{
    /**
     * GET /games
     */
    public function index(Request $request, GamesCatalog $catalog): JsonResponse
    {
        $genre = (string) $request->query('genre', 'all');
        $limit = min(40, max(1, (int) $request->query('limit', 20)));

        if (! in_array($genre, Game::GENRES, true)) {
            $genre = 'all';
        }

        return response()->json([
            'data' => $catalog->shelf($request->user(), $genre, $limit),
        ]);
    }

    /**
     * GET /games/{game:slug}
     */
    public function show(Request $request, Game $game, GamesCatalog $catalog): JsonResponse
    {
        abort_unless($game->isPublished(), 404);

        return response()->json([
            'data' => $catalog->viewFor($game, $request->user()),
        ]);
    }

    /**
     * GET /games/{game:slug}/leaderboard
     */
    public function leaderboard(Request $request, Game $game, GamesScoring $scoring): JsonResponse
    {
        abort_unless($game->isPublished(), 404);

        $limit = min(50, max(1, (int) $request->query('limit', 20)));

        return response()->json([
            'data' => [
                'game' => $game->only('id', 'slug', 'name', 'score_metric', 'score_label', 'score_unit', 'higher_is_better'),
                'metric' => $game->metricFor($request->query('metric')),
                'rows' => $scoring->leaderboard($game, $request->query('metric'), null, $limit),
                'mine' => $request->user() === null ? null : $this->best($game, $request->user(), $scoring, $request->query('metric')),
            ],
        ]);
    }

    /**
     * POST /games/{game:slug}/play
     *
     * The only endpoint that hands out the maker's address, and the receipt a later
     * claim is checked against.
     */
    public function play(Request $request, Game $game, GamesPlay $play): JsonResponse
    {
        abort_unless($game->isPublished(), 404);

        $validated = $request->validate([
            'source' => ['nullable', 'string', Rule::in(GameSession::SOURCES)],
        ]);

        return response()->json([
            'data' => $play->open($game, $request->user(), $request, $validated['source'] ?? null),
        ]);
    }

    /**
     * POST /games/{game:slug}/scores
     *
     * A claim, not a result. It goes into a queue a human reads before the number
     * reaches a board or a wallet.
     */
    public function claim(Request $request, Game $game, GamesScoring $scoring): JsonResponse
    {
        abort_unless($game->isPublished(), 404);

        /** @var User $member */
        $member = $request->user();

        $validated = $request->validate([
            'metric' => ['nullable', 'string', 'max:60'],
            'value' => ['required', 'numeric', 'min:0', 'max:10000000'],
            'display' => ['nullable', 'string', 'max:120'],
            'evidence_url' => ['nullable', 'url', 'max:500', 'starts_with:https://'],
            'note' => ['nullable', 'string', 'max:200'],
        ]);

        $score = $scoring->claim($game, $member, $validated);

        return response()->json([
            'data' => [
                'id' => (int) $score->id,
                'status' => $score->status,
                'value' => (float) $score->value,
                'line' => $score->line(),
                'quota' => $scoring->quota($member),
                'message' => 'Claimed. A reviewer reads it before it reaches the board.',
            ],
        ], 202);
    }

    /**
     * GET /games/scores/mine
     */
    public function claims(Request $request, GamesScoring $scoring): JsonResponse
    {
        /** @var User $member */
        $member = $request->user();

        return response()->json([
            'data' => [
                'quota' => $scoring->quota($member),
                'claims' => array_map(fn ($score): array => [
                    'id' => (int) $score->id,
                    'game_id' => (int) $score->game_id,
                    'game_slug' => $score->game?->slug,
                    'game_name' => $score->game?->name,
                    'metric' => $score->metric,
                    'value' => (float) $score->value,
                    'line' => $score->line(),
                    'status' => $score->status,
                    'note' => $score->note,
                    'review_note' => $score->review_note,
                    'reward_points' => (int) $score->reward_points,
                    'claimed_at' => $score->created_at?->toIso8601String(),
                    'reviewed_at' => $score->reviewed_at?->toIso8601String(),
                ], $scoring->queueFor($member, 30)),
            ],
        ]);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function best(Game $game, User $member, GamesScoring $scoring, mixed $metric): ?array
    {
        $best = $scoring->bestFor($game, $member, is_string($metric) ? $metric : null);

        return $best === null ? null : [
            'value' => (float) $best->value,
            'text' => $best->line(),
            'status' => $best->status,
            'at' => $best->created_at?->toIso8601String(),
        ];
    }
}
