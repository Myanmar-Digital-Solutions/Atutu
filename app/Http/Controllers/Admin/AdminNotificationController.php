<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\InteractsWithAdminPanel;
use App\Modules\Integrations\Push\Models\DeviceToken;
use App\Modules\Notifications\Models\UserNotification;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminNotificationController extends Controller
{
    use InteractsWithAdminPanel;

    public function index(Request $request): View
    {
        $types = $this->typeOptions();

        $total = UserNotification::query()->count();
        $read = UserNotification::query()->whereNotNull('read_at')->count();

        $stats = [
            'total' => $total,
            'unread' => UserNotification::query()->whereNull('read_at')->count(),
            'read' => $read,
            'today' => UserNotification::query()->where('created_at', '>=', now()->startOfDay())->count(),
            'types' => $types->count(),
            'recipients' => UserNotification::query()->distinct()->count('user_id'),
            'read_rate' => $total > 0 ? (int) round($read / $total * 100) : 0,
        ];

        $typeBreakdown = UserNotification::query()
            ->selectRaw('type, COUNT(*) as total')
            ->whereNotNull('type')
            ->groupBy('type')
            ->orderByDesc('total')
            ->take(10)
            ->pluck('total', 'type')
            ->map(fn ($count, $key) => ['label' => (string) $key, 'value' => (int) $count])
            ->values();

        $series = $this->dailySeries($request, 'user_notifications', 'created_at', 'COUNT(*)', 14);

        $recentNotifications = UserNotification::query()
            ->with('user')
            ->orderByDesc('id')
            ->take(6)
            ->get();

        return view('admin.notifications.index', compact(
            'types',
            'stats',
            'typeBreakdown',
            'series',
            'recentNotifications',
        ));
    }

    public function feed(Request $request): View
    {
        return $this->feedView($request, 'all');
    }

    public function deliveries(Request $request): View
    {
        $devices = DeviceToken::query()->count();
        $reachable = DeviceToken::query()
            ->where('last_used_at', '>=', now()->subDays(30))
            ->count();
        $failing = DeviceToken::query()->whereNotNull('last_error_at')->count();

        $platforms = DeviceToken::query()
            ->selectRaw('platform, COUNT(*) as total')
            ->groupBy('platform')
            ->orderByDesc('total')
            ->pluck('total', 'platform')
            ->map(fn ($count, $platform) => ['label' => ucfirst((string) $platform), 'value' => (int) $count])
            ->values();

        $mailEnabled = (bool) config('atutu.notifications.channels.mail.enabled', false);
        $pushDriver = (string) config('services.push.driver', 'log');

        $stats = [
            'devices' => $devices,
            'reachable' => $reachable,
            'failing' => $failing,
            'reach_rate' => $devices > 0 ? (int) round($reachable / $devices * 100) : 0,
            'mail' => $mailEnabled,
            'push_driver' => $pushDriver,
            'broadcast' => (string) (config('broadcasting.default') ?: 'null'),
            'queue' => (string) config('queue.default', 'sync'),
        ];

        $channels = [
            [
                'name' => 'In-app inbox',
                'status' => 'active',
                'detail' => 'Stored in user_notifications and returned by /api/notifications.',
            ],
            [
                'name' => 'Realtime broadcast',
                'status' => $stats['broadcast'] === 'null' ? 'off' : 'active',
                'detail' => 'Driver: '.$stats['broadcast'].'. Fan-out above 50 recipients skips pings.',
            ],
            [
                'name' => 'Push notifications',
                'status' => $pushDriver === 'log' ? 'log' : ($failing > 0 ? 'degraded' : 'active'),
                'detail' => 'Driver: '.$pushDriver.'. '.number_format($devices).' registered device(s).',
            ],
            [
                'name' => 'Email mirror',
                'status' => $mailEnabled ? 'active' : 'off',
                'detail' => $mailEnabled
                    ? 'Enabled through ATUTU_NOTIFY_MAIL; sends to members with an email on file.'
                    : 'Disabled; enable ATUTU_NOTIFY_MAIL to mirror notifications by email.',
            ],
        ];

        $failures = DeviceToken::query()
            ->with('user')
            ->whereNotNull('last_error_at')
            ->orderByDesc('last_error_at')
            ->take(8)
            ->get();

        $volume = UserNotification::query()
            ->selectRaw('type, COUNT(*) as total, SUM(CASE WHEN read_at IS NULL THEN 1 ELSE 0 END) as unread')
            ->where('created_at', '>=', now()->subDays(7))
            ->groupBy('type')
            ->orderByDesc('total')
            ->take(10)
            ->get();

        $series = $this->dailySeries($request, 'user_notifications', 'created_at', 'COUNT(*)', 14);

        return view('admin.notifications.deliveries', compact(
            'stats',
            'platforms',
            'channels',
            'failures',
            'volume',
            'series',
        ));
    }

    public function unread(Request $request): View
    {
        return $this->feedView($request, 'unread');
    }

    public function recipients(Request $request): View
    {
        $search = trim((string) $request->query('q'));

        [$sort, $column, $direction] = $this->resolveSort($request, [
            'total' => 'total',
            'unread' => 'unread',
            'recent' => 'last_sent_at',
        ], 'total');

        $recipients = UserNotification::query()
            ->with('user')
            ->selectRaw('user_id, COUNT(*) as total, SUM(CASE WHEN read_at IS NULL THEN 1 ELSE 0 END) as unread, MAX(created_at) as last_sent_at')
            ->when($search !== '', fn (Builder $query) => $query->whereHas(
                'user',
                fn (Builder $query) => $query->matchingSearch($search),
            ))
            ->groupBy('user_id')
            ->orderBy($column, $direction)
            ->orderByDesc('user_id')
            ->paginate(100)
            ->withQueryString();

        $deliveries = UserNotification::query()->count();
        $recipientCount = UserNotification::query()->distinct()->count('user_id');
        $highest = UserNotification::query()
            ->selectRaw('COUNT(*) as aggregate')
            ->groupBy('user_id')
            ->orderByDesc('aggregate')
            ->value('aggregate');

        $stats = [
            'recipients' => $recipientCount,
            'deliveries' => $deliveries,
            'average' => $recipientCount > 0 ? (int) round($deliveries / $recipientCount) : 0,
            'highest' => (int) ($highest ?? 0),
        ];

        return view('admin.notifications.recipients', compact('recipients', 'stats', 'search', 'sort'));
    }

    public function types(Request $request): View
    {
        $search = trim((string) $request->query('q'));

        [$sort, $column, $direction] = $this->resolveSort($request, [
            'total' => 'total',
            'unread' => 'unread',
            'recent' => 'last_sent_at',
            'name' => 'type',
        ], 'total');

        $types = UserNotification::query()
            ->selectRaw('type, COUNT(*) as total, SUM(CASE WHEN read_at IS NULL THEN 1 ELSE 0 END) as unread, COUNT(DISTINCT user_id) as recipients, MAX(created_at) as last_sent_at')
            ->whereNotNull('type')
            ->when($search !== '', fn (Builder $query) => $query->where('type', 'like', "%{$search}%"))
            ->groupBy('type')
            ->orderBy($column, $direction)
            ->paginate(100)
            ->withQueryString();

        $topType = UserNotification::query()
            ->selectRaw('type, COUNT(*) as total')
            ->whereNotNull('type')
            ->groupBy('type')
            ->orderByDesc('total')
            ->first();

        $stats = [
            'types' => UserNotification::query()->distinct()->count('type'),
            'deliveries' => UserNotification::query()->count(),
            'today' => UserNotification::query()
                ->whereNotNull('type')
                ->where('created_at', '>=', now()->startOfDay())
                ->distinct()
                ->count('type'),
            'top' => $topType?->type ?? '—',
            'top_total' => (int) ($topType?->total ?? 0),
        ];

        return view('admin.notifications.types', compact('types', 'stats', 'search', 'sort'));
    }

    public function compose(): View
    {
        $broadcasts = UserNotification::query()
            ->where('data->source', 'admin_broadcast');

        $stats = [
            'deliveries' => (clone $broadcasts)->count(),
            'recipients' => (clone $broadcasts)->distinct()->count('user_id'),
            'last' => (clone $broadcasts)->max('created_at'),
        ];

        $recentBroadcasts = $broadcasts
            ->selectRaw('type, title, body, MIN(created_at) as sent_at, COUNT(*) as recipients')
            ->groupBy('type', 'title', 'body')
            ->orderByDesc('sent_at')
            ->paginate(10);

        $types = $this->typeOptions();

        return view('admin.notifications.broadcast', compact('stats', 'recentBroadcasts', 'types'));
    }

    public function exportList(Request $request, AuditLogger $audit): StreamedResponse
    {
        $search = trim((string) $request->query('q'));
        $type = (string) $request->query('type', 'all');
        $state = (string) $request->query('state', 'all');
        $userId = (int) $request->query('user', 0);

        $rows = $this->filteredNotifications($request, $search, $type, $state, $userId)
            ->orderByDesc('id')
            ->cursor()
            ->map(fn (UserNotification $notification) => [
                $notification->id,
                $notification->user_id,
                $notification->user?->displayName(),
                $notification->type,
                $notification->title,
                $notification->body,
                $notification->read_at ? 'read' : 'unread',
                optional($notification->read_at)->toDateTimeString(),
                optional($notification->created_at)->toDateTimeString(),
            ]);

        $audit->log('admin.notifications_exported', $request->user(), null, [
            'type' => $type,
            'state' => $state,
            'user_id' => $userId > 0 ? $userId : null,
        ]);

        return $this->csvDownload(
            'atutu-notifications-'.now()->format('Ymd-His').'.csv',
            ['ID', 'Member ID', 'Recipient', 'Type', 'Title', 'Body', 'State', 'Read at', 'Created'],
            $rows,
        );
    }

    private function feedView(Request $request, string $mode): View
    {
        $search = trim((string) $request->query('q'));
        $type = (string) $request->query('type', 'all');
        $state = $mode === 'unread' ? 'unread' : (string) $request->query('state', 'all');
        $userId = (int) $request->query('user', 0);

        if (! in_array($state, ['all', 'unread', 'read'], true)) {
            $state = 'all';
        }

        [$sort] = $this->resolveSort($request, ['newest' => 'id', 'oldest' => 'id'], 'newest');

        $notifications = $this->filteredNotifications($request, $search, $type, $state, $userId)
            ->when($sort === 'oldest', fn (Builder $q) => $q->orderBy('id'))
            ->when($sort === 'newest', fn (Builder $q) => $q->orderByDesc('id'))
            ->paginate(100)
            ->withQueryString();

        $total = UserNotification::query()->count();
        $read = UserNotification::query()->whereNotNull('read_at')->count();

        $stats = [
            'total' => $total,
            'unread' => UserNotification::query()->whereNull('read_at')->count(),
            'read' => $read,
            'today' => UserNotification::query()->where('created_at', '>=', now()->startOfDay())->count(),
            'read_rate' => $total > 0 ? (int) round($read / $total * 100) : 0,
        ];

        $recipient = $userId > 0 ? User::query()->find($userId) : null;

        return view('admin.notifications.feed', [
            'notifications' => $notifications,
            'types' => $this->typeOptions(),
            'search' => $search,
            'type' => $type,
            'state' => $state,
            'userId' => $userId,
            'recipient' => $recipient,
            'sort' => $sort,
            'stats' => $stats,
            'mode' => $mode,
            'formAction' => $mode === 'unread'
                ? route('admin.notifications.unread')
                : route('admin.notifications.feed'),
        ]);
    }

    /**
     * @return Builder<UserNotification>
     */
    private function filteredNotifications(
        Request $request,
        string $search,
        string $type,
        string $state,
        int $userId = 0,
    ): Builder {
        $query = UserNotification::query()
            ->with('user')
            ->when($userId > 0, fn (Builder $query) => $query->where('user_id', $userId))
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $query) use ($search): void {
                    $query->where('title', 'like', "%{$search}%")
                        ->orWhere('body', 'like', "%{$search}%")
                        ->orWhereHas('user', function (Builder $query) use ($search): void {
                            $query->matchingSearch($search);
                        });
                });
            })
            ->when($type !== 'all', fn (Builder $query) => $query->where('type', $type))
            ->when($state === 'unread', fn (Builder $query) => $query->whereNull('read_at'))
            ->when($state === 'read', fn (Builder $query) => $query->whereNotNull('read_at'));

        return $this->applyDateRange($query, $request, 'created_at');
    }

    /**
     * @return Collection<int, string>
     */
    private function typeOptions(): Collection
    {
        return UserNotification::query()
            ->select('type')
            ->whereNotNull('type')
            ->distinct()
            ->orderBy('type')
            ->pluck('type');
    }

    public function bulk(Request $request, AuditLogger $audit): RedirectResponse
    {
        $validated = $request->validate([
            'action' => ['required', 'in:read,unread,delete'],
            'ids' => ['required', 'array', 'min:1', 'max:200'],
            'ids.*' => ['integer'],
        ]);

        $ids = $this->selectedIds($request);

        if ($validated['action'] === 'delete') {
            $count = UserNotification::query()->whereKey($ids)->delete();
        } elseif ($validated['action'] === 'read') {
            $count = UserNotification::query()->whereKey($ids)->whereNull('read_at')->update(['read_at' => now()]);
        } else {
            $count = UserNotification::query()->whereKey($ids)->whereNotNull('read_at')->update(['read_at' => null]);
        }

        $audit->log('admin.notifications_bulk', $request->user(), null, [
            'action' => $validated['action'],
            'count' => $count,
        ]);

        return back()->with('status', ucfirst($validated['action']).' applied to '.number_format($count).' notification(s).');
    }

    public function destroy(Request $request, UserNotification $notification, AuditLogger $audit): RedirectResponse
    {
        $audit->log('admin.notification_deleted', $request->user(), $notification, [
            'type' => $notification->type,
            'user_id' => $notification->user_id,
        ]);

        $notification->delete();

        return back()->with('status', 'Notification removed from the feed.');
    }

    public function broadcast(
        Request $request,
        NotificationService $notifications,
        AuditLogger $audit,
    ): RedirectResponse {
        $validated = $request->validate([
            'audience' => ['required', Rule::in(['all', 'user'])],
            'user_id' => ['nullable', 'integer', 'exists:users,id', 'required_if:audience,user'],
            'type' => ['required', 'string', 'max:60', 'regex:/^[a-z0-9._-]+$/'],
            'title' => ['required', 'string', 'max:160'],
            'body' => ['nullable', 'string', 'max:500'],
        ]);

        if ($validated['audience'] === 'user') {
            $user = User::query()->findOrFail((int) $validated['user_id']);
            $delivered = $notifications->notify(
                $user,
                $validated['type'],
                $validated['title'],
                $validated['body'] ?? null,
                ['source' => 'admin_broadcast'],
            );
            $sent = $delivered?->wasRecentlyCreated ? 1 : 0;
        } else {
            $ids = User::query()
                ->whereNull('banned_at')
                ->whereKeyNot($request->user()->id)
                ->pluck('id');

            $sent = $notifications->notifyMany(
                $ids,
                $validated['type'],
                $validated['title'],
                $validated['body'] ?? null,
                ['source' => 'admin_broadcast'],
            );
        }

        $audit->log('admin.notification_broadcast', $request->user(), null, [
            'audience' => $validated['audience'],
            'user_id' => $validated['user_id'] ?? null,
            'type' => $validated['type'],
            'recipients' => $sent,
        ]);

        return redirect()
            ->route('admin.notifications.compose')
            ->with('status', $sent > 0
                ? 'Notification delivered to '.number_format($sent).' recipient(s).'
                : 'Everyone in that audience already has this notification today, so nothing was pushed again.');
    }
}
