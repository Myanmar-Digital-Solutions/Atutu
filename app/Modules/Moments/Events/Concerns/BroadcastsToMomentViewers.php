<?php

namespace App\Modules\Moments\Events\Concerns;

use App\Modules\Moments\Models\Moment;
use App\Modules\Moments\Services\MomentFriendship;
use App\Modules\Moments\Services\MomentVisibility;
use App\Modules\Users\Models\User;
use Illuminate\Broadcasting\PrivateChannel;

trait BroadcastsToMomentViewers
{
    /**
     * Fan out to the author and every friend allowed to see the moment.
     * Payloads carry only ids; clients refetch through the visibility-checked API.
     *
     * @return array<int, PrivateChannel>
     */
    protected function viewerChannels(Moment $moment): array
    {
        $channels = [new PrivateChannel('user.'.$moment->user_id)];

        $author = User::query()->find($moment->user_id);

        if ($author === null) {
            return $channels;
        }

        $friendship = app(MomentFriendship::class);
        $visibility = app(MomentVisibility::class);

        foreach ($friendship->friendIds($author) as $friendId) {
            $friend = User::query()->find($friendId);

            if ($friend === null || $friend->deactivated_at !== null) {
                continue;
            }

            if ($visibility->canView($moment, $friend)) {
                $channels[] = new PrivateChannel('user.'.$friendId);
            }
        }

        return $channels;
    }
}