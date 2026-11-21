<?php

namespace App\Modules\HireMe\Events;

use App\Modules\HireMe\Models\HireJobSession;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class HireSessionUpdated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public HireJobSession $session,
        public string $eventType,
        public array $extra = [],
    ) {}

    /**
     * @return array<int, PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return [new PrivateChannel('hire.request.'.$this->session->request_id)];
    }

    public function broadcastAs(): string
    {
        return 'hire.session.updated';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'event' => 'hire.session.updated',
            'type' => $this->eventType,
            'request_id' => $this->session->request_id,
            'session_id' => $this->session->id,
            'sequence' => $this->session->sequence,
            'status' => $this->session->status,
            'amount' => $this->session->amount,
            ...$this->extra,
        ];
    }
}
