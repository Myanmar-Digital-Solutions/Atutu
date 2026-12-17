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
     * The inbox row for this notification. Repeating the same delivery returns
     * the row that already exists and pushes nothing again; null is only a real
     * failure.
     *
     * @param  array<string, mixed>  $data
     */
    public function notify(
        User|int $user,
        string $type,
        string $title,
        ?string $body = null,
        array $data = [],
        ?string $dedupeKey = null,
    ): ?UserNotification {
        $userId = $user instanceof User ? $user->id : $user;
        $title = mb_substr($title, 0, 160);
        $body = $body === null ? null : mb_substr($body, 0, 500);
        $key = $this->dedupeKey($type, $title, $body, $data, $dedupeKey);

        try {
            $notification = UserNotification::query()->create([
                'user_id' => $userId,
                'type' => $type,
                'title' => $title,
                'body' => $body,
                'data' => $data === [] ? null : $data,
                'dedupe_key' => $key,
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
            $already = $this->alreadyDeliveredRow($exception, $userId, $key);

            if ($already !== null) {
                return $already;
            }

            Log::warning('In-app notification failed.', [
                'type' => $type,
                'error' => $exception->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * The number of recipients that had not already been given this
     * notification; anyone holding it is skipped by inbox, push and webhook.
     *
     * @param  iterable<int|User>  $users
     * @param  array<string, mixed>  $data
     */
    public function notifyMany(
        iterable $users,
        string $type,
        string $title,
        ?string $body = null,
        array $data = [],
        ?string $dedupeKey = null,
    ): int {
        $ids = Collection::make($users)
            ->map(fn ($user) => $user instanceof User ? $user->id : (int) $user)
            ->filter(fn (int $id) => $id > 0)
            ->unique()
            ->values();

        if ($ids->isEmpty()) {
            return 0;
        }

        $title = mb_substr($title, 0, 160);
        $body = $body === null ? null : mb_substr($body, 0, 500);
        $key = $this->dedupeKey($type, $title, $body, $data, $dedupeKey);
        $now = now();
        $delivered = 0;

        try {
            $recipients = $ids->diff($this->alreadyDelivered($ids, $key))->values();

            if ($recipients->isEmpty()) {
                return 0;
            }

            foreach ($recipients->chunk(500) as $chunk) {
                UserNotification::query()->insertOrIgnore($chunk->map(fn (int $id) => [
                    'user_id' => $id,
                    'type' => $type,
                    'title' => $title,
                    'body' => $body,
                    'data' => $data === [] ? null : json_encode($data),
                    'dedupe_key' => $key,
                    'read_at' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->all());
            }

            $delivered = $recipients->count();

            if ($delivered <= self::REALTIME_FANOUT_LIMIT) {
                $this->broadcastBulkRows($recipients, $key);
            }

            $this->integrations->bulkNotification($recipients->all(), $type, $title, $body, $data);
        } catch (\Throwable $exception) {
            Log::warning('Bulk in-app notification failed.', [
                'type' => $type,
                'error' => $exception->getMessage(),
            ]);
        }

        return $delivered;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function notifyAdmins(
        string $type,
        string $title,
        ?string $body = null,
        array $data = [],
        ?string $dedupeKey = null,
    ): int {
        $adminIds = User::query()
            ->where('is_admin', true)
            ->whereNull('banned_at')
            ->pluck('id');

        return $this->notifyMany($adminIds, $type, $title, $body, $data, $dedupeKey);
    }

    /**
     * One key per recipient and notification. A caller that names the business
     * event behind the notice passes its own key, which stays folded forever;
     * without one the content is fingerprinted within the delivery day, so a
     * replayed click or queue job is suppressed while a genuine daily reminder
     * still reaches the member again.
     *
     * @param  array<string, mixed>  $data
     */
    private function dedupeKey(string $type, string $title, ?string $body, array $data, ?string $dedupeKey): string
    {
        $explicit = $dedupeKey === null ? '' : trim($dedupeKey);

        $material = $explicit === ''
            ? $type.'|'.$title.'|'.($body ?? '').'|'.$this->fingerprint($data).'|'.now()->toDateString()
            : $type.'|'.$explicit;

        return hash('sha256', $material);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function fingerprint(array $data): string
    {
        return (string) json_encode($this->sorted($data));
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    private function sorted(array $data): array
    {
        ksort($data);

        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = $this->sorted($value);
            } elseif ($value instanceof \DateTimeInterface) {
                $data[$key] = $value->format('c');
            }
        }

        return $data;
    }

    /**
     * Push each row this batch actually created, so a bulk recipient gets the
     * same banner a one-to-one recipient does instead of a bare "something
     * changed" ping. Above the fan-out limit nothing is pushed and the inbox
     * refetches when it opens.
     *
     * @param  Collection<int>  $recipients
     */
    private function broadcastBulkRows(Collection $recipients, string $key): void
    {
        $rows = UserNotification::query()
            ->where('dedupe_key', $key)
            ->whereIn('user_id', $recipients)
            ->orderBy('id')
            ->get();

        if ($rows->isEmpty()) {
            return;
        }

        $unread = UserNotification::query()
            ->selectRaw('user_id, COUNT(*) AS aggregate')
            ->whereIn('user_id', $recipients)
            ->whereNull('read_at')
            ->groupBy('user_id')
            ->pluck('aggregate', 'user_id');

        foreach ($rows as $row) {
            $this->broadcastSafely(new NotificationCreated(
                (int) $row->user_id,
                $row,
                (int) $unread->get($row->user_id, 0),
            ));
        }
    }

    /**
     * Recipients of this batch who already hold the same notification.
     *
     * @param  Collection<int>  $ids
     * @return Collection<int>
     */
    private function alreadyDelivered(Collection $ids, string $key): Collection
    {
        return $ids
            ->chunk(1000)
            ->flatMap(fn (Collection $chunk) => UserNotification::query()
                ->where('dedupe_key', $key)
                ->whereIn('user_id', $chunk)
                ->pluck('user_id')
                ->map(fn ($id) => (int) $id))
            ->values();
    }

    private function alreadyDeliveredRow(\Throwable $exception, int $userId, string $key): ?UserNotification
    {
        // MySQL names the index and SQLite the columns in a clash message, and
        // both wordings are narrower than SQLSTATE 23000, which a foreign key
        // failure also raises.
        $message = $exception->getMessage();

        if (! str_contains($message, 'Duplicate entry') && ! str_contains($message, 'UNIQUE constraint failed')) {
            return null;
        }

        return UserNotification::query()
            ->where('user_id', $userId)
            ->where('dedupe_key', $key)
            ->first();
    }
}
