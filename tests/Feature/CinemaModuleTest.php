<?php

namespace Tests\Feature;

use App\Modules\Cinema\Models\CinemaMovie;
use App\Modules\Cinema\Models\CinemaOrder;
use App\Modules\Cinema\Models\CinemaShowtime;
use App\Modules\Cinema\Models\CinemaShowtimeSeat;
use App\Modules\Cinema\Models\CinemaTicket;
use App\Modules\Cinema\Models\CinemaVenue;
use App\Modules\Cinema\Models\CinemaWaitlistEntry;
use App\Modules\Cinema\Models\CinemaWatchlistEntry;
use App\Modules\Cinema\Services\CinemaTicketingService;
use App\Modules\Notifications\Models\UserNotification;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\Wallet;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CinemaModuleTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_venue_browsing_and_seat_map_expose_reserved_layout(): void
    {
        [$venue, $movie, $showtime] = $this->cinemaSetup([
            'seat_layout' => null,
        ]);

        $reserved = $this->reservedShowtime($venue, $movie, [
            'screen_name' => 'Screen 2',
            'starts_at' => now()->addDays(3),
        ], rows: 3, perRow: 4, aisleAfter: 2);

        $meta = $this->getJson('/api/cinema/meta')->assertOk();
        $this->assertContains('Yangon', $meta->json('cities'));
        $this->assertSame($venue->slug, $meta->json('venues.0.slug'));

        $this->getJson('/api/cinema/venues?city=Yangon')
            ->assertOk()
            ->assertJsonPath('data.0.slug', $venue->slug)
            ->assertJsonPath('data.0.upcoming_showtimes_count', 2);

        $this->getJson('/api/cinema/venues/'.$venue->slug)
            ->assertOk()
            ->assertJsonPath('slug', $venue->slug)
            ->assertJsonPath('description', $venue->description)
            ->assertJsonPath('amenities.0', 'Parking');

        $this->getJson('/api/cinema/movies/'.$movie->slug.'/showtimes')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $map = $this->getJson('/api/cinema/showtimes/'.$reserved->id.'/seats')->assertOk();

        $map->assertJsonPath('seat_selection_required', true)
            ->assertJsonPath('layout.rows', 3)
            ->assertJsonPath('layout.seats_per_row', 4)
            ->assertJsonPath('layout.aisle_after', 2)
            ->assertJsonPath('seats_available', 12)
            ->assertJsonPath('is_sold_out', false);

        $this->assertCount(12, $map->json('seats'));
        $this->assertSame('A1', $map->json('seats.0.code'));
        $this->assertTrue($map->json('seats.0.available'));

        $general = $this->getJson('/api/cinema/showtimes/'.$showtime->id.'/seats')->assertOk();
        $general->assertJsonPath('seat_selection_required', false)
            ->assertJsonPath('layout', null)
            ->assertJsonPath('seats', [])
            ->assertJsonPath('seats_available', 50);
    }

    public function test_reserved_seating_purchase_reserves_exact_seats_and_validates_choices(): void
    {
        $buyer = User::factory()->create();
        $other = User::factory()->create();
        $this->fund($buyer, 100000);
        $this->fund($other, 100000);

        [$venue, $movie] = $this->cinemaSetup();
        $showtime = $this->reservedShowtime($venue, $movie, [
            'base_price' => 30000,
            'starts_at' => now()->addDays(4),
        ]);

        Sanctum::actingAs($buyer);

        $order = $this->postJson('/api/cinema/showtimes/'.$showtime->id.'/orders', [
            'quantity' => 2,
            'seats' => ['A1', 'A2'],
            'attendee_name' => 'Aung Aung',
        ])->assertCreated();

        $order->assertJsonPath('status', CinemaOrder::STATUS_PAID)
            ->assertJsonPath('subtotal', 60000)
            ->assertJsonPath('total', 60000)
            ->assertJsonCount(2, 'tickets')
            ->assertJsonPath('tickets.0.seat', 'A1')
            ->assertJsonPath('tickets.0.seat_row', 'A')
            ->assertJsonPath('tickets.0.seat_number', 1)
            ->assertJsonPath('tickets.1.seat', 'A2')
            ->assertJsonPath('seats', ['A1', 'A2']);

        $this->assertSame(2, CinemaShowtimeSeat::query()
            ->where('cinema_showtime_id', $showtime->id)
            ->where('status', CinemaShowtimeSeat::STATUS_SOLD)
            ->count());

        $map = $this->getJson('/api/cinema/showtimes/'.$showtime->id.'/seats')->assertOk();
        $map->assertJsonPath('seats_available', 6)
            ->assertJsonPath('seats.0.status', CinemaShowtimeSeat::STATUS_SOLD)
            ->assertJsonPath('seats.0.available', false);

        $this->assertSame(40000, $this->balance($buyer));
        $this->assertSame(60000, $this->systemBalance(WalletService::ACCOUNT_CINEMA_CLEARING));
        $this->assertSame(2, (int) $showtime->refresh()->seats_sold);

        Sanctum::actingAs($other);

        $this->postJson('/api/cinema/showtimes/'.$showtime->id.'/orders', [
            'quantity' => 1,
            'seats' => ['A1'],
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['seats' => 'no longer available']);

        $this->postJson('/api/cinema/showtimes/'.$showtime->id.'/orders', [
            'quantity' => 2,
            'seats' => ['A3'],
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['seats' => 'exactly 2']);

        $this->postJson('/api/cinema/showtimes/'.$showtime->id.'/orders', [
            'quantity' => 1,
            'seats' => ['Z9'],
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['seats' => 'do not belong']);

        $this->postJson('/api/cinema/showtimes/'.$showtime->id.'/orders', [
            'quantity' => 20,
        ])->assertStatus(422)->assertJsonValidationErrors(['quantity']);

        Sanctum::actingAs($buyer);

        $this->postJson('/api/cinema/orders/'.$order->json('id').'/cancel', [
            'reason' => 'Plans changed',
        ])
            ->assertOk()
            ->assertJsonPath('status', CinemaOrder::STATUS_REFUNDED)
            ->assertJsonPath('refund_amount', 60000);

        $this->assertSame(100000, $this->balance($buyer));
        $this->assertSame(0, $this->systemBalance(WalletService::ACCOUNT_CINEMA_CLEARING));
        $this->assertSame(0, (int) $showtime->refresh()->seats_sold);

        $this->assertSame(8, CinemaShowtimeSeat::query()
            ->where('cinema_showtime_id', $showtime->id)
            ->where('status', CinemaShowtimeSeat::STATUS_AVAILABLE)
            ->count());

        $this->assertSame(2, CinemaTicket::query()
            ->where('status', CinemaTicket::STATUS_REFUNDED)
            ->whereNull('cinema_seat_id')
            ->count());
    }

    public function test_quote_and_purchase_reject_showtimes_without_remaining_inventory(): void
    {
        $buyer = User::factory()->create();
        $other = User::factory()->create();
        $this->fund($buyer, 100000);
        $this->fund($other, 100000);

        [, $movie, $showtime] = $this->cinemaSetup(['total_seats' => 1]);

        Sanctum::actingAs($buyer);

        $this->postJson('/api/cinema/showtimes/'.$showtime->id.'/orders', [
            'quantity' => 1,
            'attendee_name' => 'Aung Aung',
        ])->assertCreated();

        $this->postJson('/api/cinema/movies/'.$movie->slug.'/quote', [
            'showtime_id' => $showtime->id,
            'quantity' => 1,
        ])->assertStatus(422)->assertJsonValidationErrors(['showtime']);

        Sanctum::actingAs($other);

        $this->postJson('/api/cinema/showtimes/'.$showtime->id.'/orders', [
            'quantity' => 1,
        ])->assertStatus(422)->assertJsonValidationErrors(['showtime']);

        $this->getJson('/api/cinema/showtimes/'.$showtime->id.'/seats')
            ->assertOk()
            ->assertJsonPath('is_sold_out', true)
            ->assertJsonPath('can_join_waitlist', true);
    }

    public function test_waitlist_lifecycle_notifies_waiters_when_seats_open_up(): void
    {
        $buyer = User::factory()->create();
        $first = User::factory()->create();
        $second = User::factory()->create();
        $latecomer = User::factory()->create();
        $this->fund($buyer, 100000);
        $this->fund($first, 100000);

        $movie = null;
        [, $movie, $showtime] = $this->cinemaSetup(['total_seats' => 2]);

        Sanctum::actingAs($buyer);

        $order = $this->postJson('/api/cinema/showtimes/'.$showtime->id.'/orders', [
            'quantity' => 2,
            'attendee_name' => 'Aung Aung',
        ])->assertCreated();

        Sanctum::actingAs($first);

        $this->postJson('/api/cinema/showtimes/'.$showtime->id.'/waitlist', ['quantity' => 1])
            ->assertCreated()
            ->assertJsonPath('data.status', CinemaWaitlistEntry::STATUS_WAITING)
            ->assertJsonPath('data.quantity', 1);

        Sanctum::actingAs($second);

        $this->postJson('/api/cinema/showtimes/'.$showtime->id.'/waitlist')
            ->assertCreated();

        $this->assertSame(2, CinemaWaitlistEntry::query()->count());

        Sanctum::actingAs($first);

        $this->getJson('/api/cinema/waitlist')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.showtime.id', $showtime->id);

        Sanctum::actingAs($buyer);
        $this->postJson('/api/cinema/orders/'.$order->json('id').'/cancel')->assertOk();

        $this->assertSame(CinemaWaitlistEntry::STATUS_NOTIFIED, CinemaWaitlistEntry::query()
            ->where('user_id', $first->id)
            ->value('status'));

        $this->assertSame(1, UserNotification::query()
            ->where('user_id', $first->id)
            ->where('type', 'cinema.waitlist_open')
            ->count());

        Sanctum::actingAs($first);

        $this->postJson('/api/cinema/showtimes/'.$showtime->id.'/orders', [
            'quantity' => 1,
            'attendee_name' => 'First Waiter',
        ])->assertCreated();

        $this->assertSame(CinemaWaitlistEntry::STATUS_CONVERTED, CinemaWaitlistEntry::query()
            ->where('user_id', $first->id)
            ->value('status'));

        Sanctum::actingAs($second);

        $this->deleteJson('/api/cinema/showtimes/'.$showtime->id.'/waitlist')
            ->assertOk()
            ->assertJsonPath('data.removed', true);

        $this->assertSame(CinemaWaitlistEntry::STATUS_CANCELLED, CinemaWaitlistEntry::query()
            ->where('user_id', $second->id)
            ->value('status'));

        Sanctum::actingAs($latecomer);

        $this->postJson('/api/cinema/showtimes/'.$showtime->id.'/waitlist')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['showtime']);
    }

    public function test_watchlist_add_toggle_and_remove_round_trip(): void
    {
        [$venue, $movie] = $this->cinemaSetup();
        $fan = User::factory()->create();

        Sanctum::actingAs($fan);

        $this->postJson('/api/cinema/watchlist', ['movie_slug' => $movie->slug])
            ->assertCreated()
            ->assertJsonPath('data.is_watched', true);

        $this->postJson('/api/cinema/watchlist', ['movie_slug' => $movie->slug])
            ->assertOk()
            ->assertJsonPath('data.is_watched', true);

        $this->assertSame(1, CinemaWatchlistEntry::query()->count());

        $this->getJson('/api/cinema/watchlist')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.movie.slug', $movie->slug);

        $this->getJson('/api/cinema/movies')
            ->assertOk()
            ->assertJsonPath('data.0.is_watched', true);

        $this->postJson('/api/cinema/watchlist/toggle', ['movie_slug' => $movie->slug])
            ->assertOk()
            ->assertJsonPath('data.is_watched', false);

        $this->postJson('/api/cinema/watchlist/toggle', ['movie_slug' => $movie->slug])
            ->assertOk()
            ->assertJsonPath('data.is_watched', true);

        $this->deleteJson('/api/cinema/watchlist/'.$movie->slug)
            ->assertOk()
            ->assertJsonPath('data.removed', true);

        $this->getJson('/api/cinema/watchlist')->assertOk()->assertJsonCount(0, 'data');
        $this->assertSame(0, CinemaWatchlistEntry::query()->count());
    }

    public function test_provider_can_schedule_reschedule_and_cancel_a_showtime(): void
    {
        $provider = User::factory()->create();
        $buyer = User::factory()->create();
        $stranger = User::factory()->create();
        $this->fund($buyer, 100000);

        [$venue, $movie] = $this->cinemaSetup([], $provider);

        Sanctum::actingAs($provider);

        $dashboard = $this->getJson('/api/cinema/provider/dashboard')->assertOk();
        $dashboard->assertJsonPath('data.stats.venues', 1)
            ->assertJsonPath('data.stats.upcoming_showtimes', 1)
            ->assertJsonPath('data.venues.0.id', $venue->id);

        $created = $this->postJson('/api/cinema/provider/showtimes', [
            'cinema_venue_id' => $venue->id,
            'cinema_movie_id' => $movie->id,
            'screen_name' => 'Screen 9',
            'starts_at' => now()->addDays(2)->toIso8601String(),
            'base_price' => 25000,
            'seat_rows' => 2,
            'seats_per_row' => 5,
            'aisle_after' => 2,
        ])->assertCreated();

        $created->assertJsonPath('total_seats', 10)
            ->assertJsonPath('seat_selection_required', true)
            ->assertJsonPath('seat_layout.rows', 2)
            ->assertJsonPath('seat_layout.aisle_after', 2);

        $showtimeId = (int) $created->json('id');

        $this->assertSame(10, CinemaShowtimeSeat::query()
            ->where('cinema_showtime_id', $showtimeId)
            ->count());

        $this->postJson('/api/cinema/provider/showtimes', [
            'cinema_venue_id' => $venue->id,
            'cinema_movie_id' => $movie->id,
            'screen_name' => 'Screen 9',
            'starts_at' => now()->addDays(2)->addHour()->toIso8601String(),
            'base_price' => 25000,
            'seat_rows' => 2,
            'seats_per_row' => 5,
        ])->assertStatus(422)->assertJsonValidationErrors(['starts_at']);

        Sanctum::actingAs($stranger);

        $this->postJson('/api/cinema/provider/showtimes', [
            'cinema_venue_id' => $venue->id,
            'cinema_movie_id' => $movie->id,
            'screen_name' => 'Screen 10',
            'starts_at' => now()->addDays(2)->toIso8601String(),
            'base_price' => 25000,
            'total_seats' => 20,
        ])->assertForbidden();

        Sanctum::actingAs($buyer);

        $order = $this->postJson('/api/cinema/showtimes/'.$showtimeId.'/orders', [
            'quantity' => 2,
            'seats' => ['A1', 'A2'],
        ])->assertCreated();

        Sanctum::actingAs($provider);

        $this->postJson('/api/cinema/provider/showtimes/'.$showtimeId.'/reschedule', [
            'starts_at' => now()->addDays(3)->toIso8601String(),
            'base_price' => 26000,
        ])
            ->assertOk()
            ->assertJsonPath('base_price', 26000);

        $this->assertSame(1, UserNotification::query()
            ->where('user_id', $buyer->id)
            ->where('type', 'cinema.rescheduled')
            ->count());

        $this->postJson('/api/cinema/provider/showtimes/'.$showtimeId.'/cancel', [
            'reason' => 'Screen failure',
        ])
            ->assertOk()
            ->assertJsonPath('data.status', CinemaShowtime::STATUS_CANCELLED)
            ->assertJsonPath('data.orders_cancelled', 1)
            ->assertJsonPath('data.tickets_refunded', 2)
            ->assertJsonPath('data.refund_total', 50000);

        $fresh = CinemaShowtime::query()->findOrFail($showtimeId);
        $this->assertSame(CinemaShowtime::STATUS_CANCELLED, $fresh->status);
        $this->assertNotNull($fresh->cancelled_at);
        $this->assertSame('Screen failure', $fresh->cancel_reason);
        $this->assertSame(100000, $this->balance($buyer));
        $this->assertSame(CinemaOrder::STATUS_REFUNDED, CinemaOrder::query()->findOrFail($order->json('id'))->status);

        $this->postJson('/api/cinema/provider/showtimes/'.$showtimeId.'/reschedule', [
            'starts_at' => now()->addDays(4)->toIso8601String(),
        ])->assertStatus(422)->assertJsonValidationErrors(['showtime']);

        $this->postJson('/api/cinema/provider/showtimes/'.$showtimeId.'/cancel')
            ->assertOk()
            ->assertJsonPath('data.orders_cancelled', 0)
            ->assertJsonPath('data.refund_total', 0);
    }

    /**
     * A cancelled screening closes the whole waitlist with one sentence, so the
     * closure is one bulk write; the entry that already bought its seat is left
     * alone because its order carries the news.
     */
    public function test_cancelling_a_showtime_closes_the_waitlist_in_one_write(): void
    {
        $provider = User::factory()->create();
        [, $movie, $showtime] = $this->cinemaSetup(['total_seats' => 1], $provider);

        $waiting = User::factory()->create();
        $notified = User::factory()->create();
        $converted = User::factory()->create();

        foreach ([[$waiting, CinemaWaitlistEntry::STATUS_WAITING], [$notified, CinemaWaitlistEntry::STATUS_NOTIFIED], [$converted, CinemaWaitlistEntry::STATUS_CONVERTED]] as [$user, $status]) {
            CinemaWaitlistEntry::query()->create([
                'user_id' => $user->id,
                'cinema_showtime_id' => $showtime->id,
                'quantity' => 1,
                'status' => $status,
            ]);
        }

        DB::flushQueryLog();
        DB::enableQueryLog();

        app(CinemaTicketingService::class)->cancelShowtime($showtime, $provider, 'Projector failure');

        $bulkWrites = array_filter(
            DB::getQueryLog(),
            fn (array $log): bool => str_contains(mb_strtolower($log['query']), 'insert or ignore')
                && str_contains(mb_strtolower($log['query']), 'user_notifications'),
        );

        DB::disableQueryLog();
        DB::flushQueryLog();

        $this->assertCount(1, $bulkWrites);

        $this->assertSame(CinemaWaitlistEntry::STATUS_CANCELLED, CinemaWaitlistEntry::query()
            ->where('user_id', $waiting->id)
            ->value('status'));
        $this->assertSame(CinemaWaitlistEntry::STATUS_CANCELLED, CinemaWaitlistEntry::query()
            ->where('user_id', $notified->id)
            ->value('status'));
        $this->assertSame(CinemaWaitlistEntry::STATUS_CONVERTED, CinemaWaitlistEntry::query()
            ->where('user_id', $converted->id)
            ->value('status'));

        $alerts = UserNotification::query()->where('type', 'cinema.waitlist_cancelled')->get();

        $this->assertCount(2, $alerts);
        $this->assertStringContainsString($movie->title, (string) $alerts->first()->body);
        $this->assertSame(
            [$waiting->id, $notified->id],
            $alerts->pluck('user_id')->sort()->values()->all(),
        );
    }

    public function test_provider_check_in_flow_and_authorization(): void
    {
        $provider = User::factory()->create();
        $stranger = User::factory()->create();
        $buyer = User::factory()->create();
        $this->fund($buyer, 100000);

        [$venue, $movie, $showtime] = $this->cinemaSetup([], $provider);

        Sanctum::actingAs($buyer);

        $order = $this->postJson('/api/cinema/showtimes/'.$showtime->id.'/orders', [
            'quantity' => 1,
            'attendee_name' => 'Khin Mya',
        ])->assertCreated();

        $code = (string) $order->json('tickets.0.code');

        Sanctum::actingAs($stranger);

        $this->postJson('/api/cinema/showtimes/'.$showtime->id.'/check-in', ['code' => $code])
            ->assertForbidden();

        $this->getJson('/api/cinema/showtimes/'.$showtime->id.'/orders')->assertForbidden();

        Sanctum::actingAs($provider);

        $this->getJson('/api/cinema/showtimes/'.$showtime->id.'/orders')
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $this->postJson('/api/cinema/showtimes/'.$showtime->id.'/check-in', ['code' => $code])
            ->assertOk()
            ->assertJsonPath('status', CinemaTicket::STATUS_USED)
            ->assertJsonPath('checked_in_at', fn ($value) => $value !== null);

        $this->postJson('/api/cinema/showtimes/'.$showtime->id.'/check-in', ['code' => $code])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['code']);

        $this->postJson('/api/cinema/showtimes/'.$showtime->id.'/check-in', ['code' => 'CTNOPE'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['code']);

        Sanctum::actingAs($buyer);

        $this->postJson('/api/cinema/orders/'.$order->json('id').'/cancel')->assertOk();

        Sanctum::actingAs($provider);

        $this->postJson('/api/cinema/showtimes/'.$showtime->id.'/check-in', ['code' => $code])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['code']);
    }

    public function test_provider_settlement_pays_out_after_the_showtime_ends(): void
    {
        $provider = User::factory()->create();
        $buyer = User::factory()->create();
        $this->fund($buyer, 100000);

        [$venue, , $showtime] = $this->cinemaSetup([], $provider);

        Sanctum::actingAs($buyer);

        $this->postJson('/api/cinema/showtimes/'.$showtime->id.'/orders', [
            'quantity' => 2,
            'attendee_name' => 'Aung Aung',
        ])->assertCreated();

        Sanctum::actingAs($provider);

        $this->postJson('/api/cinema/showtimes/'.$showtime->id.'/settle')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['showtime']);

        $showtime->forceFill([
            'starts_at' => now()->subHours(2),
            'ends_at' => now()->subMinutes(30),
        ])->save();

        $this->postJson('/api/cinema/showtimes/'.$showtime->id.'/settle')
            ->assertOk()
            ->assertJsonPath('data.orders_settled', 1)
            ->assertJsonPath('data.settled_at', fn ($value) => $value !== null);

        $fee = $this->percentage(60000, (int) config('atutu.cinema.platform_fee_bps', 1000));

        $this->assertSame(60000 - $fee, $this->balance($provider));
        $this->assertSame($fee, $this->systemBalance(WalletService::ACCOUNT_PLATFORM_REVENUE));
        $this->assertSame(0, $this->systemBalance(WalletService::ACCOUNT_CINEMA_CLEARING));
        $this->assertNotNull(CinemaOrder::query()->firstOrFail()->settled_at);
        $this->assertSame(1, UserNotification::query()
            ->where('user_id', $provider->id)
            ->where('type', 'cinema.settled')
            ->count());

        $this->assertSame(CinemaShowtime::STATUS_SETTLED, $showtime->fresh()->status);

        $this->postJson('/api/cinema/showtimes/'.$showtime->id.'/settle')
            ->assertOk()
            ->assertJsonPath('data.orders_settled', 0);
    }

    public function test_showtime_reminder_command_notifies_ticket_holders_once(): void
    {
        $holder = User::factory()->create();
        $this->fund($holder, 100000);

        $startsAt = now()->addHours(2)->startOfMinute();
        [, , $showtime] = $this->cinemaSetup([
            'starts_at' => $startsAt,
            'ends_at' => $startsAt->copy()->addMinutes(118),
        ]);

        Sanctum::actingAs($holder);

        $this->postJson('/api/cinema/showtimes/'.$showtime->id.'/orders', [
            'quantity' => 1,
            'attendee_name' => 'Khin Mya',
        ])->assertCreated();

        $this->artisan('cinema:showtime-reminders', ['--hours' => 3])->assertExitCode(0);

        $this->assertSame(1, UserNotification::query()
            ->where('user_id', $holder->id)
            ->where('type', 'cinema.showtime_reminder')
            ->count());
        $this->assertNotNull($showtime->fresh()->reminder_sent_at);

        $this->artisan('cinema:showtime-reminders', ['--hours' => 3])->assertExitCode(0);

        $this->assertSame(1, UserNotification::query()
            ->where('user_id', $holder->id)
            ->where('type', 'cinema.showtime_reminder')
            ->count());
    }

    public function test_admin_can_manage_cinema_catalog_check_in_and_refund(): void
    {
        $admin = User::factory()->admin()->create();
        $member = User::factory()->create();
        $buyer = User::factory()->create();
        $this->fund($buyer, 100000);

        $this->actingAs($member)->get(route('admin.cinema.index'))->assertForbidden();

        $this->actingAs($admin);

        $this->get(route('admin.cinema.index'))
            ->assertOk()
            ->assertSee('Cinema sections', false);

        foreach (['venues', 'movies', 'showtimes', 'sales', 'tickets'] as $tab) {
            $this->get(route('admin.cinema.'.$tab))
                ->assertOk()
                ->assertSee('Cinema sections', false);
        }

        $this->post(route('admin.cinema.venues.store'), [
            'name' => 'Downtown Cineplex',
            'address' => '45 Sule Road',
            'city' => 'Yangon',
            'phone' => '01-234567',
            'description' => 'A restored golden-age cinema.',
            'amenities' => "Parking\nFood court",
            'screen_count' => 3,
            'status' => CinemaVenue::STATUS_PUBLISHED,
            'is_featured' => 1,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $venue = CinemaVenue::query()->where('name', 'Downtown Cineplex')->firstOrFail();
        $this->assertSame(['Parking', 'Food court'], $venue->amenities);
        $this->assertNotNull($venue->published_at);

        $this->post(route('admin.cinema.movies.store'), [
            'title' => 'Monsoon Letters',
            'duration_minutes' => 104,
            'age_rating' => 'PG-13',
            'language' => 'Burmese',
            'genres' => "Drama\nRomance",
            'status' => CinemaMovie::STATUS_PUBLISHED,
            'is_featured' => 1,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $movie = CinemaMovie::query()->where('title', 'Monsoon Letters')->firstOrFail();
        $this->assertSame(['Drama', 'Romance'], $movie->genres);

        $startsAt = now()->addDays(2)->startOfMinute();

        $this->post(route('admin.cinema.showtimes.store'), [
            'cinema_venue_id' => $venue->id,
            'cinema_movie_id' => $movie->id,
            'screen_name' => 'Screen 1',
            'starts_at' => $startsAt->toIso8601String(),
            'base_price' => 25000,
            'seat_rows' => 2,
            'seats_per_row' => 3,
            'aisle_after' => 1,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $showtime = CinemaShowtime::query()->where('cinema_venue_id', $venue->id)->firstOrFail();
        $this->assertSame(6, $showtime->total_seats);
        $this->assertSame(6, $showtime->seats()->count());

        $this->post(route('admin.cinema.showtimes.reschedule', $showtime), [
            'starts_at' => now()->addDays(3)->toIso8601String(),
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertTrue($showtime->fresh()->starts_at->isAfter(now()->addDays(2)));

        Sanctum::actingAs($buyer);

        $order = $this->postJson('/api/cinema/showtimes/'.$showtime->id.'/orders', [
            'quantity' => 1,
            'seats' => ['A1'],
            'attendee_name' => 'Khin Mya',
        ])->assertCreated();

        $code = (string) $order->json('tickets.0.code');

        $this->actingAs($admin);

        $this->post(route('admin.cinema.check-in'), [
            'cinema_showtime_id' => $showtime->id,
            'code' => $code,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(CinemaTicket::STATUS_USED, CinemaTicket::query()->where('code', $code)->value('status'));

        $this->post(route('admin.cinema.orders.refund', $order->json('id')), [
            'reason' => 'Projector failure',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $refunded = CinemaOrder::query()->findOrFail($order->json('id'));
        $this->assertSame(CinemaOrder::STATUS_REFUNDED, $refunded->status);
        $this->assertSame(25000, (int) $refunded->refund_amount);
        $this->assertSame(100000, $this->balance($buyer));

        $this->assertSame(CinemaShowtimeSeat::STATUS_AVAILABLE, CinemaShowtimeSeat::query()
            ->where('cinema_showtime_id', $showtime->id)
            ->where('seat_code', 'A1')
            ->value('status'));

        $this->post(route('admin.cinema.venues.status', $venue), [
            'status' => CinemaVenue::STATUS_SUSPENDED,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(CinemaVenue::STATUS_SUSPENDED, $venue->fresh()->status);
        $this->assertNull($venue->fresh()->published_at);
    }

    /**
     * @return array{0: CinemaVenue, 1: CinemaMovie, 2: CinemaShowtime}
     */
    private function cinemaSetup(array $showtimeAttributes = [], ?User $provider = null): array
    {
        $venue = CinemaVenue::query()->create([
            'slug' => 'cinema-'.Str::lower(Str::random(8)),
            'name' => 'Junction City Cinema',
            'description' => 'Six screens in the heart of downtown.',
            'address' => 'Bogyoke Aung San Road',
            'city' => 'Yangon',
            'phone' => '01-987654',
            'amenities' => ['Parking', 'Food court'],
            'screen_count' => 4,
            'currency' => 'ATT',
            'provider_user_id' => $provider?->id,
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

    private function reservedShowtime(
        CinemaVenue $venue,
        CinemaMovie $movie,
        array $attributes = [],
        int $rows = 2,
        int $perRow = 4,
        int $aisleAfter = 0,
    ): CinemaShowtime {
        $startsAt = now()->addDays(4);

        return app(CinemaTicketingService::class)->createShowtime(array_merge([
            'cinema_venue_id' => $venue->id,
            'cinema_movie_id' => $movie->id,
            'screen_name' => 'Screen 2',
            'starts_at' => $startsAt->toIso8601String(),
            'ends_at' => $startsAt->copy()->addMinutes(118)->toIso8601String(),
            'base_price' => 30000,
            'seat_rows' => $rows,
            'seats_per_row' => $perRow,
            'aisle_after' => $aisleAfter,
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

    private function percentage(int $amount, int $bps): int
    {
        return (int) floor($amount * min($bps, 10000) / 10000);
    }
}
