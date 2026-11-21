<?php

namespace App\Modules\HireMe\Events;

use App\Modules\HireMe\Models\HireOffer;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class HireOfferUpdated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public HireOffer $offer,
        public string $eventType,
        public array $extra = [],
    ) {}

    /**
     * @return array<int, PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return [new PrivateChannel('conversation.'.$this->offer->conversation_id)];
    }

    public function broadcastAs(): string
    {
        return 'hire.offer.updated';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'event' => 'hire.offer.updated',
            'type' => $this->eventType,
            'offer_id' => $this->offer->id,
            'request_id' => $this->offer->request_id,
            'conversation_id' => $this->offer->conversation_id,
            'message_id' => $this->offer->message_id,
            'status' => $this->offer->status,
            'actor_id' => $this->offer->accepted_by,
            ...$this->extra,
        ];
    }
}
