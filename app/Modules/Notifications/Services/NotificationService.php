<?php

namespace App\Modules\Notifications\Services;

use App\Modules\Integrations\Services\IntegrationEventBridge;
use App\Modules\Notifications\Events\NotificationCreated;
use App\Modules\Notifications\Models\UserNotification;
use App\Modules\Shared\Http\Concerns\BroadcastsSafely;
use App\Modules\Users\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

class NotificationService
{
    use BroadcastsSafely;

    public function __construct(
        private readonly IntegrationEventBridge $integrations,
        private readonly NotificationMailer $mailer,
    ) {}

    /**
     * Each recipient costs one synchronous broadcast; large fan-outs skip
     * realtime pings because the inbox refetches when it is opened.
     */
    private const REALTIME_FANOUT_LIMIT = 50;

    /**
     * @param  array<string, mixed>  $data
     */
    public function notify(
        User|int $user,
        string $type,
        string $title,
        ?string $body = null,
        array $data = [],
    ): ?UserNotification {
        try {
            $userId = $user instanceof User ? $user->id : $user;

            $notification = UserNotification::query()->create([
                'user_id' => $userId,
                'type' => $type,
                'title' => mb_substr($title, 0, 160),
                'body' => $body === null ? null : mb_substr($body, 0, 500),
                'data' => $data === [] ? null : $data,
            ]);

            $unread = UserNotification::query()
                ->where('user_id', $userId)
                ->whereNull('read_at')
                ->count();

            $this->broadcastSafely(new NotificationCreated($userId, $notification, $unread));

            $this->integrations->notification($notification, $userId);

            $this->mailer->send($notification);

            return $notification;
        } catch (\Throwable $exception) {
            Log::warning('In-app notification failed.', [
                'type' => $type,
                'error' => $exception->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * @param  iterable<int|User>  $users
     * @param  array<string, mixed>  $data
     */
    public function notifyMany(
        iterable $users,
        string $type,
        string $title,
        ?string $body = null,
        array $data = [],
    ): int {
        $ids = Collection::make($users)
            ->map(fn ($user) => $user instanceof User ? $user->id : (int) $user)
            ->filter(fn (int $id) => $id > 0)
            ->unique()
            ->values();

        if ($ids->isEmpty()) {
            return 0;
        }

        $now = now();

        try {
            foreach ($ids->chunk(500) as $chunk) {
                UserNotification::query()->insert($chunk->map(fn (int $id) => [
                    'user_id' => $id,
                    'type' => $type,
                    'title' => mb_substr($title, 0, 160),
                    'body' => $body === null ? null : mb_substr($body, 0, 500),
                    'data' => $data === [] ? null : json_encode($data),
                    'read_at' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->all());
            }

            if ($ids->count() <= self::REALTIME_FANOUT_LIMIT) {
                foreach ($ids as $id) {
                    $this->broadcastSafely(new NotificationCreated($id));
                }
            }

            $this->integrations->bulkNotification($ids->all(), $type, $title, $body, $data);
        } catch (\Throwable $exception) {
            Log::warning('Bulk in-app notification failed.', [
                'type' => $type,
                'error' => $exception->getMessage(),
            ]);
        }

        return $ids->count();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function notifyAdmins(
        string $type,
        string $title,
        ?string $body = null,
        array $data = [],
    ): int {
        $adminIds = User::query()
            ->where('is_admin', true)
            ->whereNull('banned_at')
            ->pluck('id');

        return $this->notifyMany($adminIds, $type, $title, $body, $data);
    }
}
