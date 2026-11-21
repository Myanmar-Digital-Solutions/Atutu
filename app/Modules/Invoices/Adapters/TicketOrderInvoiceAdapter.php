<?php

namespace App\Modules\Invoices\Adapters;

use App\Modules\Bookings\Models\BookingTicket;
use App\Modules\Bookings\Models\BookingTicketOrder;
use App\Modules\Invoices\Support\InvoiceDocument;
use App\Modules\Users\Models\User;

class TicketOrderInvoiceAdapter extends AbstractInvoiceAdapter
{
    public function key(): string
    {
        return 'tickets';
    }

    public function label(): string
    {
        return 'Tickets';
    }

    public function listFor(User $user): array
    {
        return BookingTicketOrder::query()
            ->where('user_id', $user->id)
            ->with(['event', 'tickets.ticketType'])
            ->latest('id')
            ->limit($this->limit())
            ->get()
            ->map(fn (BookingTicketOrder $order) => $this->toDocument($order, $user))
            ->all();
    }

    public function findFor(User $user, string $id): ?InvoiceDocument
    {
        $order = BookingTicketOrder::query()
            ->where('user_id', $user->id)
            ->with(['event', 'tickets.ticketType'])
            ->whereKey((int) $id)
            ->first();

        return $order === null ? null : $this->toDocument($order, $user);
    }

    private function toDocument(BookingTicketOrder $order, User $user): InvoiceDocument
    {
        $status = match ($order->status) {
            BookingTicketOrder::STATUS_REFUNDED => 'refunded',
            BookingTicketOrder::STATUS_CANCELLED => 'cancelled',
            default => 'paid',
        };

        $event = $order->event;

        $items = $order->tickets
            ->groupBy(fn (BookingTicket $ticket) => (int) $ticket->booking_ticket_type_id)
            ->map(function ($tickets): array {
                /** @var BookingTicket $first */
                $first = $tickets->first();
                $quantity = $tickets->count();
                $unit = (int) ($first->ticketType->price ?? 0);

                return $this->item(
                    (string) ($first->ticketType->name ?? 'Ticket'),
                    $unit * $quantity,
                    $quantity,
                    $unit,
                    $first->ticketType->section ?? null,
                );
            })
            ->values()
            ->all();

        return $this->document(
            service: $this->key(),
            serviceLabel: $this->label(),
            id: (int) $order->id,
            number: (string) $order->reference,
            status: $status,
            title: 'Tickets '.$order->reference,
            description: $event === null
                ? null
                : trim($event->title.' · '.$event->venue_name),
            issuedAt: $this->iso($order->created_at),
            paidAt: $this->iso($order->created_at),
            subtotal: (int) $order->subtotal,
            discount: 0,
            fee: (int) $order->service_fee,
            total: (int) $order->total,
            currency: (string) $order->currency,
            items: $items,
            user: $user,
            counterparty: $event === null ? [] : ['name' => (string) $event->organizer_name],
            meta: [
                'order_status' => $order->status,
                'event_id' => $event?->id,
                'starts_at' => $event?->starts_at?->toIso8601String(),
                'tickets' => $order->tickets->map(fn (BookingTicket $ticket) => [
                    'code' => $ticket->code,
                    'attendee_name' => $ticket->attendee_name,
                    'status' => $ticket->status,
                ])->all(),
                'cancelled_at' => $this->iso($order->cancelled_at),
                'refund_amount' => (int) $order->refund_amount,
            ],
        );
    }
}
