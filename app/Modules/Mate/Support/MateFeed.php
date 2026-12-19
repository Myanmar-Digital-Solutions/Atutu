<?php

namespace App\Modules\Mate\Support;

use App\Modules\Mate\Models\MateMatch;
use App\Modules\Mate\Models\MatePost;
use App\Modules\Mate\Models\MatePostComment;
use App\Modules\Mate\Models\MatePostLike;
use App\Modules\Mate\Models\MateProfile;
use App\Modules\Mate\Support\MateMedia;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Users\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The feed: what the people around you are doing right now.
 *
 * A post is text, up to four pictures, or a voice note — the voice note is the point, since a
 * stranger feed built only on photographs teaches a member nothing about the person they matched
 * for a two-minute call.
 *
 * `visibility = matches` is the setting a cautious member actually wants: the post exists, and
 * only people who already have a thread with them can see it.
 */
final class MateFeed
{
    public function __construct(
        private readonly MateAccess $access,
        private readonly NotificationService $notifications,
    ) {}

    /**
     * @return array{posts: list<array<string, mixed>>, next_cursor: int|null}
     */
    public function timeline(User $viewer, ?int $cursor = null, int $size = 12): array
    {
        $this->access->assertAvailable();
        $peerIds = MateMatch::peerIds($viewer->id);

        $posts = MatePost::query()
            ->with('profile:id,user_id,handle,avatar_seed,vip_expires_at')
            ->where('status', 'live')
            ->where(function ($query) use ($peerIds): void {
                $query->where('visibility', 'public');

                if ($peerIds !== []) {
                    $query->orWhere(function ($inner) use ($peerIds): void {
                        $inner->where('visibility', 'matches')->whereIn('user_id', $peerIds);
                    });
                }
            })
            ->when($cursor !== null && $cursor > 0, fn ($query) => $query->where('id', '<', $cursor))
            ->orderByDesc('is_pinned')
            ->orderByDesc('id')
            ->limit(max(1, min(30, $size)) + 1)
            ->get();

        $page = $posts->take(max(1, min(30, $size)));
        $liked = $page->isEmpty() ? [] : MatePostLike::query()
            ->where('user_id', $viewer->id)
            ->whereIn('post_id', $page->pluck('id'))
            ->pluck('post_id')
            ->all();

        return [
            'posts' => $page
                ->map(fn (MatePost $post): array => $post->toClient($viewer->id, in_array((int) $post->id, array_map('intval', $liked), true)))
                ->values()
                ->all(),
            'next_cursor' => $posts->count() > $page->count() ? (int) $page->last()?->id : null,
        ];
    }

    /**
     * @param  array{body?: ?string, visibility?: string, tags?: list<string>, voice_seconds?: int,
     *               images?: list<UploadedFile>, voice?: ?UploadedFile}  $data
     * @return array<string, mixed>
     */
    public function publish(User $author, array $data): array
    {
        $this->access->assertAvailable();
        $terms = $this->access->terms()['posts'];
        $this->access->reserve($author, 'post', $terms['limit'], $terms['window'], 'You have posted enough for an hour.');

        $body = $this->access->moderate($data['body'] ?? null);
        $images = array_slice((array) ($data['images'] ?? []), 0, 4);
        $voice = $data['voice'] ?? null;

        if (($body === null || $body === '') && $images === [] && $voice === null) {
            throw ValidationException::withMessages(['body' => ['A post needs words, a picture or a voice.']]);
        }

        $media = [];

        foreach ($images as $image) {
            $path = MateMedia::putImage($image, $author->id);

            if ($path !== null) {
                $media[] = ['kind' => 'image', 'path' => $path];
            }
        }

        $voicePath = $voice instanceof UploadedFile ? MateMedia::putAudio($voice, $author->id) : null;
        $maxVoice = max(5, (int) config('atutu.mate.voice_note_seconds_max', 60));

        $post = DB::transaction(function () use ($author, $body, $media, $voicePath, $data, $maxVoice): MatePost {
            $post = MatePost::query()->create([
                'user_id' => $author->id,
                'body' => $body === null ? null : mb_substr($body, 0, 1000),
                'media' => $media === [] ? null : $media,
                'voice_path' => $voicePath,
                'voice_seconds' => $voicePath === null ? 0 : MateMedia::clampSeconds($data['voice_seconds'] ?? 0, $maxVoice),
                'tags' => array_slice(array_values(array_filter(array_map(
                    static fn ($tag): string => mb_substr(trim((string) $tag), 0, 24),
                    (array) ($data['tags'] ?? []),
                ), static fn (string $tag): bool => $tag !== '')), 0, 5),
                'visibility' => in_array($data['visibility'] ?? 'public', MatePost::VISIBILITIES, true)
                    ? (string) ($data['visibility'] ?? 'public')
                    : 'public',
            ]);

            MateProfile::query()->where('user_id', $author->id)->increment('posts_count');

            return $post;
        });

        return $post->toClient($author->id);
    }

    /**
     * @return array<string, mixed>
     */
    public function like(User $viewer, MatePost $post): array
    {
        $this->access->assertAvailable();

        $liked = DB::transaction(function () use ($viewer, $post): bool {
            $existing = MatePostLike::query()->where('post_id', $post->id)->where('user_id', $viewer->id)->first();

            if ($existing !== null) {
                $existing->delete();
                MatePost::query()->where('id', $post->id)->where('likes_count', '>', 0)->decrement('likes_count');

                return false;
            }

            MatePostLike::query()->create(['post_id' => $post->id, 'user_id' => $viewer->id]);
            MatePost::query()->where('id', $post->id)->increment('likes_count');

            return true;
        });

        if ($liked && (int) $post->user_id !== $viewer->id) {
            try {
                $this->notifications->notify(
                    (int) $post->user_id,
                    'mate.post_liked',
                    'Someone liked your post',
                    MateProfile::forUser($viewer->id)->handle.' liked something you shared.',
                    ['post_id' => (int) $post->id],
                    'mate.post_liked.'.$post->id.'.'.$viewer->id,
                );
            } catch (\Throwable $exception) {
                report($exception);
            }
        }

        return ['is_liked' => $liked, 'likes' => (int) MatePost::query()->where('id', $post->id)->value('likes_count')];
    }

    /**
     * @return array<string, mixed>
     */
    public function comment(User $viewer, MatePost $post, string $body, ?int $parentId = null): array
    {
        $this->access->assertAvailable();
        $text = $this->access->moderate($body);

        if ($text === null || $text === '') {
            throw ValidationException::withMessages(['body' => ['Write something first.']]);
        }

        $comment = MatePostComment::query()->create([
            'post_id' => $post->id,
            'user_id' => $viewer->id,
            'parent_id' => $parentId,
            'body' => mb_substr($text, 0, 400),
        ]);

        MatePost::query()->where('id', $post->id)->increment('comments_count');

        if ((int) $post->user_id !== $viewer->id) {
            try {
                $this->notifications->notify(
                    (int) $post->user_id,
                    'mate.post_comment',
                    'New reply to your post',
                    MateProfile::forUser($viewer->id)->handle.' replied: '.mb_substr($comment->body, 0, 90),
                    ['post_id' => (int) $post->id, 'comment_id' => (int) $comment->id],
                    'mate.post_comment.'.$comment->id,
                );
            } catch (\Throwable $exception) {
                report($exception);
            }
        }

        return $comment->toClient();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function comments(MatePost $post, int $limit = 30): array
    {
        return $post->comments()
            ->with('profile:id,user_id,handle,avatar_seed')
            ->where('status', 'live')
            ->orderBy('id')
            ->limit(max(1, min(100, $limit)))
            ->get()
            ->map(fn (MatePostComment $comment): array => $comment->toClient())
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function byMember(User $subject, ?User $viewer, int $limit = 20): array
    {
        $isSelf = $viewer !== null && $viewer->is($subject);
        $matched = $viewer !== null && MateMatch::between($viewer->id, $subject->id) !== null;

        return MatePost::query()
            ->with('profile:id,user_id,handle,avatar_seed,vip_expires_at')
            ->where('user_id', $subject->id)
            ->where('status', 'live')
            ->where(fn ($query) => $query->where('visibility', 'public')
                ->when($isSelf || $matched, fn ($inner) => $inner->orWhere('visibility', 'matches'))
                ->when($isSelf, fn ($inner) => $inner->orWhere('visibility', 'self')))
            ->orderByDesc('is_pinned')
            ->orderByDesc('id')
            ->limit(max(1, min(50, $limit)))
            ->get()
            ->map(fn (MatePost $post): array => $post->toClient($viewer?->id))
            ->all();
    }

    public function forget(User $viewer, MatePost $post): void
    {
        abort_unless((int) $post->user_id === $viewer->id, 403, 'That is not your post.');

        DB::transaction(function () use ($post, $viewer): void {
            foreach ((array) ($post->media ?? []) as $item) {
                if (isset($item['path'])) {
                    MateMedia::delete((string) $item['path']);
                }
            }

            MateMedia::delete($post->voice_path);
            $post->delete();
            MateProfile::query()->where('user_id', $viewer->id)->where('posts_count', '>', 0)->decrement('posts_count');
        });
    }

    public function countView(MatePost $post): void
    {
        MatePost::query()->where('id', $post->id)->increment('views_count');
    }
}
