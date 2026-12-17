<?php

namespace App\Modules\Bookings\Services;

use App\Modules\Bookings\Models\BookingEvent;
use App\Modules\Bookings\Models\BookingTicket;
use App\Modules\Bookings\Models\BookingTicketOrder;
use App\Modules\Bookings\Models\BookingTicketType;
use App\Modules\MiniApps\Platform\PlatformEventBus;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use App\Modules\Wallet\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class TicketSalesService
{
    public function __construct(
        private readonly WalletService $wallets,
        private readonly NotificationService $notifications,
        private readonly PlatformEventBus $events,
    ) {}

    /**
     * @return array<int, array<string, mixed>>
     */
    public function availability(BookingEvent $event, ?Carbon $at = null): array
    {
        $at ??= now();
        $salesOpen = $event->salesOpen($at);

        return $event->ticketTypes()
            ->where('is_active', true)
            ->orderBy('position')
            ->orderBy('id')
            ->get()
            ->map(fn (BookingTicketType $type): array => [
                'id' => $type->id,
                'name' => $type->name,
                'description' => $type->description,
                'price' => (int) $type->price,
                'remaining' => $type->remaining(),
                'min_per_order' => (int) $type->min_per_order,
                'max_per_order' => (int) $type->max_per_order,
                'section' => $type->section,
                'is_on_sale' => $salesOpen && $type->isOnSale($at),
            ])
            ->values()
            ->all();
    }

    /**
     * @param  list<array{ticket_type_id: int, quantity: int}>  $items
     * @return array<string, mixed>
     */
    public function preview(BookingEvent $event, array $items): array
    {
        $this->assertOnSale($event);

        $quantities = $this->normaliseQuantities($items);
        $types = $event->ticketTypes()
            ->whereIn('id', array_keys($quantities))
            ->orderBy('id')
            ->get()
            ->keyBy('id');

        $subtotal = 0;
        $lines = [];

        foreach ($quantities as $typeId => $quantity) {
            /** @var BookingTicketType|null $type */
            $type = $types->get($typeId);

            if ($type === null || ! $type->is_active) {
                throw ValidationException::withMessages([
                    'items' => ['One of the selected ticket types is unavailable.'],
                ]);
            }

            if (! $type->isOnSale()) {
                throw ValidationException::withMessages([
                    'items' => [$type->name.' is not currently on sale.'],
                ]);
            }

            if ($quantity < max(1, (int) $type->min_per_order) || $quantity > (int) $type->max_per_order) {
                throw ValidationException::withMessages([
                    'items' => [$type->name.' must be ordered in quantities between '
                        .$type->min_per_order.' and '.$type->max_per_order.'.'],
                ]);
            }

            if ($type->remaining() < $quantity) {
                throw ValidationException::withMessages([
                    'items' => ['Only '.$type->remaining().' ticket(s) remain for '.$type->name.'.'],
                ]);
            }

            $lineTotal = (int) $type->price * $quantity;
            $subtotal += $lineTotal;
            $lines[] = [
                'ticket_type_id' => $type->id,
                'name' => $type->name,
                'price' => (int) $type->price,
                'quantity' => $quantity,
                'amount' => $lineTotal,
            ];
        }

        $serviceFee = $this->percentage($subtotal, (int) config('atutu.tickets.service_fee_bps', 0));
        $platformFee = $this->percentage($subtotal, (int) config('atutu.tickets.platform_fee_bps', 0));

        return [
            'event_id' => $event->id,
            'currency' => $event->currency ?: config('atutu.tickets.currency', 'MMK'),
            'quantity' => array_sum($quantities),
            'subtotal' => $subtotal,
            'service_fee' => $serviceFee,
            'total' => $subtotal + $serviceFee,
            'platform_fee' => $platformFee,
            'lines' => $lines,
        ];
    }

    /**
     * @param  array{items: list<array{ticket_type_id: int, quantity: int, attendees?: list<array{name?: ?string, email?: ?string, seat?: ?string}>}>, attendee_name?: ?string, attendee_email?: ?string}  $data
     */
    public function purchase(User $buyer, BookingEvent $event, array $data): BookingTicketOrder
    {
        $this->assertOnSale($event);

        $items = $data['items'] ?? [];

        if ($items === []) {
            throw ValidationException::withMessages([
                'items' => ['Select at least one ticket.'],
            ]);
        }

        $quantities = $this->normaliseQuantities($items);
        $totalQuantity = array_sum($quantities);

        if ($totalQuantity > (int) config('atutu.tickets.max_per_order', 10)) {
            throw ValidationException::withMessages([
                'items' => ['You can buy at most '.config('atutu.tickets.max_per_order', 10).' tickets per order.'],
            ]);
        }

        $defaultName = isset($data['attendee_name']) && trim((string) $data['attendee_name']) !== ''
            ? trim((string) $data['attendee_name'])
            : $buyer->name;
        $defaultEmail = $data['attendee_email'] ?? $buyer->email ?? null;

        $order = DB::transaction(function () use ($buyer, $event, $items, $quantities, $totalQuantity, $defaultName, $defaultEmail): BookingTicketOrder {
            /** @var BookingEvent $lockedEvent */
            $lockedEvent = BookingEvent::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();

            $types = BookingTicketType::query()
                ->where('booking_event_id', $lockedEvent->id)
                ->whereIn('id', array_keys($quantities))
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $subtotal = 0;
            $allocations = [];

            foreach ($quantities as $typeId => $quantity) {
                /** @var BookingTicketType|null $type */
                $type = $types->get($typeId);

                if ($type === null || ! $type->is_active || ! $type->isOnSale()) {
                    throw ValidationException::withMessages([
                        'items' => ['One of the selected ticket types is no longer on sale.'],
                    ]);
                }

                if ($quantity < max(1, (int) $type->min_per_order) || $quantity > (int) $type->max_per_order) {
                    throw ValidationException::withMessages([
                        'items' => [$type->name.' must be ordered in quantities between '
                            .$type->min_per_order.' and '.$type->max_per_order.'.'],
                    ]);
                }

                if ((int) $type->quantity_sold + $quantity > (int) $type->quantity_total) {
                    throw ValidationException::withMessages([
                        'items' => ['Not enough tickets remain for '.$type->name.'.'],
                    ]);
                }

                $subtotal += (int) $type->price * $quantity;
                $allocations[] = [$type, $quantity];
            }

            $serviceFee = $this->percentage($subtotal, (int) config('atutu.tickets.service_fee_bps', 0));
            $total = $subtotal + $serviceFee;

            /** @var BookingTicketOrder $order */
            $order = BookingTicketOrder::query()->create([
                'reference' => $this->reference(),
                'user_id' => $buyer->id,
                'booking_event_id' => $lockedEvent->id,
                'status' => BookingTicketOrder::STATUS_PAID,
                'payment_status' => BookingTicketOrder::PAYMENT_PAID,
                'subtotal' => $subtotal,
                'service_fee' => $serviceFee,
                'total' => $total,
                'currency' => $lockedEvent->currency ?: config('atutu.tickets.currency', 'MMK'),
                'metadata' => [
                    'event_title' => $lockedEvent->title,
                    'venue_name' => $lockedEvent->venue_name,
                    'starts_at' => $lockedEvent->starts_at?->toIso8601String(),
                ],
            ]);

            $attendees = collect($items)
                ->flatMap(fn (array $item): array => $item['attendees'] ?? [])
                ->values();

            $cursor = 0;

            foreach ($allocations as [$type, $quantity]) {
                for ($i = 0; $i < $quantity; $i++) {
                    $attendee = $attendees->get($cursor++, []);
                    $name = isset($attendee['name']) && trim((string) $attendee['name']) !== ''
                        ? trim((string) $attendee['name'])
                        : $defaultName;
                    $email = isset($attendee['email']) && trim((string) $attendee['email']) !== ''
                        ? trim((string) $attendee['email'])
                        : $defaultEmail;

                    BookingTicket::query()->create([
                        'booking_ticket_order_id' => $order->id,
                        'booking_ticket_type_id' => $type->id,
                        'booking_event_id' => $lockedEvent->id,
                        'user_id' => $buyer->id,
                        'code' => $this->ticketCode(),
                        'attendee_name' => mb_substr((string) $name, 0, 120),
                        'attendee_email' => $email,
                        'seat' => $type->section ?? null,
                        'status' => BookingTicket::STATUS_VALID,
                        'issued_at' => now(),
                    ]);
                }

                $type->increment('quantity_sold', $quantity);
            }

            if ($total > 0) {
                $this->wallets->debit(
                    $buyer,
                    $total,
                    WalletTransaction::REASON_TICKET_PAYMENT,
                    $order,
                    'Tickets for '.$lockedEvent->title,
                    ['event_id' => $lockedEvent->id, 'quantity' => $totalQuantity],
                );
            }

            return $order;
        });

        $order->load(['event', 'tickets.ticketType']);

        $this->notifications->notify(
            $buyer->id,
            'ticket.purchased',
            'Tickets confirmed',
            $order->tickets->count().' ticket(s) for '.$order->event?->title.'. Ref '.$order->reference.'.',
            ['order_id' => $order->id, 'reference' => $order->reference],
        );

        $this->publish($order, 'events.ticket.purchased', $buyer);

        return $order;
    }

    public function cancel(BookingTicketOrder $order, User $actor, ?string $reason = null, bool $force = false): BookingTicketOrder
    {
        if (in_array($order->status, [BookingTicketOrder::STATUS_REFUNDED, BookingTicketOrder::STATUS_CANCELLED], true)) {
            return $order;
        }

        $refundBps = $this->refundBps($order, $force);

        $cancelled = DB::transaction(function () use ($order, $actor, $reason, $refundBps): BookingTicketOrder {
            /** @var BookingTicketOrder $locked */
            $locked = BookingTicketOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();

            if (in_array($locked->status, [BookingTicketOrder::STATUS_REFUNDED, BookingTicketOrder::STATUS_CANCELLED], true)) {
                return $locked;
            }

            $refund = $this->percentage((int) $locked->total, $refundBps);

            $locked->tickets()
                ->whereIn('status', [BookingTicket::STATUS_VALID, BookingTicket::STATUS_USED])
                ->update(['status' => BookingTicket::STATUS_REFUNDED]);

            $locked->tickets()
                ->selectRaw('booking_ticket_type_id, COUNT(*) as quantity')
                ->groupBy('booking_ticket_type_id')
                ->get()
                ->each(function ($row): void {
                    BookingTicketType::query()
                        ->whereKey($row->booking_ticket_type_id)
                        ->where('quantity_sold', '>=', (int) $row->quantity)
                        ->decrement('quantity_sold', (int) $row->quantity);
                });

            if ($refund > 0) {
                $this->wallets->credit(
                    $locked->user,
                    $refund,
                    WalletTransaction::REASON_TICKET_REFUND,
                    $locked,
                    'Refund for ticket order '.$locked->reference,
                    ['event_id' => $locked->booking_event_id, 'refund_bps' => $refundBps],
                );
            }

            $locked->forceFill([
                'status' => $refund > 0 ? BookingTicketOrder::STATUS_REFUNDED : BookingTicketOrder::STATUS_CANCELLED,
                'payment_status' => $refund > 0 ? BookingTicketOrder::PAYMENT_REFUNDED : $locked->payment_status,
                'refund_amount' => $refund,
                'cancelled_at' => now(),
                'cancelled_by' => $actor->id,
                'cancel_reason' => $reason !== null && trim($reason) !== '' ? trim($reason) : null,
            ])->save();

            return $locked;
        });

        $cancelled->load(['event']);

        $this->notifications->notify(
            $cancelled->user_id,
            'ticket.cancelled',
            'Ticket order refunded',
            'Order '.$cancelled->reference.' was refunded '
                .Money::format((int) $cancelled->refund_amount, $cancelled->currency).'.',
            ['order_id' => $cancelled->id, 'refund_amount' => (int) $cancelled->refund_amount],
        );

        $this->publish($cancelled, 'events.ticket.cancelled', $actor);

        return $cancelled;
    }

    /**
     * Tell the platform what just happened to this order. Trip Alerts is the app
     * that turns a dated place into a journey, so it reads this instead of every
     * ticket flow having to know about it.
     */
    private function publish(BookingTicketOrder $order, string $fact, ?User $actor): void
    {
        $this->events->publish($fact, [
            'order_id' => (int) $order->id,
            'event_id' => (int) $order->booking_event_id,
            'buyer_id' => (int) $order->user_id,
            'reference' => $order->reference,
            'status' => $order->status,
            'quantity' => $order->quantity(),
            'total' => (int) $order->total,
            'currency' => $order->currency,
            'starts_at' => optional($order->event?->starts_at)->toIso8601String(),
        ], $actor, 'events');
    }

    public function checkIn(BookingEvent $event, string $code, User $actor): BookingTicket
    {
        $code = strtoupper(trim($code));

        /** @var BookingTicket|null $ticket */
        $ticket = BookingTicket::query()
            ->where('booking_event_id', $event->id)
            ->where('code', $code)
            ->first();

        if ($ticket === null) {
            throw ValidationException::withMessages([
                'code' => ['Ticket not found for this event.'],
            ]);
        }

        if ($ticket->status === BookingTicket::STATUS_USED) {
            throw ValidationException::withMessages([
                'code' => ['This ticket was already checked in.'],
            ]);
        }

        if ($ticket->status !== BookingTicket::STATUS_VALID) {
            throw ValidationException::withMessages([
                'code' => ['This ticket is not valid for entry.'],
            ]);
        }

        if ($event->status === BookingEvent::STATUS_CANCELLED) {
            throw ValidationException::withMessages([
                'code' => ['This event was cancelled.'],
            ]);
        }

        $ticket->forceFill([
            'status' => BookingTicket::STATUS_USED,
            'checked_in_at' => now(),
            'checked_in_by' => $actor->id,
        ])->save();

        return $ticket;
    }

    public function settle(BookingTicketOrder $order): BookingTicketOrder
    {
        $settled = DB::transaction(function () use ($order): BookingTicketOrder {
            /** @var BookingTicketOrder $locked */
            $locked = BookingTicketOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();

            if ($locked->settled_at !== null || $locked->status !== BookingTicketOrder::STATUS_PAID) {
                return $locked;
            }

            /** @var BookingEvent $event */
            $event = BookingEvent::query()->whereKey($locked->booking_event_id)->lockForUpdate()->firstOrFail();

            if (! $event->hasEnded()) {
                return $locked;
            }

            $total = (int) $locked->total;
            $fee = $this->percentage((int) $locked->subtotal, (int) config('atutu.tickets.platform_fee_bps', 0));

            if ($event->organizer_user_id !== null && $event->organizer !== null) {
                $this->wallets->recordTicketFee($fee, $locked, 'Platform fee for order '.$locked->reference);

                $payout = max(0, $total - $fee);

                if ($payout > 0) {
                    $this->wallets->credit(
                        $event->organizer,
                        $payout,
                        WalletTransaction::REASON_TICKET_EARNING,
                        $locked,
                        'Ticket sales payout for '.$event->title,
                        ['event_id' => $event->id],
                    );
                }
            } else {
                $this->wallets->recordTicketRevenue($total, $locked, 'Ticket revenue '.$locked->reference);
            }

            $locked->forceFill(['settled_at' => now()])->save();

            if (! $event->orders()->where('status', BookingTicketOrder::STATUS_PAID)->whereNull('settled_at')->exists()) {
                $event->forceFill(['settled_at' => now()])->save();
            }

            return $locked;
        });

        if ($settled->event?->organizer_user_id !== null && $settled->wasChanged('settled_at')) {
            $this->notifications->notify(
                $settled->event->organizer_user_id,
                'ticket.settled',
                'Ticket sales settled',
                'Payout for '.$settled->event->title.' was credited to your wallet.',
                ['order_id' => $settled->id, 'event_id' => $settled->event->id],
            );
        }

        return $settled;
    }

    /**
     * Settle every paid order of an ended event.
     */
    public function settleEvent(BookingEvent $event): int
    {
        $count = 0;

        $event->orders()
            ->where('status', BookingTicketOrder::STATUS_PAID)
            ->whereNull('settled_at')
            ->each(function (BookingTicketOrder $order) use (&$count): void {
                $this->settle($order);
                $count++;
            });

        return $count;
    }

    public function reference(): string
    {
        return 'TIX-'.now()->format('ymd').'-'.Str::upper(Str::random(6));
    }

    public function ticketCode(): string
    {
        return 'TK'.strtoupper(Str::random(18));
    }

    private function assertOnSale(BookingEvent $event): void
    {
        if (! $event->isPublished()) {
            throw ValidationException::withMessages([
                'event' => ['This event is not available for booking.'],
            ]);
        }

        if (! $event->salesOpen()) {
            throw ValidationException::withMessages([
                'event' => ['Ticket sales are not open for this event.'],
            ]);
        }
    }

    /**
     * @param  list<array{ticket_type_id: int, quantity: int}>  $items
     * @return array<int, int>
     */
    private function normaliseQuantities(array $items): array
    {
        $quantities = [];

        foreach ($items as $item) {
            $typeId = (int) ($item['ticket_type_id'] ?? 0);
            $quantity = (int) ($item['quantity'] ?? 0);

            if ($typeId <= 0 || $quantity <= 0) {
                continue;
            }

            $quantities[$typeId] = ($quantities[$typeId] ?? 0) + $quantity;
        }

        if ($quantities === []) {
            throw ValidationException::withMessages([
                'items' => ['Select at least one ticket.'],
            ]);
        }

        return $quantities;
    }

    private function refundBps(BookingTicketOrder $order, bool $force): int
    {
        if ($force) {
            return 10000;
        }

        $startsAt = $order->event?->starts_at;

        if ($startsAt === null) {
            return 0;
        }

        $fullHours = (int) config('atutu.tickets.refund.full_hours', 72);
        $partialHours = (int) config('atutu.tickets.refund.partial_hours', 24);
        $partialBps = (int) config('atutu.tickets.refund.partial_bps', 5000);

        if (now()->lte($startsAt->copy()->subHours($fullHours))) {
            return 10000;
        }

        if (now()->lte($startsAt->copy()->subHours($partialHours))) {
            return $partialBps;
        }

        return 0;
    }

    private function percentage(int $amount, int $bps): int
    {
        return (int) round($amount * $bps / 10000);
    }
}
