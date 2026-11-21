<?php

namespace App\Modules\Notifications\Http\Controllers;

use App\Modules\Notifications\Events\NotificationUpdated;
use App\Modules\Notifications\Http\Resources\NotificationResource;
use App\Modules\Notifications\Models\UserNotification;
use App\Modules\Notifications\Support\NotificationCategory;
use App\Modules\Shared\Http\Concerns\BroadcastsSafely;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

class NotificationController extends Controller
{
    use BroadcastsSafely;

    public function index(Request $request): JsonResponse
    {
        $validated = $this->validatedFilters($request);

        $user = $request->user();
        $limit = (int) ($validated['limit'] ?? config('atutu.notifications.feed_limit', 30));

        $query = $this->filtered($user->userNotifications()->getQuery(), $validated)
            ->latest('id');

        if (isset($validated['before_id'])) {
            $query->where('id', '<', $validated['before_id']);
        }

        $notifications = $query->limit($limit + 1)->get();
        $hasMore = $notifications->count() > $limit;

        $payload = [
            'data' => $notifications
                ->take($limit)
                ->map(fn (UserNotification $notification) => (new NotificationResource($notification))->resolve($request))
                ->values()
                ->all(),
            'has_more' => $hasMore,
            'unread_count' => $this->countUnread($request),
            'filters' => [
                'state' => $validated['state'] ?? 'all',
                'group' => $validated['group'] ?? 'all',
                'type' => $validated['type'] ?? null,
            ],
        ];

        if (filter_var($validated['with_counts'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $payload['counts'] = $this->buildCounts($user);
        }

        return response()->json($payload);
    }

    /**
     * Per-group and per-type tallies for the inbox filter chips. Counts cover
     * the whole inbox so chip badges stay stable while the feed is filtered;
     * each entry carries both totals and unread so a chip can show either.
     */
    public function counts(Request $request): JsonResponse
    {
        return response()->json($this->buildCounts($request->user()));
    }

    public function unreadCount(Request $request): JsonResponse
    {
        return response()->json([
            'unread_count' => $this->countUnread($request),
        ]);
    }

    public function show(Request $request, UserNotification $notification): JsonResponse
    {
        $this->assertOwner($request, $notification);
        $this->markAsRead($request, $notification);

        return response()->json((new NotificationResource($notification->refresh()))->resolve($request));
    }

    public function markRead(Request $request, UserNotification $notification): JsonResponse
    {
        $this->assertOwner($request, $notification);
        $this->markAsRead($request, $notification);

        return response()->json((new NotificationResource($notification->refresh()))->resolve($request));
    }

    public function markAllRead(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'group' => ['nullable', 'string', Rule::in(array_merge(['all'], NotificationCategory::GROUPS))],
            'type' => ['nullable', 'string', 'max:60'],
        ]);

        $group = $validated['group'] ?? 'all';
        $type = $validated['type'] ?? null;

        $query = $request->user()->userNotifications()
            ->whereNull('read_at');

        if (is_string($type) && $type !== '') {
            $query->where('type', $type);
        } elseif ($group !== 'all') {
            NotificationCategory::applyGroup($query, $group);
        }

        $updated = $query->update(['read_at' => now()]);
        $remaining = $this->countUnread($request);

        if ($updated > 0) {
            $this->broadcastSafely(new NotificationUpdated(
                $request->user()->id,
                'read_all',
                null,
                $remaining,
            ));
        }

        return response()->json([
            'updated' => $updated,
            'unread_count' => $remaining,
            'group' => $group,
            'type' => $type,
        ]);
    }

    public function destroy(Request $request, UserNotification $notification): Response
    {
        $this->assertOwner($request, $notification);

        $userId = $notification->user_id;
        $notificationId = $notification->id;

        $notification->delete();

        $this->broadcastSafely(new NotificationUpdated(
            $userId,
            'deleted',
            $notificationId,
            $this->countUnread($request),
        ));

        return response()->noContent();
    }

    /**
     * @return array<string, mixed>
     */
    private function validatedFilters(Request $request): array
    {
        $validated = $request->validate([
            'unread' => ['nullable', 'boolean'],
            'state' => ['nullable', 'string', Rule::in(['all', 'unread', 'read'])],
            'group' => ['nullable', 'string', Rule::in(array_merge(['all'], NotificationCategory::GROUPS))],
            'type' => ['nullable', 'string', 'max:60'],
            'before_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
            'with_counts' => ['nullable', 'boolean'],
        ]);

        if (! isset($validated['state']) && filter_var($validated['unread'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $validated['state'] = 'unread';
        }

        return $validated;
    }

    /**
     * @param  Builder<UserNotification>  $query
     * @param  array<string, mixed>  $filters
     * @return Builder<UserNotification>
     */
    private function filtered(Builder $query, array $filters): Builder
    {
        $state = $filters['state'] ?? 'all';

        if ($state === 'unread') {
            $query->whereNull('read_at');
        } elseif ($state === 'read') {
            $query->whereNotNull('read_at');
        }

        $group = $filters['group'] ?? 'all';

        if ($group !== 'all') {
            NotificationCategory::applyGroup($query, $group);
        }

        $type = $filters['type'] ?? null;

        if (is_string($type) && $type !== '') {
            $query->where('type', $type);
        }

        return $query;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildCounts($user): array
    {
        $rows = $user->userNotifications()
            ->selectRaw('type, COUNT(*) as total, SUM(CASE WHEN read_at IS NULL THEN 1 ELSE 0 END) as unread')
            ->groupBy('type')
            ->get();

        $groups = [];

        foreach (NotificationCategory::GROUPS as $group) {
            $groups[$group] = ['total' => 0, 'unread' => 0];
        }

        $types = [];
        $total = 0;
        $unreadTotal = 0;

        foreach ($rows as $row) {
            $type = (string) $row->type;
            $group = NotificationCategory::for($type);
            $typeTotal = (int) $row->total;
            $typeUnread = (int) $row->unread;

            $groups[$group]['total'] += $typeTotal;
            $groups[$group]['unread'] += $typeUnread;
            $total += $typeTotal;
            $unreadTotal += $typeUnread;

            $types[] = [
                'type' => $type,
                'group' => $group,
                'total' => $typeTotal,
                'unread' => $typeUnread,
            ];
        }

        usort($types, fn (array $a, array $b) => $b['total'] <=> $a['total']);

        return [
            'total' => $total,
            'unread' => $unreadTotal,
            'read' => $total - $unreadTotal,
            'groups' => $groups,
            'types' => $types,
        ];
    }

    private function markAsRead(Request $request, UserNotification $notification): void
    {
        if ($notification->read_at !== null) {
            return;
        }

        $notification->forceFill(['read_at' => now()])->save();

        $this->broadcastSafely(new NotificationUpdated(
            $notification->user_id,
            'read',
            $notification->id,
            $this->countUnread($request),
            $notification,
        ));
    }

    private function countUnread(Request $request): int
    {
        return $request->user()->userNotifications()->whereNull('read_at')->count();
    }

    private function assertOwner(Request $request, UserNotification $notification): void
    {
        if ($notification->user_id !== $request->user()->id) {
            abort(404);
        }
    }
}
