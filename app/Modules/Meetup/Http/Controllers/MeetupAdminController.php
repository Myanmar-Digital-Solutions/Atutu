<?php

namespace App\Modules\Meetup\Http\Controllers;

use App\Modules\Meetup\Models\MeetupEvent;
use App\Modules\Meetup\Models\MeetupGroup;
use App\Modules\Meetup\Models\MeetupPost;
use App\Modules\Meetup\Support\MeetupCategories;
use App\Modules\Meetup\Support\MeetupCounters;
use App\Modules\Meetup\Support\MeetupNotifier;
use App\Modules\Meetup\Support\MeetupPayload;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * The operator's side of the vertical: what is growing, what is featured, what comes down.
 *
 * Deliberately small. Group life is run by its own organisers through the member endpoints;
 * an operator only intervenes to recommend a group, retire an abandoned one, or remove a post
 * somebody reported — anything more turns a community feature into a support queue.
 */
class MeetupAdminController extends Controller
{
    public function __construct(
        private readonly MeetupPayload $payload,
        private readonly MeetupCounters $counters,
        private readonly MeetupNotifier $notifier,
        private readonly AuditLogger $audit,
    ) {}

    public function overview(): JsonResponse
    {
        return response()->json([
            'groups' => [
                'total' => MeetupGroup::query()->count(),
                'active' => MeetupGroup::query()->where('status', MeetupGroup::STATUS_ACTIVE)->count(),
                'private' => MeetupGroup::query()->where('visibility', MeetupGroup::VISIBILITY_PRIVATE)->count(),
                'featured' => MeetupGroup::query()->where('is_featured', true)->count(),
            ],
            'events' => [
                'upcoming' => MeetupEvent::query()->published()->upcoming()->count(),
                'cancelled' => MeetupEvent::query()->where('status', MeetupEvent::STATUS_CANCELLED)->count(),
                'this_week' => MeetupEvent::query()->published()
                    ->whereBetween('starts_at', [now(), now()->addWeek()])->count(),
            ],
            'posts' => [
                'total' => MeetupPost::query()->count(),
                'removed' => MeetupPost::query()->whereNotNull('removed_at')->count(),
            ],
            'by_category' => MeetupGroup::query()
                ->selectRaw('category, COUNT(*) as total')->groupBy('category')
                ->pluck('total', 'category'),
            'categories' => MeetupCategories::payload(),
        ]);
    }

    public function groups(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'status' => ['nullable', 'in:'.implode(',', MeetupGroup::STATUSES)],
            'category' => ['nullable', MeetupCategories::rule()],
            'featured' => ['nullable', 'boolean'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);

        $rows = MeetupGroup::query()->with('owner')
            ->when($validated['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->when($validated['category'] ?? null, fn ($q, $v) => $q->where('category', $v))
            ->when(isset($validated['featured']), fn ($q) => $q->where('is_featured', filter_var($validated['featured'], FILTER_VALIDATE_BOOLEAN)))
            ->when($validated['q'] ?? null, function ($query, $term): void {
                $like = '%'.addcslashes($term, '%_\\').'%';
                $query->where(fn ($inner) => $inner->where('name', 'like', $like)->orWhere('slug', 'like', $like));
            })
            ->orderByDesc('members_count')
            ->limit((int) ($validated['limit'] ?? 50))
            ->get();

        return response()->json([
            'groups' => $rows->map(fn (MeetupGroup $group): array => $this->payload->group($group, null) + [
                'owner_name' => $group->owner?->name,
                'views_count' => (int) $group->views_count,
            ])->values(),
        ]);
    }

    public function events(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['nullable', 'in:'.implode(',', MeetupEvent::STATUSES)],
            'group_id' => ['nullable', 'integer'],
            'window' => ['nullable', 'in:upcoming,past'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);

        $rows = MeetupEvent::query()->with(['group', 'organizer'])
            ->when($validated['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->when($validated['group_id'] ?? null, fn ($q, $v) => $q->where('group_id', $v))
            ->when(($validated['window'] ?? 'upcoming') === 'upcoming', fn ($q) => $q->upcoming(), fn ($q) => $q->where('starts_at', '<', now()))
            ->orderBy('starts_at')
            ->limit((int) ($validated['limit'] ?? 50))
            ->get();

        return response()->json([
            'events' => $rows->map(fn (MeetupEvent $event): array => $this->payload->event($event, null))->values(),
        ]);
    }

    /**
     * Featuring a group puts it in the discovery feed ahead of the crowd, so the decision
     * is logged with the operator who made it.
     */
    public function feature(Request $request, MeetupGroup $group): JsonResponse
    {
        $validated = $request->validate(['featured' => ['required', 'boolean']]);
        $featured = filter_var($validated['featured'], FILTER_VALIDATE_BOOLEAN);

        $group->forceFill(['is_featured' => $featured])->save();
        $this->audit->log($featured ? 'meetup.group.featured' : 'meetup.group.unfeatured', $request->user(), $group);

        return response()->json(['group' => $this->payload->group($group, null, full: true)]);
    }

    /**
     * An operator retiring a group is different from an organiser archiving it: the roster
     * stays, the events stop, and the reason is recorded for whoever asks later.
     */
    public function retire(Request $request, MeetupGroup $group): JsonResponse
    {
        $validated = $request->validate(['reason' => ['nullable', 'string', 'max:300']]);
        $reason = $validated['reason'] ?? null;

        $group->forceFill([
            'status' => MeetupGroup::STATUS_ARCHIVED,
            'join_policy' => MeetupGroup::JOIN_CLOSED,
        ])->save();

        $cancelled = $group->events()->where('status', MeetupEvent::STATUS_PUBLISHED)
            ->where('starts_at', '>=', now())
            ->get();

        // Cancelled one at a time rather than in one bulk update: a retired group still
        // owes every held seat an explanation, and that is per-event work.
        foreach ($cancelled as $event) {
            $event->forceFill([
                'status' => MeetupEvent::STATUS_CANCELLED,
                'cancelled_at' => Carbon::now(),
                'cancellation_reason' => $reason,
            ])->save();

            $this->notifier->eventCancelled($event, $reason);
        }

        $this->counters->group($group);
        $this->audit->log('meetup.group.retired', $request->user(), $group, ['reason' => $reason]);

        return response()->json(['group' => $this->payload->group($group->fresh(), null, full: true)]);
    }

    public function removePost(Request $request, MeetupPost $post): JsonResponse
    {
        $validated = $request->validate(['reason' => ['nullable', 'string', 'max:300']]);

        $post->forceFill(['removed_at' => Carbon::now(), 'removed_by' => $request->user()->id])->save();
        $this->audit->log('meetup.post.operator_removed', $request->user(), $post->group, [
            'post' => $post->id,
            'reason' => $validated['reason'] ?? null,
        ]);

        return response()->json(['removed' => true]);
    }
}
