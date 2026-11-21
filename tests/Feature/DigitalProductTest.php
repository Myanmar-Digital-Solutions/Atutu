<?php

namespace Tests\Feature;

use App\Modules\Shop\Models\Order;
use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DigitalProductTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @var list<string>
     */
    private array $storedFiles = [];

    protected function tearDown(): void
    {
        Storage::disk((string) config('atutu.shop.digital_disk', 'local'))->delete($this->storedFiles);

        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function digitalProduct(string $type = Product::TYPE_MUSIC, array $attributes = []): Product
    {
        $extension = $type === Product::TYPE_MUSIC ? 'mp3' : 'pdf';
        $path = 'shop-digital/tests/'.uniqid().'.'.$extension;
        Storage::disk((string) config('atutu.shop.digital_disk', 'local'))->put($path, 'test-digital-payload');
        $this->storedFiles[] = $path;

        return Product::query()->create(array_merge([
            'name' => $type === Product::TYPE_MUSIC ? 'Mandalay Nights' : 'Burmese Cookbook',
            'slug' => 'digital-'.uniqid(),
            'sku' => 'DIG-'.uniqid(),
            'product_type' => $type,
            'price' => 3000,
            'currency' => 'ATT',
            'stock_quantity' => 0,
            'digital_path' => $path,
            'digital_file_name' => 'sample.'.$extension,
            'digital_mime' => $type === Product::TYPE_MUSIC ? 'audio/mpeg' : 'application/pdf',
            'digital_size' => 20,
            'is_active' => true,
        ], $attributes));
    }

    private function physicalProduct(): Product
    {
        return Product::query()->create([
            'name' => 'Cotton Tote',
            'slug' => 'tote-'.uniqid(),
            'sku' => 'SKU-'.uniqid(),
            'product_type' => Product::TYPE_PHYSICAL,
            'price' => 2000,
            'currency' => 'ATT',
            'stock_quantity' => 5,
            'is_active' => true,
        ]);
    }

    private function fundWallet(User $user, int $amount): void
    {
        Sanctum::actingAs($user);

        $method = (int) $this->postJson('/api/payment-methods', [
            'type' => 'card',
            'card_number' => '4242424242424242',
            'exp_month' => 12,
            'exp_year' => now()->year + 2,
            'cvv' => '123',
        ])->assertCreated()->json('id');

        $this->postJson('/api/wallet/topups', [
            'amount' => $amount,
            'payment_method_id' => $method,
        ])->assertCreated();
    }

    private function joinShop(User $user): Vendor
    {
        $slug = 'music-shop-'.Str::lower(Str::random(6));

        return Vendor::query()->create([
            'user_id' => $user->id,
            'name' => 'Music Shop '.$slug,
            'slug' => $slug,
            'phone' => '09123456789',
            'viber' => '09123456789',
            'facebook' => 'https://facebook.com/'.$slug,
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

    public function test_catalog_filters_digital_types_without_exposing_storage_paths(): void
    {
        $user = User::factory()->create();
        $track = $this->digitalProduct(Product::TYPE_MUSIC);
        $this->digitalProduct(Product::TYPE_EBOOK);
        $this->physicalProduct();

        Sanctum::actingAs($user);

        $response = $this->getJson('/api/shop/products?type=music')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $track->id)
            ->assertJsonPath('data.0.type', 'music')
            ->assertJsonPath('data.0.is_digital', true)
            ->assertJsonPath('data.0.digital.format', 'mp3')
            ->assertJsonPath('data.0.in_stock', true);

        $this->assertArrayNotHasKey('digital_path', $response->json('data.0'));
        $this->assertNull($response->json('data.0.stock_quantity'));
    }

    public function test_catalog_in_stock_filter_includes_digital_products_with_a_file(): void
    {
        $track = $this->digitalProduct(Product::TYPE_MUSIC);
        $book = $this->digitalProduct(Product::TYPE_EBOOK);
        $missingFile = $this->digitalProduct(Product::TYPE_MUSIC, ['digital_path' => null]);
        $physical = $this->physicalProduct();
        $soldOut = Product::query()->create([
            'name' => 'Sold Out Tote',
            'slug' => 'sold-out-tote-'.uniqid(),
            'sku' => 'SKU-'.uniqid(),
            'product_type' => Product::TYPE_PHYSICAL,
            'price' => 2000,
            'currency' => 'ATT',
            'stock_quantity' => 0,
            'is_active' => true,
        ]);

        Sanctum::actingAs(User::factory()->create());

        $ids = array_column(
            $this->getJson('/api/shop/products?in_stock=1')
                ->assertOk()
                ->json('data'),
            'id',
        );

        $this->assertContains($track->id, $ids);
        $this->assertContains($book->id, $ids);
        $this->assertContains($physical->id, $ids);
        $this->assertNotContains($missingFile->id, $ids);
        $this->assertNotContains($soldOut->id, $ids);
        $this->assertCount(3, $ids);
    }

    public function test_buyer_gets_signed_stream_url_only_after_a_paid_digital_order(): void
    {
        $user = User::factory()->create();
        $track = $this->digitalProduct(Product::TYPE_MUSIC, ['price' => 3000]);

        $this->fundWallet($user, 10000);
        Sanctum::actingAs($user);

        $this->getJson('/api/shop/products/'.$track->id.'/access')
            ->assertOk()
            ->assertJsonPath('owned', false)
            ->assertJsonPath('stream_url', null);

        $cart = $this->postJson('/api/shop/cart', [
            'product_id' => $track->id,
            'quantity' => 5,
        ])->assertOk()->json();

        $this->assertSame(1, $cart['items'][0]['quantity']);
        $this->assertSame(0, $cart['shipping_fee']);

        $order = $this->postJson('/api/orders', [
            'use_wallet' => true,
        ])->assertCreated()
            ->assertJsonPath('status', Order::STATUS_COMPLETED)
            ->assertJsonPath('payment_status', Order::PAYMENT_PAID)
            ->assertJsonPath('shipping_fee', 0)
            ->assertJsonPath('total', 3000)
            ->assertJsonPath('items.0.product_type', 'music')
            ->json();

        $this->assertDatabaseCount('vendor_shipments', 0);

        $access = $this->getJson('/api/shop/products/'.$track->id.'/access')
            ->assertOk()
            ->assertJsonPath('owned', true)
            ->assertJsonPath('can_stream', true)
            ->assertJsonPath('can_download', true)
            ->json();

        $this->assertStringContainsString('/storage/', (string) $access['stream_url']);

        $this->getJson('/api/shop/library')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.product.id', $track->id)
            ->assertJsonPath('data.0.access.owned', true);

        $this->assertSame(0, $track->fresh()->stock_quantity);
        $this->assertSame(Order::STATUS_COMPLETED, $order['status']);
    }

    public function test_ebook_access_is_revoked_when_the_order_is_cancelled(): void
    {
        $user = User::factory()->create();
        $book = $this->digitalProduct(Product::TYPE_EBOOK);

        Sanctum::actingAs($user);

        $this->postJson('/api/shop/cart', ['product_id' => $book->id])->assertOk();

        $order = $this->postJson('/api/orders', [])->assertCreated()
            ->assertJsonPath('status', Order::STATUS_PENDING)
            ->assertJsonPath('payment_status', Order::PAYMENT_UNPAID)
            ->json();

        $this->getJson('/api/shop/products/'.$book->id.'/access')
            ->assertOk()
            ->assertJsonPath('owned', false);

        $this->postJson('/api/orders/'.$order['id'].'/cancel')->assertOk();

        $this->getJson('/api/shop/library')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_vendor_can_upload_an_mp3_for_a_music_product(): void
    {
        $user = User::factory()->create();
        $this->joinShop($user);
        Sanctum::actingAs($user);

        $product = $this->postJson('/api/vendor/products', [
            'name' => 'Acoustic Sessions',
            'price' => 4500,
            'product_type' => 'music',
            'stock_quantity' => 0,
        ])->assertCreated()
            ->assertJsonPath('type', 'music')
            ->assertJsonPath('in_stock', false)
            ->json();

        $this->post('/api/vendor/products/'.$product['id'].'/file', [
            'file' => UploadedFile::fake()->create('sessions.mp3', 128, 'audio/mpeg'),
            'duration_seconds' => 184,
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('in_stock', true)
            ->assertJsonPath('digital.format', 'mp3')
            ->assertJsonPath('digital.duration_seconds', 184);

        $stored = Product::query()->findOrFail($product['id']);
        $this->assertNotNull($stored->digital_path);
        $this->storedFiles[] = $stored->digital_path;

        $this->post('/api/vendor/products/'.$product['id'].'/file', [
            'file' => UploadedFile::fake()->create('cover.pdf', 64, 'application/pdf'),
        ], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('file');
    }
}
