<?php

namespace App\Modules\Meetup\Support;

use App\Modules\Chat\Models\Conversation;
use App\Modules\Users\Models\User;
use App\Modules\Users\Services\UserPrivacyService;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * "Message this attendee" — which is not a Meetup feature, it is the platform's DM.
 *
 * A second inbox for the same two people would split a conversation across two screens,
 * so a meetup hands back an existing conversation and the chat app owns the rest. The
 * privacy service is consulted here rather than in the controller because the block check
 * and the message_privacy check have to be the same check everywhere.
 */
final class MeetupConversations
{
    public function __construct(private readonly UserPrivacyService $privacy) {}

    public function between(User $from, User $to): Conversation
    {
        abort_unless($this->privacy->canStartConversation($from, $to), 403, 'That member cannot be messaged.');

        $key = Conversation::directKeyFor($from->id, $to->id);
        $conversation = Conversation::query()->where('direct_key', $key)->first();

        if ($conversation === null) {
            try {
                $conversation = Conversation::query()->create([
                    'direct_key' => $key,
                    'type' => 'direct',
                    'created_by' => $from->id,
                ]);
            } catch (UniqueConstraintViolationException) {
                $conversation = Conversation::query()->where('direct_key', $key)->firstOrFail();
            }
        }

        foreach ([$from, $to] as $participant) {
            if (! $conversation->participants()->whereKey($participant->id)->exists()) {
                $conversation->participants()->attach($participant->id);
            }
        }

        return $conversation;
    }
}
