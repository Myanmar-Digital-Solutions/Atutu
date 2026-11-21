<?php

namespace Tests\Feature;

use App\Modules\Bookings\Models\BookingEvent;
use App\Modules\Bookings\Models\BookingInventory;
use App\Modules\Bookings\Models\BookingProperty;
use App\Modules\Bookings\Models\BookingRoomType;
use App\Modules\Bookings\Models\BookingStay;
use App\Modules\Bookings\Models\BookingTicket;
use App\Modules\Bookings\Models\BookingTicketOrder;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminBookingsPanelTest extends TestCase
{
    use RefreshDatabase;

    public function test_booking_admin_pages_render(): void
    {
        [$property, $roomType, $stay, $event, $order] = $this->fixtures();

        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $pages = [
            route('admin.stays.index') => 200,
            route('admin.stays.properties.index') => 200,
            route('admin.stays.properties.index', ['q' => 'smoke', 'state' => BookingProperty::STATUS_PUBLISHED, 'sort' => 'rating']) => 200,
            route('admin.stays.properties.show', $property) => 200,
            route('admin.stays.room-types.inventory', $roomType) => 200,
            route('admin.stays.bookings.index') => 200,
            route('admin.stays.bookings.index', ['q' => 'smoke', 'status' => BookingStay::STATUS_CONFIRMED, 'sort' => 'check_in']) => 200,
            route('admin.stays.bookings.show', $stay) => 200,
            route('admin.events.index') => 200,
            route('admin.events.index', ['q' => 'smoke', 'state' => BookingEvent::STATUS_PUBLISHED, 'sort' => 'soonest']) => 200,
            route('admin.events.show', $event) => 200,
            route('admin.events.orders.index') => 200,
            route('admin.events.orders.index', ['q' => 'smoke', 'status' => BookingTicketOrder::STATUS_PAID, 'sort' => 'total']) => 200,
            route('admin.events.orders.show', $order) => 200,
        ];

        foreach ($pages as $url => $status) {
            $this->get($url)->assertStatus($status);
        }
    }

    public function test_admin_can_cancel_a_stay_and_refund_a_ticket_order(): void
    {
        [$property, $roomType, $stay, $event, $order] = $this->fixtures();

        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $this->post(route('admin.stays.bookings.cancel', $stay), ['reason' => 'Admin cancelled'])
            ->assertRedirect(route('admin.stays.bookings.show', $stay));

        $stay->refresh();

        $this->assertSame(BookingStay::STATUS_CANCELLED, $stay->status);
        $this->assertSame(BookingStay::PAYMENT_REFUNDED, $stay->payment_status);
        $this->assertSame(100000, (int) $stay->refund_amount);

        $this->post(route('admin.events.orders.refund', $order), ['reason' => 'Event cancelled'])
            ->assertRedirect(route('admin.events.orders.show', $order));

        $order->refresh();

        $this->assertSame(BookingTicketOrder::STATUS_REFUNDED, $order->status);
        $this->assertSame(BookingTicketOrder::PAYMENT_REFUNDED, $order->payment_status);
        $this->assertSame(50000, (int) $order->refund_amount);
    }

    public function test_non_admins_cannot_open_the_booking_console(): void
    {
        [$property, $roomType, $stay, $event, $order] = $this->fixtures();

        $this->actingAs(User::factory()->create());

        $this->get(route('admin.stays.index'))->assertForbidden();
        $this->get(route('admin.events.index'))->assertForbidden();
    }

    /**
     * @return array{0: BookingProperty, 1: BookingRoomType, 2: BookingStay, 3: BookingEvent, 4: BookingTicketOrder}
     */
    private function fixtures(): array
    {
        $guest = User::factory()->create(['name' => 'Smoke Guest']);
        $organizer = User::factory()->create(['name' => 'Smoke Organizer']);

        $property = BookingProperty::query()->create([
            'slug' => 'smoke-panel-hotel-'.Str::lower(Str::random(6)),
            'name' => 'Smoke Panel Hotel',
            'type' => BookingProperty::TYPE_HOTEL,
            'address' => '3 Test Street',
            'city' => 'Yangon',
            'status' => BookingProperty::STATUS_PUBLISHED,
            'cancellation_policy' => BookingProperty::POLICY_FLEXIBLE,
            'cancellation_free_hours' => 24,
            'cancellation_refund_bps' => 10000,
            'currency' => 'ATT',
            'min_price' => 50000,
            'published_at' => now(),
        ]);

        $roomType = $property->roomTypes()->create([
            'name' => 'Panel Deluxe',
            'max_guests' => 2,
            'beds' => 1,
            'base_price' => 50000,
            'total_units' => 2,
            'is_active' => true,
        ]);

        BookingInventory::query()->create([
            'booking_room_type_id' => $roomType->id,
            'date' => now()->addDays(10)->toDateString(),
            'total_units' => 2,
            'booked_units' => 1,
            'price' => null,
            'is_closed' => false,
        ]);

        $stay = BookingStay::query()->create([
            'reference' => 'STY-PANEL-1',
            'user_id' => $guest->id,
            'booking_property_id' => $property->id,
            'booking_room_type_id' => $roomType->id,
            'status' => BookingStay::STATUS_CONFIRMED,
            'payment_status' => BookingStay::PAYMENT_PAID,
            'check_in' => now()->addDays(10)->toDateString(),
            'check_out' => now()->addDays(12)->toDateString(),
            'nights' => 2,
            'rooms' => 1,
            'guests' => 1,
            'guest_name' => $guest->name,
            'nightly_rate' => 50000,
            'subtotal' => 100000,
            'taxes' => 0,
            'service_fee' => 0,
            'total' => 100000,
            'currency' => 'ATT',
            'cancellation_policy' => BookingProperty::POLICY_FLEXIBLE,
            'cancellation_free_hours' => 24,
            'cancellation_refund_bps' => 10000,
        ]);

        $event = BookingEvent::query()->create([
            'slug' => 'smoke-panel-event-'.Str::lower(Str::random(6)),
            'title' => 'Smoke Panel Concert',
            'category' => BookingEvent::CATEGORY_MUSIC,
            'venue_name' => 'Panel Arena',
            'city' => 'Yangon',
            'timezone' => 'Asia/Yangon',
            'starts_at' => now()->addDays(12),
            'ends_at' => now()->addDays(12)->addHours(3),
            'organizer_name' => $organizer->name,
            'organizer_user_id' => $organizer->id,
            'status' => BookingEvent::STATUS_PUBLISHED,
            'currency' => 'ATT',
        ]);

        $ticketType = $event->ticketTypes()->create([
            'name' => 'Panel Standard',
            'price' => 50000,
            'quantity_total' => 10,
            'quantity_sold' => 1,
            'min_per_order' => 1,
            'max_per_order' => 10,
            'is_active' => true,
        ]);

        $order = BookingTicketOrder::query()->create([
            'reference' => 'TIX-PANEL-1',
            'user_id' => $guest->id,
            'booking_event_id' => $event->id,
            'status' => BookingTicketOrder::STATUS_PAID,
            'payment_status' => BookingTicketOrder::PAYMENT_PAID,
            'subtotal' => 50000,
            'service_fee' => 0,
            'total' => 50000,
            'currency' => 'ATT',
        ]);

        BookingTicket::query()->create([
            'booking_ticket_order_id' => $order->id,
            'booking_ticket_type_id' => $ticketType->id,
            'booking_event_id' => $event->id,
            'user_id' => $guest->id,
            'code' => 'TK'.Str::upper(Str::random(16)),
            'attendee_name' => $guest->name,
            'status' => BookingTicket::STATUS_VALID,
            'issued_at' => now(),
        ]);

        return [$property, $roomType, $stay, $event, $order];
    }
}
