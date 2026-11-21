<?php

namespace Tests\Feature;

use App\Modules\Settings\Services\SettingsConfigurator;
use App\Modules\Shop\Models\Order;
use App\Modules\Shop\Models\OrderItem;
use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\Wallet;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class VendorShopTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Seed an already-approved shop directly; the application flow is covered
     * by SellerApplicationTest.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function joinShop(User $user, array $attributes = []): Vendor
    {
        $name = (string) ($attributes['name'] ?? 'Aung Handmade');
        $base = Str::slug($name) ?: 'shop';
        $slug = $base;
        $suffix = 2;

        while (Vendor::query()->where('slug', $slug)->exists()) {
            $slug = $base.'-'.$suffix++;
        }

        return Vendor::query()->create(array_merge([
            'user_id' => $user->id,
            'name' => $name,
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
        ], $attributes));
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function applicationPayload(array $attributes = []): array
    {
        return array_merge([
            'name' => 'Aung Handmade',
            'phone' => '09123456789',
            'viber' => '09123456789',
            'facebook' => 'https://facebook.com/aunghandmade',
            'address' => 'No. 12, Bogyoke Road',
            'city' => 'Yangon',
            'nrc_number' => '12/ABC(N)123456',
            'seller_policy' => '1',
            'nrc' => UploadedFile::fake()->image('nrc.jpg', 800, 600),
        ], $attributes);
    }

    private function sellerProduct(User $user, array $attributes = []): Product
    {
        Sanctum::actingAs($user);

        $id = (int) $this->postJson('/api/vendor/products', array_merge([
            'name' => 'Lacquer Bowl',
            'price' => 2000,
            'stock_quantity' => 10,
        ], $attributes))
            ->assertCreated()
            ->json('id');

        return Product::query()->findOrFail($id);
    }

    private function paymentMethod(User $user): int
    {
        Sanctum::actingAs($user);

        return (int) $this->postJson('/api/payment-methods', [
            'type' => 'card',
            'card_number' => '4242424242424242',
            'exp_month' => 12,
            'exp_year' => now()->year + 2,
            'cvv' => '123',
        ])->assertCreated()->json('id');
    }

    private function fundWallet(User $user, int $amount): void
    {
        $method = $this->paymentMethod($user);

        $this->postJson('/api/wallet/topups', [
            'amount' => $amount,
            'payment_method_id' => $method,
        ])->assertCreated();
    }

    /**
     * @return array<string, mixed>
     */
    private function shipping(): array
    {
        return [
            'name' => 'Aung Aung',
            'phone' => '09777777777',
            'address' => 'No. 12, Bogyoke Road',
            'city' => 'Yangon',
        ];
    }

    public function test_any_user_can_apply_as_a_vendor_and_edit_their_shop(): void
    {
        Storage::fake('local');

        $user = User::factory()->create();

        Sanctum::actingAs($user);

        $this->getJson('/api/vendor')->assertOk()->assertJsonPath('data', null);

        $this->fundWallet($user, 30000);

        $this->post('/api/vendor', $this->applicationPayload(), ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.name', 'Aung Handmade')
            ->assertJsonPath('data.status', Vendor::STATUS_PENDING)
            ->assertJsonPath('data.commission_rate', 10)
            ->assertJsonPath('data.slug', 'aung-handmade')
            ->assertJsonPath('data.registration.has_paid', true)
            ->assertJsonPath('data.registration.fee', 30000);

        $this->postJson('/api/vendor', ['name' => 'Another Shop'])->assertStatus(409);

        $this->patchJson('/api/vendor', [
            'name' => 'Aung Home Goods',
            'description' => 'Handmade homeware from Yangon.',
            'phone' => '09123456789',
        ])
            ->assertOk()
            ->assertJsonPath('data.name', 'Aung Home Goods')
            ->assertJsonPath('data.phone', '09123456789');

        $this->getJson('/api/vendor')
            ->assertOk()
            ->assertJsonPath('data.slug', 'aung-handmade')
            ->assertJsonPath('data.stats.orders_count', 0);
    }

    public function test_vendors_can_store_shop_address_and_payout_details(): void
    {
        $user = User::factory()->create();

        $shop = $this->joinShop($user, [
            'address' => 'No. 12, Bogyoke Road',
            'city' => 'Yangon',
            'payout_method' => Vendor::PAYOUT_KBZPAY,
            'payout_account_name' => 'Aung Aung',
            'payout_account_number' => '09123456789',
        ]);

        $this->assertSame('Yangon', $shop->city);
        $this->assertSame(Vendor::PAYOUT_KBZPAY, $shop->payout_method);

        Sanctum::actingAs($user);

        $this->getJson('/api/vendor')
            ->assertOk()
            ->assertJsonPath('data.address', 'No. 12, Bogyoke Road')
            ->assertJsonPath('data.city', 'Yangon')
            ->assertJsonPath('data.payout.method', Vendor::PAYOUT_KBZPAY)
            ->assertJsonPath('data.payout.account_name', 'Aung Aung')
            ->assertJsonPath('data.payout.account_number', '09123456789');

        // A payout account needs an account number for wallet providers.
        $this->patchJson('/api/vendor', [
            'name' => 'Aung Handmade',
            'payout_method' => Vendor::PAYOUT_WAVEPAY,
        ])->assertStatus(422)->assertJsonValidationErrors([
            'payout_account_name',
            'payout_account_number',
        ]);

        // Public shoppers can see where the shop is, but never payout details.
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/shop/vendors/'.$shop->slug)
            ->assertOk()
            ->assertJsonPath('data.city', 'Yangon')
            ->assertJsonPath('data.address', 'No. 12, Bogyoke Road')
            ->assertJsonMissingPath('data.payout');
    }

    public function test_switching_to_wallet_payout_clears_provider_accounts(): void
    {
        $user = User::factory()->create();
        $shop = $this->joinShop($user, [
            'payout_method' => Vendor::PAYOUT_KBZPAY,
            'payout_account_name' => 'Aung Aung',
            'payout_account_number' => '09123456789',
        ]);

        Sanctum::actingAs($user);

        $this->patchJson('/api/vendor', [
            'name' => 'Aung Handmade',
            'payout_method' => Vendor::PAYOUT_WALLET,
        ])
            ->assertOk()
            ->assertJsonPath('data.payout.method', Vendor::PAYOUT_WALLET)
            ->assertJsonPath('data.payout.account_name', null)
            ->assertJsonPath('data.payout.account_number', null);

        $shop->refresh();
        $this->assertNull($shop->payout_account_name);
        $this->assertNull($shop->payout_account_number);
    }

    public function test_vendors_can_upload_and_remove_their_shop_logo(): void
    {
        Storage::fake('public');

        $user = User::factory()->create();
        $shop = $this->joinShop($user);

        Sanctum::actingAs($user);

        $url = $this->post('/api/vendor/logo', [
            'logo' => UploadedFile::fake()->image('shop-logo.png', 512, 512),
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->json('data.logo_url');

        $this->assertNotNull($url);
        $this->assertStringContainsString('shop-logos/'.$shop->id, $url);
        $this->assertSame($url, $shop->refresh()->logo_url);
        $this->assertCount(1, Storage::disk('public')->allFiles('shop-logos/'.$shop->id));

        // Replacing the logo deletes the previous file.
        $this->post('/api/vendor/logo', [
            'logo' => UploadedFile::fake()->image('new-logo.jpg', 256, 256),
        ], ['Accept' => 'application/json'])->assertOk();

        $this->assertCount(1, Storage::disk('public')->allFiles('shop-logos/'.$shop->id));

        $this->deleteJson('/api/vendor/logo')
            ->assertOk()
            ->assertJsonPath('data.logo_url', null);

        $this->assertNull($shop->refresh()->logo_url);
        $this->assertSame([], Storage::disk('public')->allFiles('shop-logos/'.$shop->id));
    }

    public function test_vendors_can_manage_only_their_own_products(): void
    {
        $alice = User::factory()->create();
        $bob = User::factory()->create();

        $shop = $this->joinShop($alice);
        $product = $this->sellerProduct($alice, ['stock_quantity' => 4]);

        $this->assertSame($shop->id, $product->vendor_id);

        Sanctum::actingAs($alice);

        $this->getJson('/api/vendor/products')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $product->id)
            ->assertJsonPath('data.0.vendor.name', 'Aung Handmade');

        $this->patchJson('/api/vendor/products/'.$product->id, [
            'name' => 'Polished Lacquer Bowl',
            'price' => 2500,
            'stock_quantity' => 2,
            'is_active' => false,
        ])
            ->assertOk()
            ->assertJsonPath('name', 'Polished Lacquer Bowl')
            ->assertJsonPath('price', 2500)
            ->assertJsonPath('is_active', false);

        Sanctum::actingAs($bob);
        $this->postJson('/api/vendor/products', [
            'name' => 'Not mine',
            'price' => 100,
            'stock_quantity' => 1,
        ])->assertForbidden();

        $this->joinShop($bob, ['name' => 'Bob Bags']);

        Sanctum::actingAs($bob);
        $this->patchJson('/api/vendor/products/'.$product->id, [
            'name' => 'Hijacked',
            'price' => 1,
            'stock_quantity' => 1,
        ])->assertNotFound();

        Sanctum::actingAs($alice);
        $this->deleteJson('/api/vendor/products/'.$product->id)->assertNoContent();
        $this->assertSoftDeleted('products', ['id' => $product->id]);
    }

    public function test_catalog_filters_by_vendor_and_hides_suspended_shops(): void
    {
        $alice = User::factory()->create();
        $bob = User::factory()->create();

        $shop = $this->joinShop($alice, ['name' => 'Aung Handmade']);
        $listed = $this->sellerProduct($alice, ['name' => 'Lacquer Bowl']);

        $this->joinShop($bob, ['name' => 'Bob Bags']);
        $other = $this->sellerProduct($bob, ['name' => 'Canvas Tote']);

        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/shop/products?vendor='.$shop->slug)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $listed->id)
            ->assertJsonPath('data.0.vendor.name', 'Aung Handmade');

        $this->getJson('/api/shop/vendors/'.$shop->slug)
            ->assertOk()
            ->assertJsonPath('data.name', 'Aung Handmade')
            ->assertJsonCount(1, 'data.products');

        $shop->forceFill(['status' => Vendor::STATUS_SUSPENDED])->save();

        $this->getJson('/api/shop/products')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $other->id);

        $this->getJson('/api/shop/products/'.$listed->id)->assertNotFound();
        $this->getJson('/api/shop/vendors/'.$shop->slug)->assertNotFound();

        Sanctum::actingAs($alice);
        $this->postJson('/api/vendor/products', [
            'name' => 'Hidden attempt',
            'price' => 100,
            'stock_quantity' => 1,
        ])->assertForbidden();
    }

    public function test_checkout_splits_commission_and_credits_vendor_wallet(): void
    {
        $buyer = User::factory()->create();
        $seller = User::factory()->create();

        $shop = $this->joinShop($seller);
        $shop->forceFill(['commission_rate' => 10])->save();

        $product = $this->sellerProduct($seller, ['price' => 2000, 'stock_quantity' => 10]);

        $this->fundWallet($buyer, 10000);

        Sanctum::actingAs($buyer);
        $this->postJson('/api/shop/cart', [
            'product_id' => $product->id,
            'quantity' => 2,
        ])->assertOk();

        $orderId = (int) $this->postJson('/api/orders', [
            'shipping_address' => $this->shipping(),
            'use_wallet' => true,
        ])->assertCreated()
            ->assertJsonPath('total', 4000)
            ->json('id');

        $item = OrderItem::query()->where('order_id', $orderId)->firstOrFail();
        $this->assertSame($shop->id, $item->vendor_id);
        $this->assertSame(400, $item->commission_amount);
        $this->assertSame(3600, $item->vendor_amount);
        $this->assertSame(OrderItem::PAYOUT_CREDITED, $item->payout_status);

        $this->assertSame(3600, (int) Wallet::query()->where('user_id', $seller->id)->value('balance'));
        $this->assertSame(6000, (int) Wallet::query()->where('user_id', $buyer->id)->value('balance'));

        $this->assertDatabaseHas('wallet_transactions', [
            'user_id' => $seller->id,
            'type' => WalletTransaction::TYPE_CREDIT,
            'reason' => WalletTransaction::REASON_VENDOR_SALE,
            'amount' => 3600,
        ]);

        Sanctum::actingAs($seller);

        $this->getJson('/api/vendor/orders')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $orderId)
            ->assertJsonPath('data.0.vendor_subtotal', 4000)
            ->assertJsonPath('data.0.vendor_commission', 400)
            ->assertJsonPath('data.0.vendor_earnings', 3600)
            ->assertJsonPath('data.0.items.0.payout_status', OrderItem::PAYOUT_CREDITED);

        $this->getJson('/api/vendor/orders/'.$orderId)->assertOk();

        $this->getJson('/api/vendor')
            ->assertOk()
            ->assertJsonPath('data.stats.earnings', 3600)
            ->assertJsonPath('data.stats.wallet_balance', 3600);
    }

    public function test_orders_are_visible_only_to_the_vendors_that_sold_them(): void
    {
        $buyer = User::factory()->create();
        $alice = User::factory()->create();
        $bob = User::factory()->create();

        $this->joinShop($alice, ['name' => 'Aung Handmade']);
        $bobShop = $this->joinShop($bob, ['name' => 'Bob Bags']);

        $bowl = $this->sellerProduct($alice, ['name' => 'Lacquer Bowl', 'price' => 1000]);
        $tote = $this->sellerProduct($bob, ['name' => 'Canvas Tote', 'price' => 500]);

        $this->fundWallet($buyer, 10000);

        Sanctum::actingAs($buyer);
        $this->postJson('/api/shop/cart', ['product_id' => $bowl->id, 'quantity' => 1])->assertOk();
        $this->postJson('/api/shop/cart', ['product_id' => $tote->id, 'quantity' => 1])->assertOk();

        $orderId = (int) $this->postJson('/api/orders', [
            'shipping_address' => $this->shipping(),
            'use_wallet' => true,
        ])->assertCreated()->json('id');

        $this->assertSame(2, OrderItem::query()->where('order_id', $orderId)->count());

        Sanctum::actingAs($alice);
        $this->getJson('/api/vendor/orders')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.vendor_subtotal', 1000)
            ->assertJsonCount(1, 'data.0.items')
            ->assertJsonPath('data.0.items.0.name', 'Lacquer Bowl');

        Sanctum::actingAs($bob);
        $this->getJson('/api/vendor/orders')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.vendor_subtotal', 500);

        $this->assertSame($bobShop->id, OrderItem::query()
            ->where('order_id', $orderId)
            ->where('name', 'Canvas Tote')
            ->value('vendor_id'));
    }

    public function test_cancelling_a_paid_order_reverses_vendor_earnings(): void
    {
        $buyer = User::factory()->create();
        $seller = User::factory()->create();

        $this->joinShop($seller);
        $product = $this->sellerProduct($seller, ['price' => 1000, 'stock_quantity' => 5]);

        $this->fundWallet($buyer, 5000);

        Sanctum::actingAs($buyer);
        $this->postJson('/api/shop/cart', ['product_id' => $product->id, 'quantity' => 1])->assertOk();
        $orderId = (int) $this->postJson('/api/orders', [
            'shipping_address' => $this->shipping(),
            'use_wallet' => true,
        ])->assertCreated()->json('id');

        $this->assertSame(900, (int) Wallet::query()->where('user_id', $seller->id)->value('balance'));

        $this->postJson('/api/orders/'.$orderId.'/cancel')
            ->assertOk()
            ->assertJsonPath('status', Order::STATUS_CANCELLED);

        $this->assertSame(0, (int) Wallet::query()->where('user_id', $seller->id)->value('balance'));
        $this->assertDatabaseHas('order_items', [
            'order_id' => $orderId,
            'vendor_id' => Vendor::query()->where('user_id', $seller->id)->value('id'),
            'payout_status' => OrderItem::PAYOUT_REVERSED,
        ]);
        $this->assertDatabaseHas('wallet_transactions', [
            'user_id' => $seller->id,
            'type' => WalletTransaction::TYPE_DEBIT,
            'reason' => WalletTransaction::REASON_VENDOR_REVERSAL,
            'amount' => 900,
        ]);
    }

    public function test_admin_can_suspend_a_shop_and_override_commission(): void
    {
        $seller = User::factory()->create();
        $shop = $this->joinShop($seller);

        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $this->get(route('admin.vendors.index'))->assertOk()->assertSee('Aung Handmade');
        $this->get(route('admin.vendors.show', $shop))->assertOk();

        $this->post(route('admin.vendors.commission', $shop), ['commission_rate' => 15])
            ->assertRedirect();

        $this->assertSame(15, $shop->refresh()->commission_rate);

        $this->post(route('admin.vendors.status', $shop), ['status' => Vendor::STATUS_SUSPENDED])
            ->assertRedirect();

        $this->assertSame(Vendor::STATUS_SUSPENDED, $shop->refresh()->status);

        $this->post(route('admin.vendors.status', $shop), ['status' => Vendor::STATUS_ACTIVE])
            ->assertRedirect();

        $this->assertSame(Vendor::STATUS_ACTIVE, $shop->refresh()->status);
    }

    public function test_admin_can_edit_a_shop_profile(): void
    {
        $shop = $this->joinShop(User::factory()->create());

        $this->actingAs(User::factory()->admin()->create());

        $this->get(route('admin.vendors.edit', $shop))
            ->assertOk()
            ->assertSee('Aung Handmade');

        $this->put(route('admin.vendors.update', $shop), [
            'name' => 'Aung Handmade Co.',
            'description' => 'Updated by admin.',
            'phone' => '09987654321',
            'viber' => '09987654321',
            'facebook' => 'facebook.com/aunghandmade',
            'address' => 'No. 24, Bogyoke Road',
            'city' => 'Mandalay',
            'nrc_number' => '12/ABC(N)654321',
            'payout_method' => Vendor::PAYOUT_KBZPAY,
            'payout_account_name' => 'Aung Aung',
            'payout_account_number' => '09987654321',
            'shipping_fee' => 1500,
            'free_shipping_threshold' => 50000,
            'delivery_note' => 'Ships within 2 days',
        ])->assertRedirect(route('admin.vendors.show', $shop));

        $shop->refresh();

        $this->assertSame('Aung Handmade Co.', $shop->name);
        $this->assertSame('https://facebook.com/aunghandmade', $shop->facebook);
        $this->assertSame('Mandalay', $shop->city);
        $this->assertSame(Vendor::PAYOUT_KBZPAY, $shop->payout_method);
        $this->assertSame('Aung Aung', $shop->payout_account_name);
        $this->assertSame(1500, $shop->shipping_fee);
        $this->assertSame(50000, $shop->free_shipping_threshold);

        // Switching back to the wallet clears provider account details.
        $this->put(route('admin.vendors.update', $shop), [
            'name' => 'Aung Handmade Co.',
            'payout_method' => Vendor::PAYOUT_WALLET,
        ])->assertRedirect(route('admin.vendors.show', $shop));

        $shop->refresh();

        $this->assertSame(Vendor::PAYOUT_WALLET, $shop->payout_method);
        $this->assertNull($shop->payout_account_name);
        $this->assertNull($shop->payout_account_number);
    }

    public function test_admin_can_bulk_manage_and_verify_shops(): void
    {
        $first = $this->joinShop(User::factory()->create(), [
            'name' => 'Mandalay Pottery',
            'payout_method' => Vendor::PAYOUT_WALLET,
        ]);
        $second = $this->joinShop(User::factory()->create(), [
            'name' => 'Bagan Lacquer',
            'payout_method' => Vendor::PAYOUT_WALLET,
        ]);
        $ids = [$first->id, $second->id];

        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $this->post(route('admin.vendors.bulk'), ['action' => 'suspend', 'ids' => $ids])
            ->assertRedirect();

        foreach ([$first, $second] as $shop) {
            $this->assertSame(Vendor::STATUS_SUSPENDED, $shop->refresh()->status);
        }

        $this->post(route('admin.vendors.bulk'), ['action' => 'verify', 'ids' => $ids])
            ->assertRedirect();

        foreach ([$first, $second] as $shop) {
            $this->assertTrue((bool) $shop->refresh()->is_verified);
        }

        $this->post(route('admin.vendors.verification', $first))->assertRedirect();
        $this->assertFalse((bool) $first->refresh()->is_verified);

        $this->flushSession();

        $this->get(route('admin.vendors.index', [
            'verified' => 'verified',
            'link' => 'unlinked',
            'payout' => 'wallet',
            'sort' => 'revenue',
        ]))
            ->assertOk()
            ->assertSee('Bagan Lacquer')
            ->assertDontSee('Mandalay Pottery');
    }

    public function test_admin_platform_fee_applies_to_sales_and_posts_platform_revenue(): void
    {
        $buyer = User::factory()->create();
        $seller = User::factory()->create();

        $shop = $this->joinShop($seller, ['commission_rate' => null]);
        $this->assertNull($shop->commission_rate);

        $product = $this->sellerProduct($seller, ['price' => 1000, 'stock_quantity' => 5]);
        $this->fundWallet($buyer, 5000);

        $this->actingAs(User::factory()->admin()->create())
            ->put(route('admin.settings.update', 'shop'), [
                'settings' => [
                    'platform_fee_percent' => '12',
                    'currency' => 'ATT',
                    'store_name' => 'ATUTU',
                    'shipping_fee' => '0',
                    'max_quantity' => '99',
                    'registration_fee' => '30000',
                    'digital_url_ttl' => '3600',
                    'digital_max_kb' => '102400',
                ],
            ])
            ->assertRedirect(route('admin.settings.show', 'shop'))
            ->assertSessionHasNoErrors();

        app(SettingsConfigurator::class)->apply();
        $this->assertSame(12, config('atutu.shop.platform_fee_percent'));

        Sanctum::actingAs($buyer);
        $this->postJson('/api/shop/cart', ['product_id' => $product->id, 'quantity' => 2])->assertOk();

        $orderId = (int) $this->postJson('/api/orders', [
            'shipping_address' => $this->shipping(),
            'use_wallet' => true,
        ])->assertCreated()->json('id');

        $item = OrderItem::query()->where('order_id', $orderId)->sole();
        $this->assertSame(240, $item->commission_amount);
        $this->assertSame(1760, $item->vendor_amount);
        $this->assertSame(1760, (int) Wallet::query()->where('user_id', $seller->id)->value('balance'));

        $wallets = app(WalletService::class);
        $this->assertSame(240, (int) $wallets->system(WalletService::ACCOUNT_PLATFORM_REVENUE)->balance);
        $this->assertSame(0, (int) Wallet::query()->sum('balance'));

        $this->postJson('/api/orders/'.$orderId.'/cancel')
            ->assertOk()
            ->assertJsonPath('status', Order::STATUS_CANCELLED);

        $this->assertSame(0, (int) $wallets->system(WalletService::ACCOUNT_PLATFORM_REVENUE)->balance);
        $this->assertSame(0, (int) Wallet::query()->sum('balance'));
    }

    public function test_admin_can_reset_a_vendor_to_the_platform_fee(): void
    {
        $seller = User::factory()->create();
        $shop = $this->joinShop($seller);
        $shop->forceFill(['commission_rate' => 18])->save();

        $this->actingAs(User::factory()->admin()->create())
            ->post(route('admin.vendors.commission', $shop), ['commission_rate' => ''])
            ->assertRedirect();

        $this->assertNull($shop->refresh()->commission_rate);
        $this->assertSame(Vendor::platformFeePercent(), $shop->effectiveCommissionRate());
    }
}
