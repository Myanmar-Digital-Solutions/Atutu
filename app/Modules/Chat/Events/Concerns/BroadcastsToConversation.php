<?php

namespace App\Modules\Chat\Events\Concerns;

use App\Modules\Chat\Models\Conversation;
use Illuminate\Broadcasting\PrivateChannel;

trait BroadcastsToConversation
{
    /**
     * @return array<int, PrivateChannel>
     */
    protected function conversationChannels(int $conversationId): array
    {
        $participantIds = Conversation::query()
            ->whereKey($conversationId)
            ->first()
            ?->participants()
            ->pluck('users.id') ?? collect();

        return [
            new PrivateChannel('conversation.'.$conversationId),
            ...$participantIds
                ->map(fn (int $id) => new PrivateChannel('user.'.$id))
                ->all(),
        ];
    }
}
