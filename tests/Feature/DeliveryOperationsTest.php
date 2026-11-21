<?php

namespace Tests\Feature;

use App\Modules\Delivery\Models\CourierPartner;
use App\Modules\Delivery\Models\Delivery;
use App\Modules\Delivery\Models\WarehouseSlot;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DeliveryOperationsTest extends TestCase
{
    use RefreshDatabase;

    private User $shipper;

    private User $partnerOwner;

    private CourierPartner $partner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->shipper = User::factory()->create();
        $this->partnerOwner = User::factory()->create([
            'name' => 'Partner Owner',
            'phone' => '+959100000070',
        ]);

        $vendor = Vendor::query()->create([
            'user_id' => $this->partnerOwner->id,
            'name' => 'Operations Couriers',
            'slug' => 'operations-couriers-'.uniqid(),
            'status' => Vendor::STATUS_ACTIVE,
        ]);

        $this->partner = CourierPartner::query()->create([
            'user_id' => $this->partnerOwner->id,
            'vendor_id' => $vendor->id,
            'name' => 'Operations Couriers',
            'phone' => '+959100000070',
            'status' => CourierPartner::STATUS_ACTIVE,
        ]);
    }

    public function test_booking_with_stops_and_a_pickup_slot_reserves_capacity(): void
    {
        Sanctum::actingAs($this->shipper);

        $slots = $this->getJson('/api/delivery/slots?courier_partner_id='.$this->partner->id.'&days=2')
            ->assertOk()
            ->json('slots');

        $this->assertNotEmpty($slots);

        $slot = collect($slots)->firstWhere('full', false);
        $this->assertNotNull($slot);

        $response = $this->postJson('/api/delivery/deliveries', [
            ...$this->bookingPayload(),
            'payment_method' => 'cod',
            'warehouse_slot_id' => $slot['id'],
            'stops' => [
                ['name' => 'Daw Hla', 'address' => 'Bogyoke Market, Yangon', 'latitude' => 16.7795, 'longitude' => 96.1599],
                ['name' => 'Ko Min', 'address' => 'Kandawgyi Park, Yangon'],
            ],
        ])->assertCreated()
            ->assertJsonCount(2, 'delivery.stops')
            ->assertJsonPath('delivery.stops.0.position', 1)
            ->assertJsonPath('delivery.stops.0.status', 'pending')
            ->assertJsonPath('delivery.warehouse_slot.id', $slot['id'])
            ->assertJsonPath('delivery.payment_method', 'cod');

        $this->assertSame($response->json('delivery.stops.0.id'), $response->json('delivery.next_stop.id'));

        $delivery = Delivery::query()->findOrFail($response->json('delivery.id'));

        $this->assertSame((int) $delivery->fee, (int) $response->json('delivery.cod.amount'));
        $this->assertSame($slot['id'], $delivery->warehouse_slot_id);
        $this->assertSame(1, WarehouseSlot::query()->findOrFail($slot['id'])->booked);

        $this->postJson("/api/delivery/deliveries/{$delivery->id}/cancel")->assertOk();

        $this->assertSame(0, WarehouseSlot::query()->findOrFail($slot['id'])->booked);
    }

    public function test_stops_must_be_completed_in_order_and_block_delivery(): void
    {
        Sanctum::actingAs($this->shipper);

        $delivery = $this->book(['stops' => [
            ['name' => 'First', 'address' => 'Stop one, Yangon'],
            ['name' => 'Second', 'address' => 'Stop two, Yangon'],
        ]]);

        Sanctum::actingAs($this->partnerOwner);
        $this->postJson($this->partnerPath($delivery, 'accept'))->assertOk();
        $this->postJson($this->partnerPath($delivery, 'pickup'))->assertOk();

        $this->postJson($this->partnerPath($delivery, 'deliver'), [
            'recipient_name' => 'Su Su',
        ])->assertUnprocessable()
            ->assertJsonPath('message', 'Complete every stop on the route before marking the parcel delivered.');

        $stops = $delivery->fresh()->stops;

        $this->postJson($this->stopPath($delivery, $stops[0]), ['action' => 'depart'])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Mark the stop as reached before leaving it.');

        $this->postJson($this->stopPath($delivery, $stops[1]), ['action' => 'arrive'])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Complete the stops in route order.');

        $this->postJson($this->stopPath($delivery, $stops[0]), ['action' => 'arrive'])
            ->assertOk()
            ->assertJsonPath('delivery.next_stop.id', $stops[0]->id);

        $this->assertDatabaseHas('delivery_events', [
            'delivery_id' => $delivery->id,
            'status' => Delivery::EVENT_STOP_ARRIVED,
            'label' => 'Stop 1 reached',
        ]);

        $this->postJson($this->stopPath($delivery, $stops[0]), ['action' => 'depart'])
            ->assertOk()
            ->assertJsonPath('delivery.next_stop.id', $stops[1]->id);
        $this->postJson($this->stopPath($delivery, $stops[1]), ['action' => 'arrive'])->assertOk();
        $this->postJson($this->stopPath($delivery, $stops[1]), ['action' => 'depart'])->assertOk();

        $this->postJson($this->partnerPath($delivery, 'deliver'), [
            'recipient_name' => 'Su Su',
        ])->assertOk()
            ->assertJsonPath('delivery.status', Delivery::STATUS_DELIVERED)
            ->assertJsonPath('delivery.receipt.status', Delivery::RECEIPT_PENDING)
            ->assertJsonPath('delivery.receipt.can_confirm', true);
    }

    public function test_goods_receipt_confirms_once_and_disputes_need_a_note(): void
    {
        $delivery = $this->deliveredDelivery();

        Sanctum::actingAs($this->shipper);

        $this->postJson("/api/delivery/deliveries/{$delivery->id}/receipt", [
            'condition' => 'good',
        ])->assertOk()
            ->assertJsonPath('delivery.receipt.status', Delivery::RECEIPT_CONFIRMED)
            ->assertJsonPath('delivery.receipt.condition', 'good')
            ->assertJsonPath('delivery.receipt.received_by', 'Su Su')
            ->assertJsonPath('delivery.receipt.can_confirm', false);

        $this->postJson("/api/delivery/deliveries/{$delivery->id}/receipt", [
            'condition' => 'good',
        ])->assertUnprocessable();

        $second = $this->deliveredDelivery();

        Sanctum::actingAs($this->shipper);

        $this->postJson("/api/delivery/deliveries/{$second->id}/receipt", [
            'condition' => 'partial',
        ])->assertUnprocessable()
            ->assertJsonPath('message', 'Describe the damage or missing goods.');

        $this->postJson("/api/delivery/deliveries/{$second->id}/receipt", [
            'condition' => 'partial',
            'received_by' => 'Daw Mya',
            'note' => 'Two boxes short on arrival.',
        ])->assertOk()
            ->assertJsonPath('delivery.receipt.status', Delivery::RECEIPT_DISPUTED)
            ->assertJsonPath('delivery.receipt.note', 'Two boxes short on arrival.');

        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $this->partnerOwner->id,
            'type' => 'delivery.receipt_disputed',
        ]);
    }

    public function test_cod_is_collected_when_the_parcel_is_delivered(): void
    {
        $delivery = $this->deliveredDelivery(['payment_method' => 'cod']);

        $this->assertNotNull($delivery->cod_collected_at);
        $this->assertSame((int) $delivery->fee, (int) $delivery->cod_amount);

        $this->assertDatabaseHas('delivery_events', [
            'delivery_id' => $delivery->id,
            'status' => Delivery::STATUS_DELIVERED,
        ]);
    }

    public function test_driver_offline_sync_dedupes_replayed_actions_and_pings(): void
    {
        Sanctum::actingAs($this->shipper);
        $delivery = $this->book();

        Sanctum::actingAs($this->partnerOwner);

        $action = [
            'client_id' => 'cmd-accept-1',
            'delivery_id' => $delivery->id,
            'action' => 'accept',
            'payload' => ['driver_name' => 'Ko Driver', 'driver_phone' => '+959100000071'],
        ];

        $this->postJson('/api/delivery/partner/sync', ['actions' => [$action]])
            ->assertOk()
            ->assertJsonPath('results.0.ok', true)
            ->assertJsonPath('results.0.delivery.status', Delivery::STATUS_ASSIGNED);

        $this->postJson('/api/delivery/partner/sync', ['actions' => [$action]])->assertOk();

        $this->assertSame(
            1,
            $delivery->events()->where('client_id', 'cmd-accept-1')->count(),
        );

        $picks = [
            [
                'client_id' => 'cmd-pickup-1',
                'delivery_id' => $delivery->id,
                'action' => 'pickup',
                'payload' => [],
            ],
            [
                'client_id' => 'cmd-pickup-missing',
                'delivery_id' => 999999,
                'action' => 'pickup',
                'payload' => [],
            ],
        ];

        $this->postJson('/api/delivery/partner/sync', [
            'actions' => $picks,
            'pings' => [[
                'client_id' => 'ping-1',
                'delivery_id' => $delivery->id,
                'latitude' => 16.81,
                'longitude' => 96.15,
            ], [
                'client_id' => 'ping-1',
                'delivery_id' => $delivery->id,
                'latitude' => 16.81,
                'longitude' => 96.15,
            ]],
        ])->assertOk()
            ->assertJsonPath('results.0.ok', true)
            ->assertJsonPath('results.0.delivery.status', Delivery::STATUS_PICKED_UP)
            ->assertJsonPath('results.1.ok', false)
            ->assertJsonPath('results.1.kind', 'action');

        $this->assertSame(1, $delivery->trackPoints()->where('client_id', 'ping-1')->count());
    }

    public function test_geofence_alerts_once_when_the_driver_reaches_the_dropoff(): void
    {
        config(['delivery.geofence.radius_m' => 150]);

        Sanctum::actingAs($this->shipper);
        $delivery = $this->book();

        Sanctum::actingAs($this->partnerOwner);
        $this->postJson($this->partnerPath($delivery, 'accept'))->assertOk();
        $this->postJson($this->partnerPath($delivery, 'pickup'))->assertOk();

        $this->postJson($this->partnerPath($delivery, 'location'), [
            'latitude' => 16.8409,
            'longitude' => 96.1735,
        ])->assertOk();

        $this->assertDatabaseHas('delivery_events', [
            'delivery_id' => $delivery->id,
            'status' => Delivery::EVENT_GEOFENCE,
            'label' => 'Near dropoff',
        ]);

        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $this->shipper->id,
            'type' => 'delivery.geofence',
        ]);

        $this->postJson($this->partnerPath($delivery, 'location'), [
            'latitude' => 16.84091,
            'longitude' => 96.17351,
        ])->assertOk();

        $this->assertSame(
            1,
            $delivery->events()
                ->where('status', Delivery::EVENT_GEOFENCE)
                ->where('label', 'Near dropoff')
                ->count(),
        );
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function book(array $overrides = []): Delivery
    {
        $response = $this->postJson('/api/delivery/deliveries', [
            ...$this->bookingPayload(),
            ...$overrides,
        ])->assertCreated();

        return Delivery::query()->findOrFail($response->json('delivery.id'));
    }

    /**
     * @return array<string, mixed>
     */
    private function bookingPayload(): array
    {
        return [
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
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function deliveredDelivery(array $overrides = []): Delivery
    {
        Sanctum::actingAs($this->shipper);
        $delivery = $this->book($overrides);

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

    private function stopPath(Delivery $delivery, object $stop): string
    {
        return "/api/delivery/partner/deliveries/{$delivery->id}/stops/{$stop->id}";
    }
}
