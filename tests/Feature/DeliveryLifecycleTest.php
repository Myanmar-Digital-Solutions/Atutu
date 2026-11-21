<?php

namespace Tests\Feature;

use App\Modules\Delivery\Models\CourierPartner;
use App\Modules\Delivery\Models\Delivery;
use App\Modules\Memberships\Models\LoyaltyAccount;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DeliveryLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private User $shipper;

    private User $partnerOwner;

    private CourierPartner $partner;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake((string) config('delivery.pod.disk', 'local'));

        $this->shipper = User::factory()->create();
        $this->partnerOwner = User::factory()->create([
            'name' => 'Partner Owner',
            'phone' => '+959100000070',
        ]);

        $vendor = Vendor::query()->create([
            'user_id' => $this->partnerOwner->id,
            'name' => 'Lifecycle Couriers',
            'slug' => 'lifecycle-couriers-'.uniqid(),
            'status' => Vendor::STATUS_ACTIVE,
        ]);

        $this->partner = CourierPartner::query()->create([
            'user_id' => $this->partnerOwner->id,
            'vendor_id' => $vendor->id,
            'name' => 'Lifecycle Couriers',
            'phone' => '+959100000070',
            'status' => CourierPartner::STATUS_ACTIVE,
        ]);
    }

    public function test_partner_accepts_moves_and_completes_a_delivery_with_proof(): void
    {
        Sanctum::actingAs($this->shipper);
        $delivery = $this->book();

        Sanctum::actingAs($this->partnerOwner);

        $this->getJson('/api/delivery/partner')
            ->assertOk()
            ->assertJsonPath('has_profile', true)
            ->assertJsonPath('partner.status', CourierPartner::STATUS_ACTIVE)
            ->assertJsonCount(1, 'queue')
            ->assertJsonPath('queue.0.id', $delivery->id);

        $this->postJson($this->partnerPath($delivery, 'accept'), [
            'driver_name' => 'Ko Driver',
            'driver_phone' => '+959100000071',
        ])->assertOk()
            ->assertJsonPath('delivery.status', Delivery::STATUS_ASSIGNED)
            ->assertJsonPath('delivery.driver.name', 'Ko Driver')
            ->assertJsonPath('delivery.next_actions.0', 'pickup');

        $this->postJson($this->partnerPath($delivery, 'pickup'))
            ->assertOk()
            ->assertJsonPath('delivery.status', Delivery::STATUS_PICKED_UP);

        $this->postJson($this->partnerPath($delivery, 'transit'))
            ->assertOk()
            ->assertJsonPath('delivery.status', Delivery::STATUS_IN_TRANSIT);

        $this->postJson($this->partnerPath($delivery, 'arrive'))
            ->assertOk()
            ->assertJsonPath('delivery.status', Delivery::STATUS_OUT_FOR_DELIVERY);

        $response = $this->post($this->partnerPath($delivery, 'deliver'), [
            'recipient_name' => 'Su Su',
            'notes' => 'Handed over at the lobby.',
            'latitude' => 16.8408,
            'longitude' => 96.1733,
            'photos' => [
                UploadedFile::fake()->image('door.jpg'),
                UploadedFile::fake()->image('parcel.jpg'),
            ],
            'signature' => UploadedFile::fake()->image('signature.png'),
        ], ['Accept' => 'application/json']);

        $response->assertOk()
            ->assertJsonPath('delivery.status', Delivery::STATUS_DELIVERED)
            ->assertJsonPath('delivery.proof.recipient_name', 'Su Su')
            ->assertJsonPath('delivery.can_rate', true)
            ->assertJsonCount(3, 'delivery.proof.photos');

        $this->assertSame(
            ['photo', 'photo', 'signature'],
            array_column($response->json('delivery.proof.photos'), 'kind'),
        );

        $url = $response->json('delivery.proof.photos.0.url');
        $this->assertIsString($url);
        $this->assertStringContainsString('delivery-proofs', $url);

        $proofId = $response->json('delivery.proof.photos.0.id');

        $this->get("/delivery/proofs/{$proofId}")->assertForbidden();

        $this->get(URL::temporarySignedRoute('delivery.proofs.show', now()->addMinutes(5), ['proof' => $proofId]))
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        $this->assertDatabaseHas('delivery_events', [
            'delivery_id' => $delivery->id,
            'status' => Delivery::STATUS_DELIVERED,
        ]);

        $loyalty = LoyaltyAccount::query()->where('user_id', $this->shipper->id)->firstOrFail();
        $this->assertSame(intdiv((int) $delivery->fresh()->fee, 1000), (int) $loyalty->points_balance);
        $this->assertSame((int) $delivery->fresh()->fee, (int) $loyalty->lifetime_spend);
    }

    public function test_pod_gallery_accepts_eight_proofs_and_rejects_extra_files(): void
    {
        Sanctum::actingAs($this->shipper);
        $delivery = $this->book();

        Sanctum::actingAs($this->partnerOwner);
        $this->postJson($this->partnerPath($delivery, 'accept'))->assertOk();
        $this->postJson($this->partnerPath($delivery, 'pickup'))->assertOk();
        $this->postJson($this->partnerPath($delivery, 'transit'))->assertOk();

        $photos = [];
        for ($i = 1; $i <= 8; $i++) {
            $photos[] = UploadedFile::fake()->image("proof-{$i}.jpg");
        }

        $this->post($this->partnerPath($delivery, 'deliver'), [
            'recipient_name' => 'Su Su',
            'photos' => $photos,
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonCount(8, 'delivery.proof.photos');

        $this->assertSame(
            array_fill(0, 8, 'photo'),
            array_column($delivery->fresh()->proofs()->get()->toArray(), 'kind'),
        );

        Sanctum::actingAs($this->shipper);
        $second = $this->book();

        Sanctum::actingAs($this->partnerOwner);
        $this->postJson($this->partnerPath($second, 'accept'))->assertOk();
        $this->postJson($this->partnerPath($second, 'pickup'))->assertOk();
        $this->postJson($this->partnerPath($second, 'transit'))->assertOk();
        $this->postJson($this->partnerPath($second, 'arrive'))->assertOk();

        $nine = [];
        for ($i = 1; $i <= 9; $i++) {
            $nine[] = UploadedFile::fake()->image("extra-{$i}.jpg");
        }

        $this->post($this->partnerPath($second, 'deliver'), [
            'recipient_name' => 'Su Su',
            'photos' => $nine,
        ], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('photos');

        $this->post($this->partnerPath($second, 'deliver'), [
            'recipient_name' => 'Su Su',
            'photos' => array_slice($nine, 0, 8),
            'signature' => UploadedFile::fake()->image('signature.png'),
        ], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'A delivery can keep at most 8 proof photos.');

        $second->refresh();
        $this->assertSame(Delivery::STATUS_OUT_FOR_DELIVERY, $second->status);
        $this->assertSame(0, $second->proofs()->count());
        $this->assertSame(
            [],
            Storage::disk((string) config('delivery.pod.disk', 'local'))->allFiles('delivery-proofs/'.$second->id),
        );
    }

    public function test_only_the_booked_partner_can_drive_a_delivery(): void
    {
        Sanctum::actingAs($this->shipper);
        $delivery = $this->book();

        $this->postJson($this->partnerPath($delivery, 'accept'))->assertForbidden();

        Sanctum::actingAs(User::factory()->create());
        $this->getJson('/api/delivery/partner/jobs')->assertNotFound();

        $otherOwner = User::factory()->create();
        $otherVendor = Vendor::query()->create([
            'user_id' => $otherOwner->id,
            'name' => 'Other Couriers',
            'slug' => 'other-couriers-'.uniqid(),
            'status' => Vendor::STATUS_ACTIVE,
        ]);
        CourierPartner::query()->create([
            'user_id' => $otherOwner->id,
            'vendor_id' => $otherVendor->id,
            'name' => 'Other Couriers',
            'phone' => '+959100000075',
            'status' => CourierPartner::STATUS_ACTIVE,
        ]);

        Sanctum::actingAs($otherOwner);
        $this->postJson($this->partnerPath($delivery, 'accept'))->assertNotFound();
    }

    public function test_driver_location_pings_are_shared_with_the_shipper(): void
    {
        Sanctum::actingAs($this->shipper);
        $delivery = $this->book();

        Sanctum::actingAs($this->partnerOwner);

        $this->postJson($this->partnerPath($delivery, 'location'), [
            'latitude' => 16.81,
            'longitude' => 96.15,
        ])->assertUnprocessable();

        $this->postJson($this->partnerPath($delivery, 'accept'))->assertOk();
        $this->postJson($this->partnerPath($delivery, 'pickup'))->assertOk();

        $this->postJson($this->partnerPath($delivery, 'location'), [
            'latitude' => 16.8109,
            'longitude' => 96.1501,
            'speed_kph' => 28,
        ])->assertOk()->assertJsonPath('point.latitude', 16.8109);

        $this->postJson($this->partnerPath($delivery, 'location'), [
            'latitude' => 16.8201,
            'longitude' => 96.1552,
            'speed_kph' => 32,
        ])->assertOk();

        Sanctum::actingAs($this->shipper);

        $this->getJson("/api/delivery/deliveries/{$delivery->id}/tracking")
            ->assertOk()
            ->assertJsonPath('delivery.location.latitude', 16.8201)
            ->assertJsonPath('delivery.location.stale', false)
            ->assertJsonCount(2, 'points');
    }

    public function test_a_delivered_parcel_can_only_be_rated_once(): void
    {
        $delivery = $this->deliveredDelivery();

        Sanctum::actingAs($this->shipper);

        $this->postJson("/api/delivery/deliveries/{$delivery->id}/rate", [
            'rating' => 4,
            'note' => 'Driver called ahead.',
        ])->assertOk()
            ->assertJsonPath('delivery.rating.score', 4)
            ->assertJsonPath('delivery.can_rate', false);

        $this->postJson("/api/delivery/deliveries/{$delivery->id}/rate", [
            'rating' => 5,
        ])->assertUnprocessable();

        $this->assertDatabaseHas('deliveries', [
            'id' => $delivery->id,
            'rating' => 4,
        ]);
    }

    public function test_the_sender_can_reschedule_before_pickup(): void
    {
        Sanctum::actingAs($this->shipper);
        $delivery = $this->book();

        $when = now()->addHours(3)->toIso8601String();

        $this->postJson("/api/delivery/deliveries/{$delivery->id}/reschedule", [
            'estimated_delivery_at' => $when,
            'note' => 'Recipient is out until noon.',
        ])->assertOk()
            ->assertJsonPath('delivery.estimated_delivery_at', $when);

        $this->assertDatabaseHas('delivery_events', [
            'delivery_id' => $delivery->id,
            'label' => 'Delivery rescheduled',
        ]);

        $this->postJson("/api/delivery/deliveries/{$delivery->id}/reschedule", [
            'estimated_delivery_at' => now()->subHour()->toIso8601String(),
        ])->assertUnprocessable();
    }

    public function test_partner_can_delay_then_fail_a_delivery(): void
    {
        Sanctum::actingAs($this->shipper);
        $delivery = $this->book();

        Sanctum::actingAs($this->partnerOwner);
        $this->postJson($this->partnerPath($delivery, 'accept'))->assertOk();
        $this->postJson($this->partnerPath($delivery, 'pickup'))->assertOk();

        $this->postJson($this->partnerPath($delivery, 'delay'), [
            'minutes' => 45,
            'note' => 'Heavy traffic on the bridge.',
        ])->assertOk()
            ->assertJsonPath('delivery.status', Delivery::STATUS_PICKED_UP);

        $this->assertNotNull($delivery->fresh()->delayed_at);
        $this->assertDatabaseHas('delivery_events', [
            'delivery_id' => $delivery->id,
            'status' => Delivery::EVENT_DELAYED,
        ]);

        $this->postJson($this->partnerPath($delivery, 'fail'), [
            'reason' => 'Recipient refused the parcel.',
        ])->assertOk()
            ->assertJsonPath('delivery.status', Delivery::STATUS_FAILED)
            ->assertJsonPath('delivery.failure_reason', 'Recipient refused the parcel.');
    }

    public function test_partner_dashboard_stats_and_job_scopes(): void
    {
        Sanctum::actingAs($this->shipper);
        $delivery = $this->book();

        Sanctum::actingAs($this->partnerOwner);
        $this->postJson($this->partnerPath($delivery, 'accept'))->assertOk();

        $this->getJson('/api/delivery/partner')
            ->assertOk()
            ->assertJsonPath('stats.queue', 0)
            ->assertJsonPath('stats.active', 1)
            ->assertJsonCount(1, 'active');

        $this->getJson('/api/delivery/partner/jobs?scope=active')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $delivery->id);

        $this->getJson('/api/delivery/partner/jobs?scope=queue')
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    private function book(): Delivery
    {
        $response = $this->postJson('/api/delivery/deliveries', [
            'courier_partner_id' => $this->partner->id,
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

    private function deliveredDelivery(): Delivery
    {
        Sanctum::actingAs($this->shipper);
        $delivery = $this->book();

        Sanctum::actingAs($this->partnerOwner);
        $this->postJson($this->partnerPath($delivery, 'accept'))->assertOk();
        $this->postJson($this->partnerPath($delivery, 'pickup'))->assertOk();
        $this->postJson($this->partnerPath($delivery, 'transit'))->assertOk();
        $this->postJson($this->partnerPath($delivery, 'deliver'), [
            'recipient_name' => 'Su Su',
        ])->assertOk();

        return $delivery->fresh();
    }

    private function partnerPath(Delivery $delivery, string $action): string
    {
        return "/api/delivery/partner/deliveries/{$delivery->id}/{$action}";
    }
}
