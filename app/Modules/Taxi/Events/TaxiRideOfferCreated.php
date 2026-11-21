<?php

namespace App\Modules\Taxi\Events;

use App\Modules\Taxi\Http\Resources\TaxiOfferResource;
use App\Modules\Taxi\Models\TaxiRideOffer;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class TaxiRideOfferCreated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(public TaxiRideOffer $offer)
    {
        $this->offer->loadMissing([
            'driver.user',
            'ride.rider',
            'ride.vehicleType',
        ]);
    }

    /**
     * @return array<int, PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return [new PrivateChannel('taxi.driver.'.$this->offer->driver->user_id)];
    }

    public function broadcastAs(): string
    {
        return 'taxi.ride.offer';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'event' => 'taxi.ride.offer',
            'offer' => (new TaxiOfferResource($this->offer))->resolve(),
        ];
    }
}
