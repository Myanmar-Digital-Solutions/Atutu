<?php

namespace App\Modules\Notifications\Events;

use App\Modules\Notifications\Http\Resources\NotificationResource;
use App\Modules\Notifications\Models\UserNotification;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class NotificationCreated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    /**
     * Bulk notifications pass no model: clients treat the ping as "refresh".
     */
    public function __construct(
        public int $userId,
        public ?UserNotification $notification = null,
        public ?int $unreadCount = null,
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
        return 'notification.created';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        $payload = ['event' => 'notification.created'];

        if ($this->notification !== null) {
            $payload['notification'] = (new NotificationResource($this->notification))->resolve();
        }

        if ($this->unreadCount !== null) {
            $payload['unread_count'] = $this->unreadCount;
        }

        return $payload;
    }
}
