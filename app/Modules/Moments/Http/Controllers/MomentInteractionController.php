<?php

namespace App\Modules\Moments\Http\Controllers;

use App\Modules\Moments\Events\MomentUpdated;
use App\Modules\Moments\Http\Resources\MomentCommentResource;
use App\Modules\Moments\Models\Moment;
use App\Modules\Moments\Models\MomentComment;
use App\Modules\Moments\Models\MomentReaction;
use App\Modules\Moments\Models\MomentView;
use App\Modules\Moments\Services\MomentVisibility;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Shared\Http\Concerns\BroadcastsSafely;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Users\Http\Resources\UserResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class MomentInteractionController extends Controller
{
    use BroadcastsSafely;
    public function like(
        Request $request,
        Moment $moment,
        MomentVisibility $visibility,
        NotificationService $notifications,
    ): JsonResponse {
        $this->assertVisible($moment, $request, $visibility);

        $validated = $request->validate([
            'type' => ['nullable', 'string', Rule::in(MomentReaction::TYPES)],
        ]);
        $type = $validated['type'] ?? 'like';
        $viewer = $request->user();

        $reaction = MomentReaction::query()->firstOrNew(
            ['moment_id' => $moment->id, 'user_id' => $viewer->id],
        );
        $created = ! $reaction->exists;
        $reaction->type = $type;
        $reaction->save();

        if ($created) {
            $moment->increment('reactions_count');

            if ($moment->user_id !== $viewer->id) {
                $verb = $type === 'like' ? 'liked' : 'reacted to';
                $notifications->notify(
                    $moment->user_id,
                    'moment.like',
                    $viewer->displayName().' '.$verb.' your moment',
                    $moment->body === null ? null : mb_substr($moment->body, 0, 140),
                    ['moment_id' => $moment->id, 'user_id' => $viewer->id, 'type' => $type],
                );
            }
        }

        $moment->unsetRelation('reactions');
        $this->broadcastMomentUpdate($moment, 'reaction');

        return response()->json([
            'liked' => true,
            'type' => $type,
            'likes_count' => $visibility->visibleLikesCount($moment, $viewer),
        ]);
    }

    public function unlike(
        Request $request,
        Moment $moment,
        MomentVisibility $visibility,
    ): JsonResponse {
        $this->assertVisible($moment, $request, $visibility);

        $viewer = $request->user();

        $deleted = MomentReaction::query()
            ->where('moment_id', $moment->id)
            ->where('user_id', $viewer->id)
            ->delete();

        if ($deleted > 0) {
            $moment->decrement('reactions_count');
        }

        $moment->unsetRelation('reactions');
        $this->broadcastMomentUpdate($moment, 'reaction');

        return response()->json([
            'liked' => false,
            'likes_count' => $visibility->visibleLikesCount($moment, $viewer),
        ]);
    }

    public function comments(
        Request $request,
        Moment $moment,
        MomentVisibility $visibility,
    ): JsonResponse {
        $this->assertVisible($moment, $request, $visibility);

        $validated = $request->validate([
            'after_id' => ['nullable', 'integer', 'min:0'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $limit = (int) ($validated['limit'] ?? 30);

        $query = $visibility->visibleCommentsQuery($moment, $request->user());

        if (isset($validated['after_id'])) {
            $query->where('id', '>', $validated['after_id']);
        }

        $comments = $query->limit($limit + 1)->get();
        $hasMore = $comments->count() > $limit;

        return response()->json([
            'data' => $comments
                ->take($limit)
                ->map(fn (MomentComment $comment) => (new MomentCommentResource($comment))->resolve($request))
                ->values()
                ->all(),
            'has_more' => $hasMore,
        ]);
    }

    public function comment(
        Request $request,
        Moment $moment,
        MomentVisibility $visibility,
        NotificationService $notifications,
    ): JsonResponse {
        $this->assertVisible($moment, $request, $visibility);

        $validated = $request->validate([
            'body' => ['required', 'string', 'min:1', 'max:'.max(1, (int) config('atutu.moments.comment_max', 1000))],
            'parent_id' => ['nullable', 'integer', 'exists:moment_comments,id'],
        ]);

        $viewer = $request->user();
        $parent = null;

        if (isset($validated['parent_id'])) {
            $parent = MomentComment::query()->findOrFail($validated['parent_id']);

            if ($parent->moment_id !== $moment->id) {
                throw ValidationException::withMessages([
                    'parent_id' => ['The comment being replied to belongs to another moment.'],
                ]);
            }

            if (! $visibility->canSeeComment($moment, $viewer, $parent)) {
                throw ValidationException::withMessages([
                    'parent_id' => ['You cannot reply to this comment.'],
                ]);
            }
        }

        $comment = $moment->comments()->create([
            'user_id' => $viewer->id,
            'parent_id' => $validated['parent_id'] ?? null,
            'reply_to_user_id' => $parent?->user_id,
            'body' => trim($validated['body']),
        ]);

        $moment->increment('comments_count');

        if ($parent !== null && $parent->user_id !== $viewer->id) {
            $notifications->notify(
                $parent->user_id,
                'moment.reply',
                $viewer->displayName().' replied to you',
                mb_substr($comment->body, 0, 140),
                ['moment_id' => $moment->id, 'comment_id' => $comment->id, 'user_id' => $viewer->id],
            );
        }

        if ($moment->user_id !== $viewer->id && ($parent->user_id ?? null) !== $moment->user_id) {
            $notifications->notify(
                $moment->user_id,
                'moment.comment',
                $viewer->displayName().' commented on your moment',
                mb_substr($comment->body, 0, 140),
                ['moment_id' => $moment->id, 'comment_id' => $comment->id, 'user_id' => $viewer->id],
            );
        }

        $comment->load(['user', 'replyTo']);
        $this->broadcastMomentUpdate($moment, 'comment');

        return response()->json(
            (new MomentCommentResource($comment))->resolve($request),
            201,
        );
    }

    public function deleteComment(
        Request $request,
        Moment $moment,
        MomentComment $comment,
    ): Response {
        if ($comment->moment_id !== $moment->id) {
            abort(404);
        }

        $viewer = $request->user();
        $isCommentAuthor = $comment->user_id === $viewer->id;
        $isMomentAuthor = $moment->user_id === $viewer->id;

        if (! $isCommentAuthor && ! $isMomentAuthor) {
            abort(403);
        }

        $ids = $this->descendantIds($comment);
        $ids[] = $comment->id;

        $deleted = DB::transaction(function () use ($moment, $ids): int {
            $count = MomentComment::query()->whereIn('id', $ids)->delete();

            if ($count > 0) {
                $moment->decrement('comments_count', min($count, (int) $moment->comments_count));
            }

            return $count;
        });

        if ($deleted === 0) {
            abort(404);
        }

        $this->broadcastMomentUpdate($moment, 'comment');

        return response()->noContent();
    }

    /**
     * Records that the caller opened this moment. Reopening refreshes the existing
     * row, so the counter counts people rather than reads, and the author opening
     * their own post is not an audience signal — it leaves the figure alone.
     */
    public function view(
        Request $request,
        Moment $moment,
        MomentVisibility $visibility,
    ): JsonResponse {
        $this->assertVisible($moment, $request, $visibility);

        $viewer = $request->user();

        if ($moment->user_id === $viewer->id) {
            return response()->json([
                'views_count' => (int) $moment->views_count,
                'viewed_by_me' => true,
            ]);
        }

        $row = MomentView::query()->firstOrNew([
            'moment_id' => $moment->id,
            'user_id' => $viewer->id,
        ]);
        $isNew = ! $row->exists;
        $row->viewed_at = now();
        $row->save();

        if ($isNew) {
            $moment->increment('views_count');
        }

        return response()->json([
            'views_count' => (int) $moment->views_count,
            'viewed_by_me' => true,
        ]);
    }

    /**
     * Who has seen a moment, newest first. The list belongs to the author alone —
     * the app only offers the sheet on the member's own posts, and a stranger
     * reading it would be the leak the feature is supposed to avoid.
     */
    public function viewers(Request $request, Moment $moment): JsonResponse
    {
        $validated = $request->validate([
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        if ($request->user()?->id !== $moment->user_id) {
            abort(403);
        }

        $rows = MomentView::query()
            ->where('moment_id', $moment->id)
            ->with('user')
            ->latest('viewed_at')
            ->limit((int) ($validated['limit'] ?? 50))
            ->get();

        return response()->json([
            'data' => $rows
                ->map(fn (MomentView $view): array => [
                    'viewed_at' => optional($view->viewed_at)->toIso8601String(),
                    'user' => $view->user === null
                        ? null
                        : (new UserResource($view->user))->resolve($request),
                ])
                ->values()
                ->all(),
            'total' => (int) $moment->views_count,
        ]);
    }

    /**
     * @return list<int>
     */
    private function descendantIds(MomentComment $comment): array
    {
        $ids = [];
        $frontier = [(int) $comment->id];

        while ($frontier !== []) {
            $children = MomentComment::query()
                ->whereIn('parent_id', $frontier)
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();

            $ids = array_merge($ids, $children);
            $frontier = $children;
        }

        return array_values(array_unique($ids));
    }

    private function assertVisible(
        Moment $moment,
        Request $request,
        MomentVisibility $visibility,
    ): void {
        if (! $visibility->canView($moment, $request->user())) {
            abort(404);
        }
    }

    private function broadcastMomentUpdate(Moment $moment, string $reason): void
    {
        $this->broadcastSafely(new MomentUpdated($moment, $reason));
    }
}
