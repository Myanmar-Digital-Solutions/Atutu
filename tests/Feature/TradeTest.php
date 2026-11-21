<?php

namespace Tests\Feature;

use App\Modules\Notifications\Models\UserNotification;
use App\Modules\Trade\Models\TradeInquiry;
use App\Modules\Trade\Models\TradeListing;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TradeTest extends TestCase
{
    use RefreshDatabase;

    private function listing(array $attributes = []): TradeListing
    {
        $seller = $attributes['seller'] ?? User::factory()->create();
        unset($attributes['seller']);

        return TradeListing::query()->create(array_merge([
            'user_id' => $seller->id,
            'title' => 'Emata rice bags',
            'slug' => 'emata-rice-'.uniqid(),
            'trade_type' => TradeListing::TYPE_B2B,
            'intent' => TradeListing::INTENT_OFFER,
            'category' => TradeListing::CATEGORY_AGRICULTURE,
            'quantity' => 500,
            'unit' => 'bag',
            'price' => 72000,
            'currency' => 'ATT',
            'location' => 'Yangon',
            'status' => TradeListing::STATUS_ACTIVE,
        ], $attributes));
    }

    public function test_trade_board_filters_and_hides_closed_or_expired_listings(): void
    {
        $seller = User::factory()->create();

        $b2b = $this->listing(['seller' => $seller, 'title' => 'Rice supply', 'is_featured' => true]);
        $b2c = $this->listing([
            'seller' => $seller,
            'title' => 'Solar retail kits',
            'trade_type' => TradeListing::TYPE_B2C,
            'category' => TradeListing::CATEGORY_ELECTRONICS,
            'price' => 285000,
        ]);
        $wanted = $this->listing([
            'seller' => $seller,
            'title' => 'Wanted cotton yarn',
            'trade_type' => TradeListing::TYPE_MARKETPLACE,
            'intent' => TradeListing::INTENT_WANT,
            'category' => TradeListing::CATEGORY_TEXTILES,
            'price' => 5000,
        ]);

        $this->listing(['seller' => $seller, 'title' => 'Closed listing', 'status' => TradeListing::STATUS_CLOSED]);
        $this->listing(['seller' => $seller, 'title' => 'Expired listing', 'expires_at' => now()->subDay()]);

        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/trades')
            ->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('data.0.id', $b2b->id)
            ->assertJsonPath('data.0.is_mine', false);

        $this->getJson('/api/v1/trades?q=solar')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $b2c->id);

        $this->getJson('/api/v1/trades?trade_type=b2c')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $b2c->id);

        $this->getJson('/api/v1/trades?intent=want')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $wanted->id);

        $this->getJson('/api/v1/trades?category=textiles')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $wanted->id);

        $this->getJson('/api/v1/trades?max_price=10000')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $wanted->id);

        $this->getJson('/api/v1/trades?location=Mandalay')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->getJson('/api/v1/trades?sort=price_low')
            ->assertOk()
            ->assertJsonPath('data.0.id', $wanted->id)
            ->assertJsonPath('data.2.id', $b2c->id);
    }

    public function test_owner_can_publish_update_close_and_delete_a_listing(): void
    {
        $seller = User::factory()->create();
        Sanctum::actingAs($seller);

        $id = $this->postJson('/api/v1/trades', [
            'title' => 'Wholesale coffee beans',
            'trade_type' => TradeListing::TYPE_B2B,
            'intent' => TradeListing::INTENT_OFFER,
            'category' => TradeListing::CATEGORY_AGRICULTURE,
            'description' => 'Highland arabica, sun dried.',
            'quantity' => 400,
            'unit' => 'kg',
            'price' => 18000,
            'min_order' => 20,
            'location' => 'Shan State',
        ])
            ->assertCreated()
            ->assertJsonPath('data.title', 'Wholesale coffee beans')
            ->assertJsonPath('data.slug', 'wholesale-coffee-beans')
            ->assertJsonPath('data.is_mine', true)
            ->assertJsonPath('data.seller.id', $seller->id)
            ->json('data.id');

        $this->patchJson('/api/v1/trades/'.$id, [
            'title' => 'Wholesale arabica coffee',
            'price' => 19000,
        ])
            ->assertOk()
            ->assertJsonPath('data.title', 'Wholesale arabica coffee')
            ->assertJsonPath('data.price', 19000);

        $this->getJson('/api/v1/trades/mine')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $id);

        $this->postJson('/api/v1/trades/'.$id.'/close')
            ->assertOk()
            ->assertJsonPath('data.status', TradeListing::STATUS_CLOSED)
            ->assertJsonPath('data.is_open', false);

        $this->getJson('/api/v1/trades')->assertOk()->assertJsonCount(0, 'data');

        // The owner can still reach a closed listing to manage it.
        $this->getJson('/api/v1/trades/'.$id)->assertOk();

        $this->deleteJson('/api/v1/trades/'.$id)->assertNoContent();
        $this->assertDatabaseMissing('trade_listings', ['id' => $id]);
    }

    public function test_listing_images_can_be_uploaded_and_deleted_by_owner(): void
    {
        Storage::fake('local');

        $seller = User::factory()->create();
        $listing = $this->listing(['seller' => $seller]);

        Sanctum::actingAs($seller);

        $response = $this->post(
            "/api/v1/trades/{$listing->id}/images",
            [
                'images' => [
                    UploadedFile::fake()->image('front.jpg', 800, 600),
                    UploadedFile::fake()->image('back.png', 800, 600),
                ],
            ],
            ['Accept' => 'application/json'],
        )->assertOk()
            ->assertJsonCount(2, 'data.images')
            ->assertJsonPath('data.images.0.position', 1);

        $imageId = (int) $response->json('data.images.0.id');

        $this->deleteJson("/api/v1/trades/{$listing->id}/images/{$imageId}")->assertNoContent();
        $this->assertDatabaseMissing('trade_listing_images', ['id' => $imageId]);

        $other = User::factory()->create();
        Sanctum::actingAs($other);
        $remaining = (int) $listing->images()->first()->id;
        $this->deleteJson("/api/v1/trades/{$listing->id}/images/{$remaining}")->assertForbidden();
    }

    public function test_trade_meta_exposes_image_limits(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/trades/meta')
            ->assertOk()
            ->assertJsonPath('data.max_images', 8)
            ->assertJsonPath('data.image_max_kb', 5120);
    }

    public function test_buyer_can_send_one_inquiry_and_seller_can_answer(): void
    {
        $seller = User::factory()->create();
        $buyer = User::factory()->create();
        $listing = $this->listing(['seller' => $seller]);

        Sanctum::actingAs($buyer);

        $inquiryId = $this->postJson('/api/v1/trades/'.$listing->id.'/inquiries', [
            'message' => 'Can you deliver 40 bags to Mandalay?',
            'quantity' => 40,
            'offered_price' => 70000,
        ])
            ->assertCreated()
            ->assertJsonPath('data.status', TradeInquiry::STATUS_PENDING)
            ->assertJsonPath('data.buyer.id', $buyer->id)
            ->assertJsonPath('data.listing.id', $listing->id)
            ->json('data.id');

        $this->assertSame(1, UserNotification::query()
            ->where('user_id', $seller->id)
            ->where('type', 'trade.inquiry_received')
            ->count());

        $this->postJson('/api/v1/trades/'.$listing->id.'/inquiries', [
            'message' => 'Again',
        ])->assertUnprocessable();

        $this->getJson('/api/v1/trades/'.$listing->id)
            ->assertOk()
            ->assertJsonPath('data.my_inquiry.id', $inquiryId)
            ->assertJsonPath('data.inquiries_count', 1);

        Sanctum::actingAs($seller);

        $this->getJson('/api/v1/trades/inquiries?box=received')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.buyer.id', $buyer->id);

        $this->patchJson('/api/v1/trades/inquiries/'.$inquiryId, [
            'status' => TradeInquiry::STATUS_ACCEPTED,
        ])
            ->assertOk()
            ->assertJsonPath('data.status', TradeInquiry::STATUS_ACCEPTED);

        $this->assertSame(1, UserNotification::query()
            ->where('user_id', $buyer->id)
            ->where('type', 'trade.inquiry_status')
            ->count());

        Sanctum::actingAs($buyer);

        $this->getJson('/api/v1/trades/inquiries?box=sent')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $inquiryId);
    }

    public function test_owners_cannot_inquire_on_their_own_listing_and_strangers_cannot_manage_it(): void
    {
        $seller = User::factory()->create();
        $stranger = User::factory()->create();
        $listing = $this->listing(['seller' => $seller]);

        Sanctum::actingAs($seller);

        $this->postJson('/api/v1/trades/'.$listing->id.'/inquiries', [
            'message' => 'Self inquiry',
        ])->assertUnprocessable();

        $inquiry = TradeInquiry::query()->create([
            'trade_listing_id' => $listing->id,
            'user_id' => $stranger->id,
            'message' => 'Interested',
            'status' => TradeInquiry::STATUS_PENDING,
        ]);

        Sanctum::actingAs($stranger);

        $this->patchJson('/api/v1/trades/'.$listing->id, ['title' => 'Hijacked'])
            ->assertForbidden();
        $this->postJson('/api/v1/trades/'.$listing->id.'/close')
            ->assertForbidden();
        $this->deleteJson('/api/v1/trades/'.$listing->id)
            ->assertForbidden();
        $this->patchJson('/api/v1/trades/inquiries/'.$inquiry->id, [
            'status' => TradeInquiry::STATUS_DECLINED,
        ])->assertForbidden();
    }

    public function test_listing_creation_requires_the_core_trade_fields(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/trades', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['title', 'trade_type', 'intent', 'category']);

        $this->getJson('/api/v1/trades/meta')
            ->assertOk()
            ->assertJsonPath('data.currency', 'MMK')
            ->assertJsonStructure([
                'data' => [
                    'trade_types',
                    'intents',
                    'categories',
                    'default_expiry_days',
                    'max_expiry_days',
                ],
            ]);
    }
}
