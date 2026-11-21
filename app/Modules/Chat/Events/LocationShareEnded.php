<?php

namespace App\Modules\Chat\Events;

use App\Modules\Chat\Events\Concerns\BroadcastsToViewers;
use App\Modules\Chat\Http\Resources\LocationShareResource;
use App\Modules\Chat\Models\LocationShare;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class LocationShareEnded implements ShouldBroadcastNow
{
    use BroadcastsToViewers, Dispatchable, InteractsWithSockets, SerializesModels;

    /**
     * @param  array<int, int>  $viewerIds
     */
    public function __construct(
        public LocationShare $share,
        public array $viewerIds,
        public string $reason = LocationShare::STATUS_STOPPED,
    ) {
        $this->share->loadMissing('user');
    }

    /**
     * @return array<int, PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return $this->viewerChannels($this->viewerIds);
    }

    public function broadcastAs(): string
    {
        return 'location.ended';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'event' => 'location.ended',
            'reason' => $this->reason,
            'conversation_id' => $this->share->conversation_id,
            'message_id' => $this->share->message_id,
            'share' => (new LocationShareResource($this->share))->resolve(),
        ];
    }
}
