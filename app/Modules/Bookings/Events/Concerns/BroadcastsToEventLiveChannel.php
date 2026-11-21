<?php

namespace App\Modules\Bookings\Events\Concerns;

use App\Modules\Bookings\Models\BookingEvent;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\PrivateChannel;

/**
 * Every live-second screen of one event rides the same channel, so the client
 * subscribes once when the player opens and stops caring which module produced a fact.
 */
trait BroadcastsToEventLiveChannel
{
    /**
     * @return array<int, Channel>
     */
    protected function eventLiveChannels(BookingEvent|int $event): array
    {
        $id = $event instanceof BookingEvent ? (int) $event->id : (int) $event;

        return [new PrivateChannel('event.'.$id.'.live')];
    }
}
