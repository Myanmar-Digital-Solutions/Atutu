<?php

namespace App\Modules\Chat\Events\Concerns;

use Illuminate\Broadcasting\PrivateChannel;

trait BroadcastsToViewers
{
    /**
     * Location payloads are only sent on each authorised viewer's own private
     * channel so an excluded group member never receives the coordinates.
     *
     * @param  array<int, int>  $viewerIds
     * @return array<int, PrivateChannel>
     */
    protected function viewerChannels(array $viewerIds): array
    {
        return collect($viewerIds)
            ->map(fn ($id) => (int) $id)
            ->filter(fn (int $id) => $id > 0)
            ->unique()
            ->values()
            ->map(fn (int $id) => new PrivateChannel('user.'.$id))
            ->all();
    }
}
