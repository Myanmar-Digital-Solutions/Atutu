<?php

namespace App\Modules\Taxi\Events;

use App\Modules\Taxi\Models\TaxiDriver;
use App\Modules\Taxi\Models\TaxiRide;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class TaxiDriverLocationUpdated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(public TaxiRide $ride, public TaxiDriver $driver) {}

    /**
     * @return array<int, PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return [new PrivateChannel('taxi.ride.'.$this->ride->id)];
    }

    public function broadcastAs(): string
    {
        return 'taxi.driver.location';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'event' => 'taxi.driver.location',
            'ride_id' => $this->ride->id,
            'driver_id' => $this->driver->id,
            'latitude' => (float) $this->driver->current_lat,
            'longitude' => (float) $this->driver->current_lng,
            'heading' => $this->driver->heading,
            'updated_at' => optional($this->driver->location_updated_at)->toIso8601String(),
        ];
    }
}
