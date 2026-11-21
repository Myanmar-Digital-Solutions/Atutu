<?php

namespace App\Modules\Integrations\Services;

use App\Modules\Integrations\Push\Jobs\SendPushNotification;
use App\Modules\Integrations\Push\Models\DeviceToken;
use App\Modules\Integrations\Webhooks\WebhookDispatcher;
use App\Modules\Notifications\Models\UserNotification;
use App\Modules\Notifications\Support\NotificationTarget;
use App\Modules\Users\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Forwards business notifications to the outbound integration surfaces:
 * signed webhooks for partners and FCM pushes for the recipient device.
 *
 * Chat and call notifications stay on their dedicated listeners so these
 * events are not delivered twice.
 */
class IntegrationEventBridge
{
    /**
     * @var list<string>
     */
    private const EXCLUDED_TYPES = ['message', 'call'];

    private const PAYLOAD_USER_LIMIT = 100;

    private const PUSH_RECIPIENT_LIMIT = 100;

    public function __construct(private readonly WebhookDispatcher $webhooks) {}

    public function notification(UserNotification $notification, int $userId): void
    {
        if ($this->isExcluded($notification->type)) {
            return;
        }

        $data = is_array($notification->data) ? $notification->data : [];

        try {
            $this->webhooks->dispatch($notification->type, [
                'notification_id' => $notification->id,
                'user_id' => $userId,
                'type' => $notification->type,
                'title' => $notification->title,
                'body' => $notification->body,
                'data' => $data,
                'created_at' => optional($notification->created_at)->toIso8601String(),
            ]);

            $this->pushToUsers(
                [$userId],
                $notification->type,
                $notification->title,
                $notification->body,
                $data,
                $notification->id,
            );
        } catch (\Throwable $exception) {
            $this->logFailure($notification->type, $exception);
        }
    }

    /**
     * Bulk notifications keep one webhook event (recipient ids capped) but push
     * each opted-in device, capped so a large fan-out cannot monopolise a worker.
     *
     * @param  iterable<int>  $userIds
     * @param  array<string, mixed>  $data
     */
    public function bulkNotification(
        iterable $userIds,
        string $type,
        string $title,
        ?string $body,
        array $data = [],
    ): void {
        if ($this->isExcluded($type)) {
            return;
        }

        $ids = Collection::make($userIds)
            ->map(fn ($id) => (int) $id)
            ->filter(fn (int $id) => $id > 0)
            ->unique()
            ->values();

        if ($ids->isEmpty()) {
            return;
        }

        try {
            $this->webhooks->dispatch($type, [
                'user_ids' => $ids->take(self::PAYLOAD_USER_LIMIT)->all(),
                'recipient_count' => $ids->count(),
                'type' => $type,
                'title' => $title,
                'body' => $body,
                'data' => $data,
                'created_at' => now()->toIso8601String(),
            ]);

            $this->pushToUsers(
                $ids->take(self::PUSH_RECIPIENT_LIMIT)->all(),
                $type,
                $title,
                $body,
                $data,
                null,
            );
        } catch (\Throwable $exception) {
            $this->logFailure($type, $exception);
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function event(string $event, array $payload): void
    {
        try {
            $this->webhooks->dispatch($event, $payload);
        } catch (\Throwable $exception) {
            $this->logFailure($event, $exception);
        }
    }

    /**
     * @param  list<int>  $userIds
     * @param  array<string, mixed>  $data
     */
    private function pushToUsers(
        array $userIds,
        string $type,
        string $title,
        ?string $body,
        array $data,
        ?int $notificationId,
    ): void {
        $users = User::query()
            ->whereIn('id', $userIds)
            ->where('push_notifications', true)
            ->get();

        if ($users->isEmpty()) {
            return;
        }

        $tokensByUser = DeviceToken::query()
            ->whereIn('user_id', $users->pluck('id'))
            ->get()
            ->groupBy('user_id');

        $previewTokens = [];
        $hiddenTokens = [];

        foreach ($users as $user) {
            $tokens = $tokensByUser->get($user->id, collect())
                ->pluck('token')
                ->all();

            if ($tokens === []) {
                continue;
            }

            if ((bool) $user->push_previews) {
                $previewTokens = array_merge($previewTokens, $tokens);
            } else {
                $hiddenTokens = array_merge($hiddenTokens, $tokens);
            }
        }

        if ($previewTokens === [] && $hiddenTokens === []) {
            return;
        }

        $pushData = $this->pushData($type, $data, $notificationId);

        if ($previewTokens !== []) {
            SendPushNotification::dispatch(
                $previewTokens,
                mb_substr($title, 0, 120),
                mb_substr($body ?? '', 0, 140),
                $pushData,
            );
        }

        if ($hiddenTokens !== []) {
            SendPushNotification::dispatch(
                $hiddenTokens,
                mb_substr($title, 0, 120),
                'Open Atutu to view details.',
                $pushData,
            );
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, string|int>
     */
    private function pushData(string $type, array $data, ?int $notificationId): array
    {
        $target = NotificationTarget::forType($type, $data);
        $payload = [
            'type' => $type,
            'screen' => $target['screen'],
            // The service worker reads this to open the linked screen when the
            // member taps a system notification.
            'target' => json_encode($target, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        ];

        if ($notificationId !== null) {
            $payload['notification_id'] = $notificationId;
        }

        foreach ($target['params'] as $key => $value) {
            if (is_scalar($value)) {
                $payload[$key] = $value;
            }
        }

        return $payload;
    }

    private function isExcluded(string $type): bool
    {
        return in_array($type, self::EXCLUDED_TYPES, true);
    }

    private function logFailure(string $event, \Throwable $exception): void
    {
        Log::warning('Integration event failed.', [
            'event' => $event,
            'error' => $exception->getMessage(),
        ]);
    }
}
