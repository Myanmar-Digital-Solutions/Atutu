<?php

namespace App\Modules\Chat\Services;

use App\Modules\Chat\Models\Conversation;
use App\Modules\Chat\Models\Message;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;

class SpecialMessageService
{
    /**
     * Creates a typed chat message that references another model. The caller
     * owns the surrounding transaction and realtime broadcast so the message is
     * only announced after the money movement commits.
     */
    public function create(
        Conversation $conversation,
        User $sender,
        string $type,
        string $body,
        Model $reference,
        ?string $clientId = null,
        ?int $replyToId = null,
    ): Message {
        $message = $conversation->messages()->create([
            'user_id' => $sender->id,
            'reply_to_id' => $replyToId,
            'body' => $body,
            'type' => $type,
            'client_id' => $clientId,
            'reference_type' => $reference->getMorphClass(),
            'reference_id' => $reference->getKey(),
        ]);

        $conversation->forceFill([
            'last_message_id' => $message->id,
            'last_message_at' => $message->created_at,
        ])->save();

        $conversation->participants()->updateExistingPivot(
            $sender->id,
            [
                'last_read_message_id' => $message->id,
                'draft' => null,
                'draft_updated_at' => null,
            ],
        );

        return $message->load(['sender', 'reactions', 'replyTo.sender', 'reference']);
    }
}
