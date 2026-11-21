<?php

namespace App\Modules\Chat\Http\Controllers;

use App\Modules\Chat\Events\ConversationPinned;
use App\Modules\Chat\Events\MessageDeleted;
use App\Modules\Chat\Events\MessageEdited;
use App\Modules\Chat\Events\MessageReactionUpdated;
use App\Modules\Chat\Events\MessageSent;
use App\Modules\Chat\Events\TypingUpdated;
use App\Modules\Chat\Http\Requests\StoreMessageRequest;
use App\Modules\Chat\Http\Resources\MessageResource;
use App\Modules\Chat\Models\Conversation;
use App\Modules\Chat\Models\LocationShare;
use App\Modules\Chat\Models\Message;
use App\Modules\Chat\Services\LocationShareService;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Concerns\BroadcastsSafely;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Shared\Uploads\ScansMedia;
use App\Modules\Shared\Uploads\UploadRules;
use App\Modules\Users\Models\User;
use App\Modules\Users\Services\UserPrivacyService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class MessageController extends Controller
{
    use BroadcastsSafely;
    use ScansMedia;

    public function index(Request $request, Conversation $conversation): JsonResponse
    {
        Gate::authorize('view', $conversation);

        $validated = $request->validate([
            'before_id' => ['nullable', 'integer', 'min:1'],
            'after_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        if (isset($validated['before_id']) && isset($validated['after_id'])) {
            throw ValidationException::withMessages([
                'after_id' => ['Use either after_id or before_id, not both.'],
            ]);
        }

        $limit = (int) ($validated['limit'] ?? 50);

        $query = $conversation->messages()
            ->with(['sender', 'reactions', 'replyTo.sender', 'reference']);

        if (isset($validated['after_id'])) {
            $query->where('id', '>', $validated['after_id'])->oldest('id');
        } else {
            $query->latest('id');

            if (isset($validated['before_id'])) {
                $query->where('id', '<', $validated['before_id']);
            }
        }

        $messages = $query->limit($limit + 1)->get();
        $hasMore = $messages->count() > $limit;
        $page = $messages->take($limit);

        if (! isset($validated['after_id'])) {
            $page = $page->reverse();
        }

        $page = $page->values();
        $latestId = (int) ($page->max('id') ?? 0);
        $this->markDelivered($conversation, $request->user(), $latestId);

        $payload = [
            'data' => $page
                ->map(fn (Message $message) => (new MessageResource($message))->resolve())
                ->all(),
            'has_more' => $hasMore,
        ];

        if (isset($validated['after_id'])) {
            $payload['next_after_id'] = $latestId > 0
                ? $latestId
                : (int) $validated['after_id'];
        }

        return response()->json($payload);
    }

    private function markDelivered(Conversation $conversation, User $user, int $messageId): void
    {
        if ($messageId < 1) {
            return;
        }

        $current = (int) ($conversation->participants()
            ->whereKey($user->id)
            ->first()
            ?->pivot
            ?->last_delivered_message_id ?? 0);

        if ($messageId > $current) {
            $conversation->participants()->updateExistingPivot(
                $user->id,
                ['last_delivered_message_id' => $messageId],
            );
        }
    }

    public function search(Request $request, Conversation $conversation): JsonResponse
    {
        Gate::authorize('view', $conversation);

        $validated = $request->validate([
            'q' => ['required', 'string', 'min:1', 'max:100'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $term = '%'.addcslashes(trim($validated['q']), '%_\\').'%';
        $limit = (int) ($validated['limit'] ?? 30);

        $messages = $conversation->messages()
            ->with(['sender', 'reactions', 'replyTo.sender', 'reference'])
            ->where('type', '!=', 'system')
            ->where('body', 'like', $term)
            ->latest('id')
            ->limit($limit)
            ->get();

        return response()->json([
            'data' => $messages
                ->map(fn (Message $message) => (new MessageResource($message))->resolve($request))
                ->all(),
        ]);
    }

    public function searchAll(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['required', 'string', 'min:1', 'max:100'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $term = '%'.addcslashes(trim($validated['q']), '%_\\').'%';
        $limit = (int) ($validated['limit'] ?? 30);
        $me = $request->user();

        $ids = Message::query()
            ->join('conversation_user', 'conversation_user.conversation_id', '=', 'messages.conversation_id')
            ->where('conversation_user.user_id', $me->id)
            ->where('messages.type', '!=', 'system')
            ->where('messages.body', 'like', $term)
            ->orderByDesc('messages.id')
            ->limit($limit)
            ->pluck('messages.id');

        $messages = Message::query()
            ->with(['sender', 'reactions', 'replyTo.sender', 'reference'])
            ->whereKey($ids)
            ->latest('id')
            ->get();

        return response()->json([
            'data' => $messages
                ->map(fn (Message $message) => (new MessageResource($message))->resolve($request))
                ->all(),
            'limit' => $limit,
        ]);
    }

    public function media(Request $request, Conversation $conversation): JsonResponse
    {
        Gate::authorize('view', $conversation);

        $validated = $request->validate([
            'type' => ['nullable', 'string', 'in:media,image,video,audio,voice,file'],
            'before_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $type = $validated['type'] ?? 'media';
        $limit = (int) ($validated['limit'] ?? 60);

        $query = $conversation->messages()
            ->with(['sender', 'reactions', 'replyTo.sender', 'reference'])
            ->whereNotNull('attachment_path')
            ->latest('id');

        match ($type) {
            'media' => $query->whereIn('type', ['image', 'video']),
            'audio' => $query->whereIn('type', ['audio', 'voice']),
            default => $query->where('type', $type),
        };

        if (isset($validated['before_id'])) {
            $query->where('id', '<', $validated['before_id']);
        }

        $messages = $query->limit($limit + 1)->get();
        $hasMore = $messages->count() > $limit;
        $page = $messages->take($limit)->values();

        return response()->json([
            'data' => $page
                ->map(fn (Message $message) => (new MessageResource($message))->resolve($request))
                ->all(),
            'has_more' => $hasMore,
        ]);
    }

    public function mediaSummary(Request $request, Conversation $conversation): JsonResponse
    {
        Gate::authorize('view', $conversation);

        $counts = $conversation->messages()
            ->where('type', '!=', 'system')
            ->selectRaw('type, count(*) as aggregate')
            ->groupBy('type')
            ->pluck('aggregate', 'type');

        $links = $conversation->messages()
            ->where('type', 'text')
            ->where('body', 'like', '%http%')
            ->count();

        $images = (int) ($counts['image'] ?? 0);
        $videos = (int) ($counts['video'] ?? 0);
        $audio = (int) (($counts['audio'] ?? 0) + ($counts['voice'] ?? 0));
        $files = (int) ($counts['file'] ?? 0);

        return response()->json([
            'images' => $images,
            'videos' => $videos,
            'audio' => $audio,
            'files' => $files,
            'links' => $links,
            'media' => $images + $videos,
            'total' => $images + $videos + $audio + $files,
        ]);
    }

    public function store(
        StoreMessageRequest $request,
        Conversation $conversation,
        UserPrivacyService $privacy,
        AuditLogger $audit,
    ): JsonResponse {
        Gate::authorize('send', $conversation);

        $me = $request->user();
        $clientId = $request->input('client_id');
        $body = $request->string('body')->trim()->toString();
        $replyToId = $request->filled('reply_to_id')
            ? $request->integer('reply_to_id')
            : null;

        if ($body === '') {
            throw ValidationException::withMessages(['body' => ['The body field is required.']]);
        }

        if ($replyToId !== null && ! $conversation->messages()->whereKey($replyToId)->exists()) {
            throw ValidationException::withMessages([
                'reply_to_id' => ['The message being replied to is not part of this conversation.'],
            ]);
        }

        $this->assertPeerNotBlocked($conversation, $me, $privacy);

        if ($clientId !== null) {
            $existing = $this->messageForClientId($conversation, $me->id, $clientId);

            if ($existing !== null) {
                return $this->messageResponse($existing, 200);
            }
        }

        try {
            $message = DB::transaction(function () use ($conversation, $me, $body, $clientId, $replyToId) {
                $message = $conversation->messages()->create([
                    'user_id' => $me->id,
                    'reply_to_id' => $replyToId,
                    'body' => $body,
                    'type' => 'text',
                    'client_id' => $clientId,
                ]);

                $conversation->forceFill([
                    'last_message_id' => $message->id,
                    'last_message_at' => $message->created_at,
                ])->save();

                $conversation->participants()->updateExistingPivot(
                    $me->id,
                    [
                        'last_read_message_id' => $message->id,
                        'draft' => null,
                        'draft_updated_at' => null,
                    ],
                );

                return $message;
            });
        } catch (UniqueConstraintViolationException $exception) {
            // A retried request lost the race: return the message already stored.
            $existing = $clientId === null
                ? null
                : $this->messageForClientId($conversation, $me->id, $clientId);

            if ($existing === null) {
                throw $exception;
            }

            return $this->messageResponse($existing, 200);
        }

        $message->load(['sender', 'reactions', 'replyTo.sender']);
        $this->broadcastSafely(new MessageSent($message));

        $audit->log('message.sent', $me, $message, [
            'conversation_id' => $conversation->id,
        ]);

        return $this->messageResponse($message, 201);
    }

    public function storeMedia(
        Request $request,
        Conversation $conversation,
        UserPrivacyService $privacy,
        AuditLogger $audit,
    ): JsonResponse {
        Gate::authorize('send', $conversation);

        $maxLength = max(100, (int) config('atutu.conversations.message_max_length', 4096));

        $rules = [
            'file' => ['required', 'file', 'max:'.max(1, (int) config('atutu.conversations.media_max_kb', 25600))],
            'type' => ['required', 'string', 'in:image,video,audio,voice,file'],
            'caption' => ['nullable', 'string', 'max:'.$maxLength],
            'client_id' => ['nullable', 'string', 'max:64'],
            'reply_to_id' => ['nullable', 'integer', 'min:1'],
            'duration' => ['nullable', 'integer', 'min:0', 'max:3600000'],
            'width' => ['nullable', 'integer', 'min:1', 'max:20000'],
            'height' => ['nullable', 'integer', 'min:1', 'max:20000'],
        ];

        $rules['file'][] = 'mimetypes:'.implode(',', UploadRules::forChatType((string) $request->input('type')));

        $validated = $request->validate($rules);

        $me = $request->user();
        $clientId = $validated['client_id'] ?? null;
        $replyToId = $validated['reply_to_id'] ?? null;

        $this->assertReplyInConversation($conversation, $replyToId);
        $this->assertPeerNotBlocked($conversation, $me, $privacy);

        if ($clientId !== null) {
            $existing = $this->messageForClientId($conversation, $me->id, $clientId);

            if ($existing !== null) {
                return $this->messageResponse($existing, 200);
            }
        }

        $file = $validated['file'];
        $path = $file->store(
            'chat/'.$conversation->id,
            (string) config('atutu.conversations.media_disk', 'local'),
        );

        $this->queueMediaScan((string) config('atutu.conversations.media_disk', 'local'), $path);

        $caption = trim((string) ($validated['caption'] ?? ''));
        $attachmentMime = $this->attachmentMime($validated['type'], $file);

        $message = DB::transaction(function () use ($conversation, $me, $validated, $clientId, $replyToId, $path, $file, $caption, $attachmentMime) {
            $message = $conversation->messages()->create([
                'user_id' => $me->id,
                'reply_to_id' => $replyToId,
                'body' => $caption,
                'type' => $validated['type'],
                'client_id' => $clientId,
                'attachment_path' => $path,
                'attachment_name' => $file->getClientOriginalName(),
                'attachment_mime' => $attachmentMime,
                'attachment_size' => $file->getSize(),
                'attachment_duration' => $validated['duration'] ?? null,
                'attachment_width' => $validated['width'] ?? null,
                'attachment_height' => $validated['height'] ?? null,
            ]);

            $conversation->forceFill([
                'last_message_id' => $message->id,
                'last_message_at' => $message->created_at,
            ])->save();

            $conversation->participants()->updateExistingPivot(
                $me->id,
                [
                    'last_read_message_id' => $message->id,
                    'draft' => null,
                    'draft_updated_at' => null,
                ],
            );

            return $message;
        });

        $message->load(['sender', 'reactions', 'replyTo.sender']);
        $this->broadcastSafely(new MessageSent($message));

        $audit->log('message.media_sent', $me, $message, [
            'conversation_id' => $conversation->id,
            'type' => $message->type,
        ]);

        return $this->messageResponse($message, 201);
    }

    public function edit(
        Request $request,
        Conversation $conversation,
        Message $message,
        AuditLogger $audit,
    ): JsonResponse {
        Gate::authorize('view', $conversation);
        $this->assertMessageInConversation($conversation, $message);

        $me = $request->user();

        if ($message->user_id !== $me->id) {
            abort(403, 'You can only edit your own messages.');
        }

        if ($message->isSystem()) {
            abort(422, 'System messages cannot be edited.');
        }

        if ($message->type === 'location') {
            abort(422, 'Location messages cannot be edited.');
        }

        $maxLength = max(100, (int) config('atutu.conversations.message_max_length', 4096));

        $validated = $request->validate([
            'body' => ['required', 'string', 'max:'.$maxLength],
        ]);

        $body = trim($validated['body']);

        if ($body === '') {
            throw ValidationException::withMessages(['body' => ['The body field is required.']]);
        }

        $message->forceFill([
            'body' => $body,
            'edited_at' => now(),
        ])->save();

        $message->load(['sender', 'reactions', 'replyTo.sender']);
        $this->broadcastSafely(new MessageEdited($message));

        $audit->log('message.edited', $me, $message, [
            'conversation_id' => $conversation->id,
        ]);

        return $this->messageResponse($message, 200);
    }

    public function typing(Request $request, Conversation $conversation): Response
    {
        Gate::authorize('send', $conversation);

        $this->broadcastSafely(new TypingUpdated(
            $conversation->id,
            $request->user(),
            now()->addSeconds(6)->toIso8601String(),
        ));

        return response()->noContent();
    }

    public function react(
        Request $request,
        Conversation $conversation,
        Message $message,
    ): JsonResponse {
        Gate::authorize('view', $conversation);
        $this->assertMessageInConversation($conversation, $message);

        $validated = $request->validate([
            'emoji' => ['required', 'string', 'min:1', 'max:16'],
        ]);

        $me = $request->user();
        $emoji = $validated['emoji'];
        $existing = $message->reactions()->where('user_id', $me->id)->first();

        if ($existing !== null && $existing->emoji === $emoji) {
            $existing->delete();
        } elseif ($existing !== null) {
            $existing->update(['emoji' => $emoji]);
        } else {
            $message->reactions()->create([
                'user_id' => $me->id,
                'emoji' => $emoji,
            ]);
        }

        $message->load(['sender', 'reactions', 'replyTo.sender']);

        $this->broadcastSafely(new MessageReactionUpdated($message));

        return $this->messageResponse($message, 200);
    }

    public function unreact(
        Request $request,
        Conversation $conversation,
        Message $message,
    ): Response {
        Gate::authorize('view', $conversation);
        $this->assertMessageInConversation($conversation, $message);

        $message->reactions()->where('user_id', $request->user()->id)->delete();
        $message->load(['sender', 'reactions', 'replyTo.sender']);

        $this->broadcastSafely(new MessageReactionUpdated($message));

        return response()->noContent();
    }

    public function destroy(
        Request $request,
        Conversation $conversation,
        Message $message,
        AuditLogger $audit,
        LocationShareService $locations,
    ): Response {
        Gate::authorize('view', $conversation);
        $this->assertMessageInConversation($conversation, $message);

        $me = $request->user();

        if ($message->user_id !== $me->id) {
            abort(403, 'You can only delete your own messages.');
        }

        $locationShare = $message->type === 'location' ? $message->reference : null;

        if ($locationShare instanceof LocationShare) {
            $locations->stop($me, $locationShare);
        }

        $wasPinned = $conversation->pinned_message_id === $message->id;

        if ($message->attachment_path !== null) {
            $mediaDisk = (string) config('atutu.conversations.media_disk', 'local');
            Storage::disk($mediaDisk)->delete($message->attachment_path);

            if ($mediaDisk !== 'public') {
                Storage::disk('public')->delete($message->attachment_path);
            }
        }

        $message->delete();

        if ($wasPinned) {
            $this->setPinnedMessage($conversation, null);
            $this->broadcastSafely(new ConversationPinned($conversation->id, null, null));
        }

        $this->broadcastSafely(new MessageDeleted($conversation->id, $message->id));

        $audit->log('message.deleted', $me, $message, [
            'conversation_id' => $conversation->id,
        ]);

        return response()->noContent();
    }

    public function pin(Request $request, Conversation $conversation): JsonResponse
    {
        Gate::authorize('view', $conversation);

        $validated = $request->validate([
            'message_id' => ['required', 'integer', 'min:1'],
        ]);

        $message = $conversation->messages()
            ->whereKey($validated['message_id'])
            ->first();

        if ($message === null) {
            abort(404);
        }

        $this->setPinnedMessage($conversation, $message->id);

        $message->load(['sender', 'reactions', 'replyTo.sender']);
        $pinnedAt = optional($conversation->pinned_at)->toIso8601String();

        $this->broadcastSafely(new ConversationPinned(
            $conversation->id,
            (new MessageResource($message))->resolve(),
            $pinnedAt,
        ));

        return response()->json([
            'conversation_id' => $conversation->id,
            'pinned_message' => (new MessageResource($message))->resolve($request),
            'pinned_at' => $pinnedAt,
        ]);
    }

    public function unpin(Conversation $conversation): JsonResponse
    {
        Gate::authorize('view', $conversation);

        $this->setPinnedMessage($conversation, null);
        $this->broadcastSafely(new ConversationPinned($conversation->id, null, null));

        return response()->json([
            'conversation_id' => $conversation->id,
            'pinned_message' => null,
            'pinned_at' => null,
        ]);
    }

    public function forward(
        Request $request,
        Conversation $conversation,
        Message $message,
        UserPrivacyService $privacy,
        AuditLogger $audit,
    ): JsonResponse {
        Gate::authorize('view', $conversation);
        $this->assertMessageInConversation($conversation, $message);

        $validated = $request->validate([
            'conversation_ids' => ['required', 'array', 'min:1', 'max:10'],
            'conversation_ids.*' => ['integer', 'distinct', 'exists:conversations,id'],
        ]);

        $me = $request->user();

        if (in_array($message->type, ['transfer', 'red_packet', 'hire_offer', 'location'], true)) {
            throw ValidationException::withMessages([
                'message' => ['Money, offer and location messages cannot be forwarded.'],
            ]);
        }

        $targets = Conversation::query()
            ->whereKey($validated['conversation_ids'])
            ->get();

        foreach ($targets as $target) {
            Gate::authorize('send', $target);
            $this->assertPeerNotBlocked($target, $me, $privacy);
        }

        $created = [];

        foreach ($targets as $target) {
            $copy = DB::transaction(function () use ($target, $me, $message) {
                $copy = $target->messages()->create([
                    'user_id' => $me->id,
                    'body' => $message->body,
                    'type' => $message->type,
                    'attachment_path' => $message->attachment_path,
                    'attachment_name' => $message->attachment_name,
                    'attachment_mime' => $message->attachment_mime,
                    'attachment_size' => $message->attachment_size,
                    'attachment_duration' => $message->attachment_duration,
                    'attachment_width' => $message->attachment_width,
                    'attachment_height' => $message->attachment_height,
                ]);

                $target->forceFill([
                    'last_message_id' => $copy->id,
                    'last_message_at' => $copy->created_at,
                ])->save();

                $target->participants()->updateExistingPivot(
                    $me->id,
                    ['last_read_message_id' => $copy->id],
                );

                return $copy;
            });

            $copy->load(['sender', 'reactions', 'replyTo.sender']);
            $created[] = $copy;

            $this->broadcastSafely(new MessageSent($copy));

            $audit->log('message.forwarded', $me, $copy, [
                'source_message_id' => $message->id,
                'source_conversation_id' => $conversation->id,
            ]);
        }

        return response()->json([
            'data' => array_map(
                fn (Message $copy) => (new MessageResource($copy))->resolve($request),
                $created,
            ),
        ], 201);
    }

    private function assertMessageInConversation(Conversation $conversation, Message $message): void
    {
        if ($message->conversation_id !== $conversation->id) {
            abort(404);
        }
    }

    private function attachmentMime(string $type, UploadedFile $file): string
    {
        $detected = $file->getMimeType();
        $mime = $file->getClientMimeType() ?: $detected;

        if (! in_array($type, ['audio', 'voice'], true) || str_starts_with($mime, 'audio/')) {
            return $mime;
        }

        return str_starts_with((string) $detected, 'audio/') ? $detected : 'audio/mp4';
    }

    private function assertReplyInConversation(Conversation $conversation, ?int $replyToId): void
    {
        if ($replyToId !== null && ! $conversation->messages()->whereKey($replyToId)->exists()) {
            throw ValidationException::withMessages([
                'reply_to_id' => ['The message being replied to is not part of this conversation.'],
            ]);
        }
    }

    private function setPinnedMessage(Conversation $conversation, ?int $messageId): void
    {
        $conversation->forceFill([
            'pinned_message_id' => $messageId,
            'pinned_at' => $messageId === null ? null : now(),
        ])->save();
    }

    private function assertPeerNotBlocked(
        Conversation $conversation,
        User $me,
        UserPrivacyService $privacy,
    ): void {
        if ($conversation->type !== 'direct') {
            return;
        }

        $peers = User::query()
            ->whereIn('id', $conversation->participants()->pluck('users.id'))
            ->whereKeyNot($me->id)
            ->get();

        foreach ($peers as $peer) {
            if ($privacy->blockedBetween($me, $peer)) {
                abort(403, 'You cannot message this person.');
            }
        }
    }

    private function messageForClientId(Conversation $conversation, int $userId, string $clientId): ?Message
    {
        return $conversation->messages()
            ->with(['sender', 'reactions', 'replyTo.sender', 'reference'])
            ->where('user_id', $userId)
            ->where('client_id', $clientId)
            ->first();
    }

    private function messageResponse(Message $message, int $status): JsonResponse
    {
        $message->loadMissing(['sender', 'reactions', 'replyTo.sender']);

        return response()->json(
            (new MessageResource($message))->resolve(),
            $status,
        );
    }
}
