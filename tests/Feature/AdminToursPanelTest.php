<?php

namespace Tests\Feature;

use App\Modules\Notifications\Models\UserNotification;
use App\Modules\Tours\Models\Tour;
use App\Modules\Tours\Models\TourBooking;
use App\Modules\Tours\Models\TourDeparture;
use App\Modules\Tours\Services\TourBookingService;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class AdminToursPanelTest extends TestCase
{
    use RefreshDatabase;

    public function test_index_lists_tours_and_honours_the_panel_filters(): void
    {
        $admin = User::factory()->admin()->create();
        $bagan = $this->tour(['title' => 'Bagan Sunrise Balloons', 'slug' => 'bagan-balloons', 'city' => 'Bagan']);
        $this->tour(['title' => 'Inle Lake Fishermen', 'slug' => 'inle-fishermen', 'city' => 'Taunggyi']);

        $departure = $this->departure($bagan);
        $this->book(User::factory()->create(['name' => 'Kyaw Min Htut']), $bagan, $departure, 2);

        $index = $this->actingAs($admin, 'web')->get(route('admin.tours.index'));
        $index->assertOk()
            ->assertSee('Bagan Sunrise Balloons')
            ->assertSee('Kyaw Min Htut');

        $this->assertSame(2, $index->viewData('stats')['tours']);
        $this->assertSame(2, $index->viewData('stats')['seats_sold']);
        $this->assertSame(20, $index->viewData('stats')['seats_total']);

        $filtered = $this->actingAs($admin, 'web')
            ->get(route('admin.tours.index', ['city' => 'Taunggyi']))
            ->assertOk();
        $this->assertSame(['Inle Lake Fishermen'], $filtered->viewData('tours')->pluck('title')->all());

        $this->actingAs($admin, 'web')
            ->get(route('admin.tours.index', ['q' => 'mngalar-zzz']))
            ->assertOk()
            ->assertSee('No tours match these filters.');

        $this->actingAs($admin, 'web')
            ->get(route('admin.tours.index', ['departure_window' => 'past']))
            ->assertOk()
            ->assertSee('No departures match these filters.');

        $this->actingAs($admin, 'web')
            ->get(route('admin.tours.index', ['payment_status' => TourBooking::PAYMENT_REFUNDED]))
            ->assertOk()
            ->assertSee('No bookings match these filters.');
    }

    public function test_admin_edits_a_tour_in_place_without_losing_its_slug(): void
    {
        $admin = User::factory()->admin()->create();
        $tour = $this->tour([
            'title' => 'Bagan Sunrise Balloons',
            'slug' => 'bagan-sunrise',
            'published_at' => Carbon::parse('2026-01-08 09:30'),
        ]);

        $this->actingAs($admin, 'web')
            ->put(route('admin.tours.update', $tour), $this->tourForm([
                'title' => 'Bagan Balloons and Temples',
                'summary' => 'Dawn flight, then a monk chat.',
                'base_price' => '75000',
                'includes' => "Air-conditioned transfer\nMonk chat",
            ]))
            ->assertRedirect(route('admin.tours.index'))
            ->assertSessionHasNoErrors();

        $tour->refresh();
        $this->assertSame('Bagan Balloons and Temples', $tour->title);
        $this->assertSame('Dawn flight, then a monk chat.', $tour->summary);
        $this->assertSame('bagan-sunrise', $tour->slug, 'A blank slug must keep the published URL.');
        $this->assertSame(75000, (int) $tour->base_price);
        $this->assertSame(['Air-conditioned transfer', 'Monk chat'], $tour->includes);
        $this->assertSame('2026-01-08 09:30', $tour->published_at->format('Y-m-d H:i'));
    }

    public function test_rescheduling_a_departure_moves_it_and_notifies_travellers(): void
    {
        $admin = User::factory()->admin()->create();
        $tour = $this->tour();
        $departure = $this->departure($tour, Carbon::now()->addDays(7)->setTime(6, 30), 10);
        $guest = User::factory()->create();
        $booking = $this->book($guest, $tour, $departure, 2);

        $this->actingAs($admin, 'web')
            ->put(route('admin.tours.departures.update', $departure), [
                'starts_at' => Carbon::now()->addDays(9)->setTime(5, 45)->format('Y-m-d\TH:i'),
                'ends_at' => Carbon::now()->addDays(9)->setTime(11, 15)->format('Y-m-d\TH:i'),
                'capacity' => '12',
                'price' => '64000',
            ])
            ->assertRedirect(route('admin.tours.index'))
            ->assertSessionHasNoErrors();

        $departure->refresh();
        $this->assertSame(
            Carbon::now()->addDays(9)->setTime(5, 45)->format('Y-m-d H:i'),
            $departure->starts_at->format('Y-m-d H:i'),
        );
        $this->assertSame('11:15', $departure->ends_at->format('H:i'));
        $this->assertSame(12, (int) $departure->capacity);
        $this->assertSame(64000, (int) $departure->price);
        $this->assertSame(2, (int) $departure->participants);
        $this->assertSame(
            $departure->starts_at->format('Y-m-d H:i'),
            $booking->fresh()->departure->starts_at->format('Y-m-d H:i'),
            'Held seats must follow the moved departure.',
        );

        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $guest->id,
            'type' => 'tour.rescheduled',
        ]);
    }

    public function test_capacity_below_seats_already_sold_is_rejected_and_changes_nothing(): void
    {
        $admin = User::factory()->admin()->create();
        $tour = $this->tour();
        $departure = $this->departure($tour, Carbon::now()->addDays(7)->setTime(6, 30), 10);
        $this->book(User::factory()->create(), $tour, $departure, 4);

        $this->actingAs($admin, 'web')
            ->put(route('admin.tours.departures.update', $departure), [
                'starts_at' => Carbon::now()->addDays(7)->setTime(6, 30)->format('Y-m-d\TH:i'),
                'capacity' => '3',
            ])
            ->assertStatus(302)
            ->assertSessionHasErrors('capacity');

        $this->assertSame(10, (int) $departure->fresh()->capacity);
        $this->assertSame(4, (int) $departure->fresh()->participants);
    }

    public function test_cancelling_a_departure_refunds_held_bookings_and_releases_seats(): void
    {
        $admin = User::factory()->admin()->create();
        $tour = $this->tour();
        $departure = $this->departure($tour, Carbon::now()->addDays(3)->setTime(6, 30), 10);

        $first = $this->book(User::factory()->create(['name' => 'Thiri Aung']), $tour, $departure, 2);
        $second = $this->book(User::factory()->create(['name' => 'Zaw Min']), $tour, $departure, 1);

        $this->actingAs($admin, 'web')
            ->post(route('admin.tours.departures.cancel', $departure), ['reason' => 'Boat maintenance'])
            ->assertRedirect(route('admin.tours.index'))
            ->assertSessionHasNoErrors();

        $this->assertStringStartsWith('Departure cancelled. 2 booking(s) refunded', (string) session('status'));
        $this->assertSame(TourDeparture::STATUS_CANCELLED, $departure->fresh()->status);

        foreach ([$first, $second] as $booking) {
            $booking->refresh();
            $this->assertSame(TourBooking::STATUS_CANCELLED, $booking->status);
            $this->assertSame(TourBooking::PAYMENT_REFUNDED, $booking->payment_status);
            $this->assertSame('Boat maintenance', $booking->cancel_reason);
            $this->assertSame((int) $booking->total, (int) $booking->refund_amount, 'A cancelled departure refunds in full.');
            $this->assertNull($booking->settled_at);
            $this->assertSame(
                'Refund for tour booking '.$booking->reference,
                $this->refundRow($booking)->description,
            );
            $this->assertSame(
                1,
                UserNotification::query()
                    ->where('user_id', $booking->user_id)
                    ->where('type', 'tour.cancelled')
                    ->count(),
            );
        }

        $this->assertSame(
            0,
            (int) $departure->fresh()->participants,
            'Cancelled seats must return to the pool.',
        );
    }

    public function test_cancelling_a_departure_twice_does_not_refund_twice(): void
    {
        $admin = User::factory()->admin()->create();
        $tour = $this->tour();
        $departure = $this->departure($tour, Carbon::now()->addDays(3)->setTime(6, 30), 10);
        $this->book(User::factory()->create(), $tour, $departure, 2);

        $url = route('admin.tours.departures.cancel', $departure);
        $this->actingAs($admin, 'web')->post($url, ['reason' => 'Storm warning'])->assertRedirect();

        $this->actingAs($admin, 'web')
            ->post($url, ['reason' => 'Second attempt'])
            ->assertRedirect(route('admin.tours.index'));

        $this->assertStringContainsString('0 booking(s) refunded', (string) session('status'));
        $this->assertSame(
            1,
            WalletTransaction::query()
                ->where('type', 'credit')
                ->where('reason', WalletTransaction::REASON_TOUR_REFUND)
                ->count(),
        );
    }

    public function test_export_writes_the_filtered_tour_rows_as_csv(): void
    {
        $admin = User::factory()->admin()->create();
        $bagan = $this->tour(['title' => 'Bagan Sunrise Balloons', 'slug' => 'bagan-balloons', 'city' => 'Bagan']);
        $this->tour(['title' => 'Inle Lake Fishermen', 'slug' => 'inle-fishermen', 'city' => 'Taunggyi']);

        $departure = $this->departure($bagan, Carbon::now()->addDays(5)->setTime(6, 30), 10);
        $this->book(User::factory()->create(), $bagan, $departure, 2);

        $response = $this->actingAs($admin, 'web')->get(route('admin.tours.export', ['city' => 'Bagan']));
        $response->assertOk();
        $this->assertStringContainsString('text/csv', (string) $response->headers->get('Content-Type'));

        $lines = array_values(array_filter(
            preg_split('/\R/', $response->streamedContent()),
            fn (string $line): bool => trim($line) !== '',
        ));
        $this->assertCount(2, $lines, 'A header row plus the single matching tour.');

        $row = array_combine(
            array_map(static fn (string $cell): string => trim($cell), str_getcsv($lines[0])),
            str_getcsv($lines[1]),
        );

        $this->assertSame('Bagan Sunrise Balloons', $row['Title']);
        $this->assertSame('bagan-balloons', $row['Slug']);
        $this->assertSame('1', $row['Bookings']);
        $this->assertSame('2', $row['Seats sold']);
        $this->assertSame('10', $row['Seats capacity']);
        $this->assertGreaterThan(0, (int) $row['Revenue']);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function tourForm(array $overrides = []): array
    {
        return array_merge([
            'title' => 'Bagan Sunrise Balloons',
            'slug' => '',
            'summary' => 'Dawn flight over the temples.',
            'description' => 'Dawn flight over the plains.',
            'category' => Tour::CATEGORY_CULTURAL,
            'city' => 'Bagan',
            'meeting_point' => 'Nyaung-U jetty',
            'duration_minutes' => '240',
            'includes' => "Hotel pickup\nEnglish guide",
            'excludes' => "Tips\nCamera fee",
            'images' => 'https://cdn.atutu.example/tours/bagan.jpg',
            'cover_image_url' => 'https://cdn.atutu.example/tours/bagan-cover.jpg',
            'base_price' => '60000',
            'min_participants' => '1',
            'max_participants' => '12',
            'operator_name' => 'Upline Travels',
            'status' => Tour::STATUS_PUBLISHED,
            'is_featured' => '1',
        ], $overrides);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function tour(array $overrides = []): Tour
    {
        // fresh() so the column defaults the booking rules read are hydrated.
        return Tour::query()->create(array_merge([
            'title' => 'Bagan Sunrise Balloons',
            'slug' => 'bagan-sunrise-balloons',
            'summary' => 'Dawn flight over the temples.',
            'description' => 'Dawn flight over the plains.',
            'category' => Tour::CATEGORY_CULTURAL,
            'city' => 'Bagan',
            'duration_minutes' => 240,
            'base_price' => 60000,
            'currency' => 'MMK',
            'operator_name' => 'Upline Travels',
            'status' => Tour::STATUS_PUBLISHED,
            'is_featured' => true,
            'published_at' => Carbon::now(),
        ], $overrides))->fresh();
    }

    private function departure(Tour $tour, ?Carbon $startsAt = null, int $capacity = 20): TourDeparture
    {
        $startsAt ??= Carbon::now()->addDays(6)->setTime(6, 30);

        return TourDeparture::query()->create([
            'tour_id' => $tour->id,
            'starts_at' => $startsAt,
            'ends_at' => $startsAt->copy()->addMinutes(300),
            'capacity' => $capacity,
            'participants' => 0,
            'price' => (int) $tour->base_price,
            'status' => TourDeparture::STATUS_SCHEDULED,
        ]);
    }

    private function book(User $user, Tour $tour, TourDeparture $departure, int $seats): TourBooking
    {
        app(WalletService::class)->credit(
            $user,
            500000,
            WalletTransaction::REASON_TOPUP,
            null,
            'Test wallet funding',
        );

        return app(TourBookingService::class)->create($user, $tour, $departure, ['participants' => $seats]);
    }

    private function refundRow(TourBooking $booking): WalletTransaction
    {
        return WalletTransaction::query()
            ->where('user_id', $booking->user_id)
            ->where('type', 'credit')
            ->where('reason', WalletTransaction::REASON_TOUR_REFUND)
            ->latest('id')
            ->firstOrFail();
    }
}
