<?php

namespace Tests\Feature;

use App\Modules\Bookings\Models\BookingEvent;
use App\Modules\Bookings\Models\BookingProperty;
use App\Modules\Bookings\Models\BookingStay;
use App\Modules\Bookings\Models\BookingTicket;
use App\Modules\Bookings\Models\BookingTicketOrder;
use App\Modules\Economy\Services\GoService;
use App\Modules\Economy\Support\Manifests\GoManifest;
use App\Modules\HireMe\Models\HireProfile;
use App\Modules\Jobs\Models\JobApplication;
use App\Modules\Jobs\Models\JobPosting;
use App\Modules\Legal\Models\LegalMatter;
use App\Modules\Marketplace\Models\MarketplaceListing;
use App\Modules\Marketplace\Models\MarketplaceOffer;
use App\Modules\Shop\Models\Product;
use App\Modules\Taxi\Models\TaxiDriver;
use App\Modules\Taxi\Models\TaxiRide;
use App\Modules\Taxi\Models\TaxiVehicleType;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use Database\Seeders\TaxiSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The on-the-go cockpit answers what a member can act on right now, and only from the
 * rows that already belong to them.
 */
class GoCockpitTest extends TestCase
{
    use RefreshDatabase;

    private function listing(User $seller, array $attributes = []): MarketplaceListing
    {
        return MarketplaceListing::query()->create(array_merge([
            'user_id' => $seller->id,
            'title' => 'Used sewing machine',
            'slug' => 'sewing-'.Str::lower(Str::random(8)),
            'description' => 'Works perfectly, collection only.',
            'listing_type' => MarketplaceListing::TYPE_SELL,
            'category' => MarketplaceListing::CATEGORY_OTHER,
            'condition' => MarketplaceListing::CONDITION_GOOD,
            'price_type' => MarketplaceListing::PRICE_FIXED,
            'price' => 240000,
            'currency' => 'ATT',
            'quantity' => 1,
            'location' => 'Yangon',
            'status' => MarketplaceListing::STATUS_ACTIVE,
            'expires_at' => now()->addDays(30),
        ], $attributes));
    }

    private function posting(User $employer, array $attributes = []): JobPosting
    {
        return JobPosting::query()->create(array_merge([
            'user_id' => $employer->id,
            'title' => 'Warehouse packer',
            'slug' => 'packer-'.Str::lower(Str::random(8)),
            'company' => 'Bago Freight',
            'category' => JobPosting::CATEGORY_LOGISTICS,
            'location' => 'Yangon',
            'employment_type' => JobPosting::TYPE_TEMPORARY,
            'description' => 'Evening shift packing.',
            'currency' => 'ATT',
            'is_active' => true,
        ], $attributes));
    }

    public function test_the_cockpit_needs_a_signed_in_member(): void
    {
        $this->getJson('/api/v1/go/overview')->assertUnauthorized();
    }

    public function test_a_member_without_hats_gets_doors_to_earn_instead_of_empty_counters(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $response = $this->getJson('/api/v1/go/overview')->assertOk();

        $this->assertSame(
            ['seller', 'professional', 'employer', 'trader', 'gig_poster', 'courier', 'driver', 'host', 'author', 'lawyer', 'organizer'],
            array_keys($response->json('data.roles')),
        );
        $this->assertFalse($response->json('data.roles.seller'));
        $this->assertSame([], $response->json('data.actions'), 'No hat means nothing can be waiting.');
        $this->assertNotEmpty($response->json('data.quick'));
        $this->assertNotEmpty($response->json('data.streams'));
        $this->assertSame(0, $response->json('data.money.pending_payout'));
        $this->assertSame('ATT', $response->json('data.currency'));
    }

    public function test_it_counts_only_the_work_waiting_on_the_member(): void
    {
        $seller = User::factory()->create();
        $employer = User::factory()->create();
        $buyer = User::factory()->create();
        $stranger = User::factory()->create();

        $listing = $this->listing($seller);
        MarketplaceOffer::query()->create([
            'marketplace_listing_id' => $listing->id,
            'user_id' => $buyer->id,
            'amount' => 210000,
            'currency' => 'ATT',
            'status' => MarketplaceOffer::STATUS_PENDING,
        ]);

        // Someone else's listing with its own pending offer must not leak into the count.
        $other = $this->listing($stranger);
        MarketplaceOffer::query()->create([
            'marketplace_listing_id' => $other->id,
            'user_id' => $buyer->id,
            'amount' => 100,
            'currency' => 'ATT',
            'status' => MarketplaceOffer::STATUS_PENDING,
        ]);

        $posting = $this->posting($employer);
        JobApplication::query()->create([
            'job_posting_id' => $posting->id,
            'user_id' => $buyer->id,
            'status' => JobApplication::STATUS_SUBMITTED,
        ]);

        Sanctum::actingAs($seller);
        $mine = $this->getJson('/api/v1/go/overview')->assertOk()->json('data');
        $actions = collect($mine['actions'])->keyBy('key');

        $this->assertTrue($mine['roles']['trader']);
        $this->assertFalse($mine['roles']['employer']);
        $this->assertSame(['market_offers'], array_column($mine['actions'], 'key'));
        $this->assertSame(1, $actions['market_offers']['count']);
        $this->assertSame('market-mine', $actions['market_offers']['screen']);

        Sanctum::actingAs($employer);
        $theirs = $this->getJson('/api/v1/go/overview')->assertOk()->json('data');

        $this->assertSame(1, collect($theirs['actions'])->firstWhere('key', 'job_applicants')['count']);
    }

    public function test_the_money_block_reads_the_same_ledger_as_income(): void
    {
        $user = User::factory()->create();
        app(WalletService::class)->credit($user, 45000, WalletTransaction::REASON_VENDOR_SALE, null, 'Cockpit test sale');

        Sanctum::actingAs($user);
        $data = $this->getJson('/api/v1/go/overview')->assertOk()->json('data');

        $this->assertSame(45000, $data['balance']);
        $this->assertSame(45000, $data['money']['today']);
        $this->assertSame(45000, $data['money']['this_month']);
        $this->assertSame(1, $data['money']['today_payouts']);
        $this->assertSame(0, $data['money']['withdrawals_pending']);
    }

    public function test_the_tile_line_points_at_waiting_work_before_income(): void
    {
        $seller = User::factory()->create();
        $buyer = User::factory()->create();
        $listing = $this->listing($seller);
        MarketplaceOffer::query()->create([
            'marketplace_listing_id' => $listing->id,
            'user_id' => $buyer->id,
            'amount' => 90000,
            'currency' => 'ATT',
            'status' => MarketplaceOffer::STATUS_PENDING,
        ]);

        $manifest = app(GoManifest::class);

        $this->assertSame(['label', 'tone', 'badge'], array_keys($manifest->statusFor($seller)));
        $this->assertSame('1 waiting', $manifest->statusFor($seller)['label']);
        $this->assertSame(1, $manifest->statusFor($seller)['badge']);

        $quiet = User::factory()->create();
        $this->assertSame('Open for business', $manifest->statusFor($quiet)['label']);

        app(WalletService::class)->credit($quiet, 12000, WalletTransaction::REASON_HIRE_EARNING, null, 'Cockpit test');
        $this->assertStringContainsString('this month', $manifest->statusFor($quiet)['label']);
    }

    public function test_the_queue_totals_every_waiting_row(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();

        $this->assertSame(0, app(GoService::class)->queue($user));

        $listing = $this->listing($user);

        foreach ([120000, 115000] as $amount) {
            MarketplaceOffer::query()->create([
                'marketplace_listing_id' => $listing->id,
                'user_id' => $other->id,
                'amount' => $amount,
                'currency' => 'ATT',
                'status' => MarketplaceOffer::STATUS_PENDING,
            ]);
        }

        $this->assertSame(2, app(GoService::class)->queue($user));
    }

    public function test_new_earning_hats_open_their_waiting_work_and_doors(): void
    {
        $this->seed(TaxiSeeder::class);
        $type = TaxiVehicleType::query()->firstOrFail();

        $driverUser = User::factory()->create();
        $driver = TaxiDriver::query()->create([
            'user_id' => $driverUser->id,
            'status' => TaxiDriver::STATUS_APPROVED,
            'online' => true,
            'vehicle_type_id' => $type->id,
            'vehicle_make' => 'Toyota',
            'vehicle_model' => 'Prius',
            'vehicle_color' => 'White',
            'plate_number' => 'YGN 1234',
            'license_number' => 'LIC-123456',
            'approved_at' => now(),
        ]);
        TaxiRide::query()->create([
            'code' => 'TXI-GO-1',
            'rider_id' => User::factory()->create()->id,
            'driver_id' => $driver->id,
            'vehicle_type_id' => $type->id,
            'status' => TaxiRide::STATUS_ASSIGNED,
            'pickup_lat' => 16.8409,
            'pickup_lng' => 96.1735,
            'pickup_address' => 'Sule Pagoda',
            'dropoff_lat' => 16.8667,
            'dropoff_lng' => 96.1950,
            'dropoff_address' => 'Shwedagon Pagoda',
            'distance_km' => 5.2,
            'duration_minutes' => 18,
            'estimated_fare' => 5000,
        ]);

        Sanctum::actingAs($driverUser);
        $driverData = $this->getJson('/api/v1/go/overview')->assertOk()->json('data');
        $driverActions = collect($driverData['actions'])->keyBy('key');
        $driverQuick = collect($driverData['quick'])->keyBy('key');

        $this->assertTrue($driverData['roles']['driver']);
        $this->assertSame(1, $driverActions['taxi_rides']['count']);
        $this->assertSame('taxi-driver', $driverActions['taxi_rides']['screen']);
        $this->assertSame('Open driver hub', $driverQuick['drive']['label']);
        $this->assertSame('taxi-driver', $driverQuick['drive']['screen']);

        $host = User::factory()->create();
        $property = BookingProperty::query()->create([
            'slug' => 'go-host-stay-'.Str::lower(Str::random(6)),
            'name' => 'Go Host Stay',
            'type' => BookingProperty::TYPE_HOTEL,
            'address' => '3 Test Street',
            'city' => 'Yangon',
            'provider_user_id' => $host->id,
            'status' => BookingProperty::STATUS_PUBLISHED,
            'cancellation_policy' => BookingProperty::POLICY_FLEXIBLE,
            'cancellation_free_hours' => 24,
            'cancellation_refund_bps' => 10000,
            'currency' => 'ATT',
            'min_price' => 50000,
            'published_at' => now(),
        ]);
        $roomType = $property->roomTypes()->create([
            'name' => 'Go Deluxe',
            'max_guests' => 2,
            'beds' => 1,
            'base_price' => 50000,
            'total_units' => 2,
            'is_active' => true,
        ]);
        BookingStay::query()->create([
            'reference' => 'STY-GO-1',
            'user_id' => User::factory()->create()->id,
            'booking_property_id' => $property->id,
            'booking_room_type_id' => $roomType->id,
            'provider_user_id' => $host->id,
            'status' => BookingStay::STATUS_CONFIRMED,
            'payment_status' => BookingStay::PAYMENT_PAID,
            'check_in' => now()->addDay()->toDateString(),
            'check_out' => now()->addDays(3)->toDateString(),
            'nights' => 2,
            'rooms' => 1,
            'guests' => 1,
            'guest_name' => 'Go Guest',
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

        Sanctum::actingAs($host);
        $hostData = $this->getJson('/api/v1/go/overview')->assertOk()->json('data');
        $hostActions = collect($hostData['actions'])->keyBy('key');
        $hostQuick = collect($hostData['quick'])->keyBy('key');

        $this->assertTrue($hostData['roles']['host']);
        $this->assertSame(1, $hostActions['stay_bookings']['count']);
        $this->assertSame('Run my stays', $hostQuick['host']['label']);

        $lawyer = User::factory()->create();
        HireProfile::query()->create([
            'user_id' => $lawyer->id,
            'provider_type' => HireProfile::PROVIDER_INDIVIDUAL,
            'profession' => HireProfile::PROFESSION_LAWYER,
            'headline' => 'Advocate, district court',
            'hourly_rate' => 15000,
            'experience_years' => 9,
            'service_radius_km' => 30,
            'status' => HireProfile::STATUS_APPROVED,
            'approved_at' => now(),
        ]);
        LegalMatter::query()->create([
            'number' => 'LEG-GO-1',
            'lawyer_id' => $lawyer->id,
            'client_id' => User::factory()->create()->id,
            'kind' => 'land',
            'title' => 'Boundary dispute',
            'fee' => 0,
            'currency' => 'ATT',
            'status' => LegalMatter::STATUS_OPEN,
            'opened_at' => now(),
        ]);

        Sanctum::actingAs($lawyer);
        $lawyerData = $this->getJson('/api/v1/go/overview')->assertOk()->json('data');
        $lawyerActions = collect($lawyerData['actions'])->keyBy('key');
        $lawyerQuick = collect($lawyerData['quick'])->keyBy('key');

        $this->assertTrue($lawyerData['roles']['lawyer']);
        $this->assertTrue($lawyerData['roles']['professional']);
        $this->assertSame(1, $lawyerActions['legal_matters']['count']);
        $this->assertSame('Open my matters', $lawyerQuick['legal']['label']);

        $organizer = User::factory()->create();
        $guest = User::factory()->create(['name' => 'Go Ticket Holder']);
        $event = BookingEvent::query()->create([
            'slug' => 'go-organizer-event-'.Str::lower(Str::random(6)),
            'title' => 'Go Organizer Concert',
            'category' => BookingEvent::CATEGORY_MUSIC,
            'venue_name' => 'Go Arena',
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
            'name' => 'Go Standard',
            'price' => 50000,
            'quantity_total' => 10,
            'quantity_sold' => 1,
            'min_per_order' => 1,
            'max_per_order' => 10,
            'is_active' => true,
        ]);
        $order = BookingTicketOrder::query()->create([
            'reference' => 'TIX-GO-1',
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
            'code' => 'T'.Str::upper(Str::random(15)),
            'attendee_name' => $guest->name,
            'status' => BookingTicket::STATUS_VALID,
            'issued_at' => now(),
        ]);

        Sanctum::actingAs($organizer);
        $organizerData = $this->getJson('/api/v1/go/overview')->assertOk()->json('data');
        $organizerActions = collect($organizerData['actions'])->keyBy('key');
        $organizerQuick = collect($organizerData['quick'])->keyBy('key');

        $this->assertTrue($organizerData['roles']['organizer']);
        $this->assertSame(1, $organizerActions['event_tickets']['count']);
        $this->assertSame('events', $organizerActions['event_tickets']['screen']);
        $this->assertSame('Run my events', $organizerQuick['organize']['label']);

        $author = User::factory()->create();
        Product::query()->create([
            'vendor_id' => null,
            'contributor_id' => $author->id,
            'name' => 'Go Author Novel',
            'slug' => 'go-author-novel-'.Str::lower(Str::random(6)),
            'sku' => 'GO-'.Str::upper(Str::random(6)),
            'product_type' => Product::TYPE_EBOOK,
            'price' => 3000,
            'currency' => 'ATT',
            'stock_quantity' => 0,
            'track_stock' => false,
            'is_active' => false,
            'submission_status' => Product::SUBMISSION_REJECTED,
        ]);

        Sanctum::actingAs($author);
        $authorData = $this->getJson('/api/v1/go/overview')->assertOk()->json('data');
        $authorActions = collect($authorData['actions'])->keyBy('key');
        $authorQuick = collect($authorData['quick'])->keyBy('key');

        $this->assertTrue($authorData['roles']['author']);
        $this->assertSame(1, $authorActions['author_books']['count']);
        $this->assertSame('author-studio', $authorActions['author_books']['screen']);
        $this->assertSame('Open author studio', $authorQuick['publish']['label']);
    }
}
