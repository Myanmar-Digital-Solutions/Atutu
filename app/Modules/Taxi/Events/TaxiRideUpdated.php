<?php

namespace App\Modules\Taxi\Events;

use App\Modules\Taxi\Http\Resources\TaxiRideResource;
use App\Modules\Taxi\Models\TaxiRide;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class TaxiRideUpdated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(public TaxiRide $ride)
    {
        $this->ride->loadMissing(['rider', 'driver.user', 'driver.vehicleType', 'vehicleType']);
    }

    /**
     * @return array<int, PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return [new PrivateChannel('taxi.ride.'.$this->ride->id)];
    }

    public function broadcastAs(): string
    {
        return 'taxi.ride.updated';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'event' => 'taxi.ride.updated',
            'ride' => (new TaxiRideResource($this->ride))->resolve(),
        ];
    }
}
