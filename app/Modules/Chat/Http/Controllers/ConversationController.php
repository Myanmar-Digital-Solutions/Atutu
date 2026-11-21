<?php

namespace App\Modules\Chat\Http\Controllers;

use App\Modules\Chat\Events\ConversationRead;
use App\Modules\Chat\Events\ConversationRemoved;
use App\Modules\Chat\Events\MessagesDelivered;
use App\Modules\Chat\Events\MessagesRead;
use App\Modules\Chat\Http\Requests\StoreConversationRequest;
use App\Modules\Chat\Http\Resources\ConversationResource;
use App\Modules\Chat\Models\Conversation;
use App\Modules\Chat\Services\SystemMessageService;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Concerns\BroadcastsSafely;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Users\Models\User;
use App\Modules\Users\Services\UserPrivacyService;
use App\Modules\Wallet\Services\RedPacketService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class ConversationController extends Controller
{
    use BroadcastsSafely;

    public function index(Request $request, UserPrivacyService $privacy): AnonymousResourceCollection
    {
        $user = $request->user();
        $blockedIds = $privacy->blockedUserIds($user);

        $conversations = $user->conversations()
            ->with([
                'participants',
                'lastMessage.sender',
                'pinnedMessage.sender',
            ])
            ->withCount(['messages as unread_count' => function ($query) use ($user) {
                $query->where('messages.user_id', '!=', $user->id)
                    ->where('messages.type', '!=', 'system')
                    ->whereRaw(
                        'messages.id > COALESCE((SELECT cu.last_read_message_id FROM conversation_user cu WHERE cu.conversation_id = messages.conversation_id AND cu.user_id = ?), 0)',
                        [$user->id]
                    );
            }])
            ->when($blockedIds !== [], fn ($query) => $query->where(function ($query) use ($blockedIds) {
                $query->where('conversations.type', '!=', 'direct')
                    ->orWhereDoesntHave('participants', fn ($participants) => $participants
                        ->whereIn('users.id', $blockedIds));
            }))
            ->orderByRaw('conversation_user.pinned_at IS NULL')
            ->orderByDesc('conversation_user.pinned_at')
            ->orderByRaw('COALESCE(conversations.last_message_id, 0) DESC')
            ->orderByDesc('conversations.id')
            ->get();

        return ConversationResource::collection($conversations);
    }

    public function show(Request $request, Conversation $conversation): JsonResponse
    {
        Gate::authorize('view', $conversation);

        $conversation->load([
            'participants',
            'lastMessage.sender',
            'pinnedMessage.sender',
        ]);
        $conversation->setAttribute(
            'unread_count',
            $this->unreadCount($conversation, $request->user()),
        );

        return response()->json(
            (new ConversationResource($conversation))->resolve($request),
        );
    }

    public function destroy(
        Request $request,
        Conversation $conversation,
        AuditLogger $audit,
        RedPacketService $redPackets,
    ): Response {
        Gate::authorize('view', $conversation);

        if ($conversation->isGroup()) {
            abort(422, 'Leave a group through its participants endpoint.');
        }

        $me = $request->user();

        DB::transaction(function () use ($conversation, $me, $redPackets): void {
            $conversation->participants()->detach($me->id);

            if ($conversation->participants()->count() === 0) {
                $redPackets->settleForConversation($conversation);
                $conversation->delete();
            }
        });

        $this->broadcastSafely(new ConversationRemoved($me->id, $conversation->id));
        $audit->log('conversation.deleted', $me, $conversation);

        return response()->noContent();
    }

    public function store(
        StoreConversationRequest $request,
        UserPrivacyService $privacy,
        AuditLogger $audit,
        SystemMessageService $systemMessages,
    ): JsonResponse {
        $me = $request->user();

        if ($request->input('type') === 'group') {
            return $this->storeGroup($request, $me, $audit, $systemMessages);
        }

        $peer = User::findOrFail($request->integer('user_id'));

        if ($peer->isDeactivated()) {
            return response()->json(['message' => 'This account is not available.'], 403);
        }

        $directKey = Conversation::directKeyFor($me->id, $peer->id);
        $existing = Conversation::query()->where('direct_key', $directKey)->first();

        if (! $privacy->canStartConversation($me, $peer, $existing !== null)) {
            return response()->json(
                ['message' => 'You cannot start a conversation with this person.'],
                403,
            );
        }

        if ($existing !== null) {
            $conversation = $existing;

            if (! $conversation->participants()->whereKey($me->id)->exists()) {
                $conversation->participants()->attach($me->id);
            }
        } else {
            try {
                $conversation = Conversation::create([
                    'direct_key' => $directKey,
                    'type' => 'direct',
                    'created_by' => $me->id,
                ]);
            } catch (UniqueConstraintViolationException) {
                // Two devices can race to create the same direct thread.
                $conversation = Conversation::query()
                    ->where('direct_key', $directKey)
                    ->firstOrFail();
            }

            if ($conversation->wasRecentlyCreated) {
                $conversation->participants()->attach([$me->id, $peer->id]);
                $audit->log('conversation.created', $me, $conversation, [
                    'peer_id' => $peer->id,
                ]);
            }
        }

        $conversation->load(['participants', 'lastMessage.sender', 'pinnedMessage.sender']);
        $conversation->setAttribute('unread_count', $this->unreadCount($conversation, $me));

        return response()->json(
            (new ConversationResource($conversation))->resolve($request),
            $conversation->wasRecentlyCreated ? 201 : 200,
        );
    }

    public function read(Request $request, Conversation $conversation): JsonResponse
    {
        Gate::authorize('view', $conversation);

        $me = $request->user();
        $latestMessageId = (int) $conversation->messages()->max('id');
        $pivot = $conversation->participants()
            ->whereKey($me->id)
            ->first()
            ?->pivot;
        $current = (int) ($pivot?->last_read_message_id ?? 0);
        $currentDelivered = (int) ($pivot?->last_delivered_message_id ?? 0);
        $markedRead = $latestMessageId > $current;

        if ($markedRead || $latestMessageId > $currentDelivered) {
            $conversation->participants()->updateExistingPivot(
                $me->id,
                [
                    'last_read_message_id' => max($latestMessageId, $current),
                    'last_delivered_message_id' => max($latestMessageId, $currentDelivered),
                ],
            );

            if ($markedRead) {
                $this->broadcastSafely(new ConversationRead(
                    $me->id,
                    $conversation->id,
                    max($latestMessageId, $current),
                    now()->toIso8601String(),
                ));
            }

            if ($markedRead && $me->read_receipts) {
                $this->broadcastSafely(new MessagesRead(
                    $conversation->id,
                    $me->id,
                    $latestMessageId,
                    now()->toIso8601String(),
                ));
            }
        }

        return response()->json([
            'last_read_message_id' => max($latestMessageId, $current),
            'unread_count' => 0,
        ]);
    }

    public function delivered(Request $request, Conversation $conversation): JsonResponse
    {
        Gate::authorize('view', $conversation);

        $validated = $request->validate([
            'message_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $me = $request->user();
        $target = (int) $conversation->messages()->max('id');

        if (isset($validated['message_id'])) {
            $requested = (int) $validated['message_id'];

            if (! $conversation->messages()->whereKey($requested)->exists()) {
                throw ValidationException::withMessages([
                    'message_id' => ['That message does not belong to this conversation.'],
                ]);
            }

            $target = $requested;
        }

        $current = (int) ($conversation->participants()
            ->whereKey($me->id)
            ->first()
            ?->pivot
            ?->last_delivered_message_id ?? 0);

        if ($target > $current) {
            $conversation->participants()->updateExistingPivot(
                $me->id,
                ['last_delivered_message_id' => $target],
            );

            if ($me->read_receipts) {
                $this->broadcastSafely(new MessagesDelivered(
                    $conversation->id,
                    $me->id,
                    $target,
                    now()->toIso8601String(),
                ));
            }
        }

        return response()->json([
            'last_delivered_message_id' => max($target, $current),
        ]);
    }

    private function storeGroup(
        StoreConversationRequest $request,
        User $me,
        AuditLogger $audit,
        SystemMessageService $systemMessages,
    ): JsonResponse {
        $memberIds = collect($request->input('user_ids', []))
            ->map(fn ($id) => (int) $id)
            ->reject(fn (int $id) => $id === $me->id)
            ->unique()
            ->values();

        if ($memberIds->isEmpty()) {
            throw ValidationException::withMessages([
                'user_ids' => ['Choose at least one other member for the group.'],
            ]);
        }

        $available = User::query()
            ->whereKey($memberIds->all())
            ->whereNull('deactivated_at')
            ->pluck('id');

        if ($available->count() !== $memberIds->count()) {
            throw ValidationException::withMessages([
                'user_ids' => ['One or more selected members are not available.'],
            ]);
        }

        $title = trim((string) $request->input('title'));
        $description = trim((string) $request->input('description', ''));

        $conversation = DB::transaction(function () use ($me, $memberIds, $title, $description) {
            $conversation = Conversation::create([
                'type' => 'group',
                'title' => $title,
                'description' => $description === '' ? null : $description,
                'created_by' => $me->id,
            ]);

            $conversation->participants()->attach($me->id, [
                'role' => Conversation::ROLE_OWNER,
            ]);
            $conversation->participants()->attach($memberIds->all(), [
                'role' => Conversation::ROLE_MEMBER,
            ]);

            return $conversation;
        });

        $systemMessages->write(
            $conversation,
            $me,
            $me->displayName().' created the group "'.$title.'"',
        );

        $audit->log('conversation.group_created', $me, $conversation, [
            'member_count' => $memberIds->count() + 1,
        ]);

        $conversation->load(['participants', 'lastMessage.sender', 'pinnedMessage.sender']);
        $conversation->setAttribute('unread_count', 0);

        return response()->json(
            (new ConversationResource($conversation))->resolve($request),
            201,
        );
    }

    private function unreadCount(Conversation $conversation, User $user): int
    {
        $lastReadMessageId = (int) ($conversation->participants()
            ->whereKey($user->id)
            ->first()
            ?->pivot
            ?->last_read_message_id ?? 0);

        return $conversation->messages()
            ->where('user_id', '!=', $user->id)
            ->where('type', '!=', 'system')
            ->where('id', '>', $lastReadMessageId)
            ->count();
    }
}
