<?php

namespace App\Modules\Live\Support\Manifests;

use App\Modules\Live\Models\LiveMatch;
use App\Modules\MiniApps\Support\Manifest\AbstractMiniAppModule;
use App\Modules\MiniApps\Support\Manifest\MiniAppLink;
use App\Modules\MiniApps\Support\Manifest\MiniAppSearch;
use App\Modules\MiniApps\Support\StatusTone;
use App\Modules\Users\Models\User;

/**
 * Every match that is on air somewhere, in one running order: football, boxing, UFC,
 * MMA and the rest, each one pointed at the broadcaster who owns the camera.
 *
 * The feed is never Atutu's — the hub sells nothing and re-hosts nothing. What it owns
 * is the schedule, the door for a members-only simulcast, and the scoreboard.
 */
final class LiveManifest extends AbstractMiniAppModule
{
    protected string $slug = 'live';

    protected string $name = 'Live';

    protected string $description = 'Watch football, boxing, UFC and MMA as they air, and follow the scores.';

    protected string $icon = 'sports';

    protected string $color = '#E8112D';

    protected int $position = 43;

    protected string $module = 'Live';

    public function provides(): array
    {
        return ['live.now'];
    }

    public function consumes(): array
    {
        return ['membership.check'];
    }

    /**
     * @return array<string, MiniAppLink>
     */
    public function links(): array
    {
        return [
            'home' => MiniAppLink::make('home', 'live', label: 'Live'),
            'match' => MiniAppLink::make('match', 'live-match', ['id', 'match_id', 'slug'], label: 'Match'),
            'schedule' => MiniAppLink::make('schedule', 'live', label: 'Schedule', defaults: ['rail' => 'upcoming']),
            'results' => MiniAppLink::make('results', 'live', label: 'Results', defaults: ['rail' => 'results']),
        ];
    }

    /**
     * @return list<MiniAppSearch>
     */
    public function searches(): array
    {
        return [
            MiniAppSearch::make(
                'matches',
                'Live matches',
                LiveMatch::class,
                ['title', 'title_myanmar', 'competition', 'contestant_a', 'contestant_b', 'venue', 'broadcaster_name'],
                'match',
                'title',
                ['match_id' => 'id', 'slug' => 'slug'],
                'competition',
                'published',
            ),
        ];
    }

    public function entities(): array
    {
        return ['live.match'];
    }

    public function relatedApps(): array
    {
        return ['events', 'awards', 'moments'];
    }

    /**
     * @return array{label: string, tone: string, badge: int|null}|null
     */
    public function statusFor(User $user): ?array
    {
        $onAir = LiveMatch::query()->onAir()->count();

        if ($onAir > 0) {
            return $this->entry($this->count($onAir, 'match').' on air', StatusTone::ACTIVE, $onAir);
        }

        $next = LiveMatch::query()->upcoming()->first();

        return $next === null
            ? null
            : $this->entry('Next kick-off '.$this->dayLabel($next->starts_at), StatusTone::INFO);
    }
}
