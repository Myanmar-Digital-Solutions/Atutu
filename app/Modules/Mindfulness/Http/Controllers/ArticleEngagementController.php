<?php

namespace App\Modules\Mindfulness\Http\Controllers;

use App\Modules\Mindfulness\Http\Resources\MindfulnessItemResource;
use App\Modules\Mindfulness\Models\MindfulnessItemComment;
use App\Modules\Mindfulness\Models\MindfulnessItem;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Reader engagement on Dhamma articles: a like is one row per person, and a
 * comment is stored alongside the article with the counters kept in step so
 * card listings never have to count rows.
 */
class ArticleEngagementController extends Controller
{
    public function comments(Request $request, int $item): JsonResponse
    {
        $model = MindfulnessItem::query()->published()->findOrFail($item);

        $validated = $request->validate([
            'page' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $limit = (int) ($validated['limit'] ?? 20);
        $page = (int) ($validated['page'] ?? 1);

        $query = $model->comments()
            ->with('user:id,name,username')
            ->orderByDesc('id');

        $total = (clone $query)->count();

        return response()->json([
            'data' => $query->forPage($page, $limit)->get()->map(fn (MindfulnessItemComment $comment) => [
                'id' => $comment->id,
                'body' => $comment->body,
                'user' => $comment->user ? [
                    'id' => $comment->user->id,
                    'name' => $comment->user->name,
                    'username' => $comment->user->username,
                ] : null,
                'is_mine' => (int) $comment->user_id === (int) optional($request->user())->id,
                'created_at' => optional($comment->created_at)->toIso8601String(),
            ])->all(),
            'meta' => [
                'page' => $page,
                'limit' => $limit,
                'total' => $total,
                'has_more' => $page * $limit < $total,
            ],
        ]);
    }

    public function storeComment(Request $request, int $item): JsonResponse
    {
        $validated = $request->validate([
            'body' => ['required', 'string', 'max:'.MindfulnessItemComment::MAX_BODY_LENGTH],
        ]);

        $model = MindfulnessItem::query()->published()->findOrFail($item);

        [$comment, $resource] = DB::transaction(function () use ($request, $model, $validated): array {
            $comment = $model->comments()->create([
                'user_id' => $request->user()->id,
                'body' => trim($validated['body']),
            ]);

            $model->increment('comment_count');

            return [$comment, new MindfulnessItemResource($model->refresh())];
        });

        return response()->json([
            'comment' => [
                'id' => $comment->id,
                'body' => $comment->body,
                'user' => [
                    'id' => $request->user()->id,
                    'name' => $request->user()->name,
                    'username' => $request->user()->username,
                ],
                'is_mine' => true,
                'created_at' => optional($comment->created_at)->toIso8601String(),
            ],
            'item' => $resource->resolve($request),
        ], 201);
    }

    public function destroyComment(Request $request, int $item, MindfulnessItemComment $comment): JsonResponse
    {
        $model = MindfulnessItem::query()->published()->findOrFail($item);

        abort_unless((int) $comment->item_id === (int) $model->id, 404);
        abort_unless((int) $comment->user_id === (int) $request->user()->id, 403);

        DB::transaction(function () use ($model, $comment): void {
            $comment->delete();
            $model->decrement('comment_count');
        });

        return response()->json([
            'deleted' => true,
            'item' => (new MindfulnessItemResource($model->refresh()))->resolve($request),
        ]);
    }

    public function toggleLike(Request $request, int $item): JsonResponse
    {
        $model = MindfulnessItem::query()->published()->findOrFail($item);

        $liked = DB::transaction(function () use ($request, $model): bool {
            $existing = $model->likes()->where('user_id', $request->user()->id)->first();

            if ($existing !== null) {
                $existing->delete();
                $model->decrement('likes_count');

                return false;
            }

            $model->likes()->create(['user_id' => $request->user()->id]);
            $model->increment('likes_count');

            return true;
        });

        return response()->json([
            'liked_by_me' => $liked,
            'item' => (new MindfulnessItemResource($model->refresh()))->resolve($request),
        ]);
    }
}
