<?php

namespace App\Modules\Invoices\Adapters;

use App\Modules\Delivery\Models\Delivery;
use App\Modules\Invoices\Support\InvoiceDocument;
use App\Modules\Users\Models\User;

class DeliveryAdapter extends AbstractInvoiceAdapter
{
    public function key(): string
    {
        return 'delivery';
    }

    public function label(): string
    {
        return 'Delivery';
    }

    public function listFor(User $user): array
    {
        return Delivery::query()
            ->where('user_id', $user->id)
            ->latest('id')
            ->limit($this->limit())
            ->get()
            ->map(fn (Delivery $delivery) => $this->toDocument($delivery, $user))
            ->all();
    }

    public function findFor(User $user, string $id): ?InvoiceDocument
    {
        $delivery = Delivery::query()
            ->where('user_id', $user->id)
            ->whereKey((int) $id)
            ->first();

        return $delivery === null ? null : $this->toDocument($delivery, $user);
    }

    private function toDocument(Delivery $delivery, User $user): InvoiceDocument
    {
        $status = match ($delivery->status) {
            Delivery::STATUS_DELIVERED => 'paid',
            Delivery::STATUS_CANCELLED => 'cancelled',
            Delivery::STATUS_FAILED => 'failed',
            default => 'processing',
        };

        return $this->document(
            service: $this->key(),
            serviceLabel: $this->label(),
            id: (int) $delivery->id,
            number: (string) $delivery->code,
            status: $status,
            title: 'Delivery '.$delivery->code,
            description: trim((string) $delivery->pickup_address).' → '.trim((string) $delivery->dropoff_address),
            issuedAt: $this->iso($delivery->created_at),
            paidAt: $this->iso($delivery->delivered_at),
            subtotal: (int) $delivery->fee,
            discount: 0,
            fee: 0,
            total: (int) $delivery->fee,
            currency: (string) $delivery->currency,
            items: [$this->item('Delivery fee', (int) $delivery->fee)],
            user: $user,
            meta: [
                'delivery_status' => $delivery->status,
                'payment_method' => $delivery->payment_method,
                'courier_name' => $delivery->courier_name,
                'distance_km' => $delivery->distance_km,
            ],
        );
    }
}
