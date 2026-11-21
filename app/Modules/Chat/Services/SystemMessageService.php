<?php

namespace App\Modules\Chat\Services;

use App\Modules\Chat\Events\MessageSent;
use App\Modules\Chat\Models\Conversation;
use App\Modules\Chat\Models\Message;
use App\Modules\Shared\Http\Concerns\BroadcastsSafely;
use App\Modules\Users\Models\User;
use Illuminate\Support\Facades\DB;

class SystemMessageService
{
    use BroadcastsSafely;

    public function write(Conversation $conversation, User $actor, string $body): Message
    {
        $message = DB::transaction(function () use ($conversation, $actor, $body) {
            $message = $conversation->messages()->create([
                'user_id' => $actor->id,
                'body' => $body,
                'type' => 'system',
            ]);

            $conversation->forceFill([
                'last_message_id' => $message->id,
                'last_message_at' => $message->created_at,
            ])->save();

            $conversation->participants()->updateExistingPivot(
                $actor->id,
                ['last_read_message_id' => $message->id],
            );

            return $message;
        });

        $message->load(['sender', 'reactions', 'replyTo.sender']);

        $this->broadcastSafely(new MessageSent($message));

        return $message;
    }
}
