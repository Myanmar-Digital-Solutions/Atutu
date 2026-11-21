<?php

namespace App\Modules\Live\Events;

use App\Modules\Live\Events\Concerns\BroadcastsToLiveMatchChannel;
use App\Modules\Live\Models\LiveMatch;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * The broadcast moved between states — the countdown ended, the feed went on air, the
 * whistle blew, or only the replay is left.
 *
 * The countdown has to survive the viewer closing the app, so the client re-reads
 * `/live/{slug}` on resume; this event only makes the transition instant for whoever is
 * already watching.
 */
class LiveMatchStateChanged implements ShouldBroadcastNow
{
    use BroadcastsToLiveMatchChannel, Dispatchable, InteractsWithSockets;

    /**
     * @param  array<string, mixed>  $view
     */
    public function __construct(
        public LiveMatch $match,
        public string $state,
        public array $view = [],
    ) {}

    /**
     * @return array<int, \Illuminate\Broadcasting\Channel>
     */
    public function broadcastOn(): array
    {
        return $this->matchChannels($this->match);
    }

    public function broadcastAs(): string
    {
        return 'match.state';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'event' => 'match.state',
            'match_id' => (int) $this->match->id,
            'slug' => $this->match->slug,
            'state' => $this->state,
            'live' => $this->state === LiveMatch::STATE_LIVE,
            'view' => $this->view,
        ];
    }
}
