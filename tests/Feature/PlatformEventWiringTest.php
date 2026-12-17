<?php

namespace Tests\Feature;

use App\Modules\Bookings\Models\BookingEvent;
use App\Modules\Bookings\Models\BookingProperty;
use App\Modules\Bookings\Models\BookingRoomType;
use App\Modules\Bookings\Models\BookingTicketType;
use App\Modules\Integrations\Outbox\Models\OutboxEvent;
use App\Modules\MiniApps\Models\MiniAppEventLog;
use App\Modules\MiniApps\Platform\PlatformEventBus;
use App\Modules\MiniApps\Support\Manifest\ManifestRegistry;
use App\Modules\Shop\Models\Order;
use App\Modules\Shop\Services\FulfillmentService;
use App\Modules\TripAlerts\Models\TripAlert;
use App\Modules\TripAlerts\Platform\TrackBookedTrips;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The platform event bus is how one mini app tells another that something became
 * true. These tests pin the whole chain down: a manifest declares a fact, the flow
 * that makes it true publishes it, the subscriber on the other side reacts, and the
 * same statement lands in the durable outbox for webhook partners.
 */
class PlatformEventWiringTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Record the outbox row instead of draining it inline, so a fact published
        // inside a booking transaction is visible to the assertion.
        config()->set('atutu.outbox.enabled', true);
        config()->set('atutu.outbox.inline', false);
        config()->set('atutu.platform.log_events', true);
    }

    public function test_declared_facts_are_namespaced_and_the_booking_facts_are_answered(): void
    {
        $bus = app(PlatformEventBus::class);
        $published = $bus->publishedFacts();
        $subscriptions = $bus->subscriptions();

        $this->assertSame([], app(ManifestRegistry::class)->problems());

        foreach ($published as $fact => $slugs) {
            foreach ($slugs as $slug) {
                $this->assertStringStartsWith($slug.'.', $fact);
            }
        }

        foreach (['events.ticket.purchased', 'events.ticket.cancelled', 'stays.booking.confirmed', 'stays.booking.cancelled'] as $fact) {
            $this->assertArrayHasKey($fact, $published);
            $this->assertArrayHasKey($fact, $subscriptions, $fact.' is published but nobody listens.');
            $this->assertContains(TrackBookedTrips::class, $subscriptions[$fact]);
        }

        $this->assertArrayHasKey('shop.order.paid', $published);

        $unanswered = array_column($bus->graph()['unanswered'], 'event');
        $this->assertNotContains(TrackBookedTrips::class, $unanswered);
    }

    public function test_a_ticket_purchase_opens_the_journey_alert_for_both_sides(): void
    {
        $buyer = User::factory()->create();
        $organizer = User::factory()->create();
        $this->fund($buyer, 500000);

        $event = $this->event(['organizer_user_id' => $organizer->id]);
        $type = $this->ticketType($event, ['price' => 50000, 'quantity_total' => 5]);

        Sanctum::actingAs($buyer);

        $orderId = (int) $this->postJson('/api/tickets/events/'.$event->slug.'/orders', [
            'items' => [['ticket_type_id' => $type->id, 'quantity' => 2]],
        ])->assertCreated()->json('id');

        $this->assertDatabaseHas('trip_alerts', [
            'user_id' => $buyer->id,
            'context' => TripAlert::CONTEXT_EVENT,
            'audience' => TripAlert::AUDIENCE_CUSTOMER,
            'source_type' => TripAlert::SOURCE_EVENT_TICKET_ORDER,
            'source_id' => $orderId,
            'status' => TripAlert::STATUS_ACTIVE,
            'destination_label' => 'Test Arena',
        ]);

        $this->assertDatabaseHas('trip_alerts', [
            'user_id' => $organizer->id,
            'context' => TripAlert::CONTEXT_EVENT,
            'audience' => TripAlert::AUDIENCE_PROVIDER,
            'source_type' => TripAlert::SOURCE_EVENT_TICKET_ORDER,
            'source_id' => $orderId,
            'status' => TripAlert::STATUS_ACTIVE,
        ]);

        $this->assertSame(
            1,
            MiniAppEventLog::query()
                ->where('event', 'events.ticket.purchased')
                ->where('publisher_slug', 'events')
                ->where('listener', 'TrackBookedTrips')
                ->where('status', MiniAppEventLog::STATUS_DELIVERED)
                ->count(),
        );

        $outbox = $this->outboxRow('events.ticket.purchased', 'events');
        $this->assertSame($orderId, $outbox['order_id']);
        $this->assertSame((int) $event->id, $outbox['event_id']);
        $this->assertSame((int) $buyer->id, $outbox['buyer_id']);
    }

    public function test_cancelling_a_ticket_order_closes_the_journey_alert(): void
    {
        $buyer = User::factory()->create();
        $this->fund($buyer, 500000);

        $event = $this->event();
        $type = $this->ticketType($event, ['price' => 50000, 'quantity_total' => 5]);

        Sanctum::actingAs($buyer);

        $orderId = (int) $this->postJson('/api/tickets/events/'.$event->slug.'/orders', [
            'items' => [['ticket_type_id' => $type->id, 'quantity' => 1]],
        ])->assertCreated()->json('id');

        $this->postJson('/api/tickets/orders/'.$orderId.'/cancel', ['reason' => 'Cannot attend'])
            ->assertOk();

        $this->assertSame(
            0,
            TripAlert::query()->active()
                ->where('source_type', TripAlert::SOURCE_EVENT_TICKET_ORDER)
                ->where('source_id', $orderId)
                ->count(),
        );

        $this->assertDatabaseHas('trip_alerts', [
            'source_type' => TripAlert::SOURCE_EVENT_TICKET_ORDER,
            'source_id' => $orderId,
            'status' => TripAlert::STATUS_CANCELLED,
        ]);

        $this->assertDatabaseHas('mini_app_event_logs', [
            'event' => 'events.ticket.cancelled',
            'listener' => 'TrackBookedTrips',
            'status' => MiniAppEventLog::STATUS_DELIVERED,
        ]);
    }

    public function test_a_stay_booking_opens_a_check_in_alert_and_cancelling_closes_it(): void
    {
        $guest = User::factory()->create();
        $host = User::factory()->create();
        $this->fund($guest, 500000);

        $property = $this->property(['provider_user_id' => $host->id]);
        $roomType = $this->roomType($property, ['base_price' => 50000, 'total_units' => 2]);

        Sanctum::actingAs($guest);

        $stayId = (int) $this->postJson('/api/stays/properties/'.$property->slug.'/bookings', [
            'room_type_id' => $roomType->id,
            'check_in' => now()->addDays(10)->toDateString(),
            'check_out' => now()->addDays(11)->toDateString(),
            'rooms' => 1,
            'guests' => 2,
            'guest_name' => 'Ma Thiri',
        ])->assertCreated()->json('id');

        $this->assertDatabaseHas('trip_alerts', [
            'user_id' => $guest->id,
            'context' => TripAlert::CONTEXT_STAY,
            'audience' => TripAlert::AUDIENCE_CUSTOMER,
            'source_type' => TripAlert::SOURCE_STAY,
            'source_id' => $stayId,
            'status' => TripAlert::STATUS_ACTIVE,
            'destination_label' => 'Smoke Hotel',
        ]);

        $this->assertDatabaseHas('trip_alerts', [
            'user_id' => $host->id,
            'source_type' => TripAlert::SOURCE_STAY,
            'source_id' => $stayId,
            'audience' => TripAlert::AUDIENCE_PROVIDER,
            'status' => TripAlert::STATUS_ACTIVE,
        ]);

        $outbox = $this->outboxRow('stays.booking.confirmed', 'stays');
        $this->assertSame($stayId, $outbox['stay_id']);
        $this->assertSame((int) $guest->id, $outbox['guest_id']);

        $this->postJson('/api/stays/bookings/'.$stayId.'/cancel', ['reason' => 'Plans changed'])
            ->assertOk();

        $this->assertSame(
            0,
            TripAlert::query()->active()
                ->where('source_type', TripAlert::SOURCE_STAY)
                ->where('source_id', $stayId)
                ->count(),
        );
    }

    public function test_replaying_a_fact_refreshes_the_alert_instead_of_opening_a_second_one(): void
    {
        $buyer = User::factory()->create();
        $this->fund($buyer, 500000);

        $event = $this->event();
        $type = $this->ticketType($event, ['price' => 50000, 'quantity_total' => 5]);

        Sanctum::actingAs($buyer);

        $orderId = (int) $this->postJson('/api/tickets/events/'.$event->slug.'/orders', [
            'items' => [['ticket_type_id' => $type->id, 'quantity' => 1]],
        ])->assertCreated()->json('id');

        $first = TripAlert::query()
            ->where('user_id', $buyer->id)
            ->where('source_type', TripAlert::SOURCE_EVENT_TICKET_ORDER)
            ->where('source_id', $orderId)
            ->sole();

        app(PlatformEventBus::class)->publish(
            'events.ticket.purchased',
            ['order_id' => $orderId, 'buyer_id' => (int) $buyer->id],
            $buyer,
            'events',
        );

        $again = TripAlert::query()
            ->where('user_id', $buyer->id)
            ->where('source_type', TripAlert::SOURCE_EVENT_TICKET_ORDER)
            ->where('source_id', $orderId)
            ->get();

        $this->assertCount(1, $again);
        $this->assertSame($first->id, $again->first()->id);
    }

    public function test_a_fact_with_no_subscriber_still_reaches_the_outbox(): void
    {
        $buyer = User::factory()->create();

        $order = Order::query()->create([
            'user_id' => $buyer->id,
            'number' => 'ORD-'.Str::upper(Str::random(8)),
            'status' => Order::STATUS_PENDING,
            'payment_status' => Order::PAYMENT_PAID,
            'fulfillment_type' => Order::FULFILLMENT_PICKUP,
            'subtotal' => 12500,
            'shipping_fee' => 0,
            'total' => 12500,
            'currency' => 'MMK',
            'placed_at' => now(),
        ]);

        app(FulfillmentService::class)->markPaid($order);

        $outbox = $this->outboxRow('shop.order.paid', 'shop');
        $this->assertSame((int) $order->id, $outbox['order_id']);
        $this->assertSame(12500, $outbox['total']);
        $this->assertSame('pickup', $outbox['fulfillment_type']);

        $this->assertSame(
            0,
            MiniAppEventLog::query()->where('event', 'shop.order.paid')->count(),
            'A fact nobody subscribes to is still relayed, never silently delivered to nobody.',
        );
    }

    /**
     * A trip context the client does not know still renders, but as an unnamed
     * card with no way back to the booking that caused it.
     */
    public function test_the_web_client_labels_and_jumps_every_trip_context(): void
    {
        $js = (string) file_get_contents(public_path('web/app.js'));

        preg_match('/const TRIP_ALERT_CONTEXTS = \{(.*?)\n    \};/s', $js, $labels);
        $this->assertNotEmpty($labels[1] ?? '', 'Could not locate TRIP_ALERT_CONTEXTS in app.js.');
        preg_match_all('/^\s+([a-z_]+):/m', $labels[1], $keyed);

        preg_match('/function tripAlertSourceView\(alert\).*?switch \(alert\.context\) \{(.*?)\n        \}/s', $js, $jumps);
        $this->assertNotEmpty($jumps[1] ?? '', 'Could not locate tripAlertSourceView in app.js.');
        preg_match_all("/case '([a-z_]+)':/", $jumps[1], $cases);

        foreach (TripAlert::CONTEXTS as $context) {
            $this->assertContains($context, $keyed[1], "app.js has no label for the [{$context}] trip context.");

            if ($context === TripAlert::CONTEXT_TRAVEL) {
                continue;
            }

            $this->assertContains($context, $cases[1], "app.js has no way to open the [{$context}] booking.");
        }
    }

    /**
     * The bus mirrors each fact into the durable outbox as an envelope, with the
     * business fields under `payload`, so a partner sees who said it and when.
     *
     * @return array<string, mixed>
     */
    private function outboxRow(string $event, ?string $sourceApp = null): array
    {
        $row = OutboxEvent::query()->where('event', $event)->latest('id')->first();
        $this->assertNotNull($row, "No outbox row was recorded for [{$event}].");

        $envelope = $row->payload ?? [];
        $this->assertNotEmpty($envelope['platform_event_id'] ?? null);
        $this->assertNotEmpty($envelope['occurred_at'] ?? null);

        if ($sourceApp !== null) {
            $this->assertSame($sourceApp, $envelope['source_app'] ?? null);
        }

        return $envelope['payload'] ?? [];
    }

    private function event(array $attributes = []): BookingEvent
    {
        return BookingEvent::query()->create(array_merge([
            'slug' => 'wired-event-'.Str::lower(Str::random(8)),
            'title' => 'Wired Live Show',
            'category' => BookingEvent::CATEGORY_MUSIC,
            'venue_name' => 'Test Arena',
            'address' => '2 Test Road',
            'city' => 'Yangon',
            'timezone' => 'Asia/Yangon',
            'latitude' => 16.8409,
            'longitude' => 96.1735,
            'starts_at' => now()->addDays(12),
            'ends_at' => now()->addDays(12)->addHours(3),
            'organizer_name' => 'Wired Events',
            'status' => BookingEvent::STATUS_PUBLISHED,
            'currency' => 'ATT',
        ], $attributes));
    }

    private function ticketType(BookingEvent $event, array $attributes = []): BookingTicketType
    {
        return $event->ticketTypes()->create(array_merge([
            'name' => 'Standard',
            'price' => 50000,
            'quantity_total' => 10,
            'quantity_sold' => 0,
            'min_per_order' => 1,
            'max_per_order' => 10,
            'is_active' => true,
            'position' => 0,
        ], $attributes));
    }

    private function property(array $attributes = []): BookingProperty
    {
        return BookingProperty::query()->create(array_merge([
            'slug' => 'wired-hotel-'.Str::lower(Str::random(8)),
            'name' => 'Smoke Hotel',
            'type' => BookingProperty::TYPE_HOTEL,
            'address' => '1 Test Street',
            'city' => 'Yangon',
            'latitude' => 16.8750,
            'longitude' => 96.1550,
            'status' => BookingProperty::STATUS_PUBLISHED,
            'cancellation_policy' => BookingProperty::POLICY_FLEXIBLE,
            'cancellation_free_hours' => 24,
            'cancellation_refund_bps' => 10000,
            'currency' => 'ATT',
            'published_at' => now(),
        ], $attributes));
    }

    private function roomType(BookingProperty $property, array $attributes = []): BookingRoomType
    {
        return $property->roomTypes()->create(array_merge([
            'name' => 'Deluxe Room',
            'max_guests' => 2,
            'beds' => 1,
            'base_price' => 50000,
            'total_units' => 2,
            'is_active' => true,
            'position' => 0,
        ], $attributes));
    }

    private function fund(User $user, int $amount): void
    {
        app(WalletService::class)->credit(
            $user,
            $amount,
            WalletTransaction::REASON_TOPUP,
            null,
            'Test wallet funding',
        );
    }
}
