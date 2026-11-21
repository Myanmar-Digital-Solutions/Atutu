<?php

namespace App\Modules\Chat\Events;

use App\Modules\Chat\Events\Concerns\BroadcastsToConversation;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class MessagesDelivered implements ShouldBroadcastNow
{
    use BroadcastsToConversation;
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public int $conversationId,
        public int $userId,
        public int $lastDeliveredMessageId,
        public string $deliveredAt,
    ) {}

    /**
     * @return array<int, PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return $this->conversationChannels($this->conversationId);
    }

    public function broadcastAs(): string
    {
        return 'messages.delivered';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'event' => 'messages.delivered',
            'conversation_id' => $this->conversationId,
            'user_id' => $this->userId,
            'last_delivered_message_id' => $this->lastDeliveredMessageId,
            'delivered_at' => $this->deliveredAt,
        ];
    }
}
