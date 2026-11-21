<?php

namespace App\Modules\Shorts\Services;

use App\Modules\Shorts\Models\ShortFollow;
use App\Modules\Shorts\Models\ShortLike;
use App\Modules\Users\Models\User;
use Illuminate\Support\Collection;

/**
 * Whether this viewer has already liked a clip and already follows its creator.
 *
 * Two queries per page instead of loading every like row of a clip that trended —
 * a swipe feed needs the button state, not the names behind it.
 */
final class ShortFlags
{
    /**
     * @param  Collection<int, \App\Modules\Shorts\Models\Short>  $shorts
     */
    public function annotate(Collection $shorts, ?User $viewer): void
    {
        foreach ($shorts as $short) {
            $short->setAttribute('liked_by_viewer', false);
            $short->setAttribute('followed_by_viewer', false);
        }

        if ($viewer === null || $shorts->isEmpty()) {
            return;
        }

        $liked = ShortLike::query()
            ->where('user_id', $viewer->id)
            ->whereIn('short_id', $shorts->pluck('id')->all())
            ->pluck('short_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $followed = ShortFollow::query()
            ->where('follower_id', $viewer->id)
            ->whereIn('followed_id', $shorts->pluck('user_id')->unique()->all())
            ->pluck('followed_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        foreach ($shorts as $short) {
            $short->setAttribute('liked_by_viewer', in_array((int) $short->id, $liked, true));
            $short->setAttribute('followed_by_viewer', in_array((int) $short->user_id, $followed, true));
        }
    }
}
