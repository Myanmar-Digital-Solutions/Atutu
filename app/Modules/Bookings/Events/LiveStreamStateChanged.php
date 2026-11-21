<?php

namespace App\Modules\Bookings\Events;

use App\Modules\Bookings\Events\Concerns\BroadcastsToEventLiveChannel;
use App\Modules\Bookings\Models\BookingEvent;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * The broadcast moved between states — it is about to start, it is on air, or the
 * feed is over and only the replay is left.
 *
 * The countdown has to survive the viewer closing the app, so the client re-reads the
 * live endpoint on resume; this event only makes the transition instant for whoever is
 * already watching.
 */
class LiveStreamStateChanged implements ShouldBroadcastNow
{
    use BroadcastsToEventLiveChannel, Dispatchable, InteractsWithSockets;

    public function __construct(
        public BookingEvent $event,
        public string $state,
        public array $view = [],
    ) {}

    /**
     * @return array<int, \Illuminate\Broadcasting\Channel>
     */
    public function broadcastOn(): array
    {
        return $this->eventLiveChannels($this->event);
    }

    public function broadcastAs(): string
    {
        return 'live.state';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'event' => 'live.state',
            'event_id' => (int) $this->event->id,
            'slug' => $this->event->slug,
            'state' => $this->state,
            'live' => $this->state === BookingEvent::LIVE_STATE_LIVE,
            'view' => $this->view,
        ];
    }
}
