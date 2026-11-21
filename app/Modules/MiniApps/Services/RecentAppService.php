<?php

namespace App\Modules\MiniApps\Services;

use App\Modules\MiniApps\Models\MiniApp;
use App\Modules\MiniApps\Models\MiniAppLaunch;
use App\Modules\Users\Models\User;
use Illuminate\Support\Collection;

/**
 * What this member keeps coming back to.
 *
 * A launch rewrites the member's single row for that app rather than appending, so
 * the history is bounded by the size of the registry instead of by how long the
 * account has existed.
 */
class RecentAppService
{
    public const MAX_RECENT = 12;

    public function record(User $user, string $slug): void
    {
        MiniAppLaunch::query()->updateOrCreate(
            ['user_id' => $user->id, 'slug' => $slug],
            ['launched_at' => now()],
        );
    }

    /**
     * Launcher rows in the order the member actually opens them.
     *
     * An app withdrawn from the launcher drops out of the answer on its own: the
     * registry is the filter, so a stale slug can never be handed to a client as a
     * tile it cannot open.
     *
     * @return Collection<int, MiniApp>
     */
    public function apps(User $user, int $limit = 6): Collection
    {
        $slugs = MiniAppLaunch::query()
            ->where('user_id', $user->id)
            ->recent()
            ->limit(min(self::MAX_RECENT, max(1, $limit)))
            ->pluck('slug')
            ->all();

        if ($slugs === []) {
            return collect();
        }

        $bySlug = MiniApp::query()
            ->where('is_active', true)
            ->whereIn('slug', $slugs)
            ->get()
            ->keyBy('slug');

        return collect($slugs)
            ->map(fn (string $slug): ?MiniApp => $bySlug->get($slug))
            ->filter()
            ->values();
    }
}
