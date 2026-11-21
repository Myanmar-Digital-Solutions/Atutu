<?php

namespace App\Modules\Notifications\Events;

use App\Modules\Notifications\Http\Resources\NotificationResource;
use App\Modules\Notifications\Models\UserNotification;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class NotificationUpdated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    /**
     * @param  'read'|'read_all'|'deleted'  $action
     */
    public function __construct(
        public int $userId,
        public string $action,
        public ?int $notificationId,
        public int $unreadCount,
        public ?UserNotification $notification = null,
    ) {}

    /**
     * @return array<int, PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return [new PrivateChannel('user.'.$this->userId)];
    }

    public function broadcastAs(): string
    {
        return 'notification.updated';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        $payload = [
            'event' => 'notification.updated',
            'action' => $this->action,
            'notification_id' => $this->notificationId,
            'unread_count' => $this->unreadCount,
        ];

        if ($this->notification !== null) {
            $payload['notification'] = (new NotificationResource($this->notification))->resolve();
        }

        return $payload;
    }
}
