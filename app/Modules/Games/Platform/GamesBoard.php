<?php

namespace App\Modules\Games\Platform;

use App\Modules\Games\Models\Game;
use App\Modules\Games\Services\GamesScoring;
use App\Modules\MiniApps\Platform\CapabilityRequest;
use App\Modules\MiniApps\Platform\CapabilityResult;
use App\Modules\MiniApps\Platform\Contracts\CapabilityHandler;

/**
 * A game's verified leaderboard for anybody who wants to show it — an awards page
 * crediting a champion, a shorts caption, the launcher's own tile.
 *
 * Unverified claims never leave the module through this door, because a number a
 * human has not read is a claim, not a result.
 */
final class GamesBoard implements CapabilityHandler
{
    public function __construct(private readonly GamesScoring $scoring) {}

    public function capability(): string
    {
        return 'games.board';
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'game_id' => ['nullable', 'integer', 'min:1'],
            'slug' => ['nullable', 'string', 'max:180'],
            'metric' => ['nullable', 'string', 'max:60'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ];
    }

    public function handle(CapabilityRequest $request): CapabilityResult
    {
        $game = $this->find($request);

        if ($game === null) {
            return CapabilityResult::failed('games.board needs a published game, named by id or slug.');
        }

        if (! $game->hasBoard()) {
            return CapabilityResult::ok(['rows' => []], $game->name.' keeps no scoreboard.');
        }

        $rows = $this->scoring->leaderboard($game, $request->string('metric'), null, $request->int('limit', 10) ?? 10);

        return CapabilityResult::ok([
            'game' => [
                'id' => (int) $game->id,
                'slug' => $game->slug,
                'name' => $game->name,
                'metric' => $game->metricFor($request->string('metric')),
                'label' => $game->bestScoreLine(),
                'unit' => $game->score_unit,
                'higher_is_better' => (bool) $game->higher_is_better,
            ],
            'rows' => $rows,
            'leader' => $rows[0]['name'] ?? null,
        ], $rows === [] ? 'Nobody has a verified score on this board yet.' : count($rows).' verified place(s).');
    }

    private function find(CapabilityRequest $request): ?Game
    {
        $id = $request->int('game_id');

        if ($id !== null) {
            return Game::query()->published()->find($id);
        }

        $slug = $request->string('slug');

        return $slug === null ? null : Game::query()->published()->where('slug', $slug)->first();
    }
}
