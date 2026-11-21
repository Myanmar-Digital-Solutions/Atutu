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

class CallStarted implements ShouldBroadcastNow
{
    use BroadcastsToCallParticipants, Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(public Call $call)
    {
        $this->call->loadMissing(['caller', 'callee', 'conversation', 'participants']);
    }

    /**
     * @return array<int, PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return $this->callChannels($this->call, $this->call->caller_id);
    }

    public function broadcastAs(): string
    {
        return 'call.started';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return ['event' => 'call.started', 'call' => (new CallResource($this->call))->resolve()];
    }
}
