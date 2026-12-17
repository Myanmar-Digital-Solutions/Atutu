<?php

namespace App\Modules\Games\Support\Manifests;

use App\Modules\Games\Models\Game;
use App\Modules\Games\Models\GameScore;
use App\Modules\Games\Services\GamesCatalog;
use App\Modules\MiniApps\Support\Manifest\AbstractMiniAppModule;
use App\Modules\MiniApps\Support\Manifest\MiniAppLink;
use App\Modules\MiniApps\Support\Manifest\MiniAppSearch;
use App\Modules\MiniApps\Support\Manifest\NotificationRoute;
use App\Modules\MiniApps\Support\StatusTone;
use App\Modules\Users\Models\User;

/**
 * Myanmar's browser games on one shelf, plus the traditional ones worth knowing the
 * rules of before you find a game near you.
 *
 * Atutu hosts none of them. OpenTaxi's terms forbid putting the game up on another
 * site and Mingalar Town forbids reusing its art, so a playable row here is a door:
 * verified address, credited maker, and a link out. What Atutu does own is the shelf,
 * the play receipt and a scoreboard whose ATT is only paid after a person has read
 * the claim — which is the only kind of leaderboard a link-out hub can honestly keep.
 */
final class GamesManifest extends AbstractMiniAppModule
{
    protected string $slug = 'games';

    protected string $name = 'Games';

    protected string $description = 'Play Myanmar-made browser games and keep the scores you brag about.';

    protected string $icon = 'games';

    protected string $color = '#6366F1';

    protected int $position = 47;

    protected string $module = 'Games';

    public function provides(): array
    {
        return ['games.playing', 'games.board'];
    }

    public function consumes(): array
    {
        return ['rewards.award'];
    }

    /**
     * @return array<string, MiniAppLink>
     */
    public function links(): array
    {
        return [
            'home' => MiniAppLink::make('home', 'games', label: 'Games'),
            'game' => MiniAppLink::make('game', 'game-detail', ['id', 'game_id', 'slug'], label: 'Game'),
            'leaderboard' => MiniAppLink::make('leaderboard', 'games', label: 'Leaderboards', defaults: ['rail' => 'most_played']),
            'scores' => MiniAppLink::make('scores', 'game-scores', ['game_id', 'score_id'], label: 'My scores'),
        ];
    }

    /**
     * @return list<NotificationRoute>
     */
    public function notifications(): array
    {
        return [
            // The slug travels with the id because the game page is addressed by the
            // maker's own name; a client that only has the number has to go looking.
            NotificationRoute::for('game.score_reviewed', 'games.game', ['slug', 'game_id']),
        ];
    }

    /**
     * @return list<MiniAppSearch>
     */
    public function searches(): array
    {
        return [
            MiniAppSearch::make(
                'games',
                'Games',
                Game::class,
                ['name', 'name_myanmar', 'publisher', 'tagline', 'description'],
                'game',
                'name',
                ['game_id' => 'id', 'slug' => 'slug'],
                'tagline',
                'published',
            ),
        ];
    }

    public function entities(): array
    {
        return ['game', 'game.score'];
    }

    public function relatedApps(): array
    {
        return ['awards', 'shorts', 'live', 'rewards'];
    }

    /**
     * @return array{label: string, tone: string, badge: int|null}|null
     */
    public function statusFor(User $user): ?array
    {
        $waiting = GameScore::query()->where('user_id', $user->id)->pending()->count();

        if ($waiting > 0) {
            return $this->entry($this->count($waiting, 'claim').' waiting', StatusTone::WARNING, $waiting);
        }

        $playing = array_sum(app(GamesCatalog::class)->headsByGame());

        if ($playing > 0) {
            return $this->entry($this->count($playing, 'player', 'players').' in game now', StatusTone::ACTIVE, $playing);
        }

        $featured = Game::query()->featured()->first();

        return $featured === null
            ? null
            : $this->entry('New on the shelf: '.$featured->name, StatusTone::INFO);
    }
}
