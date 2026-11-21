<?php

namespace App\Modules\Chat\Events;

use App\Modules\Chat\Events\Concerns\BroadcastsToViewers;
use App\Modules\Chat\Http\Resources\LocationShareResource;
use App\Modules\Chat\Models\LocationShare;
use App\Modules\Chat\Models\LocationShareUpdate;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class LocationShareUpdated implements ShouldBroadcastNow
{
    use BroadcastsToViewers, Dispatchable, InteractsWithSockets, SerializesModels;

    /**
     * @param  array<int, int>  $viewerIds
     */
    public function __construct(
        public LocationShare $share,
        public LocationShareUpdate $update,
        public array $viewerIds,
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
        return 'location.updated';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'event' => 'location.updated',
            'conversation_id' => $this->share->conversation_id,
            'message_id' => $this->share->message_id,
            'update_id' => $this->update->id,
            'share' => (new LocationShareResource($this->share))
                ->withCoordinates()
                ->resolve(),
        ];
    }
}
