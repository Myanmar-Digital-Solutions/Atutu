<?php

namespace App\Modules\HireMe\Events;

use App\Modules\HireMe\Models\HireServiceRequest;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class HireRequestUpdated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public HireServiceRequest $serviceRequest,
        public string $eventType,
        public array $extra = [],
    ) {}

    /**
     * @return array<int, PrivateChannel>
     */
    public function broadcastOn(): array
    {
        $channels = [new PrivateChannel('hire.request.'.$this->serviceRequest->id)];

        if ($this->eventType === 'request.created') {
            $channels[] = new PrivateChannel('hire.profession.'.$this->serviceRequest->profession);
        }

        return $channels;
    }

    public function broadcastAs(): string
    {
        return 'hire.request.updated';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'event' => 'hire.request.updated',
            'type' => $this->eventType,
            'request_id' => $this->serviceRequest->id,
            'status' => $this->serviceRequest->status,
            'profession' => $this->serviceRequest->profession,
            'title' => $this->serviceRequest->title,
            'agreed_amount' => $this->serviceRequest->agreed_amount,
            'updated_at' => optional($this->serviceRequest->updated_at)->toIso8601String(),
            ...$this->extra,
        ];
    }
}
