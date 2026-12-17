<?php

namespace App\Modules\TripAlerts\Services;

use App\Modules\Bookings\Models\BookingEvent;
use App\Modules\Bookings\Models\BookingStay;
use App\Modules\Bookings\Models\BookingTicketOrder;
use App\Modules\Cinema\Models\CinemaOrder;
use App\Modules\Cinema\Models\CinemaShowtime;
use App\Modules\Delivery\Models\Delivery;
use App\Modules\Dining\Models\DiningReservation;
use App\Modules\HireMe\Models\HireServiceRequest;
use App\Modules\Mingalarpar\Models\MarketRedemption;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Taxi\Models\TaxiRide;
use App\Modules\TripAlerts\Models\TripAlert;
use App\Modules\Users\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class TripAlertService
{
    public function __construct(private readonly NotificationService $notifications) {}

    /**
     * A member can keep a handful of destinations watched at once; more than
     * that is usually a mistake, and every active alert costs a check on each
     * incoming location.
     */
    public function create(User $user, array $data): TripAlert
    {
        $context = (string) ($data['context'] ?? TripAlert::CONTEXT_TRAVEL);

        if (! in_array($context, TripAlert::CONTEXTS, true) || $context === TripAlert::CONTEXT_TRAVEL) {
            return $this->createTravelAlert($user, $data);
        }

        return $this->createBookingAlert($user, $context, $data);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function createTravelAlert(User $user, array $data): TripAlert
    {
        $transport = (string) ($data['transport'] ?? TripAlert::TRANSPORT_OTHER);
        $ride = null;

        if ($transport === TripAlert::TRANSPORT_TAXI && ($data['ride_id'] ?? null) !== null) {
            $ride = TaxiRide::query()
                ->where('rider_id', $user->id)
                ->find((int) $data['ride_id']);

            // One generic message for missing, foreign and finished rides so
            // the endpoint cannot be used to enumerate ride ids.
            if ($ride === null || ! $ride->isActive()) {
                throw ValidationException::withMessages([
                    'ride_id' => ['You can only link an active ride that belongs to you.'],
                ]);
            }
        }

        $active = TripAlert::query()->where('user_id', $user->id)->active()->count();

        $this->assertRoomForAnother($user->id, $active);

        $destinationLabel = trim((string) ($data['destination_label'] ?? ''));

        if ($destinationLabel === '' && $ride !== null) {
            $destinationLabel = (string) $ride->dropoff_address;
        }

        $radius = (int) ($data['radius_m'] ?? config('atutu.trip_alerts.default_radius_m', 500));
        $lead = (int) ($data['lead_m'] ?? config('atutu.trip_alerts.default_lead_m', 1500));
        $minutes = (int) ($data['expires_in_minutes'] ?? config('atutu.trip_alerts.default_ttl_minutes', 240));

        return TripAlert::query()->create([
            'user_id' => $user->id,
            'ride_id' => $ride?->id,
            'transport' => $transport,
            'context' => TripAlert::CONTEXT_TRAVEL,
            'audience' => TripAlert::AUDIENCE_CUSTOMER,
            'kind' => TripAlert::KIND_ARRIVAL,
            'mover' => $ride !== null ? TripAlert::MOVER_COUNTERPARTY : TripAlert::MOVER_SELF,
            'source_type' => $ride !== null ? TripAlert::SOURCE_TAXI_RIDE : null,
            'source_id' => $ride?->id,
            'title' => trim((string) ($data['title'] ?? '')) ?: $this->defaultTitle($transport, $destinationLabel),
            'destination_label' => $destinationLabel,
            'destination_lat' => (float) $data['destination_lat'],
            'destination_lng' => (float) $data['destination_lng'],
            'radius_m' => max(100, min(5000, $radius)),
            'lead_m' => max(0, min(10000, $lead)),
            'status' => TripAlert::STATUS_ACTIVE,
            'expires_at' => now()->addMinutes(max(10, min(720, $minutes))),
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function createBookingAlert(User $user, string $context, array $data): TripAlert
    {
        $sourceType = (string) ($data['source_type'] ?? '');
        $sourceId = (int) ($data['source_id'] ?? 0);

        if ($sourceType === TripAlert::SOURCE_TAXI_RIDE || ! in_array($sourceType, TripAlert::SOURCE_TYPES, true) || $sourceId <= 0) {
            throw ValidationException::withMessages([
                'source_id' => ['Choose a booking to track.'],
            ]);
        }

        $source = $this->describeSource($sourceType, $sourceId);

        if ($source === null || $source['context'] !== $context) {
            throw ValidationException::withMessages([
                'source_id' => ['This booking cannot be tracked right now.'],
            ]);
        }

        $audience = (string) ($data['audience'] ?? TripAlert::AUDIENCE_CUSTOMER);
        $audience = in_array($audience, TripAlert::AUDIENCES, true) ? $audience : TripAlert::AUDIENCE_CUSTOMER;
        $recipientId = $audience === TripAlert::AUDIENCE_CUSTOMER ? $source['customer_id'] : $source['provider_id'];

        abort_unless($recipientId !== null && (int) $recipientId === (int) $user->id, 404);

        /** @var TripAlert $alert */
        $alert = $this->openBookingAlert($source, $audience, $data, true);

        return $alert;
    }

    /**
     * Create the standard customer alert for a HireMe! request so the member is
     * warned as the professional approaches the service address.
     */
    public function trackHireRequest(HireServiceRequest $request): ?TripAlert
    {
        return $this->trackSource(TripAlert::SOURCE_HIRE_REQUEST, (int) $request->id);
    }

    /**
     * Track a restaurant booking for both sides: the guest gets approach and
     * arrival reminders, the venue is told when the guest is approaching.
     */
    public function trackDiningReservation(DiningReservation $reservation): ?TripAlert
    {
        return $this->trackSource(TripAlert::SOURCE_DINING_RESERVATION, (int) $reservation->id);
    }

    /**
     * Track a cinema booking so the guest is reminded as the screening
     * approaches and the venue is told when the guest is nearby.
     */
    public function trackCinemaOrder(CinemaOrder $order): ?TripAlert
    {
        return $this->trackSource(TripAlert::SOURCE_CINEMA_ORDER, (int) $order->id);
    }

    /**
     * Track a Mingalarpar pickup for the member and tell the merchant when the
     * member is close enough to collect.
     */
    public function trackMarketRedemption(MarketRedemption $redemption): ?TripAlert
    {
        return $this->trackSource(TripAlert::SOURCE_MARKET_REDEMPTION, (int) $redemption->id);
    }

    /**
     * Track a parcel for the shipper. The courier's pings then drive the
     * approach and arrival notifications.
     */
    public function trackDelivery(Delivery $delivery): ?TripAlert
    {
        return $this->trackSource(TripAlert::SOURCE_DELIVERY, (int) $delivery->id);
    }

    /**
     * Track a paid ticket order so the attendee is warned as the venue closes
     * in, and the organiser is told when the crowd is on its way.
     */
    public function trackTicketOrder(BookingTicketOrder $order): ?TripAlert
    {
        return $this->trackSource(TripAlert::SOURCE_EVENT_TICKET_ORDER, (int) $order->id);
    }

    /**
     * Track a confirmed stay for the guest, and tell the host when the guest is
     * at the door early.
     */
    public function trackStay(BookingStay $stay): ?TripAlert
    {
        return $this->trackSource(TripAlert::SOURCE_STAY, (int) $stay->id);
    }

    /**
     * Open the standard alerts for a booking by source type and id. This is the
     * entry point the platform event bus uses: a sibling app states the fact,
     * this module decides what it means for a member's journey.
     */
    public function trackSource(string $sourceType, int $sourceId): ?TripAlert
    {
        if (! (bool) config('atutu.trip_alerts.auto_track', true)) {
            return null;
        }

        $source = $this->describeSource($sourceType, $sourceId);

        if ($source === null || $source['customer_id'] === null) {
            return null;
        }

        $customerAlert = $this->openBookingAlert($source, TripAlert::AUDIENCE_CUSTOMER, [], false);

        if (in_array($sourceType, [
            TripAlert::SOURCE_DINING_RESERVATION,
            TripAlert::SOURCE_MARKET_REDEMPTION,
            TripAlert::SOURCE_CINEMA_ORDER,
            TripAlert::SOURCE_EVENT_TICKET_ORDER,
            TripAlert::SOURCE_STAY,
        ], true)) {
            $this->openBookingAlert($source, TripAlert::AUDIENCE_PROVIDER, [], false);
        }

        return $customerAlert;
    }

    /**
     * @param  array<string, mixed>  $source
     * @param  array<string, mixed>  $overrides
     */
    private function openBookingAlert(array $source, string $audience, array $overrides, bool $strict): ?TripAlert
    {
        $recipientId = $audience === TripAlert::AUDIENCE_CUSTOMER ? $source['customer_id'] : $source['provider_id'];

        if ($recipientId === null) {
            if ($strict) {
                throw ValidationException::withMessages([
                    'audience' => ['The other side of this booking is not available yet.'],
                ]);
            }

            return null;
        }

        $existing = TripAlert::query()
            ->where('user_id', $recipientId)
            ->forSource((string) $source['source_type'], (int) $source['source_id'])
            ->where('audience', $audience)
            ->active()
            ->first();

        if ($existing !== null) {
            $existing->forceFill([
                'expires_at' => $this->expiryFor($source, $overrides),
            ])->save();

            return $existing;
        }

        if ($this->activeCount((int) $recipientId) >= $this->maxActive()) {
            if ($strict) {
                throw ValidationException::withMessages([
                    'destination_label' => ['Cancel another alert before adding a new one.'],
                ]);
            }

            return null;
        }

        $customerSide = $audience === TripAlert::AUDIENCE_CUSTOMER;
        $radius = (int) ($overrides['radius_m'] ?? $source['radius_m'] ?? config('atutu.trip_alerts.default_radius_m', 500));
        $lead = (int) ($overrides['lead_m'] ?? $source['lead_m'] ?? config('atutu.trip_alerts.default_lead_m', 1500));
        $title = trim((string) ($overrides['title'] ?? ''));
        $counterpartyId = $customerSide ? $source['provider_id'] : $source['customer_id'];

        return TripAlert::query()->create([
            'user_id' => $recipientId,
            'ride_id' => null,
            'transport' => TripAlert::TRANSPORT_OTHER,
            'context' => (string) $source['context'],
            'audience' => $audience,
            'kind' => $customerSide ? TripAlert::KIND_ARRIVAL : TripAlert::KIND_NEARBY,
            'mover' => $this->moverFor((string) $source['context'], $customerSide),
            'source_type' => (string) $source['source_type'],
            'source_id' => (int) $source['source_id'],
            'counterparty_user_id' => $counterpartyId,
            'title' => $title !== ''
                ? mb_substr($title, 0, 120)
                : (string) ($customerSide ? $source['title_customer'] : ($source['title_provider'] ?? $source['title_customer'])),
            'destination_label' => (string) $source['label'],
            'destination_lat' => (float) $source['latitude'],
            'destination_lng' => (float) $source['longitude'],
            'radius_m' => max(100, min(5000, $radius)),
            'lead_m' => max(0, min(10000, $lead)),
            'status' => TripAlert::STATUS_ACTIVE,
            'expires_at' => $this->expiryFor($source, $overrides),
            'metadata' => $source['metadata'] ?? null,
        ]);
    }

    /**
     * Guests walk to a restaurant or merchant themselves, while a HireMe!
     * professional or courier travels to the customer. Provider alerts always
     * watch the customer closing in.
     */
    private function moverFor(string $context, bool $customerAudience): string
    {
        if (! $customerAudience) {
            return TripAlert::MOVER_COUNTERPARTY;
        }

        return in_array($context, [
            TripAlert::CONTEXT_DINING,
            TripAlert::CONTEXT_MARKET,
            TripAlert::CONTEXT_CINEMA,
            TripAlert::CONTEXT_EVENT,
            TripAlert::CONTEXT_STAY,
        ], true)
            ? TripAlert::MOVER_SELF
            : TripAlert::MOVER_COUNTERPARTY;
    }

    /**
     * @param  array<string, mixed>  $source
     * @param  array<string, mixed>  $overrides
     */
    private function expiryFor(array $source, array $overrides = []): \DateTimeInterface
    {
        $minutes = isset($overrides['expires_in_minutes']) ? (int) $overrides['expires_in_minutes'] : null;

        if ($minutes !== null) {
            return now()->addMinutes(max(10, min(720, $minutes)));
        }

        $expires = $source['expires_at'] ?? null;

        if ($expires instanceof \DateTimeInterface) {
            return $expires->getTimestamp() > now()->getTimestamp()
                ? $expires
                : now()->addMinutes((int) config('atutu.trip_alerts.default_ttl_minutes', 240));
        }

        return now()->addMinutes((int) config('atutu.trip_alerts.default_ttl_minutes', 240));
    }

    /**
     * Resolve a booking into the coordinates, participants and copy needed to
     * track it. Returns null when the booking is missing or has no location.
     *
     * @return array<string, mixed>|null
     */
    private function describeSource(string $sourceType, int $sourceId): ?array
    {
        return match ($sourceType) {
            TripAlert::SOURCE_HIRE_REQUEST => $this->describeHireRequest($sourceId),
            TripAlert::SOURCE_DINING_RESERVATION => $this->describeDiningReservation($sourceId),
            TripAlert::SOURCE_MARKET_REDEMPTION => $this->describeMarketRedemption($sourceId),
            TripAlert::SOURCE_DELIVERY => $this->describeDelivery($sourceId),
            TripAlert::SOURCE_CINEMA_ORDER => $this->describeCinemaOrder($sourceId),
            TripAlert::SOURCE_EVENT_TICKET_ORDER => $this->describeTicketOrder($sourceId),
            TripAlert::SOURCE_STAY => $this->describeStay($sourceId),
            default => null,
        };
    }

    /**
     * @return array<string, mixed>|null
     */
    private function describeHireRequest(int $id): ?array
    {
        $request = HireServiceRequest::query()->find($id);

        if ($request === null
            || in_array($request->status, [
                HireServiceRequest::STATUS_COMPLETED,
                HireServiceRequest::STATUS_CANCELLED,
                HireServiceRequest::STATUS_EXPIRED,
            ], true)
            || $request->latitude === null
            || $request->longitude === null) {
            return null;
        }

        $label = trim((string) $request->address) ?: 'Service address';
        $target = $request->scheduled_at !== null && $request->scheduled_at->isFuture()
            ? $request->scheduled_at->copy()
            : now();

        return [
            'context' => TripAlert::CONTEXT_HIRE,
            'source_type' => TripAlert::SOURCE_HIRE_REQUEST,
            'source_id' => (int) $request->id,
            'customer_id' => (int) $request->customer_id,
            'provider_id' => $request->professional_id !== null ? (int) $request->professional_id : null,
            'label' => $label,
            'latitude' => (float) $request->latitude,
            'longitude' => (float) $request->longitude,
            'radius_m' => 700,
            'lead_m' => 2500,
            'expires_at' => $target->addMinutes((int) config('atutu.trip_alerts.booking_grace_minutes', 180)),
            'title_customer' => mb_substr('HireMe! to '.$label, 0, 120),
            'title_provider' => mb_substr('Customer arriving at '.$label, 0, 120),
            'metadata' => [
                'service_request_id' => (int) $request->id,
                'scheduled_at' => optional($request->scheduled_at)->toIso8601String(),
            ],
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function describeDiningReservation(int $id): ?array
    {
        $reservation = DiningReservation::query()->with('venue')->find($id);
        $venue = $reservation?->venue;

        if ($reservation === null
            || in_array($reservation->status, [
                DiningReservation::STATUS_COMPLETED,
                DiningReservation::STATUS_CANCELLED,
                DiningReservation::STATUS_NO_SHOW,
            ], true)
            || $venue === null
            || $venue->latitude === null
            || $venue->longitude === null) {
            return null;
        }

        $label = trim((string) $venue->name) ?: 'Restaurant';

        return [
            'context' => TripAlert::CONTEXT_DINING,
            'source_type' => TripAlert::SOURCE_DINING_RESERVATION,
            'source_id' => (int) $reservation->id,
            'customer_id' => (int) $reservation->user_id,
            'provider_id' => $reservation->provider_user_id !== null ? (int) $reservation->provider_user_id : null,
            'label' => $label,
            'latitude' => (float) $venue->latitude,
            'longitude' => (float) $venue->longitude,
            'radius_m' => 400,
            'lead_m' => 1200,
            'expires_at' => $reservation->reservationDateAt()->addMinutes(90),
            'title_customer' => mb_substr('Table at '.$label, 0, 120),
            'title_provider' => mb_substr('Guest arriving at '.$label, 0, 120),
            'metadata' => [
                'reservation_id' => (int) $reservation->id,
                'reference' => $reservation->reference,
            ],
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function describeMarketRedemption(int $id): ?array
    {
        $redemption = MarketRedemption::query()->with(['merchant', 'location'])->find($id);
        $location = $redemption?->location;

        if ($redemption === null
            || in_array($redemption->status, [
                MarketRedemption::STATUS_COMPLETED,
                MarketRedemption::STATUS_EXPIRED,
                MarketRedemption::STATUS_CANCELLED,
                MarketRedemption::STATUS_VOIDED,
            ], true)
            || $location === null
            || $location->latitude === null
            || $location->longitude === null) {
            return null;
        }

        $label = trim((string) $location->name)
            ?: trim((string) $redemption->merchant?->name)
            ?: 'Merchant';

        return [
            'context' => TripAlert::CONTEXT_MARKET,
            'source_type' => TripAlert::SOURCE_MARKET_REDEMPTION,
            'source_id' => (int) $redemption->id,
            'customer_id' => (int) $redemption->user_id,
            'provider_id' => $redemption->merchant?->owner_user_id !== null ? (int) $redemption->merchant->owner_user_id : null,
            'label' => $label,
            'latitude' => (float) $location->latitude,
            'longitude' => (float) $location->longitude,
            'radius_m' => 400,
            'lead_m' => 1200,
            'expires_at' => $redemption->expires_at,
            'title_customer' => mb_substr('Pickup at '.$label, 0, 120),
            'title_provider' => mb_substr('Customer arriving at '.$label, 0, 120),
            'metadata' => [
                'redemption_id' => (int) $redemption->id,
                'reference' => $redemption->reference,
                'offer_id' => (int) $redemption->offer_id,
            ],
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function describeCinemaOrder(int $id): ?array
    {
        $order = CinemaOrder::query()->with(['showtime.venue', 'showtime.movie'])->find($id);
        $showtime = $order?->showtime;
        $venue = $showtime?->venue;

        if ($order === null || $showtime === null || $venue === null || $venue->latitude === null || $venue->longitude === null) {
            return null;
        }

        if ($order->status !== CinemaOrder::STATUS_PAID
            || $showtime->status === CinemaShowtime::STATUS_CANCELLED
            || $showtime->hasEnded()) {
            return null;
        }

        $label = trim((string) $venue->name) ?: 'Cinema';
        $movieTitle = trim((string) $showtime->movie?->title);
        $target = $showtime->starts_at !== null && $showtime->starts_at->isFuture()
            ? $showtime->starts_at->copy()
            : now();

        return [
            'context' => TripAlert::CONTEXT_CINEMA,
            'source_type' => TripAlert::SOURCE_CINEMA_ORDER,
            'source_id' => (int) $order->id,
            'customer_id' => (int) $order->user_id,
            'provider_id' => $venue->provider_user_id !== null ? (int) $venue->provider_user_id : null,
            'label' => $label,
            'latitude' => (float) $venue->latitude,
            'longitude' => (float) $venue->longitude,
            'radius_m' => 400,
            'lead_m' => 1500,
            'expires_at' => $target->addMinutes((int) config('atutu.trip_alerts.booking_grace_minutes', 180)),
            'title_customer' => mb_substr(($movieTitle !== '' ? $movieTitle.' at ' : 'Screening at ').$label, 0, 120),
            'title_provider' => mb_substr('Guest arriving for '.($movieTitle !== '' ? $movieTitle : 'a screening'), 0, 120),
            'metadata' => [
                'order_id' => (int) $order->id,
                'reference' => $order->reference,
                'showtime_id' => (int) $showtime->id,
                'movie_id' => (int) $showtime->cinema_movie_id,
                'screen_name' => $showtime->screen_name,
                'starts_at' => optional($showtime->starts_at)->toIso8601String(),
            ],
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function describeTicketOrder(int $id): ?array
    {
        $order = BookingTicketOrder::query()->with('event')->find($id);
        $event = $order?->event;

        if ($order === null || $event === null || $event->latitude === null || $event->longitude === null) {
            return null;
        }

        if ($order->status !== BookingTicketOrder::STATUS_PAID
            || $event->status === BookingEvent::STATUS_CANCELLED
            || $event->starts_at === null
            || $event->hasEnded()) {
            return null;
        }

        $label = trim((string) $event->venue_name) ?: trim((string) $event->title) ?: 'Event';
        $arrival = $event->doors_open_at ?? $event->starts_at;
        $target = $arrival !== null && $arrival->isFuture() ? $arrival->copy() : now();

        return [
            'context' => TripAlert::CONTEXT_EVENT,
            'source_type' => TripAlert::SOURCE_EVENT_TICKET_ORDER,
            'source_id' => (int) $order->id,
            'customer_id' => (int) $order->user_id,
            'provider_id' => $event->organizer_user_id !== null ? (int) $event->organizer_user_id : null,
            'label' => $label,
            'latitude' => (float) $event->latitude,
            'longitude' => (float) $event->longitude,
            'radius_m' => 500,
            'lead_m' => 2000,
            'expires_at' => $target->addMinutes((int) config('atutu.trip_alerts.booking_grace_minutes', 180)),
            'title_customer' => mb_substr($event->title.' at '.$label, 0, 120),
            'title_provider' => mb_substr('Ticket holders arriving for '.$event->title, 0, 120),
            'metadata' => [
                'order_id' => (int) $order->id,
                'reference' => $order->reference,
                'event_id' => (int) $event->id,
                'starts_at' => optional($event->starts_at)->toIso8601String(),
            ],
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function describeStay(int $id): ?array
    {
        $stay = BookingStay::query()->with('property')->find($id);
        $property = $stay?->property;

        if ($stay === null || $property === null || $property->latitude === null || $property->longitude === null) {
            return null;
        }

        if (! in_array($stay->status, [BookingStay::STATUS_CONFIRMED, BookingStay::STATUS_COMPLETED], true)
            || $stay->checked_in_at !== null
            || $stay->check_in === null
            || $stay->check_in->isPast()) {
            return null;
        }

        $label = trim((string) $property->name) ?: 'Stay';

        return [
            'context' => TripAlert::CONTEXT_STAY,
            'source_type' => TripAlert::SOURCE_STAY,
            'source_id' => (int) $stay->id,
            'customer_id' => (int) $stay->user_id,
            'provider_id' => $property->provider_user_id !== null ? (int) $property->provider_user_id : null,
            'label' => $label,
            'latitude' => (float) $property->latitude,
            'longitude' => (float) $property->longitude,
            'radius_m' => 300,
            'lead_m' => 2000,
            'expires_at' => $stay->check_in->copy()->addMinutes((int) config('atutu.trip_alerts.booking_grace_minutes', 180)),
            'title_customer' => mb_substr('Check in at '.$label, 0, 120),
            'title_provider' => mb_substr('Guest arriving at '.$label, 0, 120),
            'metadata' => [
                'stay_id' => (int) $stay->id,
                'reference' => $stay->reference,
                'property_id' => (int) $property->id,
                'check_in' => optional($stay->check_in)->toIso8601String(),
            ],
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function describeDelivery(int $id): ?array
    {
        $delivery = Delivery::query()->find($id);

        if ($delivery === null
            || in_array($delivery->status, [
                Delivery::STATUS_DELIVERED,
                Delivery::STATUS_CANCELLED,
                Delivery::STATUS_FAILED,
            ], true)
            || $delivery->dropoff_lat === null
            || $delivery->dropoff_lng === null) {
            return null;
        }

        $label = trim((string) $delivery->dropoff_address) ?: 'Drop-off address';
        $target = $delivery->estimated_delivery_at !== null && $delivery->estimated_delivery_at->isFuture()
            ? $delivery->estimated_delivery_at->copy()
            : now();

        return [
            'context' => TripAlert::CONTEXT_DELIVERY,
            'source_type' => TripAlert::SOURCE_DELIVERY,
            'source_id' => (int) $delivery->id,
            'customer_id' => (int) $delivery->user_id,
            'provider_id' => $delivery->driver_user_id !== null ? (int) $delivery->driver_user_id : null,
            'label' => $label,
            'latitude' => (float) $delivery->dropoff_lat,
            'longitude' => (float) $delivery->dropoff_lng,
            'radius_m' => 500,
            'lead_m' => 1500,
            'expires_at' => $target->addMinutes((int) config('atutu.trip_alerts.booking_grace_minutes', 180)),
            'title_customer' => mb_substr('Parcel to '.$label, 0, 120),
            'title_provider' => mb_substr('Delivering to '.$label, 0, 120),
            'metadata' => [
                'delivery_id' => (int) $delivery->id,
                'code' => $delivery->code,
            ],
        ];
    }

    /**
     * @return Collection<int, TripAlert>
     */
    public function alertsFor(User $user, int $limit = 30, ?string $context = null): Collection
    {
        $this->expireStale($user->id);

        return TripAlert::query()
            ->where('user_id', $user->id)
            ->when($context !== null && in_array($context, TripAlert::CONTEXTS, true), fn ($query) => $query->where('context', $context))
            ->orderByRaw("case when status = 'active' then 0 else 1 end")
            ->orderByDesc('id')
            ->limit(max(1, min(100, $limit)))
            ->get();
    }

    public function cancel(TripAlert $alert): TripAlert
    {
        if ($alert->isActive()) {
            $alert->forceFill([
                'status' => TripAlert::STATUS_CANCELLED,
                'cancelled_at' => now(),
            ])->save();
        }

        return $alert;
    }

    /**
     * Close every open alert that belongs to a booking, e.g. when a delivery is
     * cancelled or a coupon is voided.
     */
    public function cancelForSource(string $sourceType, int $sourceId): int
    {
        return TripAlert::query()
            ->forSource($sourceType, $sourceId)
            ->active()
            ->update([
                'status' => TripAlert::STATUS_CANCELLED,
                'cancelled_at' => now(),
                'updated_at' => now(),
            ]);
    }

    /**
     * Judge the member's ride-linked alerts against a driver GPS breadcrumb.
     *
     * @return array{approaching: list<int>, arrived: list<int>}
     */
    public function observeRide(TaxiRide $ride, float $lat, float $lng): array
    {
        $alerts = TripAlert::query()
            ->where('ride_id', $ride->id)
            ->where('mover', TripAlert::MOVER_COUNTERPARTY)
            ->active()
            ->get();

        return $this->evaluate($alerts, $lat, $lng, 'counterparty');
    }

    /**
     * Judge a courier's or professional's breadcrumb against the customer
     * alerts linked to their booking.
     *
     * @return array{approaching: list<int>, arrived: list<int>}
     */
    public function observeSource(string $sourceType, int $sourceId, float $lat, float $lng): array
    {
        $alerts = TripAlert::query()
            ->forSource($sourceType, $sourceId)
            ->where('mover', TripAlert::MOVER_COUNTERPARTY)
            ->active()
            ->get();

        return $this->evaluate($alerts, $lat, $lng, 'counterparty');
    }

    /**
     * Resolve every alert linked to a ride when the driver completes the trip,
     * even if the final breadcrumb never crossed the arrival radius.
     */
    public function arriveRide(TaxiRide $ride): int
    {
        $alerts = TripAlert::query()
            ->where('ride_id', $ride->id)
            ->active()
            ->get();

        return $this->arriveAll($alerts);
    }

    /**
     * Resolve open alerts for a booking when its provider marks it arrived or
     * complete.
     */
    public function arriveSource(string $sourceType, int $sourceId): int
    {
        $alerts = TripAlert::query()
            ->forSource($sourceType, $sourceId)
            ->active()
            ->get();

        return $this->arriveAll($alerts);
    }

    /**
     * @param  Collection<int, TripAlert>  $alerts
     */
    private function arriveAll(Collection $alerts): int
    {
        $count = 0;

        foreach ($alerts as $alert) {
            if ($this->claimArrival($alert, null)) {
                $this->notifyArrived($alert, $alert->mover === TripAlert::MOVER_SELF ? 'self' : 'counterparty');
                $count++;
            }
        }

        return $count;
    }

    /**
     * Judge alerts from the observer's own location. The observer can be the
     * alert owner (travelling to their destination) or the counterparty whose
     * movement the alert owner is waiting on.
     *
     * @return array{approaching: list<int>, arrived: list<int>, relayed: int}
     */
    public function observeLocation(User|int $user, float $lat, float $lng): array
    {
        $userId = $user instanceof User ? $user->id : $user;

        $own = TripAlert::query()
            ->where('user_id', $userId)
            ->where('mover', TripAlert::MOVER_SELF)
            ->active()
            ->get();

        $relayed = TripAlert::query()
            ->where('counterparty_user_id', $userId)
            ->where('mover', TripAlert::MOVER_COUNTERPARTY)
            ->active()
            ->get();

        $ownResult = $this->evaluate($own, $lat, $lng, 'self');
        $relayedResult = $this->evaluate($relayed, $lat, $lng, 'counterparty');

        return [
            'approaching' => $ownResult['approaching'],
            'arrived' => $ownResult['arrived'],
            'relayed' => count($relayedResult['approaching']) + count($relayedResult['arrived']),
        ];
    }

    /**
     * Mark every alert whose window has passed, so the active index stays small.
     */
    public function expireStale(?int $userId = null): int
    {
        $query = TripAlert::query()
            ->where('status', TripAlert::STATUS_ACTIVE)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now());

        if ($userId !== null) {
            $query->where('user_id', $userId);
        }

        return $query->update([
            'status' => TripAlert::STATUS_EXPIRED,
            'updated_at' => now(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function present(TripAlert $alert): array
    {
        return [
            'id' => $alert->id,
            'context' => $alert->context ?? TripAlert::CONTEXT_TRAVEL,
            'audience' => $alert->audience ?? TripAlert::AUDIENCE_CUSTOMER,
            'kind' => $alert->kind ?? TripAlert::KIND_ARRIVAL,
            'mover' => $alert->mover ?? TripAlert::MOVER_SELF,
            'transport' => $alert->transport,
            'title' => $alert->title,
            'destination_label' => $alert->destination_label,
            'destination' => [
                'label' => $alert->destination_label,
                'latitude' => $alert->destination_lat,
                'longitude' => $alert->destination_lng,
            ],
            'radius_m' => $alert->radius_m,
            'lead_m' => $alert->lead_m,
            'status' => $alert->status,
            'ride_id' => $alert->ride_id,
            'source_type' => $alert->source_type,
            'source_id' => $alert->source_id,
            'counterparty_user_id' => $alert->counterparty_user_id,
            'distance_m' => $alert->last_distance_m,
            'last_observed_at' => optional($alert->last_observed_at)->toIso8601String(),
            'approach_notified_at' => optional($alert->approach_notified_at)->toIso8601String(),
            'arrived_at' => optional($alert->arrived_at)->toIso8601String(),
            'cancelled_at' => optional($alert->cancelled_at)->toIso8601String(),
            'expires_at' => optional($alert->expires_at)->toIso8601String(),
            'created_at' => optional($alert->created_at)->toIso8601String(),
            'is_active' => $alert->isActive(),
            'is_customer_audience' => $alert->isCustomerAudience(),
        ];
    }

    /**
     * @param  Collection<int, TripAlert>  $alerts
     * @return array{approaching: list<int>, arrived: list<int>}
     */
    private function evaluate(Collection $alerts, float $lat, float $lng, string $mover): array
    {
        $approaching = [];
        $arrived = [];

        foreach ($alerts as $alert) {
            if ($alert->hasExpired()) {
                $alert->forceFill(['status' => TripAlert::STATUS_EXPIRED])->save();

                continue;
            }

            $distance = (int) round($this->distanceMeters(
                $lat,
                $lng,
                (float) $alert->destination_lat,
                (float) $alert->destination_lng,
            ));

            $alert->forceFill([
                'last_distance_m' => $distance,
                'last_observed_at' => now(),
            ])->save();

            if ($distance <= $alert->radius_m) {
                if ($this->claimArrival($alert, $distance)) {
                    $this->notifyArrived($alert, $mover);
                    $arrived[] = (int) $alert->id;
                }

                continue;
            }

            if ($alert->lead_m > 0 && $distance <= $alert->lead_m) {
                if ($this->claimApproach($alert)) {
                    $this->notifyApproaching($alert, $distance, $mover);
                    $approaching[] = (int) $alert->id;
                }
            }
        }

        return ['approaching' => $approaching, 'arrived' => $arrived];
    }

    /**
     * A conditional update makes the notification fire once even when two
     * breadcrumbs (or two devices) report arrival at the same moment.
     */
    private function claimArrival(TripAlert $alert, ?int $distance): bool
    {
        $values = [
            'status' => TripAlert::STATUS_ARRIVED,
            'arrived_at' => now(),
            'last_observed_at' => now(),
            'updated_at' => now(),
        ];

        if ($distance !== null) {
            $values['last_distance_m'] = $distance;
        }

        return TripAlert::query()
            ->whereKey($alert->id)
            ->whereNull('arrived_at')
            ->where('status', TripAlert::STATUS_ACTIVE)
            ->update($values) === 1;
    }

    private function claimApproach(TripAlert $alert): bool
    {
        return TripAlert::query()
            ->whereKey($alert->id)
            ->whereNull('approach_notified_at')
            ->whereNull('arrived_at')
            ->where('status', TripAlert::STATUS_ACTIVE)
            ->update([
                'approach_notified_at' => now(),
                'updated_at' => now(),
            ]) === 1;
    }

    private function notifyApproaching(TripAlert $alert, int $distance, string $mover): void
    {
        $recipientMoves = $mover === 'self';

        if (! $recipientMoves && $alert->isCustomerAudience()) {
            $actor = $this->providerNoun($alert);
            $title = $actor.' is near '.$alert->destination_label;
            $body = $actor.' is about '.$this->distanceText($distance).' from '.$alert->destination_label.'.';
        } elseif (! $alert->isCustomerAudience()) {
            $title = 'Customer is near '.$alert->destination_label;
            $body = 'A customer is about '.$this->distanceText($distance).' from '.$alert->destination_label.'.';
        } else {
            $title = 'Approaching '.$alert->destination_label;
            $body = match ($alert->context) {
                TripAlert::CONTEXT_HIRE => 'About '.$this->distanceText($distance).' from '.$alert->destination_label.'. Your professional is close.',
                TripAlert::CONTEXT_DINING => 'About '.$this->distanceText($distance).' from '.$alert->destination_label.'. Your table is waiting.',
                TripAlert::CONTEXT_CINEMA => 'About '.$this->distanceText($distance).' from '.$alert->destination_label.'. Your screening starts soon.',
                TripAlert::CONTEXT_MARKET => 'About '.$this->distanceText($distance).' from '.$alert->destination_label.'. Get ready to collect your offer.',
                TripAlert::CONTEXT_DELIVERY => 'About '.$this->distanceText($distance).' from '.$alert->destination_label.'.',
                default => match ($alert->transport) {
                    TripAlert::TRANSPORT_TAXI => 'About '.$this->distanceText($distance).' from '.$alert->destination_label.'. Get ready to arrive.',
                    TripAlert::TRANSPORT_BUS => 'About '.$this->distanceText($distance).' from '.$alert->destination_label.'. Get ready to get off.',
                    default => 'About '.$this->distanceText($distance).' from '.$alert->destination_label.'.',
                },
            };
        }

        $this->notify($alert, $this->notificationType($alert, 'approaching'), $title, $body, $distance);
    }

    private function notifyArrived(TripAlert $alert, string $mover): void
    {
        $recipientMoves = $mover === 'self';

        if (! $recipientMoves && $alert->isCustomerAudience()) {
            $actor = $this->providerNoun($alert);
            $title = $actor.' has arrived';
            $body = $actor.' has arrived at '.$alert->destination_label.'.';
        } elseif (! $alert->isCustomerAudience()) {
            $title = 'Customer has arrived';
            $body = 'Your customer has arrived at '.$alert->destination_label.'.';
        } else {
            $title = 'You have arrived at '.$alert->destination_label;
            $body = match ($alert->context) {
                TripAlert::CONTEXT_HIRE => 'You have arrived at '.$alert->destination_label.'. Your professional will meet you there.',
                TripAlert::CONTEXT_DINING => 'You have arrived at '.$alert->destination_label.'. Show your reservation at the desk.',
                TripAlert::CONTEXT_CINEMA => 'You have arrived at '.$alert->destination_label.'. Scan your ticket at the entrance.',
                TripAlert::CONTEXT_MARKET => 'You have arrived at '.$alert->destination_label.'. Show your coupon at the counter.',
                TripAlert::CONTEXT_DELIVERY => 'You have arrived at '.$alert->destination_label.'.',
                default => match ($alert->transport) {
                    TripAlert::TRANSPORT_TAXI => 'You have arrived at '.$alert->destination_label.'. Thanks for riding with Atutu.',
                    TripAlert::TRANSPORT_BUS => 'You have arrived at '.$alert->destination_label.'. Remember to take your belongings.',
                    default => 'You have arrived at '.$alert->destination_label.'.',
                },
            };
        }

        $this->notify($alert, $this->notificationType($alert, 'arrived'), $title, $body, 0);
    }

    private function providerNoun(TripAlert $alert): string
    {
        return match ($alert->context) {
            TripAlert::CONTEXT_HIRE => 'Your HireMe! professional',
            TripAlert::CONTEXT_DELIVERY => 'Your courier',
            TripAlert::CONTEXT_DINING => 'Your restaurant',
            TripAlert::CONTEXT_MARKET => 'The merchant',
            TripAlert::CONTEXT_CINEMA => 'Your cinema',
            default => 'Your driver',
        };
    }

    private function notificationType(TripAlert $alert, string $phase): string
    {
        if (! $alert->isCustomerAudience()) {
            return $phase === 'approaching' ? 'alert.customer_nearby' : 'alert.customer_arrived';
        }

        if (($alert->context ?? TripAlert::CONTEXT_TRAVEL) === TripAlert::CONTEXT_TRAVEL) {
            return 'trip.'.$phase;
        }

        return 'alert.'.$phase;
    }

    private function notify(TripAlert $alert, string $type, string $title, string $body, int $distance): void
    {
        $this->notifications->notify(
            (int) $alert->user_id,
            $type,
            $title,
            $body,
            [
                'trip_alert_id' => $alert->id,
                'context' => $alert->context,
                'audience' => $alert->audience,
                'source_type' => $alert->source_type,
                'source_id' => $alert->source_id,
                'counterparty_user_id' => $alert->counterparty_user_id,
                'transport' => $alert->transport,
                'destination_label' => $alert->destination_label,
                'distance_m' => $distance,
                'ride_id' => $alert->ride_id,
            ],
        );
    }

    private function defaultTitle(string $transport, string $destination): string
    {
        $prefix = match ($transport) {
            TripAlert::TRANSPORT_TAXI => 'Taxi to ',
            TripAlert::TRANSPORT_BUS => 'Bus to ',
            default => 'Alert for ',
        };

        return mb_substr($prefix.$destination, 0, 120);
    }

    private function distanceText(int $meters): string
    {
        if ($meters < 1000) {
            return max(50, $meters).' m';
        }

        return number_format($meters / 1000, 1).' km';
    }

    private function distanceMeters(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $earth = 6371000.0;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2
            + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return $earth * 2 * atan2(sqrt($a), sqrt(max(0.0, 1 - $a)));
    }

    private function activeCount(int $userId): int
    {
        return TripAlert::query()->where('user_id', $userId)->active()->count();
    }

    private function maxActive(): int
    {
        return max(1, (int) config('atutu.trip_alerts.max_active', 10));
    }

    private function assertRoomForAnother(int $userId, ?int $activeCount = null): void
    {
        $active = $activeCount ?? $this->activeCount($userId);

        if ($active >= $this->maxActive()) {
            throw ValidationException::withMessages([
                'destination_label' => ['Cancel another arrival alert before adding a new one.'],
            ]);
        }
    }
}
