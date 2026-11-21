<?php

namespace App\Modules\Simulation\Activities;

use App\Modules\Bookings\Models\BookingEvent;
use App\Modules\Bookings\Models\BookingTicketOrder;
use App\Modules\Bookings\Models\BookingTicketType;
use App\Modules\Bookings\Services\TicketSalesService;
use App\Modules\Simulation\Activities\Concerns\Townsquare;
use App\Modules\Simulation\Models\SimAction;
use App\Modules\Simulation\Models\SimCitizen;
use App\Modules\Simulation\Support\ActivityOutcome;
use App\Modules\Simulation\Support\Needs;
use App\Modules\Simulation\Support\SimContext;

/**
 * An event organizer sells tickets to neighbours, and once the show has run its
 * course, settles the orders so the payout lands in their wallet.
 *
 * Ticket money moves inside the sales service — buyer debited at purchase,
 * organizer credited at settle — so the outcome reports no amount of its own.
 */
class HostEvent extends SimActivity
{
    use Townsquare;

    public function __construct(private readonly TicketSalesService $tickets) {}

    public function key(): string
    {
        return 'work.event.host';
    }

    public function title(): string
    {
        return 'run the event stall';
    }

    public function category(): string
    {
        return SimAction::CATEGORY_WORK;
    }

    public function module(): ?string
    {
        return 'bookings';
    }

    /**
     * @return list<string>
     */
    public function professions(): array
    {
        return ['event organizer'];
    }

    public function earns(): bool
    {
        return true;
    }

    public function minutes(): int
    {
        return 60;
    }

    /**
     * @return array<string, float>
     */
    public function satisfies(): array
    {
        return [Needs::MONEY => 10, Needs::SOCIAL => 8];
    }

    /**
     * @return array<string, float>
     */
    public function traits(): array
    {
        return ['social' => .85, 'punctual' => .7];
    }

    public function hours(): array
    {
        return [[10, 21]];
    }

    public function estimateGain(SimCitizen $citizen, SimContext $ctx): int
    {
        return 20000;
    }

    public function blocked(SimCitizen $citizen, SimContext $ctx): ?string
    {
        if ($this->usedToday($citizen, $ctx) >= 1) {
            return 'The stall is closed for today.';
        }

        if ($this->friend($citizen, $ctx)?->user === null && $this->event($citizen)?->hasEnded() !== true) {
            return 'No neighbour wants a ticket.';
        }

        if ($this->event($citizen) === null) {
            return 'No event on the calendar.';
        }

        return null;
    }

    public function perform(SimCitizen $citizen, SimContext $ctx): ActivityOutcome
    {
        if ($citizen->user === null) {
            return ActivityOutcome::skipped($this->title(), 'No account.');
        }

        $event = $this->event($citizen);

        if ($event === null) {
            return ActivityOutcome::skipped($this->title(), 'No event on the calendar.');
        }

        if ($event->hasEnded()) {
            $settled = $this->tickets->settleEvent($event);

            if ($settled === 0) {
                return ActivityOutcome::skipped($this->title(), 'Ticket sales were already settled.');
            }

            return ActivityOutcome::acted(
                title: 'settled ticket sales for '.$event->title,
                entityType: BookingEvent::class,
                entityId: $event->id,
                durationMinutes: $this->minutes(),
                satisfied: $this->satisfies(),
                metadata: [
                    'event' => $event->title,
                    'orders_settled' => $settled,
                ],
            );
        }

        $buyer = $this->friend($citizen, $ctx);

        if ($buyer?->user === null) {
            return ActivityOutcome::skipped($this->title(), 'No neighbour wants a ticket.');
        }

        $type = BookingTicketType::query()
            ->where('booking_event_id', $event->id)
            ->active()
            ->whereColumn('quantity_sold', '<', 'quantity_total')
            ->orderBy('position')
            ->first();

        if ($type === null) {
            return ActivityOutcome::skipped($this->title(), 'Tickets are sold out.');
        }

        $quantity = min((int) $type->max_per_order, $ctx->rng->between('tickets', 1, 2));

        $order = $this->tickets->purchase($buyer->user, $event, [
            'items' => [
                ['ticket_type_id' => $type->id, 'quantity' => $quantity],
            ],
            'attendee_name' => $buyer->user->displayName(),
        ]);

        return ActivityOutcome::acted(
            title: 'sold '.$quantity.' ticket'.($quantity === 1 ? '' : 's').' to '.$buyer->user->displayName(),
            entityType: BookingTicketOrder::class,
            entityId: $order->id,
            counterpartyUserId: $buyer->user_id,
            durationMinutes: $this->minutes(),
            satisfied: $this->satisfies(),
            metadata: [
                'event' => $event->title,
                'tickets' => $quantity,
                'total' => (int) $order->total,
                'reference' => $order->reference,
            ],
        );
    }

    private function event(SimCitizen $citizen): ?BookingEvent
    {
        if ($citizen->user === null) {
            return null;
        }

        return BookingEvent::query()
            ->where('organizer_user_id', $citizen->user->id)
            ->latest('starts_at')
            ->first();
    }
}
