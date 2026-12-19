<?php

namespace App\Modules\Mate\Http\Controllers;

use App\Modules\Mate\Models\MatePost;
use App\Modules\Mate\Support\MateFeed;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Users\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The feed: words, up to four pictures, or a voice note.
 *
 * Publishing is a multipart call because the files arrive with it. A post that referenced an
 * upload in a second request would leave an orphaned recording on the disk every time a member
 * walked away between the two taps.
 */
class MateFeedController extends Controller
{
    public function __construct(private readonly MateFeed $feed) {}

    /**
     * GET /api/v1/mate/feed
     */
    public function index(Request $request): JsonResponse
    {
        return response()->json([
            'data' => $this->feed->timeline(
                $request->user(),
                $request->query('cursor') === null ? null : (int) $request->query('cursor'),
                (int) $request->query('size', 12),
            ),
        ]);
    }

    /**
     * POST /api/v1/mate/feed
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'body' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'visibility' => ['sometimes', Rule::in(MatePost::VISIBILITIES)],
            'tags' => ['sometimes', 'array', 'max:5'],
            'tags.*' => ['string', 'max:24'],
            'images' => ['sometimes', 'array', 'max:4'],
            'images.*' => ['file', 'mimes:jpg,jpeg,png,webp,gif', 'max:6144'],
            'voice' => ['sometimes', 'file', 'mimes:webm,ogg,opus,m4a,mp3,wav', 'max:10240'],
            'voice_seconds' => ['sometimes', 'integer', 'min:0', 'max:300'],
        ]);

        $files = $request->hasFile('images') ? $request->file('images') : [];

        return response()->json([
            'data' => $this->feed->publish($request->user(), $data + [
                'images' => array_values(array_filter($files, static fn ($file): bool => $file instanceof \Illuminate\Http\UploadedFile)),
                'voice' => $request->hasFile('voice') ? $request->file('voice') : null,
            ]),
        ], 201);
    }

    /**
     * GET /api/v1/mate/posts/{post}
     */
    public function show(Request $request, MatePost $post): JsonResponse
    {
        abort_unless($post->isVisibleTo($request->user()?->id ?? 0), 404, 'No such post.');
        $this->feed->countView($post);

        return response()->json([
            'data' => $post->toClient((int) $request->user()->id) + [
                'comments' => $this->feed->comments($post),
            ],
        ]);
    }

    /**
     * POST /api/v1/mate/posts/{post}/like
     */
    public function like(Request $request, MatePost $post): JsonResponse
    {
        return response()->json(['data' => $this->feed->like($request->user(), $post)]);
    }

    /**
     * POST /api/v1/mate/posts/{post}/comments
     */
    public function comment(Request $request, MatePost $post): JsonResponse
    {
        $data = $request->validate([
            'body' => ['required', 'string', 'max:400'],
            'parent_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
        ]);

        return response()->json([
            'data' => $this->feed->comment(
                $request->user(),
                $post,
                (string) $data['body'],
                isset($data['parent_id']) ? (int) $data['parent_id'] : null,
            ),
        ], 201);
    }

    /**
     * GET /api/v1/mate/posts/{post}/comments
     */
    public function comments(Request $request, MatePost $post): JsonResponse
    {
        abort_unless($post->status === 'live', 404, 'No such post.');

        return response()->json([
            'data' => ['comments' => $this->feed->comments($post, (int) $request->query('limit', 30))],
        ]);
    }

    /**
     * GET /api/v1/mate/members/{member}/posts
     *
     * What a member chose to share, behind the same visibility rules as the timeline, so opening a
     * profile from a card cannot show a post the owner meant for matches only.
     */
    public function byMember(Request $request, int $member): JsonResponse
    {
        $target = User::query()->find($member);

        if ($target === null) {
            abort(404, 'No such member.');
        }

        return response()->json([
            'data' => ['posts' => $this->feed->byMember($target, $request->user(), (int) $request->query('limit', 20))],
        ]);
    }

    /**
     * DELETE /api/v1/mate/posts/{post}
     */
    public function destroy(Request $request, MatePost $post): JsonResponse
    {
        $this->feed->forget($request->user(), $post);

        return response()->json(['data' => ['deleted' => true]]);
    }
}
