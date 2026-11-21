<?php

namespace App\Modules\Invoices\Adapters;

use App\Modules\Bookings\Models\BookingStay;
use App\Modules\Invoices\Support\InvoiceDocument;
use App\Modules\Users\Models\User;

class StayInvoiceAdapter extends AbstractInvoiceAdapter
{
    public function key(): string
    {
        return 'stays';
    }

    public function label(): string
    {
        return 'Stays';
    }

    public function listFor(User $user): array
    {
        return BookingStay::query()
            ->where('user_id', $user->id)
            ->with(['property', 'roomType'])
            ->latest('id')
            ->limit($this->limit())
            ->get()
            ->map(fn (BookingStay $stay) => $this->toDocument($stay, $user))
            ->all();
    }

    public function findFor(User $user, string $id): ?InvoiceDocument
    {
        $stay = BookingStay::query()
            ->where('user_id', $user->id)
            ->with(['property', 'roomType'])
            ->whereKey((int) $id)
            ->first();

        return $stay === null ? null : $this->toDocument($stay, $user);
    }

    private function toDocument(BookingStay $stay, User $user): InvoiceDocument
    {
        $status = match (true) {
            $stay->payment_status === BookingStay::PAYMENT_REFUNDED => 'refunded',
            $stay->status === BookingStay::STATUS_CANCELLED => 'cancelled',
            default => 'paid',
        };

        $property = $stay->property;

        return $this->document(
            service: $this->key(),
            serviceLabel: $this->label(),
            id: (int) $stay->id,
            number: (string) $stay->reference,
            status: $status,
            title: 'Stay '.$stay->reference,
            description: $property === null
                ? null
                : trim($property->name.' · '.$property->city),
            issuedAt: $this->iso($stay->created_at),
            paidAt: $this->iso($stay->checked_out_at ?? $stay->created_at),
            subtotal: (int) $stay->subtotal,
            discount: 0,
            fee: (int) $stay->taxes + (int) $stay->service_fee,
            total: (int) $stay->total,
            currency: (string) $stay->currency,
            items: [
                $this->item(
                    'Room '.$stay->nights.' night(s) × '.$stay->rooms.' room(s)',
                    (int) $stay->subtotal,
                    (int) $stay->nights * (int) $stay->rooms,
                    (int) $stay->nightly_rate,
                    $stay->roomType !== null ? (string) $stay->roomType->name : null,
                ),
            ],
            user: $user,
            counterparty: $property === null ? [] : ['name' => (string) $property->name],
            meta: [
                'stay_status' => $stay->status,
                'check_in' => $stay->check_in?->toDateString(),
                'check_out' => $stay->check_out?->toDateString(),
                'cancelled_at' => $this->iso($stay->cancelled_at),
                'cancel_reason' => $stay->cancel_reason,
                'refund_amount' => (int) $stay->refund_amount,
            ],
        );
    }
}
