<?php

namespace App\Modules\Notifications\Http\Controllers;

use App\Modules\Notifications\Events\NotificationUpdated;
use App\Modules\Notifications\Models\UserNotification;
use App\Modules\Notifications\Support\BackOfficeLink;
use App\Modules\Shared\Http\Concerns\BroadcastsSafely;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The inbox a desk surface reads when its socket says something changed.
 *
 * A bulk fan-out is broadcast as a bare ping with no row attached, because one
 * synchronous broadcast per recipient does not scale, so the bell answers that ping
 * by refetching here. Reads are broadcast back on the same channel the ping arrived
 * on, which is what keeps a second tab, or the member app of the same person, in step.
 */
class BackOfficeNotificationController extends Controller
{
    use BroadcastsSafely;

    private const LIMIT = 30;

    public function index(Request $request): JsonResponse
    {
        $surface = $this->surface($request);

        $rows = $request->user()->userNotifications()
            ->when($request->boolean('unread'), fn ($query) => $query->whereNull('read_at'))
            ->latest('id')
            ->limit(self::LIMIT + 1)
            ->get();

        return response()->json([
            'data' => $rows->take(self::LIMIT)
                ->map(fn (UserNotification $notification) => $this->payload($notification, $surface))
                ->values()
                ->all(),
            'has_more' => $rows->count() > self::LIMIT,
            'unread_count' => $this->countUnread($request),
            'surface' => $surface,
        ]);
    }

    public function read(Request $request, UserNotification $notification): JsonResponse
    {
        if ($notification->user_id !== $request->user()->id) {
            abort(404);
        }

        if ($notification->read_at === null) {
            $notification->forceFill(['read_at' => now()])->save();

            $this->broadcastSafely(new NotificationUpdated(
                $notification->user_id,
                'read',
                $notification->id,
                $this->countUnread($request),
                $notification,
            ));
        }

        return response()->json(['unread_count' => $this->countUnread($request)]);
    }

    public function readAll(Request $request): JsonResponse
    {
        $updated = $request->user()->userNotifications()
            ->whereNull('read_at')
            ->update(['read_at' => now()]);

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
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(UserNotification $notification, string $surface): array
    {
        return [
            'id' => $notification->id,
            'type' => $notification->type,
            'title' => $notification->title,
            'body' => $notification->body,
            'is_read' => $notification->isRead(),
            'ago' => $notification->created_at?->diffForHumans(),
            'url' => BackOfficeLink::for($notification, $surface),
        ];
    }

    private function surface(Request $request): string
    {
        return (string) $request->route('surface');
    }

    private function countUnread(Request $request): int
    {
        return $request->user()->userNotifications()->whereNull('read_at')->count();
    }
}
