<?php

namespace App\Modules\Taxi\Platform;

use App\Modules\MiniApps\Platform\CapabilityRequest;
use App\Modules\MiniApps\Platform\CapabilityResult;
use App\Modules\MiniApps\Platform\Contracts\CapabilityHandler;
use App\Modules\Taxi\Services\TaxiRideService;

/**
 * Books a ride for the member on whose behalf another mini app is acting.
 *
 * Getting there is a two-step flow inside Taxi — a priced quote, then the booking
 * that consumes it — so the capability runs both and returns only what the caller
 * needs to hand the member: the ride code and the fare.
 */
final class BookTaxiRide implements CapabilityHandler
{
    public function __construct(private readonly TaxiRideService $rides) {}

    public function capability(): string
    {
        return 'taxi.ride';
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'user_id' => ['sometimes', 'integer', 'min:1'],
            'vehicle_type_id' => ['required', 'integer', 'min:1'],
            'pickup_lat' => ['required', 'numeric', 'between:-90,90'],
            'pickup_lng' => ['required', 'numeric', 'between:-180,180'],
            'dropoff_lat' => ['required', 'numeric', 'between:-90,90'],
            'dropoff_lng' => ['required', 'numeric', 'between:-180,180'],
            'payment_method' => ['nullable', 'string', 'max:20'],
            'notes' => ['nullable', 'string', 'max:255'],
        ];
    }

    public function handle(CapabilityRequest $request): CapabilityResult
    {
        $rider = $request->has('user_id') ? $request->user('user_id') : $request->actor;

        if ($rider === null) {
            return CapabilityResult::denied('taxi.ride needs a rider.');
        }

        $quote = $this->rides->quote($rider, [
            'vehicle_type_id' => $request->int('vehicle_type_id'),
            'pickup_lat' => (float) $request->required('pickup_lat'),
            'pickup_lng' => (float) $request->required('pickup_lng'),
            'dropoff_lat' => (float) $request->required('dropoff_lat'),
            'dropoff_lng' => (float) $request->required('dropoff_lng'),
            'payment_method' => $request->string('payment_method'),
        ]);

        $ride = $this->rides->book($rider, $quote, $request->string('notes'));

        return CapabilityResult::ok([
            'ride_id' => $ride->id,
            'ride_code' => $ride->code ?? null,
            'status' => (string) $ride->status,
            'fare' => (int) ($ride->estimated_fare ?? $ride->final_fare ?? 0),
        ], 'Ride booked.', 201);
    }
}
