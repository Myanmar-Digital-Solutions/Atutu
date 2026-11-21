<?php

namespace App\Modules\Chat\Events;

use App\Modules\Chat\Events\Concerns\BroadcastsToConversation;
use App\Modules\Chat\Http\Resources\MessageResource;
use App\Modules\Chat\Models\Message;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class MessageUpdated implements ShouldBroadcastNow
{
    use BroadcastsToConversation, Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(public Message $message)
    {
        $this->message->loadMissing([
            'sender',
            'reactions',
            'replyTo.sender',
            'reference',
        ]);
    }

    /**
     * @return array<int, PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return $this->conversationChannels($this->message->conversation_id);
    }

    public function broadcastAs(): string
    {
        return 'message.updated';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'event' => 'message.updated',
            'message' => (new MessageResource($this->message))->resolve(),
        ];
    }
}
