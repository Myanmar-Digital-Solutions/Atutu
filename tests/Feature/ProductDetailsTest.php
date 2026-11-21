<?php

namespace Tests\Feature;

use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProductDetailsTest extends TestCase
{
    use RefreshDatabase;

    private function joinShop(User $user): Vendor
    {
        return Vendor::query()->create([
            'user_id' => $user->id,
            'name' => 'Detail Shop',
            'slug' => 'detail-shop-'.Str::lower(Str::random(6)),
            'phone' => '09123456789',
            'viber' => '09123456789',
            'facebook' => 'https://facebook.com/details',
            'address' => 'No. 12, Bogyoke Road',
            'city' => 'Yangon',
            'nrc_number' => '12/ABC(N)123456',
            'payout_method' => Vendor::PAYOUT_WALLET,
            'status' => Vendor::STATUS_ACTIVE,
            'commission_rate' => 10,
            'seller_policy_accepted_at' => now(),
            'application_submitted_at' => now(),
            'approved_at' => now(),
            'registration_fee' => 30000,
            'registration_paid_at' => now(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function productPayload(array $attributes = []): array
    {
        return array_merge([
            'name' => 'Lacquer Bowl',
            'price' => 2000,
            'stock_quantity' => 10,
            'brand' => 'Bagan Craft',
            'condition' => Product::CONDITION_NEW,
            'weight_grams' => 450,
            'width_cm' => 12,
            'height_cm' => 8,
            'length_cm' => 12,
            'tags' => ['lacquer', 'handmade'],
            'warranty_info' => '6 months',
            'return_policy' => '7-day returns',
        ], $attributes);
    }

    public function test_sellers_can_save_product_details_and_a_sale_price(): void
    {
        $user = User::factory()->create();
        $this->joinShop($user);

        Sanctum::actingAs($user);

        $this->postJson('/api/vendor/products', $this->productPayload([
            'sale_price' => 1500,
            'sale_ends_at' => now()->addWeek()->toIso8601String(),
        ]))
            ->assertCreated()
            ->assertJsonPath('sale_price', 1500)
            ->assertJsonPath('on_sale', true)
            ->assertJsonPath('effective_price', 1500)
            ->assertJsonPath('brand', 'Bagan Craft')
            ->assertJsonPath('condition', Product::CONDITION_NEW)
            ->assertJsonPath('weight_grams', 450)
            ->assertJsonPath('dimensions.width_cm', 12)
            ->assertJsonPath('tags', ['lacquer', 'handmade'])
            ->assertJsonPath('warranty_info', '6 months')
            ->assertJsonPath('return_policy', '7-day returns');
    }

    public function test_sale_price_must_be_lower_than_the_regular_price(): void
    {
        $user = User::factory()->create();
        $this->joinShop($user);

        Sanctum::actingAs($user);

        $this->postJson('/api/vendor/products', $this->productPayload([
            'sale_price' => 2500,
        ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('sale_price');
    }

    public function test_cart_quote_and_order_use_the_sale_price_while_it_is_active(): void
    {
        $seller = User::factory()->create();
        $this->joinShop($seller);

        Sanctum::actingAs($seller);
        $productId = (int) $this->postJson('/api/vendor/products', $this->productPayload([
            'sale_price' => 1500,
            'sale_ends_at' => now()->addDay()->toIso8601String(),
        ]))->assertCreated()->json('id');

        $buyer = User::factory()->create();
        Sanctum::actingAs($buyer);

        $this->postJson('/api/shop/cart', ['product_id' => $productId, 'quantity' => 2])
            ->assertOk()
            ->assertJsonPath('subtotal', 3000);

        $this->postJson('/api/shop/checkout/quote')
            ->assertOk()
            ->assertJsonPath('data.subtotal', 3000)
            ->assertJsonPath('data.lines.0.unit_price', 1500);

        $this->postJson('/api/orders', [
            'shipping_address' => [
                'name' => 'Aung Aung',
                'phone' => '09777777777',
                'address' => 'No. 12, Bogyoke Road',
                'city' => 'Yangon',
            ],
        ])
            ->assertCreated()
            ->assertJsonPath('subtotal', 3000)
            ->assertJsonPath('items.0.unit_price', 1500);
    }

    public function test_expired_sale_prices_fall_back_to_the_regular_price(): void
    {
        $seller = User::factory()->create();
        $this->joinShop($seller);

        Sanctum::actingAs($seller);
        $productId = (int) $this->postJson('/api/vendor/products', $this->productPayload([
            'sale_price' => 1500,
            'sale_ends_at' => now()->subDay()->toIso8601String(),
        ]))->assertCreated()->json('id');

        $this->getJson('/api/shop/products/'.$productId)
            ->assertOk()
            ->assertJsonPath('on_sale', false)
            ->assertJsonPath('effective_price', 2000);

        $buyer = User::factory()->create();
        Sanctum::actingAs($buyer);

        $this->postJson('/api/shop/cart', ['product_id' => $productId, 'quantity' => 1])->assertOk();
        $this->postJson('/api/shop/checkout/quote')
            ->assertOk()
            ->assertJsonPath('data.subtotal', 2000);
    }

    public function test_sellers_can_upload_replace_and_remove_a_product_image(): void
    {
        Storage::fake('public');

        $user = User::factory()->create();
        $this->joinShop($user);

        Sanctum::actingAs($user);
        $productId = (int) $this->postJson('/api/vendor/products', $this->productPayload())
            ->assertCreated()
            ->json('id');

        $url = $this->post('/api/vendor/products/'.$productId.'/image', [
            'image' => UploadedFile::fake()->image('cover.png', 800, 600),
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->json('image_url');

        $this->assertNotNull($url);
        $this->assertStringContainsString('shop-products/'.$productId, $url);
        $this->assertCount(1, Storage::disk('public')->allFiles('shop-products/'.$productId));

        $this->post('/api/vendor/products/'.$productId.'/image', [
            'image' => UploadedFile::fake()->image('cover-2.jpg', 640, 480),
        ], ['Accept' => 'application/json'])->assertOk();

        $this->assertCount(1, Storage::disk('public')->allFiles('shop-products/'.$productId));

        $this->deleteJson('/api/vendor/products/'.$productId.'/image')
            ->assertOk()
            ->assertJsonPath('image_url', null);

        $this->assertSame([], Storage::disk('public')->allFiles('shop-products/'.$productId));
    }

    public function test_other_sellers_cannot_upload_a_product_image(): void
    {
        Storage::fake('public');

        $alice = User::factory()->create();
        $this->joinShop($alice);
        Sanctum::actingAs($alice);
        $productId = (int) $this->postJson('/api/vendor/products', $this->productPayload())
            ->assertCreated()
            ->json('id');

        $bob = User::factory()->create();
        $this->joinShop($bob);
        Sanctum::actingAs($bob);

        $this->post('/api/vendor/products/'.$productId.'/image', [
            'image' => UploadedFile::fake()->image('cover.png', 800, 600),
        ], ['Accept' => 'application/json'])->assertNotFound();
    }
}
