<?php

namespace Tests\Feature;

use App\Modules\Integrations\Push\Contracts\PushSender;
use App\Modules\Integrations\Push\Models\DeviceToken;
use App\Modules\Integrations\Webhooks\Models\WebhookDelivery;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Shop\Models\Product;
use App\Modules\Taxi\Models\TaxiDriver;
use App\Modules\Taxi\Models\TaxiQuote;
use App\Modules\Taxi\Models\TaxiVehicleType;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use App\Modules\Wallet\Services\WalletTransferService;
use Database\Seeders\TaxiSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class IntegrationEventsTest extends TestCase
{
    use RefreshDatabase;

    private const PICKUP = ['lat' => 16.8409, 'lng' => 96.1735, 'address' => 'Sule Pagoda, Yangon'];

    private const DROPOFF = ['lat' => 16.8667, 'lng' => 96.1950, 'address' => 'Shwedagon Pagoda, Yangon'];

    private function fakeWebhook(array $events = ['*']): void
    {
        config([
            'services.webhooks.endpoints' => [[
                'url' => 'https://hooks.example.test/atutu',
                'secret' => 'top-secret',
                'events' => $events,
            ]],
        ]);

        Http::fake([
            'hooks.example.test/*' => Http::response(['ok' => true], 200),
        ]);
    }

    /**
     * @return object{sent: array<int, array<string, mixed>>}
     */
    private function fakePush(): object
    {
        $fake = new class implements PushSender
        {
            /** @var list<array{tokens: list<string>, title: string, body: string, data: array<string, string|int>}> */
            public array $sent = [];

            public function send(array $tokens, string $title, string $body, array $data = [], array $options = []): void
            {
                $this->sent[] = compact('tokens', 'title', 'body', 'data');
            }
        };

        $this->app->instance(PushSender::class, $fake);

        return $fake;
    }

    private function pushableDevice(User $user, string $token = 'fcm-token-1'): DeviceToken
    {
        return DeviceToken::query()->create([
            'user_id' => $user->id,
            'token' => $token,
            'platform' => 'android',
        ]);
    }

    public function test_business_notifications_send_signed_webhooks_and_push(): void
    {
        $this->fakeWebhook();
        $push = $this->fakePush();

        $user = User::factory()->create();
        $this->pushableDevice($user);

        app(NotificationService::class)->notify(
            $user,
            'order.paid',
            'Order AT-100 confirmed',
            'We received your payment.',
            ['order_id' => 55],
        );

        $this->assertDatabaseHas('webhook_deliveries', [
            'event' => 'order.paid',
            'status' => 'delivered',
        ], 'business');

        Http::assertSent(function ($request): bool {
            return $request->url() === 'https://hooks.example.test/atutu'
                && $request->hasHeader('X-Atutu-Event', 'order.paid')
                && str_contains($request->body(), '"order_id":55');
        });

        $this->assertCount(1, $push->sent);
        $this->assertSame(['fcm-token-1'], $push->sent[0]['tokens']);
        $this->assertSame('order', $push->sent[0]['data']['screen']);
        $this->assertSame(55, $push->sent[0]['data']['order_id']);
    }

    public function test_chat_and_call_notifications_are_not_duplicated(): void
    {
        $this->fakeWebhook();
        $push = $this->fakePush();

        $user = User::factory()->create();
        $this->pushableDevice($user);

        $notifications = app(NotificationService::class);
        $notifications->notify($user, 'message', 'New message', 'Hi', ['conversation_id' => 1]);
        $notifications->notify($user, 'call', 'Incoming call', 'Audio call', ['call_id' => 2]);

        $this->assertSame(0, WebhookDelivery::query()->count());
        $this->assertCount(0, $push->sent);
        Http::assertNothingSent();
    }

    public function test_push_respects_the_push_notifications_preference(): void
    {
        $this->fakeWebhook();
        $push = $this->fakePush();

        $user = User::factory()->create(['push_notifications' => false]);
        $this->pushableDevice($user);

        app(NotificationService::class)->notify($user, 'order.paid', 'Paid', 'Thanks', ['order_id' => 9]);

        $this->assertCount(0, $push->sent);
        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $user->id,
            'type' => 'order.paid',
        ]);
    }

    public function test_wallet_top_up_emits_a_wallet_integration_event(): void
    {
        $this->fakeWebhook();

        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $method = $this->postJson('/api/payment-methods', [
            'type' => 'card',
            'card_number' => '4242424242424242',
            'exp_month' => 12,
            'exp_year' => now()->year + 2,
            'cvv' => '123',
        ])->assertCreated()->json('id');

        $this->postJson('/api/wallet/topups', [
            'amount' => 5000,
            'payment_method_id' => $method,
        ])->assertCreated();

        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $user->id,
            'type' => 'wallet.topup',
        ]);

        $this->assertDatabaseHas('webhook_deliveries', [
            'event' => 'wallet.topup',
            'status' => 'delivered',
        ], 'business');
    }

    public function test_wallet_transfer_notifies_the_recipient_and_emits_webhooks(): void
    {
        $this->fakeWebhook();

        $sender = User::factory()->create();
        $recipient = User::factory()->create();

        app(WalletService::class)->credit(
            $sender,
            10000,
            WalletTransaction::REASON_ADJUSTMENT,
            null,
            'Test funding',
        );

        app(WalletTransferService::class)->create($sender, $recipient, 2500);

        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $recipient->id,
            'type' => 'wallet.transfer_received',
        ]);

        $this->assertDatabaseHas('webhook_deliveries', [
            'event' => 'wallet.transfer_received',
            'status' => 'delivered',
        ], 'business');
    }

    public function test_checkout_emits_an_order_created_event(): void
    {
        $this->fakeWebhook();

        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $method = $this->postJson('/api/payment-methods', [
            'type' => 'card',
            'card_number' => '4242424242424242',
            'exp_month' => 12,
            'exp_year' => now()->year + 2,
            'cvv' => '123',
        ])->assertCreated()->json('id');

        $this->postJson('/api/wallet/topups', [
            'amount' => 10000,
            'payment_method_id' => $method,
        ])->assertCreated();

        $product = Product::query()->create([
            'name' => 'Integration Tote',
            'slug' => 'integration-tote-'.uniqid(),
            'sku' => 'SKU-'.uniqid(),
            'price' => 2000,
            'currency' => 'ATT',
            'stock_quantity' => 5,
            'is_active' => true,
        ]);

        $this->postJson('/api/shop/cart', [
            'product_id' => $product->id,
            'quantity' => 1,
        ])->assertOk();

        $this->postJson('/api/orders', [
            'shipping_address' => [
                'name' => 'Aung Aung',
                'phone' => '09777777777',
                'address' => 'No. 12, Bogyoke Road',
                'city' => 'Yangon',
            ],
            'use_wallet' => true,
        ])->assertCreated();

        $this->assertDatabaseHas('webhook_deliveries', [
            'event' => 'order.created',
            'status' => 'delivered',
        ], 'business');
    }

    public function test_taxi_booking_and_acceptance_emit_integration_events(): void
    {
        $this->fakeWebhook();
        $this->seed(TaxiSeeder::class);
        $this->travelTo(Carbon::parse('2026-11-17 08:00:00'));
        config([
            'atutu.taxi.surge_enabled' => false,
            'atutu.taxi.auto_approve_drivers' => false,
        ]);

        $rider = User::factory()->create();
        [$driverUser] = $this->makeDriver();

        $ride = $this->bookRide($rider);

        Sanctum::actingAs($driverUser);

        $offer = $this->getJson('/api/taxi/driver/offers')->assertOk()->json('data.0');

        $this->postJson('/api/taxi/driver/offers/'.$offer['id'].'/accept')
            ->assertOk()
            ->assertJsonPath('ride.status', 'assigned');

        $this->assertDatabaseHas('webhook_deliveries', ['event' => 'taxi.ride_requested'], 'business');
        $this->assertDatabaseHas('webhook_deliveries', ['event' => 'taxi.ride_assigned'], 'business');
        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $rider->id,
            'type' => 'taxi.ride_assigned',
        ]);

        Carbon::setTestNow();
    }

    private function type(string $code = 'economy'): TaxiVehicleType
    {
        return TaxiVehicleType::query()->where('code', $code)->firstOrFail();
    }

    /**
     * @return array{0: User, 1: TaxiDriver}
     */
    private function makeDriver(): array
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
        ]);

        return [$user, $driver];
    }

    /**
     * @return array<string, mixed>
     */
    private function bookRide(User $rider): array
    {
        Sanctum::actingAs($rider);

        $quote = $this->postJson('/api/taxi/quotes', [
            'vehicle_type_id' => $this->type()->id,
            'payment_method' => TaxiQuote::PAYMENT_CASH,
            'pickup_lat' => self::PICKUP['lat'],
            'pickup_lng' => self::PICKUP['lng'],
            'pickup_address' => self::PICKUP['address'],
            'dropoff_lat' => self::DROPOFF['lat'],
            'dropoff_lng' => self::DROPOFF['lng'],
            'dropoff_address' => self::DROPOFF['address'],
        ])->assertCreated()->json('quote');

        return $this->postJson('/api/taxi/rides', ['quote_id' => $quote['id']])
            ->assertCreated()
            ->json('ride');
    }
}
