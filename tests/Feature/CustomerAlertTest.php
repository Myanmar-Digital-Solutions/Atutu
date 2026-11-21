<?php

namespace Tests\Feature;

use App\Modules\Cinema\Models\CinemaMovie;
use App\Modules\Cinema\Models\CinemaShowtime;
use App\Modules\Cinema\Models\CinemaVenue;
use App\Modules\Delivery\Models\CourierPartner;
use App\Modules\Delivery\Models\Delivery;
use App\Modules\Dining\Models\DiningVenue;
use App\Modules\HireMe\Models\HireBid;
use App\Modules\HireMe\Models\HireOffer;
use App\Modules\HireMe\Models\HireProfile;
use App\Modules\HireMe\Models\HireServiceRequest;
use App\Modules\Mingalarpar\Models\MarketCategory;
use App\Modules\Mingalarpar\Models\MarketLocation;
use App\Modules\Mingalarpar\Models\MarketMerchant;
use App\Modules\Mingalarpar\Models\MarketOffer;
use App\Modules\Mingalarpar\Models\MingalarparCard;
use App\Modules\Mingalarpar\Models\MingalarparOffer;
use App\Modules\Mingalarpar\Models\MingalarparTier;
use App\Modules\Shop\Models\Vendor;
use App\Modules\TripAlerts\Models\TripAlert;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use Database\Seeders\MingalarparSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CustomerAlertTest extends TestCase
{
    use RefreshDatabase;

    public function test_dining_reservation_creates_guest_and_venue_alerts(): void
    {
        $guest = User::factory()->create();
        $owner = User::factory()->create();

        $venue = DiningVenue::query()->create([
            'slug' => 'alert-dining-'.Str::lower(Str::random(6)),
            'name' => 'Rangoon Tea House',
            'cuisine' => 'Burmese',
            'address' => '1 Pansodan Street',
            'city' => 'Yangon',
            'price_level' => 2,
            'deposit_amount' => 0,
            'currency' => 'ATT',
            'status' => DiningVenue::STATUS_PUBLISHED,
            'published_at' => now(),
            'provider_user_id' => $owner->id,
            'latitude' => 16.8409,
            'longitude' => 96.1735,
        ]);

        $venue->tables()->create([
            'name' => 'Table 1',
            'capacity' => 4,
            'is_active' => true,
            'position' => 0,
        ]);

        Sanctum::actingAs($guest);

        $reservationId = (int) $this->postJson('/api/dining/venues/'.$venue->slug.'/reservations', [
            'reservation_date' => now()->addDays(3)->toDateString(),
            'reservation_time' => '19:00',
            'party_size' => 2,
        ])->assertCreated()->json('id');

        $guestAlert = TripAlert::query()
            ->where('user_id', $guest->id)
            ->forSource(TripAlert::SOURCE_DINING_RESERVATION, $reservationId)
            ->firstOrFail();

        $venueAlert = TripAlert::query()
            ->where('user_id', $owner->id)
            ->forSource(TripAlert::SOURCE_DINING_RESERVATION, $reservationId)
            ->firstOrFail();

        $this->assertSame(TripAlert::AUDIENCE_CUSTOMER, $guestAlert->audience);
        $this->assertSame(TripAlert::MOVER_SELF, $guestAlert->mover);
        $this->assertSame($owner->id, $guestAlert->counterparty_user_id);

        $this->assertSame(TripAlert::AUDIENCE_PROVIDER, $venueAlert->audience);
        $this->assertSame(TripAlert::MOVER_COUNTERPARTY, $venueAlert->mover);
        $this->assertSame($guest->id, $venueAlert->counterparty_user_id);

        // The guest's own phone reports the venue: both sides resolve at once.
        $this->postJson('/api/trip-alerts/ping', [
            'latitude' => 16.8409,
            'longitude' => 96.1735,
        ])
            ->assertOk()
            ->assertJsonCount(1, 'arrived')
            ->assertJsonPath('arrived.0.id', $guestAlert->id)
            ->assertJsonPath('relayed', 1);

        $this->assertSame(TripAlert::STATUS_ARRIVED, $guestAlert->fresh()->status);
        $this->assertSame(TripAlert::STATUS_ARRIVED, $venueAlert->fresh()->status);

        $this->assertSame(1, DB::table('user_notifications')
            ->where('user_id', $guest->id)
            ->where('type', 'alert.arrived')
            ->count());

        $this->assertSame(1, DB::table('user_notifications')
            ->where('user_id', $owner->id)
            ->where('type', 'alert.customer_arrived')
            ->count());
    }

    public function test_cinema_order_alerts_the_buyer_and_venue_then_closes_on_cancel(): void
    {
        $buyer = User::factory()->create();
        $owner = User::factory()->create();

        app(WalletService::class)->credit(
            $buyer,
            100000,
            WalletTransaction::REASON_TOPUP,
            null,
            'Test wallet funding',
        );

        $venue = CinemaVenue::query()->create([
            'slug' => 'alert-cinema-'.Str::lower(Str::random(6)),
            'name' => 'Junction City Cinema',
            'address' => 'Bogyoke Aung San Road',
            'city' => 'Yangon',
            'screen_count' => 4,
            'currency' => 'ATT',
            'status' => CinemaVenue::STATUS_PUBLISHED,
            'published_at' => now(),
            'provider_user_id' => $owner->id,
            'latitude' => 16.8409,
            'longitude' => 96.1735,
        ]);

        $movie = CinemaMovie::query()->create([
            'slug' => 'alert-movie-'.Str::lower(Str::random(6)),
            'title' => 'The Last Ferry',
            'genres' => ['Drama'],
            'duration_minutes' => 118,
            'age_rating' => '13+',
            'language' => 'Burmese',
            'status' => CinemaMovie::STATUS_PUBLISHED,
            'published_at' => now(),
        ]);

        $startsAt = now()->addDays(3)->setTime(19, 0);

        $showtime = CinemaShowtime::query()->create([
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
        ]);

        Sanctum::actingAs($buyer);

        $orderId = (int) $this->postJson('/api/cinema/showtimes/'.$showtime->id.'/orders', [
            'quantity' => 2,
            'attendees' => [
                ['name' => 'Aung Aung', 'seat' => 'A1'],
                ['name' => 'Su Su', 'seat' => 'A2'],
            ],
        ])->assertCreated()->json('id');

        $buyerAlert = TripAlert::query()
            ->where('user_id', $buyer->id)
            ->forSource(TripAlert::SOURCE_CINEMA_ORDER, $orderId)
            ->firstOrFail();

        $venueAlert = TripAlert::query()
            ->where('user_id', $owner->id)
            ->forSource(TripAlert::SOURCE_CINEMA_ORDER, $orderId)
            ->firstOrFail();

        $this->assertSame(TripAlert::CONTEXT_CINEMA, $buyerAlert->context);
        $this->assertSame(TripAlert::MOVER_SELF, $buyerAlert->mover);
        $this->assertSame(TripAlert::AUDIENCE_PROVIDER, $venueAlert->audience);
        $this->assertSame(TripAlert::MOVER_COUNTERPARTY, $venueAlert->mover);

        $contexts = $this->getJson('/api/trip-alerts')->assertOk()->json('contexts');
        $this->assertContains(TripAlert::CONTEXT_CINEMA, $contexts);

        $this->postJson('/api/cinema/orders/'.$orderId.'/cancel', [
            'reason' => 'Cannot make it',
        ])->assertOk();

        $this->assertSame(TripAlert::STATUS_CANCELLED, $buyerAlert->fresh()->status);
        $this->assertSame(TripAlert::STATUS_CANCELLED, $venueAlert->fresh()->status);
    }

    public function test_hire_acceptance_and_session_start_alert_the_customer(): void
    {
        $professional = $this->createProfessional();
        $customer = User::factory()->create();
        $serviceRequest = $this->createRequest($customer, [
            'latitude' => 16.8060,
            'longitude' => 96.1560,
        ]);

        $this->apply($professional, $serviceRequest);
        $offer = $this->createOffer($customer, $serviceRequest, $professional);

        Sanctum::actingAs($professional);
        $this->postJson('/api/v1/hire/offers/'.$offer->id.'/accept')->assertOk();

        $alert = TripAlert::query()
            ->where('user_id', $customer->id)
            ->forSource(TripAlert::SOURCE_HIRE_REQUEST, $serviceRequest->id)
            ->firstOrFail();

        $this->assertSame(TripAlert::CONTEXT_HIRE, $alert->context);
        $this->assertSame(TripAlert::MOVER_COUNTERPARTY, $alert->mover);
        $this->assertSame($professional->id, $alert->counterparty_user_id);

        $session = $serviceRequest->sessions()->firstOrFail();

        $this->postJson('/api/v1/hire/sessions/'.$session->id.'/start', [
            'latitude' => 16.8060,
            'longitude' => 96.1560,
        ])->assertOk();

        $this->assertSame(TripAlert::STATUS_ARRIVED, $alert->fresh()->status);

        $this->assertSame(1, DB::table('user_notifications')
            ->where('user_id', $customer->id)
            ->where('type', 'alert.arrived')
            ->count());
    }

    public function test_market_redemption_alerts_the_merchant_until_the_coupon_is_cancelled(): void
    {
        $this->seed(MingalarparSeeder::class);

        $category = MarketCategory::query()->create([
            'slug' => 'food-dining',
            'name' => 'Food & Dining',
            'position' => 0,
            'is_active' => true,
        ]);

        $owner = User::factory()->create();
        $merchant = MarketMerchant::query()->create([
            'owner_user_id' => $owner->id,
            'name' => 'Golden Spoon',
            'slug' => 'golden-spoon-'.Str::lower(Str::random(5)),
            'status' => MarketMerchant::STATUS_APPROVED,
            'verification_status' => MarketMerchant::VERIFICATION_VERIFIED,
            'approved_at' => now(),
        ]);

        $location = MarketLocation::query()->create([
            'merchant_id' => $merchant->id,
            'name' => 'Golden Spoon — Main',
            'address' => 'No. 21, Pansodan Street',
            'city' => 'Yangon',
            'latitude' => 16.7760,
            'longitude' => 96.1580,
            'is_primary' => true,
            'status' => MarketLocation::STATUS_ACTIVE,
        ]);

        $offer = MarketOffer::query()->create([
            'merchant_id' => $merchant->id,
            'category_id' => $category->id,
            'title' => '20% off dinner',
            'slug' => 'dinner-'.Str::lower(Str::random(6)),
            'description' => 'Twenty percent off your dinner bill.',
            'discount_type' => MarketOffer::DISCOUNT_PERCENT,
            'discount_value' => 20,
            'original_price' => 20000,
            'discounted_price' => 16000,
            'max_discount' => 5000,
            'min_spend' => 5000,
            'redemption_method' => MarketOffer::METHOD_QR,
            'max_redemptions' => null,
            'per_member_limit' => 1,
            'requires_membership' => true,
            'min_tier_rank' => 2,
            'status' => MarketOffer::STATUS_PUBLISHED,
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addMonth(),
            'published_at' => now(),
        ]);

        $member = $this->marketMember('gold');

        Sanctum::actingAs($member);
        $response = $this->postJson("/api/mingalarpar/market/offers/{$offer->id}/redeem", [
            'location_id' => $location->id,
        ])->assertCreated();

        $reference = (string) $response->json('data.redemption.reference');

        $customerAlert = TripAlert::query()
            ->where('user_id', $member->id)
            ->where('source_type', TripAlert::SOURCE_MARKET_REDEMPTION)
            ->firstOrFail();

        $merchantAlert = TripAlert::query()
            ->where('user_id', $owner->id)
            ->where('source_type', TripAlert::SOURCE_MARKET_REDEMPTION)
            ->firstOrFail();

        $this->assertSame(TripAlert::MOVER_SELF, $customerAlert->mover);
        $this->assertSame(TripAlert::MOVER_COUNTERPARTY, $merchantAlert->mover);
        $this->assertSame($member->id, $merchantAlert->counterparty_user_id);

        $this->postJson("/api/mingalarpar/market/redemptions/{$reference}/cancel")->assertOk();

        $this->assertSame(TripAlert::STATUS_CANCELLED, $customerAlert->fresh()->status);
        $this->assertSame(TripAlert::STATUS_CANCELLED, $merchantAlert->fresh()->status);
    }

    public function test_delivery_booking_creates_and_cancels_a_shipper_alert(): void
    {
        [$shipper, , $partner] = $this->deliverySetup();

        Sanctum::actingAs($shipper);
        $delivery = $this->bookDelivery($partner);

        $alert = TripAlert::query()
            ->where('source_type', TripAlert::SOURCE_DELIVERY)
            ->where('source_id', $delivery->id)
            ->firstOrFail();

        $this->assertSame($shipper->id, $alert->user_id);
        $this->assertSame(TripAlert::CONTEXT_DELIVERY, $alert->context);
        $this->assertSame(TripAlert::MOVER_COUNTERPARTY, $alert->mover);

        $this->postJson("/api/delivery/deliveries/{$delivery->id}/cancel")->assertOk();

        $this->assertSame(TripAlert::STATUS_CANCELLED, $alert->fresh()->status);
    }

    public function test_courier_ping_resolves_the_shipper_alert(): void
    {
        [$shipper, $partnerOwner, $partner] = $this->deliverySetup();

        Sanctum::actingAs($shipper);
        $delivery = $this->bookDelivery($partner);

        $alert = TripAlert::query()
            ->where('source_type', TripAlert::SOURCE_DELIVERY)
            ->where('source_id', $delivery->id)
            ->firstOrFail();

        Sanctum::actingAs($partnerOwner);
        $this->postJson("/api/delivery/partner/deliveries/{$delivery->id}/accept")->assertOk();
        $this->postJson("/api/delivery/partner/deliveries/{$delivery->id}/pickup")->assertOk();

        $this->postJson("/api/delivery/partner/deliveries/{$delivery->id}/location", [
            'latitude' => 16.8409,
            'longitude' => 96.1735,
        ])->assertOk();

        $this->assertSame(TripAlert::STATUS_ARRIVED, $alert->fresh()->status);

        $this->assertSame(1, DB::table('user_notifications')
            ->where('user_id', $shipper->id)
            ->where('type', 'alert.arrived')
            ->count());
    }

    public function test_a_cancelled_booking_cannot_be_manually_tracked(): void
    {
        [$shipper, , $partner] = $this->deliverySetup();

        Sanctum::actingAs($shipper);
        $delivery = $this->bookDelivery($partner);

        $this->postJson("/api/delivery/deliveries/{$delivery->id}/cancel")->assertOk();

        $this->postJson('/api/trip-alerts', [
            'context' => TripAlert::CONTEXT_DELIVERY,
            'source_type' => TripAlert::SOURCE_DELIVERY,
            'source_id' => $delivery->id,
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('source_id');
    }

    private function createProfessional(): User
    {
        $user = User::factory()->create();

        Sanctum::actingAs($user);

        $this->putJson('/api/v1/hire/profile', [
            'provider_type' => HireProfile::PROVIDER_FREELANCE,
            'profession' => HireProfile::PROFESSION_TEACHER,
            'headline' => 'Maths and physics tutor for grades 9-12',
            'bio' => 'Ten years of exam-focused tutoring around Yangon.',
            'hourly_rate' => 8000,
            'experience_years' => 10,
            'service_radius_km' => 20,
            'base_address' => 'Hlaing Township, Yangon',
            'latitude' => 16.8409,
            'longitude' => 96.1735,
        ])
            ->assertCreated()
            ->assertJsonPath('data.status', HireProfile::STATUS_APPROVED);

        return $user->refresh();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function createRequest(User $customer, array $attributes = []): HireServiceRequest
    {
        Sanctum::actingAs($customer);

        $id = (int) $this->postJson('/api/v1/hire/requests', array_merge([
            'profession' => HireProfile::PROFESSION_TEACHER,
            'title' => 'Maths tutor needed this evening',
            'description' => 'Grade 10 trigonometry for 90 minutes at home.',
            'budget_type' => HireServiceRequest::BUDGET_FIXED,
            'budget_min' => 1000,
            'budget_max' => 20000,
            'urgency' => HireServiceRequest::URGENCY_FLEXIBLE,
            'address' => 'Bahan Township, Yangon',
            'latitude' => 16.8060,
            'longitude' => 96.1560,
            'job_type' => HireServiceRequest::JOB_TYPE_ONE_OFF,
        ], $attributes))
            ->assertCreated()
            ->json('data.id');

        return HireServiceRequest::query()->findOrFail($id);
    }

    private function apply(User $professional, HireServiceRequest $serviceRequest): HireBid
    {
        Sanctum::actingAs($professional);

        $id = (int) $this->postJson('/api/v1/hire/requests/'.$serviceRequest->id.'/apply', [
            'amount' => 5000,
            'message' => 'I can help tonight.',
        ])
            ->assertCreated()
            ->json('data.id');

        return HireBid::query()->findOrFail($id);
    }

    private function createOffer(User $customer, HireServiceRequest $serviceRequest, User $professional): HireOffer
    {
        Sanctum::actingAs($customer);

        $id = (int) $this->postJson('/api/v1/hire/requests/'.$serviceRequest->id.'/offers', [
            'professional_id' => $professional->id,
            'price' => 5000,
            'scheduled_start_at' => now()->addMinutes(45)->toIso8601String(),
            'session_duration_minutes' => 90,
        ])
            ->assertCreated()
            ->json('data.offer.id');

        return HireOffer::query()->findOrFail($id);
    }

    private function marketMember(string $tierKey): User
    {
        $user = User::factory()->create();
        $tier = MingalarparTier::query()->where('key', $tierKey)->firstOrFail();
        $cardOffer = MingalarparOffer::query()->where('tier_id', $tier->id)->firstOrFail();

        MingalarparCard::query()->create([
            'user_id' => $user->id,
            'offer_id' => $cardOffer->id,
            'tier_id' => $tier->id,
            'card_number' => 'MP'.Str::upper(Str::random(12)),
            'status' => MingalarparCard::STATUS_ACTIVE,
            'price_paid' => (int) $cardOffer->price,
            'currency' => 'ATT',
            'starts_at' => now()->subDay(),
            'expires_at' => now()->addYear(),
        ]);

        return $user;
    }

    /**
     * @return array{0: User, 1: User, 2: CourierPartner}
     */
    private function deliverySetup(): array
    {
        $shipper = User::factory()->create();
        $partnerOwner = User::factory()->create();

        $vendor = Vendor::query()->create([
            'user_id' => $partnerOwner->id,
            'name' => 'Alert Couriers',
            'slug' => 'alert-couriers-'.uniqid(),
            'status' => Vendor::STATUS_ACTIVE,
        ]);

        $partner = CourierPartner::query()->create([
            'user_id' => $partnerOwner->id,
            'vendor_id' => $vendor->id,
            'name' => 'Alert Couriers',
            'phone' => '+959100000090',
            'status' => CourierPartner::STATUS_ACTIVE,
        ]);

        return [$shipper, $partnerOwner, $partner];
    }

    private function bookDelivery(CourierPartner $partner): Delivery
    {
        $response = $this->postJson('/api/delivery/deliveries', [
            'courier_partner_id' => $partner->id,
            'service' => 'standard',
            'size' => 'small',
            'weight_kg' => 2,
            'pickup_name' => 'Aung Aung',
            'pickup_phone' => '+959100000001',
            'pickup_address' => 'Sule Pagoda, Yangon',
            'pickup_lat' => 16.7746,
            'pickup_lng' => 96.1594,
            'dropoff_name' => 'Su Su',
            'dropoff_phone' => '+959100000002',
            'dropoff_address' => 'Inya Lake, Yangon',
            'dropoff_lat' => 16.8409,
            'dropoff_lng' => 96.1735,
            'parcel_type' => 'parcel',
            'declared_value' => 0,
            'payment_method' => 'cash',
        ])->assertCreated();

        return Delivery::query()->findOrFail($response->json('delivery.id'));
    }
}
