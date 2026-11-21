<?php

namespace Database\Seeders;

use App\Modules\Bookings\Models\BookingEvent;
use App\Modules\Bookings\Models\BookingProperty;
use App\Modules\Bookings\Models\BookingRoomType;
use App\Modules\Bookings\Models\BookingStay;
use App\Modules\Bookings\Models\BookingStayReview;
use App\Modules\Bookings\Models\BookingTicket;
use App\Modules\Bookings\Models\BookingTicketOrder;
use App\Modules\Bookings\Models\BookingTicketType;
use App\Modules\Users\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

class BookingsSeeder extends Seeder
{
    public function run(): void
    {
        $currency = (string) config('atutu.bookings.currency', 'MMK');

        $properties = [
            [
                'slug' => 'inya-lake-boutique-hotel',
                'name' => 'Inya Lake Boutique Hotel',
                'type' => BookingProperty::TYPE_HOTEL,
                'description' => 'A calm lakeside hotel a short ride from downtown Yangon, with a garden pool and skyline views.',
                'address' => '42 Inya Road, Kamayut Township',
                'city' => 'Yangon',
                'area' => 'Kamayut',
                'amenities' => ['Free Wi-Fi', 'Breakfast', 'Pool', 'Airport pickup', 'Parking'],
                'check_in_time' => '14:00',
                'check_out_time' => '12:00',
                'cancellation_policy' => BookingProperty::POLICY_FLEXIBLE,
                'is_featured' => true,
                'rooms' => [
                    ['name' => 'Deluxe Lake View', 'max_guests' => 2, 'beds' => 1, 'size_sqm' => 32, 'base_price' => 120000, 'total_units' => 6],
                    ['name' => 'Twin City View', 'max_guests' => 3, 'beds' => 2, 'size_sqm' => 36, 'base_price' => 145000, 'total_units' => 4],
                    ['name' => 'Family Suite', 'max_guests' => 5, 'beds' => 3, 'size_sqm' => 58, 'base_price' => 220000, 'total_units' => 2],
                ],
            ],
            [
                'slug' => 'bagan-thiri-resort',
                'name' => 'Bagan Thiri Resort',
                'type' => BookingProperty::TYPE_RESORT,
                'description' => 'Garden bungalows among the temples of Bagan, with sunrise bike tours and an outdoor pool.',
                'address' => 'Nyaung-U Road, Bagan',
                'city' => 'Bagan',
                'area' => 'Nyaung-U',
                'amenities' => ['Free Wi-Fi', 'Pool', 'Bicycle hire', 'Restaurant', 'Tour desk'],
                'check_in_time' => '15:00',
                'check_out_time' => '11:00',
                'cancellation_policy' => BookingProperty::POLICY_MODERATE,
                'is_featured' => true,
                'rooms' => [
                    ['name' => 'Garden Bungalow', 'max_guests' => 2, 'beds' => 1, 'size_sqm' => 40, 'base_price' => 95000, 'total_units' => 10],
                    ['name' => 'Temple View Bungalow', 'max_guests' => 3, 'beds' => 2, 'size_sqm' => 46, 'base_price' => 130000, 'total_units' => 5],
                ],
            ],
            [
                'slug' => 'mandalay-hill-homestay',
                'name' => 'Mandalay Hill Homestay',
                'type' => BookingProperty::TYPE_HOMESTAY,
                'description' => 'A family homestay at the foot of Mandalay Hill with home-cooked meals and sunset walks.',
                'address' => '19B 26th Street, Aungmyaythazan',
                'city' => 'Mandalay',
                'area' => 'Aungmyaythazan',
                'amenities' => ['Breakfast', 'Home-cooked meals', 'Bicycle hire'],
                'check_in_time' => '13:00',
                'check_out_time' => '12:00',
                'cancellation_policy' => BookingProperty::POLICY_STRICT,
                'is_featured' => false,
                'rooms' => [
                    ['name' => 'Private Double Room', 'max_guests' => 2, 'beds' => 1, 'size_sqm' => 18, 'base_price' => 45000, 'total_units' => 4],
                ],
            ],
        ];

        foreach ($properties as $definition) {
            $rooms = $definition['rooms'];
            unset($definition['rooms']);

            $property = BookingProperty::query()->updateOrCreate(
                ['slug' => $definition['slug']],
                $definition + [
                    'currency' => $currency,
                    'status' => BookingProperty::STATUS_PUBLISHED,
                    'published_at' => now()->subDays(7),
                ],
            );

            foreach ($rooms as $position => $room) {
                BookingRoomType::query()->updateOrCreate(
                    ['booking_property_id' => $property->id, 'name' => $room['name']],
                    $room + ['is_active' => true, 'position' => $position],
                );
            }

            $property->forceFill([
                'min_price' => (int) $property->roomTypes()->min('base_price'),
            ])->save();
        }

        $this->seedPastStays();

        $this->seedEvents($currency);
    }

    protected function seedPastStays(): void
    {
        $aung = User::query()->byPhone('+959100000001')->first();
        $su = User::query()->byPhone('+959100000002')->first();

        if ($aung === null || $su === null) {
            return;
        }

        $property = BookingProperty::query()->where('slug', 'inya-lake-boutique-hotel')->first();

        if ($property === null) {
            return;
        }

        $room = $property->roomTypes()->orderBy('id')->first();

        if ($room === null) {
            return;
        }

        $reviews = [
            [$aung, 5, 'Spotless room, quiet lake view and a very helpful front desk.', now()->subDays(24)],
            [$su, 4, 'Great breakfast and easy airport transfer. The pool closes early.', now()->subDays(11)],
        ];

        foreach ($reviews as $index => [$user, $rating, $comment, $daysAgo]) {
            $checkIn = Carbon::parse($daysAgo)->subDays(2)->startOfDay();
            $checkOut = $checkIn->copy()->addDays(2);

            $stay = BookingStay::query()->firstOrCreate(
                ['reference' => 'STY-DEMO-'.($index + 1)],
                [
                    'user_id' => $user->id,
                    'booking_property_id' => $property->id,
                    'booking_room_type_id' => $room->id,
                    'provider_user_id' => $property->provider_user_id,
                    'status' => BookingStay::STATUS_COMPLETED,
                    'payment_status' => BookingStay::PAYMENT_PAID,
                    'check_in' => $checkIn,
                    'check_out' => $checkOut,
                    'nights' => 2,
                    'rooms' => 1,
                    'guests' => 2,
                    'guest_name' => $user->displayName(),
                    'guest_phone' => $user->phone,
                    'guest_email' => $user->email,
                    'nightly_rate' => $room->base_price,
                    'subtotal' => $room->base_price * 2,
                    'taxes' => 0,
                    'service_fee' => 0,
                    'total' => $room->base_price * 2,
                    'currency' => $property->currency,
                    'cancellation_policy' => $property->cancellation_policy,
                    'cancellation_free_hours' => (int) $property->cancellation_free_hours,
                    'cancellation_refund_bps' => (int) $property->cancellation_refund_bps,
                    'checked_in_at' => $checkIn->copy()->addHours(15),
                    'checked_out_at' => $checkOut->copy()->addHours(11),
                ],
            );

            BookingStayReview::query()->updateOrCreate(
                ['booking_stay_id' => $stay->id],
                [
                    'booking_property_id' => $property->id,
                    'user_id' => $user->id,
                    'rating' => $rating,
                    'cleanliness' => $rating,
                    'location' => 5,
                    'service' => $rating,
                    'value' => max(1, $rating - 1),
                    'comment' => $comment,
                ],
            );
        }

        $property->refreshRating();
    }

    protected function seedEvents(string $currency): void
    {
        $timezone = (string) config('atutu.mini_apps.timezone', 'Asia/Yangon');
        $local = fn (int $days, int $hour, int $minute = 0) => now()->addDays($days)->timezone($timezone)->setTime($hour, $minute)->utc();

        $events = [
            [
                'slug' => 'yangon-music-night',
                'title' => 'Yangon Music Night',
                'description' => 'An open-air evening of Burmese pop, indie and acoustic sets by the lake.',
                'category' => BookingEvent::CATEGORY_MUSIC,
                'venue_name' => 'People’s Park Amphitheatre',
                'address' => 'Pyay Road, Dagon Township',
                'city' => 'Yangon',
                'starts_at' => $local(12, 19),
                'ends_at' => $local(12, 22, 30),
                'doors_open_at' => $local(12, 18),
                'organizer_name' => 'Atutu Events',
                'is_featured' => true,
                'age_limit' => 16,
                'tickets' => [
                    ['name' => 'Early Bird', 'price' => 25000, 'quantity_total' => 200, 'max_per_order' => 4, 'section' => 'Lawn'],
                    ['name' => 'General Admission', 'price' => 40000, 'quantity_total' => 500, 'max_per_order' => 6, 'section' => 'Lawn'],
                    ['name' => 'Front Row', 'price' => 80000, 'quantity_total' => 80, 'max_per_order' => 4, 'section' => 'Front'],
                ],
            ],
            [
                'slug' => 'stand-up-comedy-evening',
                'title' => 'Stand-up Comedy Evening',
                'description' => 'Five Myanmar comedians, one mic and an hour and a half of new material.',
                'category' => BookingEvent::CATEGORY_COMEDY,
                'venue_name' => 'Yangon Comedy Club',
                'address' => 'Kabar Aye Pagoda Road, Bahan',
                'city' => 'Yangon',
                'starts_at' => $local(20, 20),
                'ends_at' => $local(20, 21, 45),
                'doors_open_at' => $local(20, 19, 30),
                'organizer_name' => 'Laugh Riot Collective',
                'is_featured' => false,
                'age_limit' => 18,
                'tickets' => [
                    ['name' => 'Standard', 'price' => 30000, 'quantity_total' => 120, 'max_per_order' => 4, 'section' => 'Table'],
                    ['name' => 'Front Table', 'price' => 55000, 'quantity_total' => 40, 'max_per_order' => 4, 'section' => 'Front'],
                ],
            ],
            [
                'slug' => 'mandalay-food-festival',
                'title' => 'Mandalay Food Festival',
                'description' => 'Two days of street food, home cooking and craft drinks from across Upper Myanmar.',
                'category' => BookingEvent::CATEGORY_FESTIVAL,
                'venue_name' => 'Mandalay Palace Grounds',
                'address' => '66th Street, Aungmyaythazan',
                'city' => 'Mandalay',
                'starts_at' => $local(35, 10),
                'ends_at' => $local(36, 21),
                'doors_open_at' => $local(35, 9, 30),
                'organizer_name' => 'Mandalay Food Guild',
                'is_featured' => true,
                'age_limit' => 0,
                'tickets' => [
                    ['name' => 'Day Pass', 'price' => 15000, 'quantity_total' => 800, 'max_per_order' => 8, 'section' => 'Gate'],
                    ['name' => 'Weekend Pass', 'price' => 25000, 'quantity_total' => 400, 'max_per_order' => 8, 'section' => 'Gate'],
                ],
            ],
        ];

        foreach ($events as $definition) {
            $tickets = $definition['tickets'];
            unset($definition['tickets']);

            $event = BookingEvent::query()->updateOrCreate(
                ['slug' => $definition['slug']],
                $definition + [
                    'timezone' => 'Asia/Yangon',
                    'status' => BookingEvent::STATUS_PUBLISHED,
                    'currency' => $currency,
                ],
            );

            foreach ($tickets as $position => $ticket) {
                BookingTicketType::query()->updateOrCreate(
                    ['booking_event_id' => $event->id, 'name' => $ticket['name']],
                    $ticket + ['is_active' => true, 'position' => $position, 'min_per_order' => 1],
                );
            }
        }

        $this->seedDemoTicketOrder();
    }

    protected function seedDemoTicketOrder(): void
    {
        $user = User::query()->byPhone('+959100000001')->first();
        $event = BookingEvent::query()->where('slug', 'yangon-music-night')->first();

        if ($user === null || $event === null) {
            return;
        }

        $ticketType = $event->ticketTypes()->orderBy('position')->first();

        if ($ticketType === null || BookingTicketOrder::query()->where('reference', 'TIX-DEMO-1')->exists()) {
            return;
        }

        $order = BookingTicketOrder::query()->create([
            'reference' => 'TIX-DEMO-1',
            'user_id' => $user->id,
            'booking_event_id' => $event->id,
            'status' => BookingTicketOrder::STATUS_PAID,
            'payment_status' => BookingTicketOrder::PAYMENT_PAID,
            'subtotal' => $ticketType->price * 2,
            'service_fee' => 0,
            'total' => $ticketType->price * 2,
            'currency' => $event->currency,
        ]);

        foreach ([$user->displayName(), $user->displayName().' +1'] as $attendee) {
            BookingTicket::query()->create([
                'booking_ticket_order_id' => $order->id,
                'booking_ticket_type_id' => $ticketType->id,
                'booking_event_id' => $event->id,
                'user_id' => $user->id,
                'code' => 'TK'.strtoupper(Str::random(18)),
                'attendee_name' => $attendee,
                'attendee_email' => $user->email,
                'status' => BookingTicket::STATUS_VALID,
                'issued_at' => now(),
            ]);
        }

        $ticketType->increment('quantity_sold', 2);
    }
}
