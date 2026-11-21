<?php

namespace Tests\Feature;

use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Models\ShopCategory;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AdminProductFormTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->admin()->create();
    }

    public function test_create_page_renders_the_extended_form(): void
    {
        $admin = $this->admin();
        $vendor = Vendor::query()->create([
            'user_id' => User::factory()->create()->id,
            'name' => 'Golden Tea House',
            'slug' => 'golden-tea-house',
            'status' => Vendor::STATUS_ACTIVE,
            'commission_rate' => 10,
        ]);
        ShopCategory::query()->create(['name' => 'Bags', 'slug' => 'bags', 'position' => 0, 'is_active' => true]);

        $this->actingAs($admin)
            ->get(route('admin.shop.products.create'))
            ->assertOk()
            ->assertSee('Customer preview')
            ->assertSee('Sale price')
            ->assertSee('Digital delivery')
            ->assertSee('Upload image')
            ->assertSee('Shipping')
            ->assertSee('Golden Tea House')
            ->assertSee('Bags');
    }

    public function test_extended_fields_are_saved_on_create(): void
    {
        $admin = $this->admin();
        $vendor = Vendor::query()->create([
            'user_id' => User::factory()->create()->id,
            'name' => 'Golden Tea House',
            'slug' => 'golden-tea-house',
            'status' => Vendor::STATUS_ACTIVE,
            'commission_rate' => 10,
        ]);

        $this->actingAs($admin)
            ->post(route('admin.shop.products.store'), [
                'name' => 'Handwoven Tote',
                'price' => 25000,
                'sale_price' => 19900,
                'sale_ends_at' => now()->addWeek()->format('Y-m-d\TH:i'),
                'vendor_id' => $vendor->id,
                'brand' => 'Atutu Loom',
                'condition' => Product::CONDITION_NEW,
                'stock_quantity' => 12,
                'weight_grams' => 400,
                'width_cm' => 30,
                'height_cm' => 35,
                'length_cm' => 10,
                'tags' => 'handmade, cotton, tote, handmade',
                'warranty_info' => '6 months',
                'return_policy' => '7 days for damaged items',
                'is_active' => 1,
            ])
            ->assertRedirect(route('admin.shop.products.index'));

        $product = Product::query()->where('name', 'Handwoven Tote')->sole();

        $this->assertSame(19900, $product->sale_price);
        $this->assertNotNull($product->sale_ends_at);
        $this->assertSame($vendor->id, $product->vendor_id);
        $this->assertSame('Atutu Loom', $product->brand);
        $this->assertSame(12, $product->stock_quantity);
        $this->assertSame(400, $product->weight_grams);
        $this->assertSame(30, $product->width_cm);
        $this->assertSame(['handmade', 'cotton', 'tote'], $product->tags);
        $this->assertSame('6 months', $product->warranty_info);
        $this->assertSame('7 days for damaged items', $product->return_policy);
        $this->assertTrue($product->is_active);
    }

    public function test_sale_price_must_be_lower_than_the_price(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)
            ->post(route('admin.shop.products.store'), [
                'name' => 'Overpriced Sale',
                'price' => 10000,
                'sale_price' => 12000,
            ])
            ->assertSessionHasErrors('sale_price');

        $this->assertDatabaseMissing('products', ['name' => 'Overpriced Sale']);
    }

    public function test_rejected_digital_file_does_not_create_a_product(): void
    {
        Storage::fake('local');

        $admin = $this->admin();

        $this->actingAs($admin)
            ->post(route('admin.shop.products.store'), [
                'name' => 'Broken Track',
                'price' => 5000,
                'product_type' => Product::TYPE_MUSIC,
                'digital_file' => UploadedFile::fake()->create('track.wav', 500, 'audio/wav'),
            ])
            ->assertSessionHasErrors('digital_file');

        $this->assertDatabaseMissing('products', ['name' => 'Broken Track']);
    }

    public function test_music_upload_stores_the_file_and_ignores_stock(): void
    {
        Storage::fake('local');

        $admin = $this->admin();

        $this->actingAs($admin)
            ->post(route('admin.shop.products.store'), [
                'name' => 'Midnight Song',
                'price' => 3000,
                'product_type' => Product::TYPE_MUSIC,
                'duration_seconds' => 215,
                'stock_quantity' => 99,
                'digital_file' => UploadedFile::fake()->create('midnight.mp3', 300, 'audio/mpeg'),
            ])
            ->assertRedirect(route('admin.shop.products.index'));

        $product = Product::query()->where('name', 'Midnight Song')->sole();

        $this->assertNotNull($product->digital_path);
        $this->assertSame('midnight.mp3', $product->digital_file_name);
        $this->assertSame(215, $product->duration_seconds);
        $this->assertSame(0, $product->stock_quantity);
        Storage::disk('local')->assertExists($product->digital_path);
    }

    public function test_edit_page_prefills_extended_values(): void
    {
        $admin = $this->admin();
        $product = Product::query()->create([
            'name' => 'Vinyl Record',
            'slug' => 'vinyl-record',
            'price' => 45000,
            'sale_price' => 39000,
            'brand' => 'Retro Sound',
            'condition' => Product::CONDITION_REFURBISHED,
            'stock_quantity' => 3,
            'tags' => ['vinyl', 'music'],
            'warranty_info' => '3 months',
            'return_policy' => 'No returns',
            'is_active' => true,
        ]);

        $this->actingAs($admin)
            ->get(route('admin.shop.products.edit', $product))
            ->assertOk()
            ->assertSee('Vinyl Record')
            ->assertSee('value="39000"', false)
            ->assertSee('Retro Sound')
            ->assertSee('vinyl, music')
            ->assertSee('No returns')
            ->assertSee('3 months');
    }

    public function test_uploading_an_image_replaces_the_product_url_and_old_file(): void
    {
        Storage::fake('public');

        $admin = $this->admin();
        $product = Product::query()->create([
            'name' => 'Lacquer Box',
            'slug' => 'lacquer-box',
            'price' => 18000,
            'image_url' => 'https://cdn.atutu.test/box-legacy.jpg',
            'is_active' => true,
        ]);

        $this->actingAs($admin)
            ->put(route('admin.shop.products.update', $product), [
                'name' => 'Lacquer Box',
                'price' => 18000,
                'is_active' => 1,
                'image_url' => 'https://cdn.atutu.test/box-legacy.jpg',
                'image' => UploadedFile::fake()->image('box.png'),
            ])
            ->assertRedirect(route('admin.shop.products.index'));

        $product->refresh();

        $this->assertStringContainsString('shop-products/'.$product->id, (string) $product->image_url);
        $this->assertCount(1, Storage::disk('public')->allFiles('shop-products/'.$product->id));

        $this->actingAs($admin)
            ->put(route('admin.shop.products.update', $product), [
                'name' => 'Lacquer Box',
                'price' => 18000,
                'is_active' => 1,
                'image' => UploadedFile::fake()->image('box-lid.jpg'),
            ])
            ->assertRedirect(route('admin.shop.products.index'));

        $this->assertCount(1, Storage::disk('public')->allFiles('shop-products/'.$product->id));
    }

    public function test_uploading_an_image_while_creating_a_product_stores_it(): void
    {
        Storage::fake('public');

        $admin = $this->admin();

        $this->actingAs($admin)
            ->post(route('admin.shop.products.store'), [
                'name' => 'Bamboo Basket',
                'price' => 6000,
                'is_active' => 1,
                'image' => UploadedFile::fake()->image('basket.png'),
            ])
            ->assertRedirect(route('admin.shop.products.index'));

        $product = Product::query()->where('name', 'Bamboo Basket')->sole();

        $this->assertStringContainsString('shop-products/'.$product->id, (string) $product->image_url);
        $this->assertCount(1, Storage::disk('public')->allFiles('shop-products/'.$product->id));
    }

    public function test_uploaded_product_images_must_be_photos(): void
    {
        Storage::fake('public');

        $admin = $this->admin();
        $product = Product::query()->create([
            'name' => 'Vinyl Record',
            'slug' => 'vinyl-record',
            'price' => 45000,
            'is_active' => true,
        ]);

        $this->actingAs($admin)
            ->put(route('admin.shop.products.update', $product), [
                'name' => 'Vinyl Record',
                'price' => 45000,
                'is_active' => 1,
                'image' => UploadedFile::fake()->create('sleeve-notes.txt', 20, 'text/plain'),
            ])
            ->assertSessionHasErrors('image');

        $this->assertNull($product->refresh()->image_url);
        $this->assertSame([], Storage::disk('public')->allFiles('shop-products'));
    }
}
