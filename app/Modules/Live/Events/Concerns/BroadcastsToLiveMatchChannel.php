<?php

namespace App\Modules\Live\Events\Concerns;

use App\Modules\Live\Models\LiveMatch;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\PrivateChannel;

/**
 * Every live-second fact about one match rides the same channel, so a viewer
 * subscribes once when the player opens and stops caring which screen produced it.
 */
trait BroadcastsToLiveMatchChannel
{
    /**
     * @return array<int, Channel>
     */
    protected function matchChannels(LiveMatch|int $match): array
    {
        $id = $match instanceof LiveMatch ? (int) $match->id : (int) $match;

        return [new PrivateChannel('live.'.$id.'.air')];
    }
}
