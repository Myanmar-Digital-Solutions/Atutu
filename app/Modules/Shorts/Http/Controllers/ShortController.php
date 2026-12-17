<?php

namespace App\Modules\Shorts\Http\Controllers;

use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Shorts\Http\Requests\StoreShortRequest;
use App\Modules\Shorts\Http\Requests\UpdateShortRequest;
use App\Modules\Shorts\Http\Resources\ShortResource;
use App\Modules\Shorts\Models\Short;
use App\Modules\Shorts\Services\ShortAccess;
use App\Modules\Shorts\Services\ShortEarnings;
use App\Modules\Shorts\Services\ShortFeed;
use App\Modules\Shorts\Services\ShortFlags;
use App\Modules\Shorts\Services\ShortViews;
use App\Modules\Shorts\Support\ShortMedia;
use App\Modules\Users\Http\Resources\UserResource;
use App\Modules\Users\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class ShortController extends Controller
{
    /**
     * One of the swipe rails: a page of clips plus the buttons this viewer has
     * already pressed, so a feed paints without a second call.
     */
    public function feed(Request $request, ShortFeed $feed, ShortFlags $flags): JsonResponse
    {
        $validated = $request->validate([
            'rail' => ['nullable', Rule::in(['for-you', 'trending', 'topic', 'following', 'creator', 'mine'])],
            'topic' => ['nullable', 'string', 'max:60'],
            'creator_id' => ['nullable', 'integer', 'min:1'],
            'page' => ['nullable', 'integer', 'min:1', 'max:200'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $viewer = $request->user();
        $rail = $validated['rail'] ?? 'for-you';

        if (in_array($rail, ['following', 'mine'], true) && $viewer === null) {
            abort(401, 'Sign in to see this rail.');
        }

        $result = $feed->rail(
            rail: $rail,
            viewer: $viewer,
            topic: $validated['topic'] ?? null,
            creatorId: isset($validated['creator_id']) ? (string) $validated['creator_id'] : null,
            page: (int) ($validated['page'] ?? 1),
            limit: isset($validated['limit']) ? (int) $validated['limit'] : null,
        );

        $flags->annotate($result['items']->getCollection(), $viewer);

        return response()->json([
            'data' => ShortResource::collection($result['items'])->resolve($request),
            'rail' => $result['rail'],
            'page' => $result['items']->currentPage(),
            'per_page' => $result['items']->perPage(),
            'has_more' => $result['items']->hasMorePages(),
            'total' => $result['items']->total(),
        ]);
    }

    public function show(Request $request, Short $short, ShortAccess $access, ShortFlags $flags, ShortEarnings $earnings): JsonResponse
    {
        $access->assertVisible($short, $request->user());
        $short->loadMissing('creator');
        $flags->annotate(collect([$short]), $request->user());

        return response()->json([
            'data' => (new ShortResource($short))->resolve($request),
            // The player needs to know whether a tip button belongs on this clip
            // without a second call, and a viewer never sees the creator's balance.
            'tips' => $short->creator === null
                ? ['tips_enabled' => false]
                : $earnings->publicView($short->creator, (int) $short->id),
        ]);
    }

    public function store(
        StoreShortRequest $request,
        ShortMedia $storage,
        ShortFlags $flags,
        AuditLogger $audit,
    ): JsonResponse {
        $data = $request->validated();
        $user = $request->user();
        $video = $request->file('video');
        $poster = $request->file('poster');

        $videoPath = $storage->store($video, (int) $user->id);
        $posterPath = $poster === null ? null : $storage->store($poster, (int) $user->id);

        try {
            $caption = $data['caption'] ?? null;
            $topic = $this->topic($caption, $data['topic'] ?? null);

            $short = Short::query()->create([
                'user_id' => $user->id,
                'caption' => $caption,
                'topic' => $topic,
                'tags' => $caption === null ? [] : Short::extractTags($caption),
                'video_path' => $videoPath,
                'video_mime' => $video->getMimeType() ?: $video->getClientMimeType(),
                'video_size' => $video->getSize(),
                'duration_seconds' => $data['duration_seconds'] ?? null,
                'width' => $data['width'] ?? null,
                'height' => $data['height'] ?? null,
                'poster_path' => $posterPath,
                'visibility' => $data['visibility'] ?? Short::VISIBILITY_PUBLIC,
                'allow_comments' => (bool) ($data['allow_comments'] ?? true),
            ]);
        } catch (\Throwable $exception) {
            $storage->delete($videoPath);

            if ($posterPath !== null) {
                $storage->delete($posterPath);
            }

            throw $exception;
        }

        $audit->log('short.created', $user, $short, [
            'visibility' => $short->visibility,
            'size' => $short->video_size,
            'duration_seconds' => $short->duration_seconds,
        ]);

        $short->loadMissing('creator');
        $flags->annotate(collect([$short]), $user);

        return response()->json(['data' => (new ShortResource($short))->resolve($request)], 201);
    }

    public function update(
        UpdateShortRequest $request,
        Short $short,
        ShortFlags $flags,
        AuditLogger $audit,
    ): JsonResponse {
        if (! $short->isOwnedBy($request->user())) {
            abort(404);
        }

        $data = $request->validated();
        $updates = [];

        foreach (['caption', 'topic', 'visibility', 'allow_comments'] as $field) {
            if (array_key_exists($field, $data)) {
                $updates[$field] = $data[$field];
            }
        }

        if (array_key_exists('caption', $updates)) {
            $updates['tags'] = Short::extractTags((string) $updates['caption']);
            $updates['topic'] = $this->topic($updates['caption'], $updates['topic'] ?? null);
        }

        if ($updates !== []) {
            $short->fill($updates)->save();
        }

        $audit->log('short.updated', $request->user(), $short, ['fields' => array_keys($updates)]);

        $short->loadMissing('creator');
        $flags->annotate(collect([$short]), $request->user());

        return response()->json(['data' => (new ShortResource($short))->resolve($request)]);
    }

    public function destroy(Request $request, Short $short, ShortMedia $storage, AuditLogger $audit): Response
    {
        if (! $short->isOwnedBy($request->user())) {
            abort(404);
        }

        $paths = array_filter([$short->video_path, $short->poster_path]);

        $short->delete();

        // The file goes with the row: a deleted clip still sitting on the disk is one
        // mistyped URL away from being watchable.
        foreach ($paths as $path) {
            $storage->delete($path);
        }

        $audit->log('short.deleted', $request->user(), $short);

        return response()->noContent();
    }

    /**
     * Stream a clip. The local disk cannot mint signed URLs, so every byte passes
     * through here and is re-checked against the clip's audience.
     */
    public function media(Request $request, Short $short, ShortAccess $access, ShortMedia $storage): BinaryFileResponse
    {
        $access->assertVisible($short, $request->user());

        $response = $storage->response($short->video_path, $short->video_mime);

        abort_if($response === null, 404);

        return $response;
    }

    /**
     * Count a swipe into the ledger. The client never reports how many views a clip
     * has; it reports that one more person played it.
     */
    public function view(Request $request, Short $short, ShortAccess $access, ShortViews $views): JsonResponse
    {
        $validated = $request->validate([
            'completed' => ['nullable', 'boolean'],
        ]);

        $access->assertVisible($short, $request->user());

        return response()->json(
            $views->record($short, $request->user(), $request, (bool) ($validated['completed'] ?? false)),
            202,
        );
    }

    /**
     * A creator's page: their clips plus the numbers they judge themselves by.
     */
    public function creator(
        Request $request,
        User $creator,
        ShortFeed $feed,
        ShortFlags $flags,
        ShortViews $views,
        ShortEarnings $earnings,
    ): JsonResponse {
        $validated = $request->validate([
            'page' => ['nullable', 'integer', 'min:1', 'max:200'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $viewer = $request->user();

        $result = $feed->rail(
            rail: 'creator',
            viewer: $viewer,
            creatorId: (string) $creator->id,
            page: (int) ($validated['page'] ?? 1),
            limit: isset($validated['limit']) ? (int) $validated['limit'] : null,
        );

        $flags->annotate($result['items']->getCollection(), $viewer);

        return response()->json([
            'data' => ShortResource::collection($result['items'])->resolve($request),
            'creator' => (new UserResource($creator))->resolve($request) + $views->creatorStats($creator),
            'tips' => $earnings->publicView($creator),
            'page' => $result['items']->currentPage(),
            'has_more' => $result['items']->hasMorePages(),
        ]);
    }

    /**
     * The first hashtag is the shelf a clip sits on; a creator can name one
     * explicitly, and that wins.
     */
    private function topic(?string $caption, ?string $explicit): ?string
    {
        $explicit = trim((string) $explicit);

        if ($explicit !== '') {
            return mb_substr($explicit, 0, 60);
        }

        $tags = $caption === null ? [] : Short::extractTags($caption);

        return $tags === [] ? null : mb_substr($tags[0], 0, 60);
    }
}
