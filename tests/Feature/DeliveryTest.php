<?php

namespace Tests\Feature;

use App\Modules\Delivery\Models\CourierPartner;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DeliveryTest extends TestCase
{
    use RefreshDatabase;

    private CourierPartner $partner;

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'courier_partner_id' => $this->partner->id,
            'service' => 'standard',
            'size' => 'small',
            'weight_kg' => 2,
            'pickup_name' => 'Aung Aung',
            'pickup_phone' => '+959100000001',
            'pickup_address' => 'Sule Pagoda, Yangon',
            'dropoff_name' => 'Su Su',
            'dropoff_phone' => '+959100000002',
            'dropoff_address' => 'Inya Lake, Yangon',
            'parcel_type' => 'parcel',
            'declared_value' => 0,
            'payment_method' => 'cash',
        ], $overrides);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $owner = User::factory()->create();
        $vendor = Vendor::query()->create([
            'user_id' => $owner->id,
            'name' => 'Atutu Courier',
            'slug' => 'atutu-courier-'.uniqid(),
            'status' => Vendor::STATUS_ACTIVE,
        ]);

        $this->partner = CourierPartner::query()->create([
            'user_id' => $owner->id,
            'vendor_id' => $vendor->id,
            'name' => 'Atutu Courier',
            'phone' => '+959100000009',
            'status' => CourierPartner::STATUS_ACTIVE,
        ]);

        Sanctum::actingAs(User::factory()->create());
    }

    public function test_meta_exposes_couriers_services_and_empty_stats(): void
    {
        $response = $this->getJson('/api/delivery/meta')->assertOk();

        $this->assertCount(1, $response->json('couriers'));
        $this->assertSame($this->partner->id, $response->json('couriers.0.id'));
        $this->assertFalse($response->json('courier_partner.eligible'));
        $this->assertFalse($response->json('courier_partner.has_profile'));
        $this->assertCount(3, $response->json('services'));
        $this->assertCount(3, $response->json('sizes'));
        $this->assertSame(0, $response->json('stats.total'));
        $this->assertSame([], $response->json('active'));
    }

    public function test_it_quotes_a_delivery(): void
    {
        $response = $this->getJson("/api/delivery/quote?courier_partner_id={$this->partner->id}&service=standard&size=small&weight_kg=2")
            ->assertOk();

        $this->assertGreaterThan(0, $response->json('quote.fee'));
        $this->assertNotEmpty($response->json('quote.breakdown'));
        $this->assertSame('partner-'.$this->partner->id, $response->json('quote.courier'));
    }

    public function test_quotes_are_clamped_to_the_configured_service_range(): void
    {
        config([
            'delivery.services.standard.min_fee' => 5000,
            'delivery.services.standard.max_fee' => 5000,
        ]);

        $quote = $this->getJson("/api/delivery/quote?courier_partner_id={$this->partner->id}&service=standard&size=small&weight_kg=2")
            ->assertOk();

        $this->assertSame(5000, $quote->json('quote.fee'));
    }

    public function test_service_ranges_default_to_five_and_ten_thousand_for_standard(): void
    {
        $services = collect(config('delivery.services'));

        $this->assertSame(5000, $services['standard']['min_fee']);
        $this->assertSame(10000, $services['standard']['max_fee']);
        $this->assertSame(0, $services['express']['min_fee']);
        $this->assertSame(0, $services['express']['max_fee']);
    }

    public function test_missing_pickup_coordinates_default_to_the_viewers_location(): void
    {
        Sanctum::actingAs(User::factory()->create([
            'location_lat' => 16.7746,
            'location_lng' => 96.1594,
        ]));

        $created = $this->postJson('/api/delivery/deliveries', $this->payload([
            'dropoff_lat' => 16.8409,
            'dropoff_lng' => 96.1735,
        ]))->assertCreated();

        $this->assertEqualsWithDelta(16.7746, (float) $created->json('delivery.pickup.latitude'), 1e-4);
        $this->assertEqualsWithDelta(96.1594, (float) $created->json('delivery.pickup.longitude'), 1e-4);
        $this->assertGreaterThan(8.0, (float) $created->json('delivery.distance_km'));
    }

    public function test_without_any_location_the_default_distance_is_kept(): void
    {
        $quote = $this->getJson("/api/delivery/quote?courier_partner_id={$this->partner->id}&service=standard&size=small&weight_kg=2&dropoff_lat=16.8409&dropoff_lng=96.1735")
            ->assertOk();

        $this->assertSame(
            (float) config('delivery.default_distance_km', 8),
            (float) $quote->json('quote.distance_km'),
        );
    }

    public function test_it_validates_the_booking_payload(): void
    {
        $this->postJson('/api/delivery/deliveries', $this->payload(['weight_kg' => 0]))
            ->assertStatus(422);

        $this->postJson('/api/delivery/deliveries', $this->payload(['dropoff_address' => '']))
            ->assertStatus(422);
    }

    public function test_it_books_tracks_and_cancels_a_delivery(): void
    {
        $created = $this->postJson('/api/delivery/deliveries', $this->payload())->assertCreated();

        $id = $created->json('delivery.id');
        $code = $created->json('delivery.code');

        $this->assertStringStartsWith('ATD-', $code);
        $this->assertSame('confirmed', $created->json('delivery.status'));
        $this->assertSame($this->partner->id, $created->json('delivery.courier_partner_id'));
        $this->assertSame('Atutu Courier', $created->json('delivery.courier_name'));
        $this->assertCount(1, $created->json('delivery.events'));

        $this->getJson('/api/delivery/deliveries')
            ->assertOk()
            ->assertJsonPath('data.0.id', $id);

        $this->getJson("/api/delivery/deliveries/{$id}")
            ->assertOk()
            ->assertJsonPath('delivery.code', $code);

        $this->getJson('/api/delivery/track?code='.strtolower($code))
            ->assertOk()
            ->assertJsonPath('delivery.id', $id);

        $this->postJson("/api/delivery/deliveries/{$id}/cancel")
            ->assertOk()
            ->assertJsonPath('delivery.status', 'cancelled')
            ->assertJsonPath('delivery.can_cancel', false);

        $this->postJson("/api/delivery/deliveries/{$id}/cancel")->assertStatus(422);
    }

    public function test_another_user_cannot_view_or_cancel_the_delivery(): void
    {
        $id = $this->postJson('/api/delivery/deliveries', $this->payload())
            ->assertCreated()
            ->json('delivery.id');

        Sanctum::actingAs(User::factory()->create());

        $this->getJson("/api/delivery/deliveries/{$id}")->assertNotFound();
        $this->postJson("/api/delivery/deliveries/{$id}/cancel")->assertNotFound();
    }

    public function test_inactive_partners_are_hidden_and_cannot_be_quoted(): void
    {
        $this->partner->forceFill(['status' => CourierPartner::STATUS_SUSPENDED])->save();

        $this->getJson('/api/delivery/meta')->assertOk()->assertJsonCount(0, 'couriers');

        $this->getJson("/api/delivery/quote?courier_partner_id={$this->partner->id}&service=standard&size=small&weight_kg=2")
            ->assertStatus(422);

        $this->postJson('/api/delivery/deliveries', $this->payload())->assertStatus(422);
    }

    public function test_a_partner_with_an_inactive_business_profile_is_hidden(): void
    {
        $this->partner->vendor->forceFill(['status' => Vendor::STATUS_SUSPENDED])->save();

        $this->getJson('/api/delivery/meta')->assertOk()->assertJsonCount(0, 'couriers');

        $this->getJson("/api/delivery/quote?courier_partner_id={$this->partner->id}&service=standard&size=small&weight_kg=2")
            ->assertStatus(422);
    }

    public function test_unknown_tracking_code_returns_404(): void
    {
        $this->getJson('/api/delivery/track?code=ATD-NOPE')->assertNotFound();
    }
}
