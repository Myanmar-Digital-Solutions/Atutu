<?php

namespace App\Modules\Mate\Support;

use App\Modules\Chat\Models\Conversation;
use App\Modules\Chat\Services\SystemMessageService;
use App\Modules\Mate\Models\MateMatch;
use App\Modules\Users\Models\User;
use App\Modules\Users\Services\UserPrivacyService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Opening the Chat thread a match or a finished voice date implies.
 *
 * Mate does not have its own messenger. It creates a normal direct conversation, which means a
 * matched member finds the thread in the same inbox, with the same read receipts, the same
 * report button and the same block behaviour as a thread opened from anywhere else. Duplicating
 * messaging here would have produced a second chat with no moderation.
 */
final class MateThreads
{
    public function __construct(
        private readonly UserPrivacyService $privacy,
        private readonly SystemMessageService $system,
    ) {}

    /**
     * @return Conversation|null null when the pair is not allowed to talk
     */
    public function open(User $from, User $to, string $note): ?Conversation
    {
        if ($to->isDeactivated() || ! $this->privacy->canStartConversation($from, $to, false)) {
            return null;
        }

        $key = Conversation::directKeyFor($from->id, $to->id);
        $existing = Conversation::query()->where('direct_key', $key)->first();

        if ($existing !== null) {
            if (! $existing->participants()->whereKey($from->id)->exists()) {
                $existing->participants()->attach($from->id);
            }

            return $existing;
        }

        $conversation = DB::transaction(function () use ($key, $from, $to): Conversation {
            try {
                $created = Conversation::create([
                    'direct_key' => $key,
                    'type' => 'direct',
                    'created_by' => $from->id,
                ]);
            } catch (UniqueConstraintViolationException) {
                return Conversation::query()->where('direct_key', $key)->firstOrFail();
            }

            $created->participants()->attach([$from->id, $to->id]);

            return $created;
        });

        if ($conversation->wasRecentlyCreated && $note !== '') {
            try {
                $this->system->write($conversation, $from, $note);
            } catch (\Throwable $exception) {
                // A missing welcome line must not cost two people their conversation.
                report($exception);
            }
        }

        return $conversation;
    }

    /**
     * Attach a thread to a match, or throw when the match row belongs to somebody else.
     */
    public function attachToMatch(MateMatch $match, int $conversationId): void
    {
        if ($match->conversation_id === (int) $conversationId) {
            return;
        }

        if ($match->conversation_id !== null) {
            throw ValidationException::withMessages([
                'conversation' => ['This pair already has a thread.'],
            ]);
        }

        $match->forceFill(['conversation_id' => $conversationId])->save();
    }
}
