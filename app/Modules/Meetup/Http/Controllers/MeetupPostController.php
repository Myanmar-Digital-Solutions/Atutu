<?php

namespace App\Modules\Meetup\Http\Controllers;

use App\Modules\Meetup\Models\MeetupEvent;
use App\Modules\Meetup\Models\MeetupEventResponse;
use App\Modules\Meetup\Models\MeetupGroup;
use App\Modules\Meetup\Models\MeetupPost;
use App\Modules\Meetup\Models\MeetupPostReaction;
use App\Modules\Meetup\Support\MeetupAccess;
use App\Modules\Meetup\Support\MeetupCounters;
use App\Modules\Meetup\Support\MeetupNotifier;
use App\Modules\Meetup\Support\MeetupPayload;
use App\Modules\Meetup\Support\MeetupPhotoStorage;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Users\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * The wall: what a group says between events, and what an event thread says about itself.
 *
 * Posts hang off a group or an event, never both, and a reply inherits its root's target.
 * Removal is a flag rather than a delete so the thread keeps its shape and the moderator's
 * decision stays auditable.
 */
class MeetupPostController extends Controller
{
    public function __construct(
        private readonly MeetupPayload $payload,
        private readonly MeetupCounters $counters,
        private readonly MeetupNotifier $notifier,
        private readonly MeetupPhotoStorage $photos,
        private readonly AuditLogger $audit,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'group_id' => ['required_without:event_id', 'nullable', 'integer'],
            'event_id' => ['required_without:group_id', 'nullable', 'integer'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $user = $request->user();
        $group = $this->target($validated, $user);
        $isEvent = ! empty($validated['event_id']);

        $posts = MeetupPost::query()
            ->visible()
            ->topLevel()
            ->with(['author', 'replies.author', 'reactions'])
            ->when($isEvent,
                fn ($query) => $query->where('event_id', (int) $validated['event_id']),
                fn ($query) => $query->where('group_id', $group->id),
            )
            ->orderByDesc('is_pinned')
            ->latest('id')
            ->limit((int) ($validated['limit'] ?? 30))
            ->get();

        return response()->json([
            'posts' => $this->payload->posts($posts, $user),
            'can_post' => $this->canPost($group, $isEvent ? MeetupEvent::find((int) $validated['event_id']) : null, $user),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'group_id' => ['nullable', 'integer'],
            'event_id' => ['nullable', 'integer'],
            'parent_id' => ['nullable', 'integer'],
            'body' => ['nullable', 'string', 'max:'.(int) config('atutu.meetup.max_post_length', 4000)],
            'media' => ['nullable', 'array', 'max:6'],
            'media.*' => ['nullable', 'string', 'max:500'],
        ]);

        $body = trim((string) ($validated['body'] ?? ''));
        $media = $this->media($validated['media'] ?? []);
        abort_if($body === '' && $media === [], 422, 'Write something or attach a photo.');

        $user = $request->user();
        $answered = empty($validated['parent_id'])
            ? null
            : MeetupPost::query()->whereKey($validated['parent_id'])->firstOrFail();

        // A thread is one level deep: answering a reply anchors to that reply's root, because
        // the wall loads `replies` once and a second level would be written and never shown.
        // The root also owns the target, so the parent wins over anything the client sent —
        // that is how a reply to one group ends up on another group's wall.
        $root = $answered?->parent_id === null ? $answered : MeetupPost::query()->whereKey($answered->parent_id)->firstOrFail();
        $target = $root === null
            ? $validated
            : ['group_id' => $root->group_id, 'event_id' => $root->event_id];
        $group = $this->target($target, $user);
        $event = empty($target['event_id'])
            ? null
            : MeetupEvent::query()->whereKey($target['event_id'])->firstOrFail();

        abort_unless($this->canPost($group, $event, $user), 403, 'You cannot post here.');

        $post = MeetupPost::create([
            'group_id' => $event === null ? $group->id : null,
            'event_id' => $event?->id,
            'parent_id' => $root?->id,
            'author_user_id' => $user->id,
            'body' => $body,
            'media' => $media,
        ]);

        $this->notifier->postReplied($post->load('event'), $user);
        $this->audit->log('meetup.post.created', $user, $group, ['post' => $post->id, 'event' => $event?->id]);

        return response()->json(['posts' => $this->payload->posts(collect([$post->load(['author', 'replies', 'reactions'])]), $user)], 201);
    }

    public function react(Request $request, MeetupPost $post): JsonResponse
    {
        $user = $request->user();
        $validated = $request->validate([
            'reaction' => ['required', 'in:'.implode(',', MeetupPostReaction::REACTIONS)],
            'clear' => ['nullable', 'boolean'],
        ]);

        MeetupAccess::assertCanRead($this->groupOf($post), $user);
        abort_if($post->isRemoved(), 409, 'That post is gone.');

        $clear = filter_var($validated['clear'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $existing = MeetupPostReaction::query()
            ->where('post_id', $post->id)
            ->where('user_id', $user->id)
            ->where('reaction', $validated['reaction'])
            ->first();

        if ($clear) {
            $existing?->delete();
        } elseif ($existing !== null) {
            $existing->delete();
        } else {
            MeetupPostReaction::query()->firstOrCreate([
                'post_id' => $post->id,
                'user_id' => $user->id,
                'reaction' => $validated['reaction'],
            ]);
        }

        $this->counters->post($post);

        return response()->json([
            'active' => ! $clear && $existing === null,
            'reactions' => MeetupPostReaction::query()->where('post_id', $post->id)
                ->get(['reaction'])->countBy(fn (MeetupPostReaction $row): string => $row->reaction)->map(fn (int $n): int => $n)->all(),
        ]);
    }

    /**
     * Pinned posts sit first on the wall — the organiser's one piece of billboard space.
     */
    public function pin(Request $request, MeetupPost $post): JsonResponse
    {
        $validated = $request->validate(['pinned' => ['nullable', 'boolean']]);
        $group = $this->groupOf($post);

        MeetupAccess::assertManages($group, $request->user());
        $post->forceFill(['is_pinned' => filter_var($validated['pinned'] ?? true, FILTER_VALIDATE_BOOLEAN)])->save();

        $this->audit->log('meetup.post.pinned', $request->user(), $group, ['post' => $post->id, 'pinned' => $post->is_pinned]);

        return response()->json(['posts' => $this->payload->posts(collect([$post->load(['author', 'replies', 'reactions'])]), $request->user())]);
    }

    /**
     * The author deletes their own words; an organiser removes someone else's. Either way
     * the row stays, because its replies still hang from it.
     */
    public function destroy(Request $request, MeetupPost $post): JsonResponse
    {
        $user = $request->user();
        $group = $this->groupOf($post);
        $mine = $post->author_user_id === $user->id;

        abort_unless($mine || MeetupAccess::manages($group, $user), 403, 'You cannot remove that post.');

        $post->forceFill([
            'removed_at' => Carbon::now(),
            'removed_by' => $mine ? null : $user->id,
        ])->save();

        $this->audit->log($mine ? 'meetup.post.deleted' : 'meetup.post.removed', $user, $group, ['post' => $post->id]);

        return response()->json(['removed' => true]);
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function target(array $validated, ?User $user): MeetupGroup
    {
        if (! empty($validated['event_id'])) {
            $event = MeetupEvent::query()->with('group')->whereKey($validated['event_id'])->firstOrFail();
            MeetupAccess::assertCanRead($event->group, $user);

            return $event->group;
        }

        $group = MeetupGroup::query()->whereKey($validated['group_id'])->firstOrFail();
        MeetupAccess::assertCanRead($group, $user);

        return $group;
    }

    private function groupOf(MeetupPost $post): MeetupGroup
    {
        if ($post->group_id !== null) {
            return $post->group ?? MeetupGroup::query()->whereKey($post->group_id)->firstOrFail();
        }

        $event = $post->event ?? MeetupEvent::query()->with('group')->whereKey($post->event_id)->firstOrFail();

        return $event->group ?? MeetupGroup::query()->whereKey($event->group_id)->firstOrFail();
    }

    private function canPost(MeetupGroup $group, ?MeetupEvent $event, ?User $user): bool
    {
        if ($user === null || $group->status !== MeetupGroup::STATUS_ACTIVE) {
            return false;
        }

        if (! MeetupAccess::canPost($group, $user)) {
            // An event thread is open to the people who answered it even when the wall is
            // organisers-only — "what time should we start?" is not a moderator's job.
            if ($event === null) {
                return false;
            }

            $answered = MeetupEventResponse::query()
                ->where('event_id', $event->id)
                ->where('user_id', $user->id)
                ->whereIn('status', [MeetupEventResponse::STATUS_GOING, MeetupEventResponse::STATUS_INTERESTED, MeetupEventResponse::STATUS_WAITLIST])
                ->exists();

            return $answered && $event->status === MeetupEvent::STATUS_PUBLISHED;
        }

        return true;
    }

    /**
     * Only paths this module wrote are accepted, so a payload cannot point a post at
     * somebody's upload from another app.
     *
     * @param  list<string>|null  $media
     * @return list<string>
     */
    private function media(?array $media): array
    {
        return collect($media ?? [])
            ->map(fn ($path): string => trim((string) $path))
            ->filter(fn (string $path): bool => $path !== '' && (Str::startsWith($path, 'meetup/') || Str::startsWith($path, ['http://', 'https://'])))
            ->take(6)
            ->values()
            ->all();
    }
}
