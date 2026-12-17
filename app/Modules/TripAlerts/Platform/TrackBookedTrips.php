<?php

namespace App\Modules\TripAlerts\Platform;

use App\Modules\MiniApps\Platform\Contracts\PlatformEventSubscriber;
use App\Modules\MiniApps\Platform\PlatformEvent;
use App\Modules\TripAlerts\Models\TripAlert;
use App\Modules\TripAlerts\Services\TripAlertService;

/**
 * The journey half of a booking belongs to this app, not to whoever sold it.
 *
 * An app that takes money for a dated place should not have to know that its
 * buyer now has somewhere to get to, or that cancelling the booking has to stop
 * the reminders that booking started. It states the fact; this decides what it
 * means for the member's trip. Both directions, because a reminder outliving the
 * booking it was made for is the worse failure.
 *
 * Replayed events are harmless: an alert is keyed to its source and re-tracking
 * refreshes the one that already exists, and closing an untracked booking
 * matches nothing.
 */
final class TrackBookedTrips implements PlatformEventSubscriber
{
    /**
     * @var array<string, array{0: string, 1: string}>
     */
    private const TRACK = [
        'events.ticket.purchased' => [TripAlert::SOURCE_EVENT_TICKET_ORDER, 'order_id'],
        'stays.booking.confirmed' => [TripAlert::SOURCE_STAY, 'stay_id'],
    ];

    /**
     * @var array<string, array{0: string, 1: string}>
     */
    private const CLOSE = [
        'events.ticket.cancelled' => [TripAlert::SOURCE_EVENT_TICKET_ORDER, 'order_id'],
        'stays.booking.cancelled' => [TripAlert::SOURCE_STAY, 'stay_id'],
    ];

    public function __construct(private readonly TripAlertService $alerts) {}

    /**
     * @return list<string>
     */
    public function subscribes(): array
    {
        return [...array_keys(self::TRACK), ...array_keys(self::CLOSE)];
    }

    public function handle(PlatformEvent $event): void
    {
        $tracked = self::TRACK[$event->name] ?? null;

        if ($tracked !== null) {
            $this->alerts->trackSource($tracked[0], (int) $event->input($tracked[1]));

            return;
        }

        $closed = self::CLOSE[$event->name] ?? null;

        if ($closed !== null) {
            $this->alerts->cancelForSource($closed[0], (int) $event->input($closed[1]));
        }
    }
}
