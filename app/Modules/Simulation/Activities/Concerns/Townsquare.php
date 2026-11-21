<?php

namespace App\Modules\Simulation\Activities\Concerns;

use App\Modules\Moments\Services\MomentFriendship;
use App\Modules\Simulation\Models\SimCitizen;
use App\Modules\Simulation\Support\SimContext;

/**
 * Who else lives in the town.
 *
 * Anything a citizen does to another person has to land on a simulated account: an
 * engine that hired, sold to or messaged a real member would be doing something to
 * them rather than studying itself. The neighbour list is memoised per run because
 * it only changes when citizens are seeded, never while a tick is in flight.
 */
trait Townsquare
{
    /**
     * @return list<int>
     */
    protected function neighbours(SimContext $ctx): array
    {
        return $ctx->memo('citizen-user-ids', static fn (): array => SimCitizen::query()
            ->where('status', SimCitizen::STATUS_ACTIVE)
            ->pluck('user_id')
            ->map(static fn ($id): int => (int) $id)
            ->values()
            ->all());
    }

    /**
     * A friend this citizen actually has — mutual contacts — who is also simulated.
     */
    protected function friend(SimCitizen $citizen, SimContext $ctx): ?SimCitizen
    {
        if ($citizen->user === null) {
            return null;
        }

        $shared = array_values(array_intersect(
            $ctx->service(MomentFriendship::class)->friendIds($citizen->user),
            $this->neighbours($ctx),
        ));

        $picked = $ctx->rng->pick('friend:'.$this->key(), $shared);

        return $picked === null
            ? null
            : SimCitizen::query()->with('user')->where('user_id', $picked)->first();
    }
}
