<?php

namespace App\Modules\Calls\Events;

use App\Modules\Calls\Models\Call;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class CallSignal implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public Call $call,
        public int $fromUserId,
        public int $toUserId,
        public string $type,
        public array $payload,
    ) {}

    /**
     * @return array<int, PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return [new PrivateChannel('user.'.$this->toUserId)];
    }

    public function broadcastAs(): string
    {
        return 'call.signal';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'event' => 'call.signal',
            'call_id' => $this->call->id,
            'conversation_id' => $this->call->conversation_id,
            'from_user_id' => $this->fromUserId,
            'to_user_id' => $this->toUserId,
            'type' => $this->type,
            'payload' => $this->payload,
        ];
    }
}
