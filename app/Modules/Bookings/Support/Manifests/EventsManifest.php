<?php

namespace App\Modules\Bookings\Support\Manifests;

use App\Modules\Bookings\Models\BookingEvent;
use App\Modules\Bookings\Models\BookingTicket;
use App\Modules\MiniApps\Support\Manifest\AbstractMiniAppModule;
use App\Modules\MiniApps\Support\Manifest\MiniAppLink;
use App\Modules\MiniApps\Support\Manifest\MiniAppSearch;
use App\Modules\MiniApps\Support\StatusTone;
use App\Modules\Users\Models\User;

/**
 * Concerts, comedy and festivals, plus the tickets already bought.
 */
final class EventsManifest extends AbstractMiniAppModule
{
    protected string $slug = 'events';

    protected string $name = 'Events';

    protected string $description = 'Find concerts, comedy, festivals and buy tickets.';

    protected string $icon = 'ticket';

    protected string $color = '#9333EA';

    protected int $position = 25;

    protected string $module = 'Bookings';

    public function consumes(): array
    {
        return ['wallet.charge', 'wallet.refund', 'chat.share', 'membership.check'];
    }

    public function publishes(): array
    {
        return ['events.ticket.purchased', 'events.ticket.cancelled'];
    }

    /**
     * @return array<string, MiniAppLink>
     */
    public function links(): array
    {
        return [
            'home' => MiniAppLink::make('home', 'events', label: 'Events'),
            'event' => MiniAppLink::make('event', 'events', ['id', 'booking_id', 'event_id'], label: 'Event'),
            'tickets' => MiniAppLink::make('tickets', 'events', ['booking_id'], 'My tickets'),
        ];
    }

    /**
     * @return list<MiniAppSearch>
     */
    public function searches(): array
    {
        return [
            MiniAppSearch::make(
                'events',
                'Events',
                BookingEvent::class,
                ['title', 'description', 'venue_name', 'city', 'organizer_name'],
                'event',
                'title',
                ['event_id' => 'id'],
                'venue_name',
                'published',
            ),
        ];
    }

    public function entities(): array
    {
        return ['booking.ticket'];
    }

    public function relatedApps(): array
    {
        return ['dining', 'cinema', 'nearby'];
    }

    /**
     * @return array{label: string, tone: string, badge: int|null}|null
     */
    public function statusFor(User $user): ?array
    {
        $count = BookingTicket::query()
            ->where('user_id', $user->id)
            ->valid()
            ->whereHas('event', fn ($query) => $query->where('starts_at', '>=', now()))
            ->count();

        return $count > 0 ? $this->entry($this->count($count, 'ticket'), StatusTone::INFO, $count) : null;
    }
}
