<?php

namespace App\Modules\Calls\Events;

use App\Modules\Calls\Events\Concerns\BroadcastsToCallParticipants;
use App\Modules\Calls\Http\Resources\CallResource;
use App\Modules\Calls\Models\Call;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class CallEnded implements ShouldBroadcastNow
{
    use BroadcastsToCallParticipants, Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(public Call $call, public int $endedBy)
    {
        $this->call->loadMissing(['caller', 'callee', 'conversation', 'participants']);
    }

    /**
     * @return array<int, PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return $this->callChannels($this->call);
    }

    public function broadcastAs(): string
    {
        return 'call.ended';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'event' => 'call.ended',
            'call' => (new CallResource($this->call))->resolve(),
            'ended_by' => $this->endedBy,
        ];
    }
}
