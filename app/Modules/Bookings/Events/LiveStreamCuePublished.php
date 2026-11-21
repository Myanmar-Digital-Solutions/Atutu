<?php

namespace App\Modules\Bookings\Events;

use App\Modules\Bookings\Events\Concerns\BroadcastsToEventLiveChannel;
use App\Modules\Bookings\Models\BookingEvent;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * The broadcaster pushed a fact about tonight's show — who is on stage, what segment
 * is running, or that the results are about to be revealed.
 *
 * A TV feed cannot say "the next award is yours to decide", but the second screen can,
 * so this is the cue that moves the viewer from watching to voting.
 */
class LiveStreamCuePublished implements ShouldBroadcastNow
{
    use BroadcastsToEventLiveChannel, Dispatchable, InteractsWithSockets;

    public function __construct(
        public BookingEvent $event,
        public string $kind,
        public string $message,
        public array $data = [],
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
        return 'live.cue';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'event' => 'live.cue',
            'event_id' => (int) $this->event->id,
            'slug' => $this->event->slug,
            'kind' => $this->kind,
            'message' => $this->message,
            'data' => $this->data,
            'posted_at' => now()->toIso8601String(),
        ];
    }
}
