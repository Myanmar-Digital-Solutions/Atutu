<?php

namespace Tests\Feature;

use App\Modules\Taxi\Models\TaxiDriver;
use App\Modules\Taxi\Models\TaxiPromotion;
use App\Modules\Taxi\Models\TaxiPromotionRedemption;
use App\Modules\Taxi\Models\TaxiQuote;
use App\Modules\Taxi\Models\TaxiRide;
use App\Modules\Taxi\Models\TaxiRideIssue;
use App\Modules\Taxi\Models\TaxiSafetyContact;
use App\Modules\Taxi\Models\TaxiSafetyEvent;
use App\Modules\Taxi\Models\TaxiVehicleType;
use App\Modules\Users\Models\User;
use Database\Seeders\TaxiSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TaxiParityTest extends TestCase
{
    use RefreshDatabase;

    private const PICKUP = [
        'lat' => 16.8409,
        'lng' => 96.1735,
        'address' => 'Sule Pagoda, Yangon',
    ];

    private const DROPOFF = [
        'lat' => 16.8667,
        'lng' => 96.1950,
        'address' => 'Shwedagon Pagoda, Yangon',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(TaxiSeeder::class);
        $this->travelTo(Carbon::parse('2026-11-17 08:00:00'));
        config([
            'atutu.taxi.surge_enabled' => false,
            'atutu.taxi.auto_approve_drivers' => false,
            'atutu.taxi.weather_surcharge_bps' => 0,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function type(string $code = 'economy'): TaxiVehicleType
    {
        return TaxiVehicleType::query()->where('code', $code)->firstOrFail();
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array{0: User, 1: TaxiDriver}
     */
    private function makeDriver(array $overrides = []): array
    {
        $user = User::factory()->create();

        $driver = TaxiDriver::query()->create([
            'user_id' => $user->id,
            'status' => TaxiDriver::STATUS_APPROVED,
            'online' => true,
            'vehicle_type_id' => $this->type()->id,
            'vehicle_make' => 'Toyota',
            'vehicle_model' => 'Prius',
            'vehicle_color' => 'White',
            'vehicle_year' => 2020,
            'plate_number' => 'YGN 1234',
            'license_number' => 'LIC-123456',
            'current_lat' => self::PICKUP['lat'] + 0.001,
            'current_lng' => self::PICKUP['lng'] + 0.001,
            'location_updated_at' => now(),
            'approved_at' => now(),
            ...$overrides,
        ]);

        return [$user, $driver];
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function requestQuote(User $rider, array $overrides = []): array
    {
        Sanctum::actingAs($rider);

        return $this->postJson('/api/taxi/quotes', [
            'vehicle_type_id' => $this->type()->id,
            'payment_method' => TaxiQuote::PAYMENT_CASH,
            'pickup_lat' => self::PICKUP['lat'],
            'pickup_lng' => self::PICKUP['lng'],
            'pickup_address' => self::PICKUP['address'],
            'dropoff_lat' => self::DROPOFF['lat'],
            'dropoff_lng' => self::DROPOFF['lng'],
            'dropoff_address' => self::DROPOFF['address'],
            ...$overrides,
        ])->assertCreated()->json('quote');
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function bookRide(User $rider, array $overrides = []): array
    {
        $quote = $this->requestQuote($rider, $overrides);

        return $this->postJson('/api/taxi/rides', ['quote_id' => $quote['id']])
            ->assertCreated()
            ->json('ride');
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function makePromotion(array $attributes = []): TaxiPromotion
    {
        return TaxiPromotion::query()->create([
            'code' => 'RIDE20',
            'name' => 'Ride 20% off',
            'type' => TaxiPromotion::TYPE_PERCENT,
            'value' => 2000,
            'min_fare' => 0,
            'per_user_limit' => 1,
            'is_active' => true,
            ...$attributes,
        ]);
    }

    public function test_riders_manage_and_isolate_emergency_contacts(): void
    {
        $rider = User::factory()->create();
        $other = User::factory()->create();

        Sanctum::actingAs($rider);

        $contact = $this->postJson('/api/taxi/safety/contacts', [
            'name' => 'Daw Aye',
            'phone' => '09 111 222 333',
            'relationship' => 'Sister',
            'is_primary' => true,
        ])->assertCreated()->json('contact');

        $this->assertTrue($contact['is_primary']);
        $this->assertTrue($contact['notify_on_ride']);

        $this->getJson('/api/taxi/safety/contacts')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Daw Aye');

        $this->patchJson('/api/taxi/safety/contacts/'.$contact['id'], [
            'name' => 'Daw Aye',
            'phone' => '09 999 888 777',
            'relationship' => 'Aunt',
        ])->assertOk()
            ->assertJsonPath('contact.phone', '09 999 888 777')
            ->assertJsonPath('contact.relationship', 'Aunt');

        Sanctum::actingAs($other);
        $this->patchJson('/api/taxi/safety/contacts/'.$contact['id'], ['name' => 'Nope'])
            ->assertNotFound();

        Sanctum::actingAs($rider);
        $this->deleteJson('/api/taxi/safety/contacts/'.$contact['id'])
            ->assertOk()
            ->assertJsonPath('deleted', true);

        $this->assertSame(0, TaxiSafetyContact::query()->count());
    }

    public function test_emergency_contacts_respect_the_configured_limit(): void
    {
        config(['atutu.taxi.safety.max_contacts' => 2]);
        $rider = User::factory()->create();
        Sanctum::actingAs($rider);

        foreach (['One', 'Two'] as $name) {
            $this->postJson('/api/taxi/safety/contacts', [
                'name' => $name,
                'phone' => '09 100 200 300',
            ])->assertCreated();
        }

        $this->postJson('/api/taxi/safety/contacts', [
            'name' => 'Three',
            'phone' => '09 100 200 300',
        ])->assertStatus(422)->assertJsonValidationErrors('contact');
    }

    public function test_live_trip_share_exposes_a_public_tracking_payload(): void
    {
        $rider = User::factory()->create();
        $ride = $this->bookRide($rider);

        $share = $this->postJson('/api/taxi/rides/'.$ride['id'].'/share')
            ->assertOk()
            ->assertJsonPath('share.active', true)
            ->json('share');

        $this->assertNotEmpty($share['token']);
        $this->assertStringContainsString($share['token'], $share['url']);

        $this->getJson('/api/taxi/share/'.$share['token'])
            ->assertOk()
            ->assertJsonPath('trip.code', $ride['code'])
            ->assertJsonPath('trip.pickup.address', self::PICKUP['address'])
            ->assertJsonPath('trip.dropoff.address', self::DROPOFF['address']);

        $other = User::factory()->create();
        Sanctum::actingAs($other);
        $this->postJson('/api/taxi/rides/'.$ride['id'].'/share')->assertStatus(422);

        Sanctum::actingAs($rider);
        $this->deleteJson('/api/taxi/rides/'.$ride['id'].'/share')
            ->assertOk()
            ->assertJsonPath('revoked', true);

        $this->getJson('/api/taxi/share/'.$share['token'])->assertNotFound();
    }

    public function test_sos_alerts_contacts_and_creates_an_open_event(): void
    {
        $rider = User::factory()->create();
        Sanctum::actingAs($rider);
        $this->postJson('/api/taxi/safety/contacts', [
            'name' => 'Ko Min',
            'phone' => '09 111 222 333',
            'notify_on_ride' => true,
        ])->assertCreated();

        $ride = $this->bookRide($rider);

        $result = $this->postJson('/api/taxi/safety/sos', [
            'ride_id' => $ride['id'],
            'latitude' => self::PICKUP['lat'],
            'longitude' => self::PICKUP['lng'],
            'message' => 'Unsafe route',
        ])->assertCreated()
            ->assertJsonPath('contacts_notified', 1)
            ->assertJsonPath('event.type', TaxiSafetyEvent::TYPE_SOS)
            ->assertJsonPath('event.status', TaxiSafetyEvent::STATUS_OPEN)
            ->json();

        $this->assertNotNull($result['share']['token']);

        $events = $this->getJson('/api/taxi/safety/events')->assertOk()->json('data');
        $this->assertTrue(collect($events)->contains(
            fn (array $event) => $event['id'] === $result['event']['id']
                && $event['type'] === TaxiSafetyEvent::TYPE_SOS
        ));

        $admin = User::factory()->admin()->create();
        Sanctum::actingAs($admin);

        $this->getJson('/api/admin/taxi/safety-events')
            ->assertOk()
            ->assertJsonPath('stats.open_sos', 1)
            ->assertJsonPath('data.0.ride_code', $ride['code']);

        $this->postJson('/api/admin/taxi/safety-events/'.$result['event']['id'].'/resolve', [
            'resolution' => 'Rider confirmed safe.',
        ])->assertOk()
            ->assertJsonPath('event.status', TaxiSafetyEvent::STATUS_RESOLVED);
    }

    public function test_pickup_pin_gates_the_start_and_receipt_follows_completion(): void
    {
        $rider = User::factory()->create();
        [$driverUser] = $this->makeDriver();
        $ride = $this->bookRide($rider);

        $this->assertNotEmpty($ride['pickup_pin']);

        Sanctum::actingAs($driverUser);
        $offer = $this->getJson('/api/taxi/driver/offers')->json('data.0');
        $this->postJson('/api/taxi/driver/offers/'.$offer['id'].'/accept')->assertOk();
        $this->postJson('/api/taxi/driver/rides/'.$ride['id'].'/arrive')->assertOk();

        $this->postJson('/api/taxi/driver/rides/'.$ride['id'].'/start')
            ->assertStatus(422);

        $this->postJson('/api/taxi/driver/rides/'.$ride['id'].'/start', ['pin' => '0000'])
            ->assertStatus(422);

        $pin = TaxiRide::query()->findOrFail($ride['id'])->pickup_pin;

        $this->postJson('/api/taxi/driver/rides/'.$ride['id'].'/start', ['pin' => $pin])
            ->assertOk()
            ->assertJsonPath('ride.status', TaxiRide::STATUS_IN_PROGRESS);

        Sanctum::actingAs($rider);
        $this->getJson('/api/taxi/rides/'.$ride['id'].'/receipt')->assertStatus(422);

        Sanctum::actingAs($driverUser);
        $completed = $this->postJson('/api/taxi/driver/rides/'.$ride['id'].'/complete')
            ->assertOk()
            ->assertJsonPath('ride.status', TaxiRide::STATUS_COMPLETED)
            ->json('ride');

        Sanctum::actingAs($rider);
        $this->getJson('/api/taxi/rides/'.$ride['id'].'/receipt')
            ->assertOk()
            ->assertJsonPath('receipt.code', $ride['code'])
            ->assertJsonPath('receipt.totals.total', $completed['fare']['total'])
            ->assertJsonPath('receipt.payment_method', TaxiQuote::PAYMENT_CASH);
    }

    public function test_promotions_discount_quotes_and_release_when_a_ride_is_cancelled(): void
    {
        $rider = User::factory()->create();
        $promotion = $this->makePromotion();

        $quote = $this->requestQuote($rider, ['promotion_code' => 'ride20']);

        $this->assertSame($promotion->code, $quote['promotion']['code']);
        $this->assertGreaterThan(0, $quote['fare']['discount']);
        $this->assertSame(
            $quote['fare']['total'] + $quote['fare']['discount'],
            $quote['fare']['subtotal'],
        );

        $this->postJson('/api/taxi/promotions/validate', [
            'code' => 'RIDE20',
            'vehicle_type_id' => $this->type()->id,
            'subtotal_fare' => 10000,
        ])->assertOk()
            ->assertJsonPath('valid', true)
            ->assertJsonPath('discount', 2000);

        $ride = $this->postJson('/api/taxi/rides', ['quote_id' => $quote['id']])
            ->assertCreated()
            ->assertJsonPath('ride.promotion.code', $promotion->code)
            ->json('ride');

        $this->assertSame($quote['fare']['discount'], $ride['fare']['discount']);
        $this->assertDatabaseHas('taxi_promotion_redemptions', [
            'ride_id' => $ride['id'],
            'status' => TaxiPromotionRedemption::STATUS_APPLIED,
        ]);
        $this->assertSame(1, $promotion->fresh()->used_count);

        $this->postJson('/api/taxi/rides/'.$ride['id'].'/cancel')->assertOk();

        $this->assertSame(
            TaxiPromotionRedemption::STATUS_CANCELLED,
            TaxiPromotionRedemption::query()->where('ride_id', $ride['id'])->value('status'),
        );
        $this->assertSame(0, $promotion->fresh()->used_count);
    }

    public function test_invalid_and_exhausted_promotions_are_rejected(): void
    {
        $rider = User::factory()->create();
        Sanctum::actingAs($rider);

        $this->postJson('/api/taxi/quotes', [
            'vehicle_type_id' => $this->type()->id,
            'payment_method' => TaxiQuote::PAYMENT_CASH,
            'pickup_lat' => self::PICKUP['lat'],
            'pickup_lng' => self::PICKUP['lng'],
            'pickup_address' => self::PICKUP['address'],
            'dropoff_lat' => self::DROPOFF['lat'],
            'dropoff_lng' => self::DROPOFF['lng'],
            'dropoff_address' => self::DROPOFF['address'],
            'promotion_code' => 'NOPE',
        ])->assertStatus(422)->assertJsonValidationErrors('promotion_code');

        $promotion = $this->makePromotion(['per_user_limit' => 1]);
        TaxiPromotionRedemption::query()->create([
            'promotion_id' => $promotion->id,
            'user_id' => $rider->id,
            'code' => $promotion->code,
            'discount_amount' => 1000,
            'status' => TaxiPromotionRedemption::STATUS_APPLIED,
        ]);

        $this->postJson('/api/taxi/promotions/validate', ['code' => 'RIDE20'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('promotion_code');
    }

    public function test_admin_manages_promotions(): void
    {
        $admin = User::factory()->admin()->create();
        Sanctum::actingAs($admin);

        $promotion = $this->postJson('/api/admin/taxi/promotions', [
            'code' => 'ride20',
            'name' => 'Ride 20% off',
            'description' => 'Weekday discount',
            'type' => TaxiPromotion::TYPE_PERCENT,
            'value' => 2000,
            'max_discount' => 5000,
            'per_user_limit' => 2,
        ])->assertCreated()
            ->assertJsonPath('promotion.code', 'RIDE20')
            ->assertJsonPath('promotion.is_active', true)
            ->json('promotion');

        $this->postJson('/api/admin/taxi/promotions', [
            'code' => 'RIDE20',
            'name' => 'Duplicate',
            'type' => TaxiPromotion::TYPE_PERCENT,
            'value' => 1000,
        ])->assertStatus(422)->assertJsonValidationErrors('code');

        $this->postJson('/api/admin/taxi/promotions', [
            'code' => 'TOOBIG',
            'name' => 'Too big',
            'type' => TaxiPromotion::TYPE_PERCENT,
            'value' => 12000,
        ])->assertStatus(422)->assertJsonValidationErrors('value');

        $this->patchJson('/api/admin/taxi/promotions/'.$promotion['id'], [
            'code' => 'RIDE20',
            'name' => 'Ride 20% off',
            'type' => TaxiPromotion::TYPE_PERCENT,
            'value' => 2000,
            'is_active' => false,
        ])->assertOk()
            ->assertJsonPath('promotion.is_active', false);

        $this->postJson('/api/admin/taxi/promotions/'.$promotion['id'].'/toggle')
            ->assertOk()
            ->assertJsonPath('promotion.is_active', true);

        $this->getJson('/api/admin/taxi/promotions')
            ->assertOk()
            ->assertJsonPath('stats.promotions', 1)
            ->assertJsonPath('data.0.code', 'RIDE20');
    }

    public function test_riders_report_issues_and_admins_resolve_them(): void
    {
        config(['atutu.taxi.issues.max_open_per_ride' => 1]);

        $rider = User::factory()->create();
        [$driverUser] = $this->makeDriver();
        $ride = $this->bookRide($rider);

        Sanctum::actingAs($driverUser);
        $offer = $this->getJson('/api/taxi/driver/offers')->json('data.0');
        $this->postJson('/api/taxi/driver/offers/'.$offer['id'].'/accept')->assertOk();

        $stranger = User::factory()->create();
        Sanctum::actingAs($stranger);
        $this->postJson('/api/taxi/rides/'.$ride['id'].'/issues', [
            'type' => TaxiRideIssue::TYPE_FARE,
            'subject' => 'Overcharged',
            'description' => 'The fare looks much higher than the estimate.',
        ])->assertStatus(422);

        Sanctum::actingAs($rider);
        $issue = $this->postJson('/api/taxi/rides/'.$ride['id'].'/issues', [
            'type' => TaxiRideIssue::TYPE_LOST_ITEM,
            'subject' => 'Left my umbrella',
            'description' => 'A black umbrella was left on the back seat.',
        ])->assertCreated()
            ->assertJsonPath('issue.status', TaxiRideIssue::STATUS_OPEN)
            ->json('issue');

        $this->postJson('/api/taxi/rides/'.$ride['id'].'/issues', [
            'type' => TaxiRideIssue::TYPE_FARE,
            'subject' => 'Second issue',
            'description' => 'Trying to open more reports than allowed.',
        ])->assertStatus(422);

        $this->getJson('/api/taxi/issues')
            ->assertOk()
            ->assertJsonPath('data.0.subject', 'Left my umbrella');

        $admin = User::factory()->admin()->create();
        Sanctum::actingAs($admin);

        $this->getJson('/api/admin/taxi/issues')
            ->assertOk()
            ->assertJsonPath('stats.open', 1);

        $this->postJson('/api/admin/taxi/issues/'.$issue['id'].'/resolve', [
            'status' => TaxiRideIssue::STATUS_RESOLVED,
            'resolution' => 'Driver returned the umbrella.',
        ])->assertOk()
            ->assertJsonPath('issue.status', TaxiRideIssue::STATUS_RESOLVED);
    }

    public function test_demand_heatmap_reports_supply_and_requests(): void
    {
        [$driverUser] = $this->makeDriver();
        $rider = User::factory()->create();
        $this->bookRide($rider);

        Sanctum::actingAs($driverUser);

        $demand = $this->getJson('/api/taxi/insights/demand?'.http_build_query([
            'latitude' => self::PICKUP['lat'],
            'longitude' => self::PICKUP['lng'],
            'radius_km' => 8,
            'hours' => 6,
        ]))->assertOk()->json('demand');

        $this->assertSame(6, $demand['window_hours']);
        $this->assertGreaterThanOrEqual(1, $demand['totals']['requests']);
        $this->assertGreaterThanOrEqual(1, $demand['totals']['online_drivers']);
        $this->assertNotEmpty($demand['cells']);

        $cell = $demand['cells'][0];
        foreach (['latitude', 'longitude', 'requests', 'drivers', 'average_fare', 'surge_multiplier', 'score'] as $key) {
            $this->assertArrayHasKey($key, $cell);
        }
    }

    public function test_driver_metrics_include_earnings_series_and_areas(): void
    {
        $rider = User::factory()->create();
        [$driverUser] = $this->makeDriver();
        $ride = $this->bookRide($rider);

        Sanctum::actingAs($driverUser);
        $offer = $this->getJson('/api/taxi/driver/offers')->json('data.0');
        $this->postJson('/api/taxi/driver/offers/'.$offer['id'].'/accept')->assertOk();
        $this->postJson('/api/taxi/driver/rides/'.$ride['id'].'/arrive')->assertOk();
        $this->postJson('/api/taxi/driver/rides/'.$ride['id'].'/start', [
            'pin' => TaxiRide::query()->findOrFail($ride['id'])->pickup_pin,
        ])->assertOk();
        $this->postJson('/api/taxi/driver/rides/'.$ride['id'].'/complete')->assertOk();

        $metrics = $this->getJson('/api/taxi/driver/metrics')
            ->assertOk()
            ->json('metrics');

        $this->assertSame(1, $metrics['rides']['completed']);
        $this->assertSame(1, $metrics['rides']['completion_rate']);
        $this->assertSame(1, $metrics['offers']['received']);
        $this->assertSame(1, $metrics['offers']['acceptance_rate']);
        $this->assertGreaterThan(0, $metrics['earnings']['lifetime']);
        $this->assertCount(7, $metrics['series']);
        $this->assertArrayHasKey('5', $metrics['rating']['distribution']);
        $this->assertSame(self::DROPOFF['address'], $metrics['top_areas'][0]['address']);
    }

    public function test_quote_carries_preferences_and_pickup_notes_into_the_ride(): void
    {
        $rider = User::factory()->create();

        $quote = $this->requestQuote($rider, [
            'preferences' => ['quiet_ride', 'pets', 'not_a_preference'],
            'pickup_note' => '  Blue gate, call when you arrive  ',
        ]);

        $this->assertSame(['quiet_ride', 'pets'], $quote['preferences']);
        $this->assertSame('Blue gate, call when you arrive', $quote['pickup_note']);

        $ride = $this->postJson('/api/taxi/rides', ['quote_id' => $quote['id']])
            ->assertCreated()
            ->json('ride');

        $this->assertSame(['quiet_ride', 'pets'], $ride['preferences']);
        $this->assertSame('Blue gate, call when you arrive', $ride['pickup_note']);
    }
}
