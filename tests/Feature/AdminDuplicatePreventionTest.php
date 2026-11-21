<?php

namespace Tests\Feature;

use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Models\ShopCategory;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\Wallet;
use Database\Seeders\AdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminDuplicatePreventionTest extends TestCase
{
    use RefreshDatabase;

    public function test_double_submitting_the_product_form_creates_one_product(): void
    {
        $admin = User::factory()->admin()->create();

        $payload = [
            'name' => 'Smart Watch',
            'price' => 75000,
            'stock_quantity' => 4,
            'is_active' => 1,
        ];

        $this->actingAs($admin)
            ->post(route('admin.shop.products.store'), $payload)
            ->assertRedirect(route('admin.shop.products.index'));

        $this->actingAs($admin)
            ->post(route('admin.shop.products.store'), $payload)
            ->assertRedirect();

        $this->assertSame(1, Product::query()->where('name', 'Smart Watch')->count());
    }

    public function test_double_submitting_the_category_form_creates_one_category(): void
    {
        $admin = User::factory()->admin()->create();

        $payload = ['name' => 'Gadgets', 'position' => 2, 'is_active' => 1];

        $this->actingAs($admin)->post(route('admin.shop.categories.store'), $payload)->assertRedirect();
        $this->actingAs($admin)->post(route('admin.shop.categories.store'), $payload)->assertRedirect();

        $this->assertSame(1, ShopCategory::query()->where('name', 'Gadgets')->count());
    }

    public function test_duplicate_category_names_are_rejected_instead_of_renamed(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->post(route('admin.shop.categories.store'), ['name' => 'Gadgets'])
            ->assertRedirect();

        $this->actingAs($admin)
            ->post(route('admin.shop.categories.store'), ['name' => ' gadgets '])
            ->assertSessionHasErrors('name');

        $this->assertSame(1, ShopCategory::query()->count());
        $this->assertSame(1, ShopCategory::query()->where('slug', 'gadgets')->count());
    }

    public function test_failed_validation_does_not_block_a_corrected_resubmission(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->post(route('admin.shop.products.store'), ['name' => '', 'price' => -5])
            ->assertSessionHasErrors(['name', 'price']);

        $this->actingAs($admin)
            ->post(route('admin.shop.products.store'), [
                'name' => 'Canvas Bag',
                'price' => 12000,
                'stock_quantity' => 2,
            ])
            ->assertRedirect(route('admin.shop.products.index'));

        $this->assertSame(1, Product::query()->where('name', 'Canvas Bag')->count());
    }

    public function test_double_submitting_a_wallet_adjustment_credits_only_once(): void
    {
        $admin = User::factory()->admin()->create();
        $customer = User::factory()->create();

        $wallet = Wallet::query()->create([
            'user_id' => $customer->id,
            'balance' => 0,
            'currency' => 'ATT',
        ]);

        $payload = [
            'type' => 'credit',
            'amount' => 5000,
            'description' => 'Goodwill credit',
        ];

        $this->actingAs($admin)->post(route('admin.wallets.adjust', $wallet), $payload)->assertRedirect();
        $this->actingAs($admin)->post(route('admin.wallets.adjust', $wallet), $payload)->assertRedirect();

        $this->assertSame(5000, $wallet->refresh()->balance);
        $this->assertSame(1, $wallet->transactions()->count());
    }

    public function test_admin_sidebar_renders_every_destination_once(): void
    {
        $admin = User::factory()->admin()->create();

        $html = $this->actingAs($admin)
            ->get(route('admin.dashboard'))
            ->assertOk()
            ->getContent();

        preg_match('/<nav class="nav"[^>]*>(.*?)<\/nav>/s', $html, $nav);

        $this->assertNotEmpty($nav[1] ?? null, 'Admin navigation was not rendered.');

        preg_match_all('/href="([^"]+)"/', $nav[1], $matches);

        $links = array_values(array_filter(
            $matches[1],
            fn (string $href) => str_contains($href, '/admin'),
        ));

        $this->assertSame($links, array_values(array_unique($links)));
        $this->assertContains(route('admin.dashboard'), $links);
        $this->assertContains(route('admin.calls.index'), $links);
        $this->assertContains(route('admin.settings.index'), $links);
    }

    public function test_admin_seeder_is_idempotent(): void
    {
        $this->seed(AdminSeeder::class);
        $this->seed(AdminSeeder::class);

        $admins = User::withTrashed()->where('is_admin', true)->get();

        $this->assertCount(1, $admins);
        $this->assertSame('tklinn@gmail.com', $admins->first()->email);
        $this->assertSame('+959900000001', $admins->first()->phone);
        $this->assertSame('admin', $admins->first()->username);
    }

    public function test_admin_seeder_promotes_an_existing_account_with_the_seed_phone(): void
    {
        $existing = User::factory()->create([
            'email' => 'owner@example.com',
            'phone' => '+959900000001',
            'name' => 'Existing Owner',
        ]);

        $this->seed(AdminSeeder::class);

        $this->assertSame(1, User::withTrashed()->count());
        $this->assertTrue($existing->refresh()->is_admin);
        $this->assertSame('tklinn@gmail.com', $existing->email);
    }
}
