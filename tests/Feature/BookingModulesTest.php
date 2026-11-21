<?php

namespace Tests\Feature;

use App\Modules\Cinema\Models\CinemaMovie;
use App\Modules\Cinema\Models\CinemaOrder;
use App\Modules\Cinema\Models\CinemaShowtime;
use App\Modules\Cinema\Models\CinemaTicket;
use App\Modules\Cinema\Models\CinemaVenue;
use App\Modules\Dining\Models\DiningReservation;
use App\Modules\Dining\Models\DiningVenue;
use App\Modules\Tours\Models\Tour;
use App\Modules\Tours\Models\TourBooking;
use App\Modules\Tours\Models\TourDeparture;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\Wallet;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use App\Modules\Wellness\Models\WellnessAppointment;
use App\Modules\Wellness\Models\WellnessService;
use App\Modules\Wellness\Models\WellnessVenue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BookingModulesTest extends TestCase
{
    use RefreshDatabase;

    public function test_dining_catalog_lists_published_venues_with_tables(): void
    {
        $venue = $this->diningVenue(['city' => 'Yangon', 'cuisine' => 'Burmese']);
        $this->diningTable($venue, ['name' => 'Window 4', 'capacity' => 4]);

        $this->diningVenue([
            'slug' => 'draft-dining-'.Str::lower(Str::random(6)),
            'status' => DiningVenue::STATUS_DRAFT,
            'published_at' => null,
        ]);

        $meta = $this->getJson('/api/dining/meta')->assertOk();
        $this->assertContains('Yangon', $meta->json('cities'));
        $this->assertContains('Burmese', $meta->json('cuisines'));
        $this->assertSame(12, $meta->json('limits.max_party'));

        $list = $this->getJson('/api/dining/venues')->assertOk();
        $this->assertCount(1, $list->json('data'));
        $list->assertJsonPath('data.0.slug', $venue->slug)
            ->assertJsonCount(1, 'data.0.tables')
            ->assertJsonPath('data.0.tables.0.name', 'Window 4');

        $this->getJson('/api/dining/venues/'.$venue->slug)
            ->assertOk()
            ->assertJsonPath('slug', $venue->slug)
            ->assertJsonPath('tables.0.capacity', 4);

        $this->getJson('/api/dining/venues/draft-dining-missing')->assertNotFound();
    }

    public function test_dining_availability_and_quote_price_the_deposit(): void
    {
        $venue = $this->diningVenue(['deposit_amount' => 20000]);
        $this->diningTable($venue, ['capacity' => 4]);
        $date = now()->addDays(3)->toDateString();

        $availability = $this->getJson('/api/dining/venues/'.$venue->slug.'/availability?'.http_build_query([
            'date' => $date,
            'party_size' => 4,
        ]))->assertOk();

        $availability->assertJsonPath('date', $date)
            ->assertJsonPath('party_size', 4);

        $slot = collect($availability->json('slots'))->firstWhere('time', '19:00');
        $this->assertNotEmpty($slot);
        $this->assertTrue($slot['available']);
        $this->assertSame(1, $slot['remaining_tables']);

        $this->postJson('/api/dining/venues/'.$venue->slug.'/quote', [
            'reservation_date' => $date,
            'reservation_time' => '19:00',
            'party_size' => 4,
        ])
            ->assertOk()
            ->assertJsonPath('deposit', 20000)
            ->assertJsonPath('total', 20000)
            ->assertJsonPath('currency', 'ATT');

        $this->getJson('/api/dining/venues/'.$venue->slug.'/availability?'.http_build_query([
            'date' => $date,
            'party_size' => 20,
        ]))->assertStatus(422);
    }

    public function test_dining_reservation_debits_the_wallet_and_cancels_with_a_refund(): void
    {
        $guest = User::factory()->create();
        $this->fund($guest, 100000);

        $venue = $this->diningVenue(['deposit_amount' => 20000]);
        $this->diningTable($venue, ['capacity' => 4]);
        $date = now()->addDays(3)->toDateString();

        Sanctum::actingAs($guest);

        $reservation = $this->postJson('/api/dining/venues/'.$venue->slug.'/reservations', [
            'reservation_date' => $date,
            'reservation_time' => '19:00',
            'party_size' => 4,
            'guest_name' => 'Ma Thiri',
            'special_requests' => 'Window seat if possible',
        ])->assertCreated();

        $reservation
            ->assertJsonPath('status', DiningReservation::STATUS_CONFIRMED)
            ->assertJsonPath('payment_status', DiningReservation::PAYMENT_PAID)
            ->assertJsonPath('total', 20000)
            ->assertJsonPath('deposit_amount', 20000)
            ->assertJsonPath('guest_name', 'Ma Thiri')
            ->assertJsonPath('venue.slug', $venue->slug)
            ->assertJsonPath('table.capacity', 4)
            ->assertJsonPath('can_cancel', true);

        $this->assertStringStartsWith('DIN-', $reservation->json('reference'));
        $this->assertSame(80000, $this->balance($guest));
        $this->assertSame(20000, $this->systemBalance(WalletService::ACCOUNT_DINING_CLEARING));

        $this->getJson('/api/dining/reservations')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $reservation->json('id'));

        $this->postJson('/api/dining/reservations/'.$reservation->json('id').'/cancel', [
            'reason' => 'Plans changed',
        ])
            ->assertOk()
            ->assertJsonPath('status', DiningReservation::STATUS_CANCELLED)
            ->assertJsonPath('payment_status', DiningReservation::PAYMENT_REFUNDED)
            ->assertJsonPath('refund_amount', 20000)
            ->assertJsonPath('cancel_reason', 'Plans changed');

        $this->assertSame(100000, $this->balance($guest));
        $this->assertSame(0, $this->systemBalance(WalletService::ACCOUNT_DINING_CLEARING));
    }

    public function test_dining_reservation_requests_with_the_same_key_are_replayed(): void
    {
        $guest = User::factory()->create();
        $this->fund($guest, 100000);

        $venue = $this->diningVenue(['deposit_amount' => 20000]);
        $this->diningTable($venue, ['capacity' => 4]);

        $payload = [
            'reservation_date' => now()->addDays(3)->toDateString(),
            'reservation_time' => '19:00',
            'party_size' => 2,
        ];

        Sanctum::actingAs($guest);

        $first = $this->postJson('/api/dining/venues/'.$venue->slug.'/reservations', $payload, [
            'Idempotency-Key' => 'dining-reservation-key-0001',
        ])->assertCreated();

        $second = $this->postJson('/api/dining/venues/'.$venue->slug.'/reservations', $payload, [
            'Idempotency-Key' => 'dining-reservation-key-0001',
        ])->assertCreated();

        $second->assertHeader('Idempotency-Replayed', 'true');
        $this->assertSame($first->json('reference'), $second->json('reference'));
        $this->assertSame(1, DiningReservation::query()->count());
        $this->assertSame(80000, $this->balance($guest));
    }

    public function test_dining_provider_completion_settles_the_payout(): void
    {
        $provider = User::factory()->create();
        $guest = User::factory()->create();
        $this->fund($guest, 100000);

        $venue = $this->diningVenue([
            'deposit_amount' => 20000,
            'provider_user_id' => $provider->id,
        ]);
        $this->diningTable($venue, ['capacity' => 4]);

        Sanctum::actingAs($guest);

        $reservationId = (int) $this->postJson('/api/dining/venues/'.$venue->slug.'/reservations', [
            'reservation_date' => now()->addDays(3)->toDateString(),
            'reservation_time' => '19:00',
            'party_size' => 2,
        ])->assertCreated()->json('id');

        $this->postJson('/api/dining/reservations/'.$reservationId.'/complete')->assertForbidden();

        Sanctum::actingAs($provider);

        $this->postJson('/api/dining/reservations/'.$reservationId.'/seat')
            ->assertOk()
            ->assertJsonPath('status', DiningReservation::STATUS_SEATED);

        $this->postJson('/api/dining/reservations/'.$reservationId.'/complete')
            ->assertOk()
            ->assertJsonPath('status', DiningReservation::STATUS_COMPLETED)
            ->assertJsonPath('settled_at', fn ($value) => $value !== null);

        $fee = $this->percentage(20000, (int) config('atutu.dining.platform_fee_bps', 800));

        $this->assertSame(20000 - $fee, $this->balance($provider));
        $this->assertSame($fee, $this->systemBalance(WalletService::ACCOUNT_PLATFORM_REVENUE));
        $this->assertSame(0, $this->systemBalance(WalletService::ACCOUNT_DINING_CLEARING));
        $this->assertSame(80000, $this->balance($guest));
    }

    public function test_cinema_public_catalog_and_quote_price_the_order(): void
    {
        [$venue, $movie, $showtime] = $this->cinemaSetup();

        $meta = $this->getJson('/api/cinema/meta')->assertOk();
        $this->assertContains('Yangon', $meta->json('cities'));

        $this->getJson('/api/cinema/movies')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.slug', $movie->slug);

        $this->getJson('/api/cinema/movies/'.$movie->slug)
            ->assertOk()
            ->assertJsonPath('slug', $movie->slug)
            ->assertJsonPath('genres.0', 'Action');

        $this->getJson('/api/cinema/movies/'.$movie->slug.'/showtimes')
            ->assertOk()
            ->assertJsonPath('data.0.id', $showtime->id)
            ->assertJsonPath('data.0.venue.slug', $venue->slug)
            ->assertJsonPath('data.0.seats_remaining', 50);

        $this->postJson('/api/cinema/movies/'.$movie->slug.'/quote', [
            'showtime_id' => $showtime->id,
            'quantity' => 2,
        ])
            ->assertOk()
            ->assertJsonPath('quantity', 2)
            ->assertJsonPath('unit_price', 30000)
            ->assertJsonPath('subtotal', 60000)
            ->assertJsonPath('total', 60000);
    }

    public function test_cinema_purchase_issues_tickets_and_cancel_refunds(): void
    {
        $buyer = User::factory()->create();
        $this->fund($buyer, 100000);

        [$venue, $movie, $showtime] = $this->cinemaSetup();

        Sanctum::actingAs($buyer);

        $order = $this->postJson('/api/cinema/showtimes/'.$showtime->id.'/orders', [
            'quantity' => 2,
            'attendees' => [
                ['name' => 'Aung Aung', 'seat' => 'H7'],
                ['name' => 'Su Su', 'seat' => 'H8'],
            ],
        ])->assertCreated();

        $order
            ->assertJsonPath('status', CinemaOrder::STATUS_PAID)
            ->assertJsonPath('payment_status', 'paid')
            ->assertJsonPath('subtotal', 60000)
            ->assertJsonPath('total', 60000)
            ->assertJsonPath('showtime.id', $showtime->id)
            ->assertJsonCount(2, 'tickets')
            ->assertJsonPath('tickets.0.attendee_name', 'Aung Aung')
            ->assertJsonPath('tickets.0.seat', 'H7');

        $this->assertStringStartsWith('CIN-', (string) $order->json('reference'));
        $this->assertSame(40000, $this->balance($buyer));
        $this->assertSame(60000, $this->systemBalance(WalletService::ACCOUNT_CINEMA_CLEARING));
        $this->assertSame(2, (int) $showtime->refresh()->seats_sold);
        $this->assertSame(2, CinemaTicket::query()->count());

        $ticketCode = (string) $order->json('tickets.0.code');

        $this->getJson('/api/cinema/tickets')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $this->getJson('/api/cinema/tickets/'.$ticketCode)
            ->assertOk()
            ->assertJsonPath('code', $ticketCode);

        $this->postJson('/api/cinema/orders/'.$order->json('id').'/cancel', [
            'reason' => 'Cannot make it',
        ])
            ->assertOk()
            ->assertJsonPath('status', CinemaOrder::STATUS_REFUNDED)
            ->assertJsonPath('refund_amount', 60000)
            ->assertJsonPath('cancel_reason', 'Cannot make it');

        $this->assertSame(100000, $this->balance($buyer));
        $this->assertSame(0, $this->systemBalance(WalletService::ACCOUNT_CINEMA_CLEARING));
        $this->assertSame(0, (int) $showtime->refresh()->seats_sold);
        $this->assertSame(2, CinemaTicket::query()->where('status', CinemaTicket::STATUS_REFUNDED)->count());
    }

    public function test_tour_public_catalog_and_quote_price_the_departure(): void
    {
        [$tour, $departure] = $this->tourSetup();

        $meta = $this->getJson('/api/tours/meta')->assertOk();
        $this->assertContains('day_trip', $meta->json('categories'));

        $this->getJson('/api/tours')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.slug', $tour->slug);

        $this->getJson('/api/tours/'.$tour->slug)
            ->assertOk()
            ->assertJsonPath('slug', $tour->slug)
            ->assertJsonPath('departures.0.id', $departure->id);

        $this->getJson('/api/tours/'.$tour->slug.'/departures')
            ->assertOk()
            ->assertJsonPath('data.0.id', $departure->id)
            ->assertJsonPath('data.0.seats_remaining', 10);

        $this->postJson('/api/tours/'.$tour->slug.'/quote', [
            'departure_id' => $departure->id,
            'participants' => 2,
        ])
            ->assertOk()
            ->assertJsonPath('participants', 2)
            ->assertJsonPath('unit_price', 50000)
            ->assertJsonPath('subtotal', 100000)
            ->assertJsonPath('total', 100000);
    }

    public function test_tour_booking_reserves_seats_and_cancels_with_a_refund(): void
    {
        $guest = User::factory()->create();
        $this->fund($guest, 200000);

        [$tour, $departure] = $this->tourSetup();

        Sanctum::actingAs($guest);

        $booking = $this->postJson('/api/tours/'.$tour->slug.'/bookings', [
            'departure_id' => $departure->id,
            'participants' => 2,
            'contact_name' => 'Ma Thiri',
            'notes' => 'Vegetarian lunch please',
        ])->assertCreated();

        $booking
            ->assertJsonPath('status', TourBooking::STATUS_CONFIRMED)
            ->assertJsonPath('participants', 2)
            ->assertJsonPath('contact_name', 'Ma Thiri')
            ->assertJsonPath('subtotal', 100000)
            ->assertJsonPath('total', 100000)
            ->assertJsonPath('tour.slug', $tour->slug)
            ->assertJsonPath('departure.id', $departure->id)
            ->assertJsonPath('can_cancel', true);

        $this->assertSame(100000, $this->balance($guest));
        $this->assertSame(100000, $this->systemBalance(WalletService::ACCOUNT_TOUR_CLEARING));
        $this->assertSame(2, (int) $departure->refresh()->participants);

        $this->getJson('/api/tour-bookings')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $booking->json('id'));

        $this->postJson('/api/tour-bookings/'.$booking->json('id').'/cancel', [
            'reason' => 'Weather looks bad',
        ])
            ->assertOk()
            ->assertJsonPath('status', TourBooking::STATUS_CANCELLED)
            ->assertJsonPath('refund_amount', 100000)
            ->assertJsonPath('cancel_reason', 'Weather looks bad');

        $this->assertSame(200000, $this->balance($guest));
        $this->assertSame(0, $this->systemBalance(WalletService::ACCOUNT_TOUR_CLEARING));
        $this->assertSame(0, (int) $departure->refresh()->participants);
    }

    public function test_tour_provider_completion_settles_the_payout(): void
    {
        $provider = User::factory()->create();
        $guest = User::factory()->create();
        $this->fund($guest, 200000);

        [$tour, $departure] = $this->tourSetup(['provider_user_id' => $provider->id]);

        Sanctum::actingAs($guest);

        $bookingId = (int) $this->postJson('/api/tours/'.$tour->slug.'/bookings', [
            'departure_id' => $departure->id,
            'participants' => 2,
        ])->assertCreated()->json('id');

        $this->postJson('/api/tour-bookings/'.$bookingId.'/complete')->assertForbidden();

        Sanctum::actingAs($provider);

        $this->postJson('/api/tour-bookings/'.$bookingId.'/complete')
            ->assertOk()
            ->assertJsonPath('status', TourBooking::STATUS_COMPLETED)
            ->assertJsonPath('settled_at', fn ($value) => $value !== null);

        $fee = $this->percentage(100000, (int) config('atutu.tours.platform_fee_bps', 1200));

        $this->assertSame(100000 - $fee, $this->balance($provider));
        $this->assertSame($fee, $this->systemBalance(WalletService::ACCOUNT_PLATFORM_REVENUE));
        $this->assertSame(0, $this->systemBalance(WalletService::ACCOUNT_TOUR_CLEARING));
        $this->assertSame(100000, $this->balance($guest));
    }

    public function test_wellness_availability_and_quote_price_the_service(): void
    {
        [$venue, $service] = $this->wellnessSetup();
        $date = now()->addDays(5)->toDateString();

        $this->getJson('/api/wellness/meta')
            ->assertOk()
            ->assertJsonPath('currency', 'MMK');

        $this->getJson('/api/wellness/venues')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.slug', $venue->slug)
            ->assertJsonPath('data.0.services.0.id', $service->id);

        $this->getJson('/api/wellness/venues/'.$venue->slug)
            ->assertOk()
            ->assertJsonPath('slug', $venue->slug);

        $availability = $this->getJson('/api/wellness/venues/'.$venue->slug.'/availability?'.http_build_query([
            'service_id' => $service->id,
            'date' => $date,
        ]))->assertOk();

        $availability->assertJsonPath('service_id', $service->id);

        $slot = collect($availability->json('slots'))->firstWhere('time', '10:00');
        $this->assertNotEmpty($slot);
        $this->assertTrue($slot['available']);
        $this->assertSame(2, $slot['remaining']);

        $this->postJson('/api/wellness/venues/'.$venue->slug.'/quote', [
            'service_id' => $service->id,
            'appointment_date' => $date,
            'start_time' => '10:00',
        ])
            ->assertOk()
            ->assertJsonPath('price', 40000)
            ->assertJsonPath('total', 40000)
            ->assertJsonPath('end_time', '11:00');
    }

    public function test_wellness_appointment_books_and_cancels_with_a_refund(): void
    {
        $guest = User::factory()->create();
        $this->fund($guest, 100000);

        [$venue, $service] = $this->wellnessSetup();
        $date = now()->addDays(5)->toDateString();

        Sanctum::actingAs($guest);

        $appointment = $this->postJson('/api/wellness/venues/'.$venue->slug.'/appointments', [
            'service_id' => $service->id,
            'appointment_date' => $date,
            'start_time' => '10:00',
            'guest_name' => 'Ma Thiri',
            'notes' => 'Prefer a quiet room',
        ])->assertCreated();

        $appointment
            ->assertJsonPath('status', WellnessAppointment::STATUS_CONFIRMED)
            ->assertJsonPath('appointment_date', $date)
            ->assertJsonPath('start_time', '10:00')
            ->assertJsonPath('end_time', '11:00')
            ->assertJsonPath('price', 40000)
            ->assertJsonPath('total', 40000)
            ->assertJsonPath('venue.slug', $venue->slug)
            ->assertJsonPath('service.id', $service->id)
            ->assertJsonPath('can_cancel', true);

        $this->assertSame(60000, $this->balance($guest));
        $this->assertSame(40000, $this->systemBalance(WalletService::ACCOUNT_WELLNESS_CLEARING));

        $this->getJson('/api/wellness/appointments')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $appointment->json('id'));

        $this->postJson('/api/wellness/appointments/'.$appointment->json('id').'/cancel', [
            'reason' => 'Feeling unwell',
        ])
            ->assertOk()
            ->assertJsonPath('status', WellnessAppointment::STATUS_CANCELLED)
            ->assertJsonPath('refund_amount', 40000);

        $this->assertSame(100000, $this->balance($guest));
        $this->assertSame(0, $this->systemBalance(WalletService::ACCOUNT_WELLNESS_CLEARING));
    }

    public function test_wellness_provider_check_in_and_completion_settles_the_payout(): void
    {
        $provider = User::factory()->create();
        $guest = User::factory()->create();
        $this->fund($guest, 100000);

        [$venue, $service] = $this->wellnessSetup(['provider_user_id' => $provider->id]);

        Sanctum::actingAs($guest);

        $appointmentId = (int) $this->postJson('/api/wellness/venues/'.$venue->slug.'/appointments', [
            'service_id' => $service->id,
            'appointment_date' => now()->addDays(5)->toDateString(),
            'start_time' => '10:00',
        ])->assertCreated()->json('id');

        $this->postJson('/api/wellness/appointments/'.$appointmentId.'/check-in')->assertForbidden();

        Sanctum::actingAs($provider);

        $this->postJson('/api/wellness/appointments/'.$appointmentId.'/check-in')
            ->assertOk()
            ->assertJsonPath('status', WellnessAppointment::STATUS_CHECKED_IN);

        $this->postJson('/api/wellness/appointments/'.$appointmentId.'/complete')
            ->assertOk()
            ->assertJsonPath('status', WellnessAppointment::STATUS_COMPLETED)
            ->assertJsonPath('settled_at', fn ($value) => $value !== null);

        $fee = $this->percentage(40000, (int) config('atutu.wellness.platform_fee_bps', 1500));

        $this->assertSame(40000 - $fee, $this->balance($provider));
        $this->assertSame($fee, $this->systemBalance(WalletService::ACCOUNT_PLATFORM_REVENUE));
        $this->assertSame(0, $this->systemBalance(WalletService::ACCOUNT_WELLNESS_CLEARING));
        $this->assertSame(60000, $this->balance($guest));
    }

    public function test_booking_module_write_endpoints_require_authentication(): void
    {
        $venue = $this->diningVenue();
        $this->diningTable($venue);

        [, , $showtime] = $this->cinemaSetup();
        [$tour, $departure] = $this->tourSetup();
        [$wellnessVenue, $service] = $this->wellnessSetup();
        $date = now()->addDays(5)->toDateString();

        $this->postJson('/api/dining/venues/'.$venue->slug.'/reservations', [
            'reservation_date' => $date,
            'reservation_time' => '19:00',
            'party_size' => 2,
        ])->assertUnauthorized();

        $this->postJson('/api/cinema/showtimes/'.$showtime->id.'/orders', [
            'quantity' => 1,
        ])->assertUnauthorized();

        $this->postJson('/api/tours/'.$tour->slug.'/bookings', [
            'departure_id' => $departure->id,
            'participants' => 1,
        ])->assertUnauthorized();

        $this->postJson('/api/wellness/venues/'.$wellnessVenue->slug.'/appointments', [
            'service_id' => $service->id,
            'appointment_date' => $date,
            'start_time' => '10:00',
        ])->assertUnauthorized();
    }

    private function diningVenue(array $attributes = []): DiningVenue
    {
        return DiningVenue::query()->create(array_merge([
            'slug' => 'dining-'.Str::lower(Str::random(8)),
            'name' => 'Rangoon Tea House',
            'cuisine' => 'Burmese',
            'address' => '1 Pansodan Street',
            'city' => 'Yangon',
            'price_level' => 2,
            'deposit_amount' => 20000,
            'currency' => 'ATT',
            'status' => DiningVenue::STATUS_PUBLISHED,
            'published_at' => now(),
        ], $attributes));
    }

    private function diningTable(DiningVenue $venue, array $attributes = []): void
    {
        $venue->tables()->create(array_merge([
            'name' => 'Table 1',
            'capacity' => 4,
            'is_active' => true,
            'position' => 0,
        ], $attributes));
    }

    /**
     * @return array{0: CinemaVenue, 1: CinemaMovie, 2: CinemaShowtime}
     */
    private function cinemaSetup(array $showtimeAttributes = []): array
    {
        $venue = CinemaVenue::query()->create([
            'slug' => 'cinema-'.Str::lower(Str::random(8)),
            'name' => 'Junction City Cinema',
            'address' => 'Bogyoke Aung San Road',
            'city' => 'Yangon',
            'screen_count' => 4,
            'currency' => 'ATT',
            'status' => CinemaVenue::STATUS_PUBLISHED,
            'published_at' => now(),
        ]);

        $movie = CinemaMovie::query()->create([
            'slug' => 'movie-'.Str::lower(Str::random(8)),
            'title' => 'The Last Ferry',
            'synopsis' => 'A river crossing changes everything.',
            'genres' => ['Action', 'Drama'],
            'duration_minutes' => 118,
            'age_rating' => '13+',
            'language' => 'Burmese',
            'status' => CinemaMovie::STATUS_PUBLISHED,
            'published_at' => now(),
        ]);

        $startsAt = now()->addDays(5);

        $showtime = CinemaShowtime::query()->create(array_merge([
            'cinema_venue_id' => $venue->id,
            'cinema_movie_id' => $movie->id,
            'screen_name' => 'Screen 1',
            'starts_at' => $startsAt,
            'ends_at' => $startsAt->copy()->addMinutes(118),
            'base_price' => 30000,
            'currency' => 'ATT',
            'total_seats' => 50,
            'seats_sold' => 0,
            'status' => CinemaShowtime::STATUS_SCHEDULED,
        ], $showtimeAttributes));

        return [$venue, $movie, $showtime];
    }

    /**
     * @return array{0: Tour, 1: TourDeparture}
     */
    private function tourSetup(array $tourAttributes = []): array
    {
        $tour = Tour::query()->create(array_merge([
            'slug' => 'tour-'.Str::lower(Str::random(8)),
            'title' => 'Bagan Sunrise Temples',
            'summary' => 'Watch the sun rise over the temples of Bagan.',
            'category' => 'day_trip',
            'city' => 'Bagan',
            'meeting_point' => 'Nyaung-U jetty',
            'duration_minutes' => 300,
            'base_price' => 50000,
            'currency' => 'ATT',
            'min_participants' => 1,
            'max_participants' => 10,
            'operator_name' => 'Atutu Tours',
            'status' => Tour::STATUS_PUBLISHED,
            'published_at' => now(),
        ], $tourAttributes));

        $startsAt = now()->addDays(10);

        $departure = $tour->departures()->create([
            'starts_at' => $startsAt,
            'ends_at' => $startsAt->copy()->addMinutes(300),
            'capacity' => 10,
            'participants' => 0,
            'price' => null,
            'status' => TourDeparture::STATUS_SCHEDULED,
        ]);

        return [$tour, $departure->load('tour')];
    }

    /**
     * @return array{0: WellnessVenue, 1: WellnessService}
     */
    private function wellnessSetup(array $venueAttributes = []): array
    {
        $venue = WellnessVenue::query()->create(array_merge([
            'slug' => 'wellness-'.Str::lower(Str::random(8)),
            'name' => 'Lakeside Yoga Studio',
            'type' => 'spa',
            'address' => '12 Kan Yeik Thar Road',
            'city' => 'Yangon',
            'open_time' => '08:00',
            'close_time' => '20:00',
            'currency' => 'ATT',
            'status' => WellnessVenue::STATUS_PUBLISHED,
            'published_at' => now(),
        ], $venueAttributes));

        $service = $venue->services()->create([
            'name' => 'Deep Tissue Massage',
            'type' => 'treatment',
            'duration_minutes' => 60,
            'price' => 40000,
            'capacity' => 2,
            'is_active' => true,
            'position' => 0,
        ]);

        return [$venue, $service];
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

    private function percentage(int $amount, int $bps): int
    {
        return (int) floor($amount * min($bps, 10000) / 10000);
    }
}
