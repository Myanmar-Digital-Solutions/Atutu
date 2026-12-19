<?php

namespace App\Modules\Mate\Events;

use App\Modules\Mate\Models\MateRoom;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Anything that changed in a party room, as one event with a kind.
 *
 * A room has one audience and a dozen different reasons to poke it — a seat taken, a mic opened,
 * a gift landed, a line of chat. One channel and one event name keeps a client's listener to a
 * single subscription, which matters when the same person is in three rooms.
 */
final class MateRoomTick implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public MateRoom $room,
        public string $kind,
        public array $payload = [],
    ) {}

    /**
     * @return array<int, Channel>
     */
    public function broadcastOn(): array
    {
        return [new PrivateChannel('mate.room.'.$this->room->id)];
    }

    public function broadcastAs(): string
    {
        return 'mate.room';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return $this->payload + [
            'event' => 'mate.room',
            'kind' => $this->kind,
            'room_id' => (int) $this->room->id,
            'at' => now()->toIso8601String(),
        ];
    }
}
