<?php

namespace Tests\Feature;

use App\Modules\Bookings\Models\BookingEvent;
use App\Modules\Bookings\Models\BookingTicket;
use App\Modules\Bookings\Models\BookingTicketOrder;
use App\Modules\Bookings\Models\BookingTicketType;
use App\Modules\Invoices\Support\InvoiceRegistry;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\Wallet;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class EventTicketingTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_event_catalog_exposes_upcoming_events_and_ticket_availability(): void
    {
        $event = $this->event(['title' => 'Yangon Live 2026']);
        $type = $this->ticketType($event, ['name' => 'Standard', 'price' => 50000, 'quantity_total' => 5]);

        $this->event([
            'slug' => 'draft-event-'.Str::lower(Str::random(6)),
            'status' => BookingEvent::STATUS_DRAFT,
        ]);

        $this->event([
            'slug' => 'past-event-'.Str::lower(Str::random(6)),
            'starts_at' => now()->subDays(5),
            'ends_at' => now()->subDays(5)->addHours(3),
        ]);

        $this->getJson('/api/events/meta')
            ->assertOk()
            ->assertJsonPath('currency', 'MMK')
            ->assertJsonPath('categories.0', BookingEvent::CATEGORY_MUSIC);

        $list = $this->getJson('/api/events')->assertOk();
        $this->assertCount(1, $list->json('data'));
        $list->assertJsonPath('data.0.slug', $event->slug)
            ->assertJsonPath('data.0.from_price', 50000);

        $this->getJson('/api/events/'.$event->slug)
            ->assertOk()
            ->assertJsonPath('ticket_types.0.id', $type->id)
            ->assertJsonPath('sales_open', true)
            ->assertJsonPath('has_ended', false);

        $this->getJson('/api/events/'.$event->slug.'/tickets')
            ->assertOk()
            ->assertJsonPath('data.0.remaining', 5)
            ->assertJsonPath('data.0.is_on_sale', true)
            ->assertJsonPath('meta.sales_open', true);

        $this->postJson('/api/events/'.$event->slug.'/quote', [
            'items' => [['ticket_type_id' => $type->id, 'quantity' => 2]],
        ])
            ->assertOk()
            ->assertJsonPath('quantity', 2)
            ->assertJsonPath('subtotal', 100000)
            ->assertJsonPath('service_fee', 0)
            ->assertJsonPath('total', 100000);
    }

    public function test_purchase_issues_tickets_decrements_stock_and_debits_the_wallet(): void
    {
        $buyer = User::factory()->create();
        $this->fund($buyer, 500000);

        $event = $this->event();
        $type = $this->ticketType($event, ['price' => 50000, 'quantity_total' => 5]);

        Sanctum::actingAs($buyer);

        $order = $this->postJson('/api/tickets/events/'.$event->slug.'/orders', [
            'items' => [[
                'ticket_type_id' => $type->id,
                'quantity' => 2,
                'attendees' => [
                    ['name' => 'Aung Aung', 'email' => 'aung@example.com'],
                    ['name' => 'Su Su'],
                ],
            ]],
        ])->assertCreated();

        $order
            ->assertJsonPath('status', BookingTicketOrder::STATUS_PAID)
            ->assertJsonPath('quantity', 2)
            ->assertJsonPath('subtotal', 100000)
            ->assertJsonPath('total', 100000)
            ->assertJsonCount(2, 'tickets');

        $this->assertStringStartsWith('TIX-', $order->json('reference'));

        $codes = collect($order->json('tickets'))->pluck('code');
        $this->assertTrue($codes->every(fn (string $code) => str_starts_with($code, 'TK')));
        $this->assertSame('Aung Aung', $order->json('tickets.0.attendee_name'));

        $this->assertSame(400000, $this->balance($buyer));
        $this->assertSame(100000, $this->systemBalance(WalletService::ACCOUNT_TICKET_CLEARING));
        $this->assertSame(2, (int) $type->fresh()->quantity_sold);
        $this->assertSame(3, $type->fresh()->remaining());

        $this->getJson('/api/tickets/mine')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $this->getJson('/api/tickets/orders')
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }

    public function test_purchase_rejects_oversized_and_sold_out_quantities(): void
    {
        $buyer = User::factory()->create();
        $this->fund($buyer, 500000);

        $event = $this->event();
        $type = $this->ticketType($event, ['price' => 10000, 'quantity_total' => 5, 'min_per_order' => 1, 'max_per_order' => 4]);

        Sanctum::actingAs($buyer);

        $this->postJson('/api/tickets/events/'.$event->slug.'/orders', [
            'items' => [['ticket_type_id' => $type->id, 'quantity' => 5]],
        ])->assertStatus(422);

        $type->forceFill(['quantity_sold' => 4])->save();

        $this->postJson('/api/tickets/events/'.$event->slug.'/orders', [
            'items' => [['ticket_type_id' => $type->id, 'quantity' => 2]],
        ])->assertStatus(422);

        $this->postJson('/api/events/'.$event->slug.'/quote', [
            'items' => [['ticket_type_id' => $type->id, 'quantity' => 5]],
        ])->assertStatus(422);

        $this->assertSame(0, BookingTicketOrder::query()->count());
        $this->assertSame(500000, $this->balance($buyer));
    }

    public function test_purchase_without_wallet_balance_is_rejected(): void
    {
        $buyer = User::factory()->create();
        $event = $this->event();
        $type = $this->ticketType($event);

        Sanctum::actingAs($buyer);

        $this->postJson('/api/tickets/events/'.$event->slug.'/orders', [
            'items' => [['ticket_type_id' => $type->id, 'quantity' => 1]],
        ])->assertStatus(422);

        $this->assertSame(0, BookingTicketOrder::query()->count());
    }

    public function test_ticket_cancellation_refunds_in_full_before_the_deadline(): void
    {
        $buyer = User::factory()->create();
        $this->fund($buyer, 500000);

        $event = $this->event();
        $type = $this->ticketType($event, ['price' => 50000, 'quantity_total' => 5]);

        Sanctum::actingAs($buyer);

        $orderId = (int) $this->postJson('/api/tickets/events/'.$event->slug.'/orders', [
            'items' => [['ticket_type_id' => $type->id, 'quantity' => 2]],
        ])->assertCreated()->json('id');

        $this->postJson('/api/tickets/orders/'.$orderId.'/cancel', ['reason' => 'Cannot attend'])
            ->assertOk()
            ->assertJsonPath('status', BookingTicketOrder::STATUS_REFUNDED)
            ->assertJsonPath('payment_status', BookingTicketOrder::PAYMENT_REFUNDED)
            ->assertJsonPath('refund_amount', 100000);

        $this->assertSame(500000, $this->balance($buyer));
        $this->assertSame(0, $this->systemBalance(WalletService::ACCOUNT_TICKET_CLEARING));
        $this->assertSame(0, (int) $type->fresh()->quantity_sold);
        $this->assertSame(
            0,
            BookingTicket::query()->where('booking_ticket_order_id', $orderId)
                ->where('status', '!=', BookingTicket::STATUS_REFUNDED)
                ->count(),
        );
    }

    public function test_ticket_cancellation_refunds_partially_then_not_at_all(): void
    {
        $buyer = User::factory()->create();
        $this->fund($buyer, 500000);

        $partialEvent = $this->event([
            'slug' => 'partial-event-'.Str::lower(Str::random(6)),
            'starts_at' => now()->addHours(48),
            'ends_at' => now()->addHours(51),
        ]);
        $partialType = $this->ticketType($partialEvent, ['price' => 50000]);

        $lateEvent = $this->event([
            'slug' => 'late-event-'.Str::lower(Str::random(6)),
            'starts_at' => now()->addHours(12),
            'ends_at' => now()->addHours(15),
        ]);
        $lateType = $this->ticketType($lateEvent, ['price' => 50000]);

        Sanctum::actingAs($buyer);

        $partialOrder = (int) $this->postJson('/api/tickets/events/'.$partialEvent->slug.'/orders', [
            'items' => [['ticket_type_id' => $partialType->id, 'quantity' => 2]],
        ])->assertCreated()->json('id');

        $this->postJson('/api/tickets/orders/'.$partialOrder.'/cancel')
            ->assertOk()
            ->assertJsonPath('refund_amount', 50000);

        $this->assertSame(450000, $this->balance($buyer));

        $lateOrder = (int) $this->postJson('/api/tickets/events/'.$lateEvent->slug.'/orders', [
            'items' => [['ticket_type_id' => $lateType->id, 'quantity' => 1]],
        ])->assertCreated()->json('id');

        $this->postJson('/api/tickets/orders/'.$lateOrder.'/cancel')
            ->assertOk()
            ->assertJsonPath('status', BookingTicketOrder::STATUS_CANCELLED)
            ->assertJsonPath('refund_amount', 0);

        $this->assertSame(400000, $this->balance($buyer));
    }

    public function test_organizer_cancellation_forces_a_full_refund(): void
    {
        $organizer = User::factory()->create();
        $buyer = User::factory()->create();
        $this->fund($buyer, 500000);

        $event = $this->event([
            'organizer_user_id' => $organizer->id,
            'starts_at' => now()->addHours(12),
            'ends_at' => now()->addHours(15),
        ]);
        $type = $this->ticketType($event, ['price' => 50000]);

        Sanctum::actingAs($buyer);

        $orderId = (int) $this->postJson('/api/tickets/events/'.$event->slug.'/orders', [
            'items' => [['ticket_type_id' => $type->id, 'quantity' => 2]],
        ])->assertCreated()->json('id');

        Sanctum::actingAs($organizer);

        $this->postJson('/api/tickets/organizer/orders/'.$orderId.'/refund', ['reason' => 'Event cancelled'])
            ->assertOk()
            ->assertJsonPath('status', BookingTicketOrder::STATUS_REFUNDED)
            ->assertJsonPath('refund_amount', 100000);

        $this->assertSame(500000, $this->balance($buyer));
    }

    public function test_organizer_check_in_marks_tickets_used_and_rejects_duplicates(): void
    {
        $organizer = User::factory()->create();
        $stranger = User::factory()->create();
        $buyer = User::factory()->create();
        $this->fund($buyer, 500000);

        $event = $this->event(['organizer_user_id' => $organizer->id]);
        $type = $this->ticketType($event);

        Sanctum::actingAs($buyer);

        $ticket = $this->postJson('/api/tickets/events/'.$event->slug.'/orders', [
            'items' => [['ticket_type_id' => $type->id, 'quantity' => 1]],
        ])->assertCreated()->json('tickets.0');

        Sanctum::actingAs($organizer);

        $this->postJson('/api/tickets/organizer/events/'.$event->id.'/check-in', ['code' => $ticket['code']])
            ->assertOk()
            ->assertJsonPath('status', BookingTicket::STATUS_USED)
            ->assertJsonPath('checked_in_at', fn ($value) => $value !== null);

        $this->postJson('/api/tickets/organizer/events/'.$event->id.'/check-in', ['code' => $ticket['code']])
            ->assertStatus(422);

        Sanctum::actingAs($stranger);

        $this->postJson('/api/tickets/organizer/events/'.$event->id.'/check-in', ['code' => $ticket['code']])
            ->assertForbidden();
    }

    /**
     * The door screen in the web client reads three things: the organizer's event
     * list, one event's checked-in counter, and codes short enough and plain enough
     * for a camera to hand over untouched.
     */
    public function test_organizer_door_exposes_events_counts_and_scannable_codes(): void
    {
        $organizer = User::factory()->create();
        $buyer = User::factory()->create();
        $this->fund($buyer, 500000);

        $event = $this->event(['organizer_user_id' => $organizer->id, 'title' => 'Shwe Pyi Daw Fest']);
        $type = $this->ticketType($event, ['name' => 'Gate A']);

        Sanctum::actingAs($buyer);

        $tickets = $this->postJson('/api/tickets/events/'.$event->slug.'/orders', [
            'items' => [['ticket_type_id' => $type->id, 'quantity' => 2]],
        ])->assertCreated()->json('tickets');

        Sanctum::actingAs($organizer);

        foreach ($tickets as $ticket) {
            $this->assertMatchesRegularExpression('/^[A-Z0-9]{6,40}$/', $ticket['code']);
        }

        $this->getJson('/api/tickets/organizer/events?limit=50')
            ->assertOk()
            ->assertJsonPath('data.0.id', $event->id)
            ->assertJsonPath('data.0.title', 'Shwe Pyi Daw Fest')
            ->assertJsonPath('data.0.tickets_count', 2);

        $this->getJson('/api/tickets/organizer/events/'.$event->id)
            ->assertOk()
            ->assertJsonPath('stats.tickets_sold', 2)
            ->assertJsonPath('stats.checked_in', 0);

        $this->postJson('/api/tickets/organizer/events/'.$event->id.'/check-in', ['code' => $tickets[0]['code']])
            ->assertOk()
            ->assertJsonPath('code', $tickets[0]['code'])
            ->assertJsonPath('ticket_type.name', 'Gate A');

        $this->getJson('/api/tickets/organizer/events/'.$event->id)
            ->assertOk()
            ->assertJsonPath('stats.checked_in', 1);
    }

    public function test_settling_an_ended_event_pays_the_organizer_and_records_the_fee(): void
    {
        $organizer = User::factory()->create();
        $buyer = User::factory()->create();
        $this->fund($buyer, 500000);

        $event = $this->event(['organizer_user_id' => $organizer->id]);
        $type = $this->ticketType($event, ['price' => 50000]);

        Sanctum::actingAs($buyer);

        $orderId = (int) $this->postJson('/api/tickets/events/'.$event->slug.'/orders', [
            'items' => [['ticket_type_id' => $type->id, 'quantity' => 2]],
        ])->assertCreated()->json('id');

        $event->forceFill([
            'starts_at' => now()->subHours(2),
            'ends_at' => now()->subHour(),
        ])->save();

        Sanctum::actingAs($organizer);

        $this->postJson('/api/tickets/organizer/events/'.$event->id.'/settle')
            ->assertOk()
            ->assertJsonPath('settled_orders', 1);

        /** @var BookingTicketOrder $order */
        $order = BookingTicketOrder::query()->findOrFail($orderId);

        $this->assertNotNull($order->settled_at);
        $this->assertNotNull($event->fresh()->settled_at);

        // 8% of the 100000 subtotal is platform revenue, the rest pays out.
        $this->assertSame(92000, $this->balance($organizer));
        $this->assertSame(8000, $this->systemBalance(WalletService::ACCOUNT_PLATFORM_REVENUE));
        $this->assertSame(0, $this->systemBalance(WalletService::ACCOUNT_TICKET_CLEARING));
    }

    public function test_ticket_orders_are_exposed_through_the_invoice_registry(): void
    {
        $buyer = User::factory()->create();
        $this->fund($buyer, 500000);

        $event = $this->event();
        $type = $this->ticketType($event);

        Sanctum::actingAs($buyer);

        $orderId = (int) $this->postJson('/api/tickets/events/'.$event->slug.'/orders', [
            'items' => [['ticket_type_id' => $type->id, 'quantity' => 1]],
        ])->assertCreated()->json('id');

        $this->assertArrayHasKey('tickets', app(InvoiceRegistry::class)->labels());

        $this->getJson('/api/invoices/tickets/'.$orderId)
            ->assertOk()
            ->assertJsonPath('data.status', 'paid')
            ->assertJsonPath('data.total', 50000)
            ->assertJsonCount(1, 'data.items');
    }

    public function test_ticket_endpoints_require_authentication(): void
    {
        $event = $this->event();
        $type = $this->ticketType($event);

        $this->postJson('/api/tickets/events/'.$event->slug.'/orders', [
            'items' => [['ticket_type_id' => $type->id, 'quantity' => 1]],
        ])->assertUnauthorized();
    }

    private function event(array $attributes = []): BookingEvent
    {
        return BookingEvent::query()->create(array_merge([
            'slug' => 'live-event-'.Str::lower(Str::random(8)),
            'title' => 'Smoke Live Show',
            'category' => BookingEvent::CATEGORY_MUSIC,
            'venue_name' => 'Test Arena',
            'address' => '2 Test Road',
            'city' => 'Yangon',
            'timezone' => 'Asia/Yangon',
            'starts_at' => now()->addDays(12),
            'ends_at' => now()->addDays(12)->addHours(3),
            'organizer_name' => 'Smoke Events',
            'status' => BookingEvent::STATUS_PUBLISHED,
            'currency' => 'ATT',
        ], $attributes));
    }

    private function ticketType(BookingEvent $event, array $attributes = []): BookingTicketType
    {
        return $event->ticketTypes()->create(array_merge([
            'name' => 'Standard',
            'price' => 50000,
            'quantity_total' => 5,
            'quantity_sold' => 0,
            'min_per_order' => 1,
            'max_per_order' => 10,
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

    private function balance(User $user): int
    {
        return (int) Wallet::query()->where('user_id', $user->id)->value('balance');
    }

    private function systemBalance(string $account): int
    {
        return (int) Wallet::query()
            ->where('type', Wallet::TYPE_SYSTEM)
            ->where('code', $account)
            ->value('balance');
    }
}
