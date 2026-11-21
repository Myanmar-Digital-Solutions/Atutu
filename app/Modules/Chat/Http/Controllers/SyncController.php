<?php

namespace App\Modules\Chat\Http\Controllers;

use App\Modules\Chat\Http\Resources\ConversationResource;
use App\Modules\Chat\Http\Resources\MessageResource;
use App\Modules\Chat\Models\Conversation;
use App\Modules\Chat\Models\Message;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Users\Models\User;
use App\Modules\Users\Services\UserPrivacyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class SyncController extends Controller
{
    public function __invoke(Request $request, UserPrivacyService $privacy): JsonResponse
    {
        $validated = $request->validate([
            'after_id' => ['nullable', 'integer', 'min:0'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:200'],
            'since' => ['nullable', 'date'],
        ]);

        $me = $request->user();
        $afterId = (int) ($validated['after_id'] ?? 0);
        $limit = (int) ($validated['limit'] ?? 100);
        $blockedIds = $privacy->blockedUserIds($me);
        $excluded = $blockedIds === []
            ? []
            : $this->blockedConversationIds($me->id, $blockedIds);

        $messages = Message::query()
            ->join('conversation_user', 'conversation_user.conversation_id', '=', 'messages.conversation_id')
            ->where('conversation_user.user_id', $me->id)
            ->where('messages.id', '>', $afterId)
            ->when($excluded !== [], fn ($query) => $query->whereNotIn('messages.conversation_id', $excluded))
            ->with(['sender', 'reactions', 'replyTo.sender', 'reference'])
            ->select('messages.*')
            ->orderBy('messages.id')
            ->limit($limit + 1)
            ->get();

        $hasMore = $messages->count() > $limit;
        $page = $messages->take($limit)->values();
        $nextAfterId = (int) ($page->last()?->id ?? $afterId);

        $this->markDelivered($me, $page);

        $payload = [
            'messages' => $page
                ->map(fn (Message $message) => (new MessageResource($message))->resolve())
                ->all(),
            'has_more' => $hasMore,
            'next_after_id' => $nextAfterId,
            'server_time' => now()->toIso8601String(),
        ];

        if (isset($validated['since'])) {
            $since = Carbon::parse($validated['since']);

            $payload['deleted'] = $this->deletedMessages($me->id, $since, $excluded);
            $payload['conversations'] = $this->changedConversations($request, $me, $since, $blockedIds);
        }

        return response()->json($payload);
    }

    /**
     * @param  \Illuminate\Support\Collection<int, Message>  $messages
     */
    private function markDelivered(User $user, $messages): void
    {
        $latest = $messages
            ->groupBy('conversation_id')
            ->map(fn ($group) => (int) $group->max('id'));

        foreach ($latest as $conversationId => $messageId) {
            $conversation = Conversation::find($conversationId);
            if ($conversation === null) {
                continue;
            }

            $current = (int) ($conversation->participants()
                ->whereKey($user->id)
                ->first()?->pivot?->last_delivered_message_id ?? 0);

            if ($messageId > $current) {
                $conversation->participants()->updateExistingPivot($user->id, [
                    'last_delivered_message_id' => $messageId,
                ]);
            }
        }
    }

    /**
     * @param  list<int>  $blockedIds
     * @return list<int>
     */
    private function blockedConversationIds(int $userId, array $blockedIds): array
    {
        return Conversation::query()
            ->where('type', 'direct')
            ->whereHas('participants', fn ($query) => $query->whereKey($userId))
            ->whereHas('participants', fn ($query) => $query->whereIn('users.id', $blockedIds))
            ->pluck('id')
            ->all();
    }

    /**
     * @param  list<int>  $excluded
     * @return list<array<string, mixed>>
     */
    private function deletedMessages(int $userId, Carbon $since, array $excluded): array
    {
        $conversationIds = Conversation::query()
            ->whereHas('participants', fn ($query) => $query->whereKey($userId))
            ->when($excluded !== [], fn ($query) => $query->whereNotIn('id', $excluded))
            ->pluck('id');

        return Message::onlyTrashed()
            ->whereIn('conversation_id', $conversationIds)
            ->where('deleted_at', '>=', $since)
            ->orderBy('id')
            ->get(['id', 'conversation_id', 'deleted_at'])
            ->map(fn (Message $message) => [
                'id' => $message->id,
                'conversation_id' => $message->conversation_id,
                'deleted_at' => optional($message->deleted_at)->toIso8601String(),
            ])
            ->all();
    }

    /**
     * @param  list<int>  $blockedIds
     * @return array<int, array<string, mixed>>
     */
    private function changedConversations(
        Request $request,
        User $me,
        Carbon $since,
        array $blockedIds,
    ): array {
        $conversations = $me->conversations()
            ->with([
                'participants',
                'lastMessage.sender',
                'pinnedMessage.sender',
            ])
            ->withCount(['messages as unread_count' => function ($query) use ($me) {
                $query->where('messages.user_id', '!=', $me->id)
                    ->where('messages.type', '!=', 'system')
                    ->whereRaw(
                        'messages.id > COALESCE((SELECT cu.last_read_message_id FROM conversation_user cu WHERE cu.conversation_id = messages.conversation_id AND cu.user_id = ?), 0)',
                        [$me->id]
                    );
            }])
            ->where(function ($query) use ($since) {
                $query->where('conversations.updated_at', '>=', $since)
                    ->orWhere('conversation_user.updated_at', '>=', $since);
            })
            ->when($blockedIds !== [], fn ($query) => $query->where(function ($query) use ($blockedIds) {
                $query->where('conversations.type', '!=', 'direct')
                    ->orWhereDoesntHave('participants', fn ($participants) => $participants
                        ->whereIn('users.id', $blockedIds));
            }))
            ->orderByDesc('conversations.id')
            ->get();

        return ConversationResource::collection($conversations)->resolve($request);
    }
}
