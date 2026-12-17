<?php

namespace App\Modules\Moments\Http\Controllers;

use App\Modules\Moments\Events\MomentCreated;
use App\Modules\Moments\Events\MomentDeleted;
use App\Modules\Moments\Events\MomentUpdated;
use App\Modules\Moments\Http\Requests\StoreMomentRequest;
use App\Modules\Moments\Http\Requests\UpdateMomentRequest;
use App\Modules\Moments\Http\Resources\MomentResource;
use App\Modules\Moments\Models\Moment;
use App\Modules\Moments\Models\MomentComment;
use App\Modules\Moments\Models\MomentMedia as MomentMediaModel;
use App\Modules\Moments\Services\MomentFriendship;
use App\Modules\Moments\Services\MomentVisibility;
use App\Modules\Moments\Support\MomentMedia;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Concerns\BroadcastsSafely;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Users\Http\Resources\UserResource;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class MomentController extends Controller
{
    use BroadcastsSafely;

    public function feed(
        Request $request,
        MomentVisibility $visibility,
    ): JsonResponse {
        $validated = $request->validate([
            'before_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
            'booking_event_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $limit = (int) ($validated['limit'] ?? config('atutu.moments.feed_limit', 20));

        $query = $visibility->visibleQuery($request->user())
            ->with($this->feedRelations())
            ->latest('id');

        if (isset($validated['booking_event_id'])) {
            $query->where('booking_event_id', (int) $validated['booking_event_id']);
        }

        if (isset($validated['before_id'])) {
            $query->where('id', '<', $validated['before_id']);
        }

        $moments = $query->limit($limit + 1)->get();
        $hasMore = $moments->count() > $limit;
        $page = $moments->take($limit);
        $this->attachCommentPreviews($page);
        $this->attachVisibleCommentTotals($page, $request->user(), $visibility);

        return response()->json([
            'data' => $page
                ->map(function (Moment $moment) use ($request, $visibility): array {
                    $visibility->filterInteractions($moment, $request->user());

                    return (new MomentResource($moment))->resolve($request);
                })
                ->values()
                ->all(),
            'has_more' => $hasMore,
        ]);
    }

    public function store(
        StoreMomentRequest $request,
        AuditLogger $audit,
        MomentMedia $storage,
        NotificationService $notifications,
    ): JsonResponse {
        $data = $request->validated();
        $user = $request->user();
        $files = $request->file('media') ?? [];
        $files = is_array($files) ? array_values($files) : [$files];
        $audience = array_values(array_unique(array_map('intval', $data['audience_user_ids'] ?? [])));
        $reminders = array_values(array_unique(array_map('intval', $data['remind_user_ids'] ?? [])));
        $mentions = array_values(array_unique(array_map('intval', $data['mention_user_ids'] ?? [])));
        $storedPaths = [];

        try {
            $moment = DB::transaction(function () use ($data, $files, $user, $audience, $reminders, $mentions, $storage, &$storedPaths): Moment {
                $moment = Moment::query()->create([
                    'user_id' => $user->id,
                    'booking_event_id' => isset($data['booking_event_id']) ? (int) $data['booking_event_id'] : null,
                    'body' => $data['body'] ?? null,
                    'visibility' => $data['visibility'] ?? Moment::VISIBILITY_PUBLIC,
                    'location_name' => $data['location_name'] ?? null,
                    'location_lat' => $data['location_lat'] ?? null,
                    'location_lng' => $data['location_lng'] ?? null,
                ]);

                $storedPaths = $this->attachMedia(
                    $moment,
                    $files,
                    $data['media_width'] ?? [],
                    $data['media_height'] ?? [],
                    0,
                    $storage,
                );

                if ($audience !== []) {
                    $moment->audience()->sync($audience);
                }

                if ($reminders !== []) {
                    $moment->reminders()->sync($reminders);
                }

                if ($mentions !== []) {
                    $moment->mentions()->sync($mentions);
                }

                return $moment;
            });
        } catch (\Throwable $exception) {
            foreach ($storedPaths as $path) {
                $storage->delete($path);
            }

            throw $exception;
        }

        foreach ($reminders as $reminderId) {
            if (in_array($reminderId, $mentions, true)) {
                continue;
            }

            $notifications->notify(
                $reminderId,
                'moment.mention',
                $user->displayName().' mentioned you in a moment',
                $moment->body === null ? null : mb_substr($moment->body, 0, 140),
                ['moment_id' => $moment->id, 'user_id' => $user->id],
            );
        }

        foreach ($mentions as $mentionId) {
            $notifications->notify(
                $mentionId,
                'moment.mention',
                $user->displayName().' mentioned you in a moment',
                $moment->body === null ? null : mb_substr($moment->body, 0, 140),
                ['moment_id' => $moment->id, 'user_id' => $user->id, 'mention' => true],
            );
        }

        $audit->log('moment.created', $user, $moment, [
            'visibility' => $moment->visibility,
            'media_count' => count($files),
            'audience_count' => count($audience),
            'reminder_count' => count($reminders),
            'mention_count' => count($mentions),
        ]);

        $this->broadcastSafely(new MomentCreated($moment));

        return response()->json(
            (new MomentResource($this->loadForResponse($moment, true)))->resolve($request),
            201,
        );
    }

    public function show(
        Request $request,
        Moment $moment,
        MomentVisibility $visibility,
    ): JsonResponse {
        if (! $visibility->canView($moment, $request->user())) {
            abort(404);
        }

        $isOwner = $request->user()->id === $moment->user_id;
        $this->loadForResponse($moment, $isOwner);
        $visibility->filterInteractions($moment, $request->user());

        return response()->json((new MomentResource($moment))->resolve($request));
    }

    public function destroy(
        Request $request,
        Moment $moment,
        AuditLogger $audit,
        MomentMedia $storage,
    ): Response {
        if ($moment->user_id !== $request->user()->id) {
            abort(404);
        }

        $paths = $moment->media()->pluck('path')->all();

        $moment->delete();

        foreach ($paths as $path) {
            $storage->delete($path);
        }

        $audit->log('moment.deleted', $request->user(), $moment);

        $this->broadcastSafely(new MomentDeleted($moment));

        return response()->noContent();
    }

    public function update(
        UpdateMomentRequest $request,
        Moment $moment,
        AuditLogger $audit,
        MomentMedia $storage,
        NotificationService $notifications,
    ): JsonResponse {
        if ($moment->user_id !== $request->user()->id) {
            abort(404);
        }

        $data = $request->validated();
        $user = $request->user();
        $files = $request->file('media') ?? [];
        $files = is_array($files) ? array_values(array_filter($files)) : [$files];
        $removeIds = array_values(array_unique(array_map('intval', $data['remove_media_ids'] ?? [])));
        $audienceProvided = array_key_exists('audience_user_ids', $data);
        $audience = array_values(array_unique(array_map('intval', $data['audience_user_ids'] ?? [])));
        $remindersProvided = array_key_exists('remind_user_ids', $data);
        $reminders = array_values(array_unique(array_map('intval', $data['remind_user_ids'] ?? [])));
        $mentionsProvided = array_key_exists('mention_user_ids', $data);
        $mentions = array_values(array_unique(array_map('intval', $data['mention_user_ids'] ?? [])));

        $moment->load(['audience', 'reminders', 'mentions', 'media']);
        $beforeReminderIds = $moment->reminders
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
        $beforeMentionIds = $moment->mentions
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
        $removedMedia = $moment->media->whereIn('id', $removeIds);
        $removedPaths = $removedMedia->pluck('path')->filter()->values()->all();
        $storedPaths = [];

        try {
            DB::transaction(function () use (
                $moment,
                $data,
                $files,
                $removeIds,
                $audienceProvided,
                $audience,
                $remindersProvided,
                $reminders,
                $mentionsProvided,
                $mentions,
                $storage,
                &$storedPaths,
            ): void {
                $updates = [];

                foreach (['body', 'visibility', 'location_name', 'location_lat', 'location_lng'] as $field) {
                    if (array_key_exists($field, $data)) {
                        $updates[$field] = $data[$field];
                    }
                }

                if ($updates !== []) {
                    $moment->fill($updates)->save();
                }

                if ($removeIds !== []) {
                    MomentMediaModel::query()
                        ->where('moment_id', $moment->id)
                        ->whereIn('id', $removeIds)
                        ->delete();
                }

                $startPosition = (int) $moment->media()->max('position') + 1;

                $storedPaths = $this->attachMedia(
                    $moment,
                    $files,
                    $data['media_width'] ?? [],
                    $data['media_height'] ?? [],
                    $startPosition,
                    $storage,
                );

                if ($audienceProvided) {
                    $moment->audience()->sync($audience);
                } elseif (in_array($moment->visibility, [Moment::VISIBILITY_PUBLIC, Moment::VISIBILITY_PRIVATE], true)) {
                    $moment->audience()->sync([]);
                }

                if ($remindersProvided) {
                    $moment->reminders()->sync($reminders);
                } elseif ($moment->visibility === Moment::VISIBILITY_PRIVATE) {
                    $moment->reminders()->sync([]);
                }

                if ($mentionsProvided) {
                    $moment->mentions()->sync($mentions);
                } elseif ($moment->visibility === Moment::VISIBILITY_PRIVATE) {
                    $moment->mentions()->sync([]);
                }
            });
        } catch (\Throwable $exception) {
            foreach ($storedPaths as $path) {
                $storage->delete($path);
            }

            throw $exception;
        }

        foreach ($removedPaths as $path) {
            $storage->delete($path);
        }

        $afterReminderIds = $moment->reminders()
            ->pluck('user_id')
            ->map(fn ($id) => (int) $id)
            ->all();
        $afterMentionIds = $moment->mentions()
            ->pluck('user_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        foreach (array_diff($afterReminderIds, $beforeReminderIds, $afterMentionIds) as $reminderId) {
            $notifications->notify(
                (int) $reminderId,
                'moment.mention',
                $user->displayName().' mentioned you in a moment',
                $moment->body === null ? null : mb_substr($moment->body, 0, 140),
                ['moment_id' => $moment->id, 'user_id' => $user->id],
            );
        }

        foreach (array_diff($afterMentionIds, $beforeMentionIds) as $mentionId) {
            $notifications->notify(
                (int) $mentionId,
                'moment.mention',
                $user->displayName().' mentioned you in a moment',
                $moment->body === null ? null : mb_substr($moment->body, 0, 140),
                ['moment_id' => $moment->id, 'user_id' => $user->id, 'mention' => true],
            );
        }

        $audit->log('moment.updated', $user, $moment, [
            'fields' => array_keys($data),
            'media_added' => count($files),
            'media_removed' => count($removeIds),
        ]);

        $this->broadcastSafely(new MomentUpdated($moment, 'edit'));

        return response()->json(
            (new MomentResource($this->loadForResponse($moment->refresh(), true)))->resolve($request),
        );
    }

    /**
     * Stream private moment media to viewers allowed to see the moment.
     * The local disk cannot mint temporary URLs, so the file is served
     * behind sanctum auth + the existing visibility rules.
     */
    public function streamMedia(
        Request $request,
        MomentMediaModel $media,
        MomentVisibility $visibility,
        MomentMedia $storage,
    ): BinaryFileResponse {
        $moment = $media->moment;

        if ($moment === null || ! $visibility->canView($moment, $request->user())) {
            abort(404);
        }

        $response = $storage->response($media->path, $media->mime);

        abort_if($response === null, 404);

        return $response;
    }

    public function destroyMedia(
        Request $request,
        Moment $moment,
        MomentMediaModel $media,
        AuditLogger $audit,
        MomentMedia $storage,
    ): Response {
        if ($moment->user_id !== $request->user()->id || $media->moment_id !== $moment->id) {
            abort(404);
        }

        if (trim((string) $moment->body) === '' && $moment->media()->count() <= 1) {
            throw ValidationException::withMessages([
                'media' => ['Add a caption or another photo before removing the last one.'],
            ]);
        }

        $path = $media->path;
        $media->delete();
        $storage->delete($path);

        $audit->log('moment.media_deleted', $request->user(), $moment, ['media_id' => $media->id]);

        return response()->noContent();
    }

    public function userMoments(
        Request $request,
        User $user,
        MomentVisibility $visibility,
    ): JsonResponse {
        $validated = $request->validate([
            'before_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $viewer = $request->user();
        $limit = (int) ($validated['limit'] ?? 20);

        $query = $viewer->id === $user->id
            ? Moment::query()->where('user_id', $user->id)
            : $visibility->visibleQuery($viewer)->where('user_id', $user->id);

        if (isset($validated['before_id'])) {
            $isPinnedCursor = (clone $query)
                ->whereKey($validated['before_id'])
                ->whereNotNull('pinned_at')
                ->exists();

            $query->whereNull('pinned_at');

            // A visible wall pin may be older than the unpinned posts that follow it.
            if (! $isPinnedCursor) {
                $query->where('id', '<', $validated['before_id']);
            }
        }

        $moments = $query
            ->with($this->feedRelations())
            ->orderByRaw('pinned_at IS NULL')
            ->orderByDesc('pinned_at')
            ->latest('id')
            ->limit($limit + 1)
            ->get();

        $hasMore = $moments->count() > $limit;
        $page = $moments->take($limit);
        $this->attachCommentPreviews($page);
        $this->attachVisibleCommentTotals($page, $request->user(), $visibility);

        return response()->json([
            'data' => $page
                ->map(function (Moment $moment) use ($request, $visibility): array {
                    $visibility->filterInteractions($moment, $request->user());

                    return (new MomentResource($moment))->resolve($request);
                })
                ->values()
                ->all(),
            'has_more' => $hasMore,
        ]);
    }

    public function newCount(Request $request, MomentVisibility $visibility): JsonResponse
    {
        $user = $request->user();

        $query = $visibility->visibleQuery($user)
            ->where('user_id', '!=', $user->id);

        if ($user->moments_seen_at !== null) {
            $query->where('created_at', '>', $user->moments_seen_at);
        }

        return response()->json([
            'count' => $query->count(),
            'seen_at' => optional($user->moments_seen_at)->toIso8601String(),
        ]);
    }

    public function markSeen(Request $request): JsonResponse
    {
        $user = $request->user();
        $user->forceFill(['moments_seen_at' => now()])->save();

        return response()->json([
            'seen_at' => optional($user->moments_seen_at)->toIso8601String(),
        ]);
    }

    public function friends(Request $request, MomentFriendship $friendship): JsonResponse
    {
        $friendIds = $friendship->friendIds($request->user());

        if ($friendIds === []) {
            return response()->json(['data' => []]);
        }

        $friends = User::query()
            ->whereIn('id', $friendIds)
            ->whereNull('deactivated_at')
            ->orderBy('name')
            ->get();

        return response()->json([
            'data' => UserResource::collection($friends)->resolve($request),
        ]);
    }

    public function pin(Request $request, Moment $moment): JsonResponse
    {
        if ($moment->user_id !== $request->user()->id) {
            abort(404);
        }

        Moment::query()
            ->where('user_id', $request->user()->id)
            ->whereNotNull('pinned_at')
            ->whereKeyNot($moment->id)
            ->update(['pinned_at' => null]);

        $moment->forceFill(['pinned_at' => now()])->save();

        return response()->json(['pinned' => true]);
    }

    public function unpin(Request $request, Moment $moment): JsonResponse
    {
        if ($moment->user_id !== $request->user()->id) {
            abort(404);
        }

        $moment->forceFill(['pinned_at' => null])->save();

        return response()->json(['pinned' => false]);
    }

    /**
     * @return array<int, mixed>
     */
    private function feedRelations(): array
    {
        return [
            'author',
            'media',
            'mentions',
            'reactions.user',
        ];
    }

    /**
     * Feed payloads carry only the latest comments; the detail endpoint loads them all.
     */
    private function attachCommentPreviews(Collection $moments): void
    {
        if ($moments->isEmpty()) {
            return;
        }

        $limit = max(1, (int) config('atutu.moments.feed_comments', 3));

        $latestIds = MomentComment::query()
            ->whereIn('moment_id', $moments->pluck('id')->all())
            ->orderByDesc('id')
            ->get(['id', 'moment_id'])
            ->groupBy('moment_id')
            ->flatMap(fn (Collection $comments) => $comments->take($limit)->pluck('id'))
            ->unique()
            ->values()
            ->all();

        $comments = $latestIds === []
            ? collect()
            : MomentComment::query()
                ->with(['user', 'replyTo'])
                ->whereIn('id', $latestIds)
                ->orderBy('id')
                ->get()
                ->groupBy('moment_id');

        foreach ($moments as $moment) {
            $moment->setRelation('comments', $comments->get($moment->id, collect())->values());
        }
    }

    private function attachVisibleCommentTotals(Collection $moments, User $viewer, MomentVisibility $visibility): void
    {
        if ($moments->isEmpty()) {
            return;
        }

        $totals = $visibility->commentTotals($moments, $viewer);

        foreach ($moments as $moment) {
            $moment->setAttribute('comments_visible_total', $totals[$moment->id] ?? 0);
        }
    }

    /**
     * @param  array<int, UploadedFile>  $files
     * @param  array<int, mixed>  $widths
     * @param  array<int, mixed>  $heights
     * @return list<string>
     */
    private function attachMedia(
        Moment $moment,
        array $files,
        array $widths,
        array $heights,
        int $startPosition,
        MomentMedia $storage,
    ): array {
        $paths = [];

        foreach ($files as $index => $file) {
            $path = $storage->store($file, (int) $moment->user_id);
            $paths[] = $path;
            $mime = $file->getMimeType() ?: $file->getClientMimeType();
            [$width, $height] = $this->dimensions(
                $file,
                $widths[$index] ?? null,
                $heights[$index] ?? null,
            );

            $moment->media()->create([
                'path' => $path,
                'mime' => $mime,
                'type' => is_string($mime) && str_starts_with($mime, 'video') ? 'video' : 'image',
                'size' => $file->getSize(),
                'width' => $width,
                'height' => $height,
                'position' => $startPosition + $index,
            ]);
        }

        return $paths;
    }

    private function loadForResponse(Moment $moment, bool $withAudience): Moment
    {
        $relations = $this->feedRelations();
        $relations['comments'] = fn ($query) => $query->with(['user', 'replyTo'])->orderBy('id');

        if ($withAudience) {
            $relations[] = 'audience';
            $relations[] = 'reminders';
        }

        return $moment->load($relations);
    }

    /**
     * @return array{0: int|null, 1: int|null}
     */
    private function dimensions(UploadedFile $file, mixed $width, mixed $height): array
    {
        if (is_numeric($width) && is_numeric($height)) {
            return [(int) $width, (int) $height];
        }

        $path = $file->getRealPath();
        $size = $path === false ? false : @getimagesize($path);

        if ($size === false) {
            return [null, null];
        }

        return [(int) $size[0], (int) $size[1]];
    }
}
