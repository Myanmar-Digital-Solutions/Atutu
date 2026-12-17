<?php

namespace App\Modules\Integrations\Listeners;

use App\Modules\Integrations\Push\Jobs\SendWebPushNotification;
use App\Modules\Notifications\Events\NotificationCreated;
use App\Modules\Notifications\Models\UserNotification;
use App\Modules\Notifications\Support\NotificationTarget;

/**
 * The browser is a device like any other, so each inbox row also goes to the
 * member's registered service workers. A bulk fan-out pushes a bare ping with
 * no row to show, and that stays on the socket.
 */
class SendWebPushOnNotificationCreated
{
    public function handle(NotificationCreated $event): void
    {
        $notification = $event->notification;

        if ($notification === null) {
            return;
        }

        SendWebPushNotification::dispatch(
            [(int) $notification->user_id],
            $notification->title,
            $notification->body,
            $this->payload($notification),
        );
    }

    /**
     * @return array<string, string|int>
     */
    private function payload(UserNotification $notification): array
    {
        $target = NotificationTarget::for($notification);

        $payload = [
            'type' => $notification->type,
            'screen' => $target['screen'],
            // The service worker reads this to open the linked screen when the
            // member taps the banner.
            'target' => json_encode($target, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'notification_id' => $notification->id,
            // The in-page banner uses the same tag, so a member with a tab open
            // replaces that banner instead of stacking a second one on it.
            'tag' => 'atutu-notification-'.$notification->id,
        ];

        foreach ($target['params'] as $key => $value) {
            if (is_scalar($value)) {
                $payload[$key] = $value;
            }
        }

        return $payload;
    }
}
