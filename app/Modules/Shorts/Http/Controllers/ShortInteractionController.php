<?php

namespace App\Modules\Shorts\Http\Controllers;

use App\Modules\MiniApps\Platform\CapabilityBroker;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Shorts\Http\Resources\ShortCommentResource;
use App\Modules\Shorts\Models\Short;
use App\Modules\Shorts\Models\ShortComment;
use App\Modules\Shorts\Models\ShortFollow;
use App\Modules\Shorts\Models\ShortLike;
use App\Modules\Shorts\Services\ShortAccess;
use App\Modules\Users\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * The buttons on a clip: like, comment, share, follow.
 *
 * Each one writes a row of its own before it touches a counter, because a
 * creator's numbers are what they are offered a post for and a counter a client
 * can set is a counter nobody can trust.
 */
class ShortInteractionController extends Controller
{
    public function like(Request $request, Short $short, ShortAccess $access, NotificationService $notifications): JsonResponse
    {
        $access->assertVisible($short, $request->user());
        $viewer = $request->user();

        $like = ShortLike::query()->firstOrNew(['short_id' => $short->id, 'user_id' => $viewer->id]);

        if ($like->exists) {
            return $this->likeState($short, true);
        }

        $like->save();
        $short->increment('likes_count');

        if ((int) $short->user_id !== (int) $viewer->id) {
            $notifications->notify(
                $short->user_id,
                'short.like',
                $viewer->displayName().' liked your short',
                $short->caption === null ? null : mb_substr($short->caption, 0, 140),
                ['short_id' => $short->id, 'user_id' => $viewer->id],
            );
        }

        return $this->likeState($short, true);
    }

    public function unlike(Request $request, Short $short, ShortAccess $access): JsonResponse
    {
        $access->assertVisible($short, $request->user());
        $viewer = $request->user();

        $deleted = ShortLike::query()
            ->where('short_id', $short->id)
            ->where('user_id', $viewer->id)
            ->delete();

        if ($deleted > 0) {
            $short->decrement('likes_count', min($deleted, (int) $short->likes_count));
        }

        return $this->likeState($short, false);
    }

    public function comments(Request $request, Short $short, ShortAccess $access): JsonResponse
    {
        $access->assertVisible($short, $request->user());

        $validated = $request->validate([
            'before_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $limit = (int) ($validated['limit'] ?? max(1, (int) config('atutu.shorts.feed_comments', 20)));

        $comments = $short->comments()
            ->with('user')
            ->when(
                isset($validated['before_id']),
                fn ($query) => $query->where('id', '<', (int) $validated['before_id']),
            )
            ->latest('id')
            ->limit($limit + 1)
            ->get();

        $hasMore = $comments->count() > $limit;
        $page = $comments->take($limit);

        return response()->json([
            'data' => ShortCommentResource::collection($page)->resolve($request),
            'has_more' => $hasMore,
            'total' => (int) $short->comments_count,
        ]);
    }

    public function comment(
        Request $request,
        Short $short,
        ShortAccess $access,
        NotificationService $notifications,
    ): JsonResponse {
        $access->assertVisible($short, $request->user());

        if (! $short->allow_comments) {
            throw ValidationException::withMessages([
                'body' => ['This creator has turned comments off.'],
            ]);
        }

        $validated = $request->validate([
            'body' => ['required', 'string', 'min:1', 'max:'.max(1, (int) config('atutu.shorts.comment_max', 1000))],
        ]);

        $viewer = $request->user();

        $comment = $short->comments()->create([
            'user_id' => $viewer->id,
            'body' => trim($validated['body']),
        ]);

        $short->increment('comments_count');

        if ((int) $short->user_id !== (int) $viewer->id) {
            $notifications->notify(
                $short->user_id,
                'short.comment',
                $viewer->displayName().' commented on your short',
                mb_substr($comment->body, 0, 140),
                ['short_id' => $short->id, 'comment_id' => $comment->id, 'user_id' => $viewer->id],
            );
        }

        $comment->load('user');

        return response()->json(['data' => (new ShortCommentResource($comment))->resolve($request)], 201);
    }

    /**
     * The clip's author may clear their comment thread; the writer may take back
     * their own words. Nobody else decides what a viewer may read here.
     */
    public function deleteComment(Request $request, Short $short, ShortComment $comment): JsonResponse
    {
        if ((int) $comment->short_id !== (int) $short->id) {
            abort(404);
        }

        $viewer = $request->user();

        if ((int) $comment->user_id !== (int) $viewer->id && (int) $short->user_id !== (int) $viewer->id) {
            abort(403);
        }

        $comment->delete();
        $short->decrement('comments_count', min(1, (int) $short->comments_count));

        return response()->json(['deleted' => true]);
    }

    /**
     * Hand out the words a share is made of, and count the share.
     *
     * The link is Atutu's own page, never a copy of the file: a clip shared is a
     * viewer invited to open the app, which is the only place its audience rule holds.
     */
    public function share(Request $request, Short $short, ShortAccess $access, CapabilityBroker $platform): JsonResponse
    {
        $access->assertVisible($short, $request->user());
        $viewer = $request->user();

        $validated = $request->validate([
            'conversation_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $short->increment('shares_count');

        $url = rtrim((string) config('app.url'), '/').'/web/?short='.$short->id;
        $caption = trim((string) $short->caption);
        $text = $caption === ''
            ? $short->creator?->displayName()."'s short on Atutu"
            : mb_substr($caption, 0, 140).' — via Atutu';

        $payload = [
            'short_id' => (int) $short->id,
            'url' => $url,
            'text' => $text,
            'shares_count' => (int) $short->shares_count,
        ];

        if (isset($validated['conversation_id'])) {
            $result = $platform->invoke(
                'chat.share',
                ['conversation_id' => (int) $validated['conversation_id'], 'message' => $text.' '.$url],
                $viewer,
                'shorts',
            );

            $payload['shared_to_chat'] = $result->succeeded();
            $payload['chat_message'] = $result->message;
        }

        return response()->json($payload, 201);
    }

    public function follow(Request $request, User $creator, NotificationService $notifications): JsonResponse
    {
        $viewer = $request->user();

        if ((int) $creator->id === (int) $viewer->id) {
            throw ValidationException::withMessages([
                'creator_id' => ['You already follow yourself.'],
            ]);
        }

        $follow = ShortFollow::query()->firstOrNew(['follower_id' => $viewer->id, 'followed_id' => $creator->id]);

        if (! $follow->exists) {
            $follow->save();

            $notifications->notify(
                $creator->id,
                'short.follow',
                $viewer->displayName().' started following your shorts',
                null,
                ['user_id' => $viewer->id],
            );
        }

        return response()->json(['following' => true, 'followers' => $this->followers($creator)]);
    }

    public function unfollow(Request $request, User $creator): JsonResponse
    {
        ShortFollow::query()
            ->between($request->user()->id, $creator->id)
            ->delete();

        return response()->json(['following' => false, 'followers' => $this->followers($creator)]);
    }

    private function followers(User $creator): int
    {
        return ShortFollow::query()->where('followed_id', $creator->id)->count();
    }

    private function likeState(Short $short, bool $liked): JsonResponse
    {
        return response()->json([
            'liked' => $liked,
            'likes_count' => (int) $short->fresh()->likes_count,
        ]);
    }
}
