<?php

namespace Tests\Feature;

use App\Modules\Marketplace\Models\MarketplaceListing;
use App\Modules\Marketplace\Models\MarketplaceOffer;
use App\Modules\Memberships\Models\LoyaltyAccount;
use App\Modules\Notifications\Models\UserNotification;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MarketplaceTest extends TestCase
{
    use RefreshDatabase;

    private function listing(array $attributes = []): MarketplaceListing
    {
        $seller = $attributes['seller'] ?? User::factory()->create();
        unset($attributes['seller']);

        return MarketplaceListing::query()->create(array_merge([
            'user_id' => $seller->id,
            'title' => 'iPhone 13 Pro',
            'slug' => 'iphone-13-pro-'.uniqid(),
            'description' => 'Barely used, includes box.',
            'listing_type' => MarketplaceListing::TYPE_SELL,
            'category' => MarketplaceListing::CATEGORY_PHONES,
            'condition' => MarketplaceListing::CONDITION_LIKE_NEW,
            'price_type' => MarketplaceListing::PRICE_NEGOTIABLE,
            'price' => 1200000,
            'currency' => 'ATT',
            'quantity' => 1,
            'location' => 'Yangon',
            'status' => MarketplaceListing::STATUS_ACTIVE,
            'expires_at' => now()->addDays(30),
        ], $attributes));
    }

    public function test_marketplace_browse_filters_and_hides_unavailable_listings(): void
    {
        $seller = User::factory()->create();

        $phone = $this->listing(['seller' => $seller, 'title' => 'iPhone 13 Pro', 'is_featured' => true]);
        $bike = $this->listing([
            'seller' => $seller,
            'title' => 'City bicycle',
            'category' => MarketplaceListing::CATEGORY_SPORTS,
            'condition' => MarketplaceListing::CONDITION_GOOD,
            'price' => 250000,
        ]);
        $wanted = $this->listing([
            'seller' => $seller,
            'title' => 'Looking for a laptop',
            'listing_type' => MarketplaceListing::TYPE_WANTED,
            'category' => MarketplaceListing::CATEGORY_COMPUTERS,
            'condition' => null,
            'price_type' => MarketplaceListing::PRICE_CONTACT,
            'price' => null,
        ]);
        $reserved = $this->listing([
            'seller' => $seller,
            'title' => 'Reserved sofa',
            'category' => MarketplaceListing::CATEGORY_HOME,
            'status' => MarketplaceListing::STATUS_RESERVED,
        ]);

        $this->listing(['seller' => $seller, 'title' => 'Sold TV', 'status' => MarketplaceListing::STATUS_SOLD]);
        $this->listing(['seller' => $seller, 'title' => 'Paused ad', 'status' => MarketplaceListing::STATUS_PAUSED]);
        $this->listing(['seller' => $seller, 'title' => 'Expired ad', 'expires_at' => now()->subDay()]);

        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/marketplace')
            ->assertOk()
            ->assertJsonCount(4, 'data')
            ->assertJsonPath('data.0.id', $phone->id)
            ->assertJsonPath('data.0.is_saved', false)
            ->assertJsonPath('meta.has_more', false);

        $this->getJson('/api/v1/marketplace?q=bicycle')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $bike->id);

        $this->getJson('/api/v1/marketplace?category=computers&listing_type=wanted')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $wanted->id);

        $this->getJson('/api/v1/marketplace?category=home')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $reserved->id)
            ->assertJsonPath('data.0.is_reserved', true);

        $this->getJson('/api/v1/marketplace?max_price=300000')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $bike->id);

        $this->getJson('/api/v1/marketplace?price_type=contact')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $wanted->id);

        $this->getJson('/api/v1/marketplace?sort=price_low')
            ->assertOk()
            ->assertJsonPath('data.0.id', $bike->id);

        $this->getJson('/api/v1/marketplace?condition=good')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $bike->id);
    }

    public function test_owner_can_create_update_status_and_delete_listing(): void
    {
        $seller = User::factory()->create();
        Sanctum::actingAs($seller);

        $created = $this->postJson('/api/v1/marketplace', [
            'title' => 'Sony WH-1000XM4 headphones',
            'description' => 'Noise cancelling, one year old.',
            'listing_type' => MarketplaceListing::TYPE_SELL,
            'category' => MarketplaceListing::CATEGORY_ELECTRONICS,
            'condition' => MarketplaceListing::CONDITION_GOOD,
            'price_type' => MarketplaceListing::PRICE_FIXED,
            'price' => 320000,
            'brand' => 'Sony',
            'model' => 'WH-1000XM4',
            'location' => 'Mandalay',
            'contact_phone' => '+959100000001',
            'delivery_options' => [MarketplaceListing::DELIVERY_PICKUP, MarketplaceListing::DELIVERY_SHIPPING],
            'expires_in_days' => 60,
        ])
            ->assertCreated()
            ->assertJsonPath('data.title', 'Sony WH-1000XM4 headphones')
            ->assertJsonPath('data.price', 320000)
            ->assertJsonPath('data.is_mine', true)
            ->assertJsonPath('data.status', MarketplaceListing::STATUS_ACTIVE)
            ->assertJsonPath('data.delivery_options.1', MarketplaceListing::DELIVERY_SHIPPING);

        $id = (int) $created->json('data.id');

        $this->patchJson("/api/v1/marketplace/{$id}", [
            'title' => 'Sony WH-1000XM4 headphones (boxed)',
            'price_type' => MarketplaceListing::PRICE_FREE,
        ])
            ->assertOk()
            ->assertJsonPath('data.title', 'Sony WH-1000XM4 headphones (boxed)')
            ->assertJsonPath('data.is_free', true)
            ->assertJsonPath('data.price', null);

        $this->postJson("/api/v1/marketplace/{$id}/status", ['status' => MarketplaceListing::STATUS_SOLD])
            ->assertOk()
            ->assertJsonPath('data.status', MarketplaceListing::STATUS_SOLD)
            ->assertJsonPath('data.is_sold', true);

        $other = User::factory()->create();
        Sanctum::actingAs($other);
        $this->patchJson("/api/v1/marketplace/{$id}", ['title' => 'Hijacked'])->assertForbidden();
        $this->postJson("/api/v1/marketplace/{$id}/status", ['status' => MarketplaceListing::STATUS_ACTIVE])->assertForbidden();
        $this->deleteJson("/api/v1/marketplace/{$id}")->assertForbidden();

        Sanctum::actingAs($seller);
        $this->deleteJson("/api/v1/marketplace/{$id}")->assertNoContent();
        $this->assertDatabaseMissing('marketplace_listings', ['id' => $id]);
    }

    public function test_listing_can_be_saved_and_unsaved(): void
    {
        $seller = User::factory()->create();
        $buyer = User::factory()->create();
        $listing = $this->listing(['seller' => $seller]);

        Sanctum::actingAs($buyer);

        $this->postJson("/api/v1/marketplace/{$listing->id}/favorite")
            ->assertOk()
            ->assertJsonPath('data.is_saved', true)
            ->assertJsonPath('data.favorites_count', 1);

        $this->getJson('/api/v1/marketplace/saved')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $listing->id)
            ->assertJsonPath('data.0.is_saved', true);

        $this->deleteJson("/api/v1/marketplace/{$listing->id}/favorite")
            ->assertOk()
            ->assertJsonPath('data.is_saved', false)
            ->assertJsonPath('data.favorites_count', 0);

        $this->getJson('/api/v1/marketplace/saved')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_offers_can_be_sent_accepted_and_competing_offers_declined(): void
    {
        $seller = User::factory()->create();
        $buyer = User::factory()->create(['name' => 'Thiri']);
        $rival = User::factory()->create();
        $listing = $this->listing(['seller' => $seller]);

        Sanctum::actingAs($buyer);

        $offerId = (int) $this->postJson("/api/v1/marketplace/{$listing->id}/offers", [
            'amount' => 1000000,
            'message' => 'Can pick up today.',
        ])
            ->assertCreated()
            ->assertJsonPath('data.status', MarketplaceOffer::STATUS_PENDING)
            ->assertJsonPath('data.is_mine', true)
            ->json('data.id');

        $this->postJson("/api/v1/marketplace/{$listing->id}/offers", ['amount' => 900000])
            ->assertUnprocessable();

        $this->patchJson("/api/v1/marketplace/offers/{$offerId}", ['status' => MarketplaceOffer::STATUS_ACCEPTED])
            ->assertForbidden();

        Sanctum::actingAs($rival);
        $rivalOfferId = (int) $this->postJson("/api/v1/marketplace/{$listing->id}/offers", ['amount' => 1100000])
            ->assertCreated()
            ->json('data.id');

        Sanctum::actingAs($seller);

        $this->getJson('/api/v1/marketplace/offers?box=received')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $this->patchJson("/api/v1/marketplace/offers/{$offerId}", ['status' => MarketplaceOffer::STATUS_ACCEPTED])
            ->assertOk()
            ->assertJsonPath('data.status', MarketplaceOffer::STATUS_ACCEPTED);

        $this->assertDatabaseHas('marketplace_listings', [
            'id' => $listing->id,
            'status' => MarketplaceListing::STATUS_RESERVED,
        ]);
        $this->assertDatabaseHas('marketplace_offers', [
            'id' => $rivalOfferId,
            'status' => MarketplaceOffer::STATUS_DECLINED,
        ]);
        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $buyer->id,
            'type' => 'marketplace.offer_accepted',
        ]);
        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $rival->id,
            'type' => 'marketplace.offer_declined',
        ]);
        $this->assertGreaterThan(0, UserNotification::query()->where('user_id', $seller->id)->count());

        Sanctum::actingAs($buyer);
        $this->getJson('/api/v1/marketplace/offers?box=sent')
            ->assertOk()
            ->assertJsonPath('data.0.status', MarketplaceOffer::STATUS_ACCEPTED);

        Sanctum::actingAs($seller);
        $this->postJson("/api/v1/marketplace/{$listing->id}/status", ['status' => MarketplaceListing::STATUS_SOLD])
            ->assertOk();

        $loyalty = LoyaltyAccount::query()->where('user_id', $buyer->id)->firstOrFail();
        $this->assertSame(1000, (int) $loyalty->points_balance);
        $this->assertSame(1000000, (int) $loyalty->lifetime_spend);

        $this->postJson("/api/v1/marketplace/{$listing->id}/status", ['status' => MarketplaceListing::STATUS_ACTIVE])
            ->assertOk();

        $loyalty->refresh();
        $this->assertSame(0, (int) $loyalty->points_balance);
        $this->assertSame(0, (int) $loyalty->lifetime_spend);
    }

    public function test_buyer_can_withdraw_pending_offer(): void
    {
        $seller = User::factory()->create();
        $buyer = User::factory()->create();
        $listing = $this->listing(['seller' => $seller]);

        Sanctum::actingAs($buyer);
        $offerId = (int) $this->postJson("/api/v1/marketplace/{$listing->id}/offers", ['amount' => 500000])
            ->assertCreated()
            ->json('data.id');

        $this->patchJson("/api/v1/marketplace/offers/{$offerId}", ['status' => MarketplaceOffer::STATUS_WITHDRAWN])
            ->assertOk()
            ->assertJsonPath('data.status', MarketplaceOffer::STATUS_WITHDRAWN);

        Sanctum::actingAs($seller);
        $this->patchJson("/api/v1/marketplace/offers/{$offerId}", ['status' => MarketplaceOffer::STATUS_ACCEPTED])
            ->assertUnprocessable();
    }

    public function test_listing_images_can_be_uploaded_and_deleted_by_owner(): void
    {
        Storage::fake('local');

        $seller = User::factory()->create();
        $listing = $this->listing(['seller' => $seller]);

        Sanctum::actingAs($seller);

        $response = $this->post(
            "/api/v1/marketplace/{$listing->id}/images",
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

        $this->deleteJson("/api/v1/marketplace/{$listing->id}/images/{$imageId}")->assertNoContent();
        $this->assertDatabaseMissing('marketplace_listing_images', ['id' => $imageId]);

        $other = User::factory()->create();
        Sanctum::actingAs($other);
        $remaining = (int) $listing->images()->first()->id;
        $this->deleteJson("/api/v1/marketplace/{$listing->id}/images/{$remaining}")->assertForbidden();
    }

    public function test_listing_detail_returns_similar_items_and_tracks_views(): void
    {
        $seller = User::factory()->create();
        $listing = $this->listing(['seller' => $seller, 'title' => 'Pixel 8']);
        $this->listing([
            'seller' => $seller,
            'title' => 'Pixel 7',
            'category' => MarketplaceListing::CATEGORY_PHONES,
        ]);

        Sanctum::actingAs(User::factory()->create());

        $this->getJson("/api/v1/marketplace/{$listing->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $listing->id)
            ->assertJsonCount(1, 'data.similar')
            ->assertJsonPath('data.similar.0.title', 'Pixel 7');

        $this->assertSame(1, (int) $listing->refresh()->views_count);
    }

    public function test_marketplace_meta_and_seller_listings(): void
    {
        $seller = User::factory()->create();
        $this->listing(['seller' => $seller, 'title' => 'Seller item']);

        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/marketplace/meta')
            ->assertOk()
            ->assertJsonPath('data.currency', 'MMK')
            ->assertJsonPath('data.max_images', 8)
            ->assertJsonCount(count(MarketplaceListing::CATEGORIES), 'data.categories');

        $this->getJson("/api/v1/marketplace/users/{$seller->id}")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.title', 'Seller item');
    }

    public function test_expire_command_marks_stale_listings(): void
    {
        $stale = $this->listing(['expires_at' => now()->subHour()]);
        $live = $this->listing([
            'slug' => 'live-listing-'.uniqid(),
            'expires_at' => now()->addDay(),
        ]);

        $this->artisan('marketplace:expire')->assertSuccessful();

        $this->assertDatabaseHas('marketplace_listings', [
            'id' => $stale->id,
            'status' => MarketplaceListing::STATUS_EXPIRED,
        ]);
        $this->assertDatabaseHas('marketplace_listings', [
            'id' => $live->id,
            'status' => MarketplaceListing::STATUS_ACTIVE,
        ]);
    }

    public function test_marketplace_filters_by_radius_and_sorts_by_distance(): void
    {
        $near = $this->listing(['title' => 'Near phone', 'latitude' => 16.7750, 'longitude' => 96.1598]);
        $mid = $this->listing(['title' => 'Mid phone', 'latitude' => 16.7830, 'longitude' => 96.1650]);
        $this->listing(['title' => 'Far phone', 'latitude' => 17.5000, 'longitude' => 96.5000]);
        $this->listing(['title' => 'Locationless phone']);

        Sanctum::actingAs(User::factory()->create());

        $response = $this->getJson('/api/v1/marketplace?latitude=16.7746&longitude=96.1594&radius_km=3&sort=distance')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $near->id)
            ->assertJsonPath('data.1.id', $mid->id)
            ->assertJsonPath('meta.total', 2);

        $this->assertLessThan(
            (float) $response->json('data.1.distance_km'),
            (float) $response->json('data.0.distance_km'),
        );
    }

    public function test_marketplace_distance_sort_uses_the_saved_viewer_location(): void
    {
        $near = $this->listing(['title' => 'Near phone', 'latitude' => 16.7750, 'longitude' => 96.1598]);
        $this->listing(['title' => 'Far phone', 'latitude' => 17.5000, 'longitude' => 96.5000]);

        Sanctum::actingAs(User::factory()->create([
            'location_lat' => 16.7746,
            'location_lng' => 96.1594,
        ]));

        $this->getJson('/api/v1/marketplace?sort=distance')
            ->assertOk()
            ->assertJsonPath('data.0.id', $near->id)
            ->assertJsonPath('meta.total', 2);
    }

    public function test_marketplace_defaults_to_the_viewer_city(): void
    {
        $this->listing(['title' => 'Yangon bike', 'location' => 'Downtown Yangon']);
        $this->listing(['title' => 'Mandalay bike', 'location' => 'Mandalay']);

        Sanctum::actingAs(User::factory()->create(['location_city' => 'Yangon']));

        $this->getJson('/api/v1/marketplace')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.title', 'Yangon bike');

        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/marketplace')
            ->assertOk()
            ->assertJsonCount(2, 'data');
    }

    public function test_marketplace_radius_requires_a_center(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $response = $this->getJson('/api/v1/marketplace?radius_km=5')
            ->assertUnprocessable();

        $this->assertArrayHasKey('latitude', (array) $response->json('error.details'));
    }
}
