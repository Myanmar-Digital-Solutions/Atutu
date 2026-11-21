<?php

namespace Tests\Feature;

use App\Modules\Bookings\Models\BookingInventory;
use App\Modules\Bookings\Models\BookingProperty;
use App\Modules\Bookings\Models\BookingRoomType;
use App\Modules\Bookings\Models\BookingStay;
use App\Modules\Invoices\Support\InvoiceRegistry;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\Wallet;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BookingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_catalog_lists_and_shows_published_properties_only(): void
    {
        $property = $this->property(['name' => 'Inya Lake Hotel', 'city' => 'Yangon']);
        $roomType = $this->roomType($property, ['name' => 'Deluxe Lake View', 'base_price' => 50000, 'total_units' => 2]);

        $this->property([
            'slug' => 'draft-hotel-'.Str::lower(Str::random(6)),
            'status' => BookingProperty::STATUS_DRAFT,
            'published_at' => null,
        ]);

        $this->getJson('/api/stays/meta')
            ->assertOk()
            ->assertJsonPath('currency', 'MMK')
            ->assertJsonPath('cities.0', 'Yangon')
            ->assertJsonPath('types.0', BookingProperty::TYPE_HOTEL);

        $list = $this->getJson('/api/stays/properties')->assertOk();
        $this->assertCount(1, $list->json('data'));
        $list->assertJsonPath('data.0.slug', $property->slug)
            ->assertJsonPath('data.0.room_types_count', 1);

        $this->getJson('/api/stays/properties/'.$property->slug)
            ->assertOk()
            ->assertJsonPath('room_types.0.id', $roomType->id)
            ->assertJsonPath('cancellation_terms.free_hours', 24);

        $this->getJson('/api/stays/properties/draft-hotel-missing')->assertNotFound();
    }

    public function test_availability_and_quote_price_each_night(): void
    {
        $property = $this->property();
        $roomType = $this->roomType($property, ['base_price' => 50000, 'total_units' => 3]);
        $checkIn = now()->addDays(10)->toDateString();
        $checkOut = now()->addDays(12)->toDateString();

        $this->getJson('/api/stays/properties/'.$property->slug.'/availability?'.http_build_query([
            'check_in' => $checkIn,
            'check_out' => $checkOut,
            'rooms' => 2,
        ]))
            ->assertOk()
            ->assertJsonPath('data.0.room_type_id', $roomType->id)
            ->assertJsonPath('data.0.available', true)
            ->assertJsonCount(2, 'data.0.days')
            ->assertJsonPath('meta.available', true);

        $this->postJson('/api/stays/properties/'.$property->slug.'/quote', [
            'room_type_id' => $roomType->id,
            'check_in' => $checkIn,
            'check_out' => $checkOut,
            'rooms' => 2,
            'guests' => 3,
        ])
            ->assertOk()
            ->assertJsonPath('nights', 2)
            ->assertJsonPath('rooms', 2)
            ->assertJsonPath('subtotal', 200000)
            ->assertJsonPath('taxes', 0)
            ->assertJsonPath('service_fee', 0)
            ->assertJsonPath('total', 200000)
            ->assertJsonPath('available', true);
    }

    public function test_booking_debits_wallet_and_holds_inventory(): void
    {
        $guest = User::factory()->create();
        $this->fund($guest, 500000);

        $property = $this->property();
        $roomType = $this->roomType($property, ['base_price' => 50000, 'total_units' => 2]);
        $checkIn = now()->addDays(10)->toDateString();
        $checkOut = now()->addDays(12)->toDateString();

        Sanctum::actingAs($guest);

        $response = $this->postJson('/api/stays/properties/'.$property->slug.'/bookings', [
            'room_type_id' => $roomType->id,
            'check_in' => $checkIn,
            'check_out' => $checkOut,
            'rooms' => 1,
            'guests' => 2,
            'guest_name' => 'Ma Thiri',
        ])->assertCreated();

        $response
            ->assertJsonPath('status', BookingStay::STATUS_CONFIRMED)
            ->assertJsonPath('payment_status', BookingStay::PAYMENT_PAID)
            ->assertJsonPath('nights', 2)
            ->assertJsonPath('total', 100000)
            ->assertJsonPath('property.name', $property->name)
            ->assertJsonPath('room_type.id', $roomType->id);

        $this->assertStringStartsWith('STY-', $response->json('reference'));
        $this->assertSame(400000, $this->balance($guest));
        $this->assertSame(100000, $this->systemBalance(WalletService::ACCOUNT_BOOKING_CLEARING));

        $held = BookingInventory::query()
            ->where('booking_room_type_id', $roomType->id)
            ->orderBy('date')
            ->pluck('booked_units')
            ->all();

        $this->assertSame([1, 1], $held);

        $this->getJson('/api/stays/bookings')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $response->json('id'));

        $this->getJson('/api/stays/provider/bookings')
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_booking_requests_with_the_same_idempotency_key_are_replayed(): void
    {
        $guest = User::factory()->create();
        $this->fund($guest, 500000);

        $property = $this->property();
        $roomType = $this->roomType($property, ['base_price' => 50000, 'total_units' => 2]);

        $payload = [
            'room_type_id' => $roomType->id,
            'check_in' => now()->addDays(10)->toDateString(),
            'check_out' => now()->addDays(11)->toDateString(),
            'rooms' => 1,
            'guests' => 1,
        ];

        Sanctum::actingAs($guest);

        $first = $this->postJson('/api/stays/properties/'.$property->slug.'/bookings', $payload, [
            'Idempotency-Key' => 'stay-booking-key-0001',
        ])->assertCreated();

        $second = $this->postJson('/api/stays/properties/'.$property->slug.'/bookings', $payload, [
            'Idempotency-Key' => 'stay-booking-key-0001',
        ])->assertCreated();

        $second->assertHeader('Idempotency-Replayed', 'true');
        $this->assertSame($first->json('reference'), $second->json('reference'));
        $this->assertSame(1, BookingStay::query()->count());
        $this->assertSame(450000, $this->balance($guest));
    }

    public function test_booking_rejects_sold_out_dates_and_oversized_parties(): void
    {
        $guest = User::factory()->create();
        $this->fund($guest, 500000);

        $property = $this->property();
        $single = $this->roomType($property, ['name' => 'Single', 'base_price' => 30000, 'total_units' => 1]);
        $small = $this->roomType($property, ['name' => 'Small', 'base_price' => 40000, 'total_units' => 3, 'max_guests' => 2]);

        $checkIn = now()->addDays(20)->toDateString();
        $checkOut = now()->addDays(22)->toDateString();

        Sanctum::actingAs($guest);

        $this->postJson('/api/stays/properties/'.$property->slug.'/bookings', [
            'room_type_id' => $single->id,
            'check_in' => $checkIn,
            'check_out' => $checkOut,
            'rooms' => 1,
            'guests' => 1,
        ])->assertCreated();

        $this->postJson('/api/stays/properties/'.$property->slug.'/bookings', [
            'room_type_id' => $single->id,
            'check_in' => $checkIn,
            'check_out' => $checkOut,
            'rooms' => 1,
            'guests' => 1,
        ])->assertStatus(422);

        $this->postJson('/api/stays/properties/'.$property->slug.'/bookings', [
            'room_type_id' => $small->id,
            'check_in' => $checkIn,
            'check_out' => $checkOut,
            'rooms' => 1,
            'guests' => 3,
        ])->assertStatus(422)->assertJsonValidationErrors('guests');
    }

    public function test_booking_without_wallet_balance_is_rejected(): void
    {
        $guest = User::factory()->create();
        $property = $this->property();
        $roomType = $this->roomType($property, ['base_price' => 50000]);

        Sanctum::actingAs($guest);

        $this->postJson('/api/stays/properties/'.$property->slug.'/bookings', [
            'room_type_id' => $roomType->id,
            'check_in' => now()->addDays(10)->toDateString(),
            'check_out' => now()->addDays(11)->toDateString(),
        ])->assertStatus(422);

        $this->assertSame(0, BookingStay::query()->count());
    }

    public function test_cancelling_a_stay_refunds_the_wallet_and_releases_inventory(): void
    {
        $guest = User::factory()->create();
        $this->fund($guest, 500000);

        $property = $this->property();
        $roomType = $this->roomType($property, ['base_price' => 50000, 'total_units' => 2]);

        Sanctum::actingAs($guest);

        $stay = $this->postJson('/api/stays/properties/'.$property->slug.'/bookings', [
            'room_type_id' => $roomType->id,
            'check_in' => now()->addDays(10)->toDateString(),
            'check_out' => now()->addDays(12)->toDateString(),
            'rooms' => 1,
            'guests' => 1,
        ])->assertCreated()->json();

        $this->postJson('/api/stays/bookings/'.$stay['id'].'/cancel', ['reason' => 'Plans changed'])
            ->assertOk()
            ->assertJsonPath('status', BookingStay::STATUS_CANCELLED)
            ->assertJsonPath('payment_status', BookingStay::PAYMENT_REFUNDED)
            ->assertJsonPath('refund_amount', 100000)
            ->assertJsonPath('cancel_reason', 'Plans changed');

        $this->assertSame(500000, $this->balance($guest));
        $this->assertSame(0, $this->systemBalance(WalletService::ACCOUNT_BOOKING_CLEARING));
        $this->assertSame(0, (int) BookingInventory::query()
            ->where('booking_room_type_id', $roomType->id)
            ->sum('booked_units'));
    }

    public function test_provider_check_in_and_check_out_settles_the_payout(): void
    {
        $provider = User::factory()->create();
        $guest = User::factory()->create();
        $this->fund($guest, 500000);

        $property = $this->property(['provider_user_id' => $provider->id]);
        $roomType = $this->roomType($property, ['base_price' => 50000]);

        Sanctum::actingAs($guest);

        $stayId = (int) $this->postJson('/api/stays/properties/'.$property->slug.'/bookings', [
            'room_type_id' => $roomType->id,
            'check_in' => now()->addDays(10)->toDateString(),
            'check_out' => now()->addDays(12)->toDateString(),
            'rooms' => 1,
            'guests' => 1,
        ])->assertCreated()->json('id');

        Sanctum::actingAs($guest);
        $this->postJson('/api/stays/bookings/'.$stayId.'/check-in')->assertForbidden();

        Sanctum::actingAs($provider);

        $this->postJson('/api/stays/bookings/'.$stayId.'/check-in')
            ->assertOk()
            ->assertJsonPath('status', BookingStay::STATUS_CONFIRMED)
            ->assertJsonPath('checked_in_at', fn ($value) => $value !== null);

        $this->postJson('/api/stays/bookings/'.$stayId.'/check-out')
            ->assertOk()
            ->assertJsonPath('status', BookingStay::STATUS_COMPLETED)
            ->assertJsonPath('settled_at', fn ($value) => $value !== null);

        // 12% of the 100000 subtotal is platform revenue, the rest is the payout.
        $this->assertSame(88000, $this->balance($provider));
        $this->assertSame(12000, $this->systemBalance(WalletService::ACCOUNT_PLATFORM_REVENUE));
        $this->assertSame(0, $this->systemBalance(WalletService::ACCOUNT_BOOKING_CLEARING));
        $this->assertSame(400000, $this->balance($guest));
    }

    public function test_guest_can_review_a_finished_stay_and_the_rating_refreshes(): void
    {
        $guest = User::factory()->create();
        $property = $this->property();
        $roomType = $this->roomType($property);
        $stay = $this->createStay($guest, $property, $roomType, [
            'check_in' => now()->subDays(4)->toDateString(),
            'check_out' => now()->subDays(2)->toDateString(),
            'status' => BookingStay::STATUS_COMPLETED,
        ]);

        Sanctum::actingAs($guest);

        $this->postJson('/api/stays/bookings/'.$stay->id.'/review', [
            'rating' => 4,
            'cleanliness' => 5,
            'comment' => 'Quiet rooms and friendly staff.',
        ])
            ->assertCreated()
            ->assertJsonPath('rating', 4)
            ->assertJsonPath('cleanliness', 5);

        $property->refresh();

        $this->assertSame(1, (int) $property->reviews_count);
        $this->assertSame(4.0, (float) $property->rating_avg);

        $this->postJson('/api/stays/bookings/'.$stay->id.'/review', ['rating' => 5])
            ->assertStatus(422);
    }

    public function test_stay_invoices_are_exposed_through_the_invoice_registry(): void
    {
        $guest = User::factory()->create();
        $property = $this->property();
        $roomType = $this->roomType($property);
        $stay = $this->createStay($guest, $property, $roomType);

        $this->assertArrayHasKey('stays', app(InvoiceRegistry::class)->labels());

        Sanctum::actingAs($guest);

        $this->getJson('/api/invoices/stays/'.$stay->id)
            ->assertOk()
            ->assertJsonPath('data.number', $stay->reference)
            ->assertJsonPath('data.status', 'paid')
            ->assertJsonPath('data.total', 100000)
            ->assertJsonPath('data.items.0.quantity', 2);
    }

    public function test_booking_endpoints_require_authentication(): void
    {
        $property = $this->property();
        $roomType = $this->roomType($property);

        $this->postJson('/api/stays/properties/'.$property->slug.'/bookings', [
            'room_type_id' => $roomType->id,
            'check_in' => now()->addDays(10)->toDateString(),
            'check_out' => now()->addDays(11)->toDateString(),
        ])->assertUnauthorized();
    }

    private function property(array $attributes = []): BookingProperty
    {
        return BookingProperty::query()->create(array_merge([
            'slug' => 'smoke-hotel-'.Str::lower(Str::random(8)),
            'name' => 'Smoke Hotel',
            'type' => BookingProperty::TYPE_HOTEL,
            'address' => '1 Test Street',
            'city' => 'Yangon',
            'status' => BookingProperty::STATUS_PUBLISHED,
            'cancellation_policy' => BookingProperty::POLICY_FLEXIBLE,
            'cancellation_free_hours' => 24,
            'cancellation_refund_bps' => 10000,
            'currency' => 'ATT',
            'published_at' => now(),
        ], $attributes));
    }

    private function roomType(BookingProperty $property, array $attributes = []): BookingRoomType
    {
        return $property->roomTypes()->create(array_merge([
            'name' => 'Deluxe Room',
            'max_guests' => 2,
            'beds' => 1,
            'base_price' => 50000,
            'total_units' => 2,
            'is_active' => true,
            'position' => 0,
        ], $attributes));
    }

    private function createStay(User $guest, BookingProperty $property, BookingRoomType $roomType, array $attributes = []): BookingStay
    {
        return BookingStay::query()->create(array_merge([
            'reference' => 'STY-'.Str::upper(Str::random(10)),
            'user_id' => $guest->id,
            'booking_property_id' => $property->id,
            'booking_room_type_id' => $roomType->id,
            'provider_user_id' => $property->provider_user_id,
            'status' => BookingStay::STATUS_CONFIRMED,
            'payment_status' => BookingStay::PAYMENT_PAID,
            'check_in' => now()->addDays(10)->toDateString(),
            'check_out' => now()->addDays(12)->toDateString(),
            'nights' => 2,
            'rooms' => 1,
            'guests' => 1,
            'guest_name' => $guest->name,
            'nightly_rate' => 50000,
            'subtotal' => 100000,
            'taxes' => 0,
            'service_fee' => 0,
            'total' => 100000,
            'currency' => 'ATT',
            'cancellation_policy' => BookingProperty::POLICY_FLEXIBLE,
            'cancellation_free_hours' => 24,
            'cancellation_refund_bps' => 10000,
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
}
