<?php

namespace App\Modules\Chat\Events;

use App\Modules\Chat\Events\Concerns\BroadcastsToConversation;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class ConversationPinned implements ShouldBroadcastNow
{
    use BroadcastsToConversation, Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public int $conversationId,
        public ?array $pinnedMessage,
        public ?string $pinnedAt,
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
        return 'conversation.pinned';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'event' => 'conversation.pinned',
            'conversation_id' => $this->conversationId,
            'pinned_message' => $this->pinnedMessage,
            'pinned_at' => $this->pinnedAt,
        ];
    }
}
