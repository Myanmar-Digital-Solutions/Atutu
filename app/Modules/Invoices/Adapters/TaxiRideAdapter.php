<?php

namespace App\Modules\Invoices\Adapters;

use App\Modules\Invoices\Support\InvoiceDocument;
use App\Modules\Taxi\Models\TaxiRide;
use App\Modules\Users\Models\User;

class TaxiRideAdapter extends AbstractInvoiceAdapter
{
    public function key(): string
    {
        return 'taxi';
    }

    public function label(): string
    {
        return 'Taxi';
    }

    public function listFor(User $user): array
    {
        return TaxiRide::query()
            ->with(['rider', 'driver.user', 'vehicleType'])
            ->where('status', TaxiRide::STATUS_COMPLETED)
            ->whereNotNull('final_fare')
            ->where(fn ($query) => $query
                ->where('rider_id', $user->id)
                ->orWhereHas('driver', fn ($driver) => $driver->where('user_id', $user->id)))
            ->latest('id')
            ->limit($this->limit())
            ->get()
            ->map(fn (TaxiRide $ride) => $this->toDocument($ride, $user))
            ->all();
    }

    public function findFor(User $user, string $id): ?InvoiceDocument
    {
        $ride = TaxiRide::query()
            ->with(['rider', 'driver.user', 'vehicleType'])
            ->where('status', TaxiRide::STATUS_COMPLETED)
            ->whereNotNull('final_fare')
            ->where(fn ($query) => $query
                ->where('rider_id', $user->id)
                ->orWhereHas('driver', fn ($driver) => $driver->where('user_id', $user->id)))
            ->whereKey((int) $id)
            ->first();

        return $ride === null ? null : $this->toDocument($ride, $user);
    }

    private function toDocument(TaxiRide $ride, User $user): InvoiceDocument
    {
        $total = (int) ($ride->final_fare ?? $ride->agreed_fare ?? $ride->estimated_fare ?? $ride->offered_fare ?? 0);
        $tip = (int) $ride->tip_amount;
        $discount = (int) $ride->discount_amount;
        $subtotal = max(0, $total - $tip + $discount);

        $items = [];

        foreach ([
            'Base fare' => $ride->base_fare,
            'Distance' => $ride->distance_fare,
            'Time' => $ride->time_fare,
            'Waiting' => $ride->waiting_fare,
            'Night surcharge' => $ride->night_surcharge,
            'Peak surcharge' => $ride->peak_surcharge,
            'Weather surcharge' => $ride->weather_surcharge,
            'Luggage' => $ride->luggage_fee,
            'Toll' => $ride->toll_fee,
            'Parking' => $ride->parking_fee,
            'Tip' => $ride->tip_amount,
        ] as $label => $amount) {
            $amount = (int) $amount;

            if ($amount !== 0) {
                $items[] = $this->item($label, $amount);
            }
        }

        if ($items === []) {
            $items = [$this->item('Taxi ride '.$ride->code, $total)];
        }

        $isDriver = $ride->driver !== null && (int) $ride->driver->user_id === (int) $user->id;
        $counterparty = $isDriver
            ? ['name' => $ride->rider?->name]
            : ['name' => $ride->driver?->user?->name];

        return $this->document(
            service: $this->key(),
            serviceLabel: $this->label(),
            id: (int) $ride->id,
            number: (string) $ride->code,
            status: 'paid',
            title: 'Taxi ride '.$ride->code,
            description: trim((string) $ride->pickup_address).' → '.trim((string) $ride->dropoff_address),
            issuedAt: $this->iso($ride->completed_at ?? $ride->created_at),
            paidAt: $this->iso($ride->payment_confirmed_at ?? $ride->completed_at),
            subtotal: $subtotal,
            discount: $discount,
            fee: 0,
            total: $total,
            currency: (string) $ride->currency,
            items: $items,
            user: $user,
            counterparty: array_filter($counterparty, fn ($value) => $value !== null && $value !== ''),
            meta: [
                'audience' => $isDriver ? 'driver' : 'rider',
                'ride_status' => $ride->status,
                'payment_method' => $ride->payment_method,
                'payment_reference' => $ride->payment_reference,
                'distance_km' => $ride->actual_distance_km ?? $ride->distance_km,
                'earnings' => $isDriver ? [
                    'commission' => (int) $ride->platform_fee,
                    'net' => (int) $ride->driver_earnings,
                ] : null,
            ],
        );
    }
}
