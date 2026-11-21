<?php

namespace App\Modules\Delivery\Events;

use App\Modules\Delivery\Models\Delivery;
use App\Modules\Delivery\Models\DeliveryTrackPoint;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class DeliveryLocationUpdated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public Delivery $delivery,
        public DeliveryTrackPoint $point,
    ) {}

    /**
     * @return array<int, PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return [new PrivateChannel('delivery.'.$this->delivery->id)];
    }

    public function broadcastAs(): string
    {
        return 'delivery.location';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'event' => 'delivery.location',
            'delivery_id' => $this->delivery->id,
            'latitude' => (float) $this->point->latitude,
            'longitude' => (float) $this->point->longitude,
            'heading' => $this->point->heading,
            'speed_kph' => $this->point->speed_kph,
            'recorded_at' => $this->point->recorded_at?->toIso8601String(),
        ];
    }
}
