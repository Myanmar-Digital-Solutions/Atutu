<?php

namespace App\Modules\Games\Platform;

use App\Modules\Games\Models\Game;
use App\Modules\Games\Services\GamesCatalog;
use App\Modules\MiniApps\Platform\CapabilityRequest;
use App\Modules\MiniApps\Platform\CapabilityResult;
use App\Modules\MiniApps\Platform\Contracts\CapabilityHandler;
use Illuminate\Validation\Rule;

/**
 * "Who is playing what right now?" — answered for the launcher, a moments feed or
 * an awards page without anybody importing the Games tables.
 *
 * Only published rows appear, and the number is the ledger's, not a client's.
 */
final class GamesPlaying implements CapabilityHandler
{
    public function __construct(private readonly GamesCatalog $catalog) {}

    public function capability(): string
    {
        return 'games.playing';
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'genre' => ['nullable', 'string', Rule::in(Game::GENRES)],
            'limit' => ['nullable', 'integer', 'min:1', 'max:20'],
        ];
    }

    public function handle(CapabilityRequest $request): CapabilityResult
    {
        $limit = $request->int('limit', 5) ?? 5;
        $heads = $this->catalog->headsByGame();

        $rows = Game::query()
            ->published()
            ->forGenre($request->string('genre'))
            ->orderByDesc('plays_count')
            ->limit(40)
            ->get()
            ->map(fn (Game $game): array => [
                'id' => (int) $game->id,
                'slug' => $game->slug,
                'name' => $game->name,
                'genre' => $game->genre,
                'genre_label' => $this->catalog->genreLabel((string) $game->genre),
                'kind' => $game->kind,
                'heads' => $heads[(int) $game->id] ?? 0,
                'plays_count' => (int) $game->plays_count,
            ])
            ->sortByDesc('heads')
            ->take($limit)
            ->values();

        $busy = $rows->filter(fn (array $row): bool => $row['heads'] > 0);

        return CapabilityResult::ok(
            ['playing' => $rows->all(), 'total_now' => (int) $busy->sum('heads')],
            $busy->isEmpty() ? 'Nobody is in a game right now.' : $busy->count().' game(s) have players in them.',
        );
    }
}
