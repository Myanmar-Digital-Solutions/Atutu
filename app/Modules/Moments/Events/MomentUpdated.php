<?php

namespace App\Modules\Moments\Events;

use App\Modules\Moments\Events\Concerns\BroadcastsToMomentViewers;
use App\Modules\Moments\Models\Moment;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class MomentUpdated implements ShouldBroadcastNow
{
    use BroadcastsToMomentViewers, Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(public Moment $moment, public string $reason = 'edit') {}

    /**
     * @return array<int, PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return $this->viewerChannels($this->moment);
    }

    public function broadcastAs(): string
    {
        return 'moment.updated';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'event' => 'moment.updated',
            'moment_id' => $this->moment->id,
            'author_id' => $this->moment->user_id,
            'reason' => $this->reason,
        ];
    }
}