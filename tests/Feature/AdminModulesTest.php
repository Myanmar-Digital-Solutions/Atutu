<?php

namespace Tests\Feature;

use App\Modules\Devices\Models\Device;
use App\Modules\Devices\Models\DeviceEvent;
use App\Modules\Devices\Models\DeviceLocation;
use App\Modules\Moments\Models\Moment;
use App\Modules\Payments\Models\Payment;
use App\Modules\Reports\Models\Report;
use App\Modules\Security\Models\AuditLog;
use App\Modules\Shop\Models\Order;
use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Models\ProductReview;
use App\Modules\Shop\Models\ShopCategory;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\Wallet;
use App\Modules\Wallet\Models\WalletTransaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminModulesTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function admin(array $attributes = []): User
    {
        return User::factory()->admin()->create(array_merge([
            'name' => 'Admin',
        ], $attributes));
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function product(array $attributes = []): Product
    {
        return Product::query()->create(array_merge([
            'name' => 'Canvas Bag',
            'slug' => 'canvas-bag-'.uniqid(),
            'sku' => 'SKU-'.uniqid(),
            'price' => 2500,
            'currency' => 'MMK',
            'stock_quantity' => 5,
            'is_active' => true,
        ], $attributes));
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function order(User $user, array $attributes = []): Order
    {
        return Order::query()->create(array_merge([
            'user_id' => $user->id,
            'number' => 'AT-TEST-'.uniqid(),
            'status' => Order::STATUS_PENDING,
            'payment_status' => Order::PAYMENT_UNPAID,
            'subtotal' => 2500,
            'shipping_fee' => 0,
            'total' => 2500,
            'currency' => 'ATT',
            'shipping_address' => [
                'name' => 'Aung Aung',
                'phone' => '09777777777',
                'address' => 'No. 12, Bogyoke Road',
                'city' => 'Yangon',
            ],
            'placed_at' => now(),
        ], $attributes));
    }

    private function seedModules(User $customer): array
    {
        $category = ShopCategory::query()->create([
            'name' => 'Bags',
            'slug' => 'bags',
            'position' => 0,
            'is_active' => true,
        ]);

        $product = $this->product(['shop_category_id' => $category->id]);

        $order = $this->order($customer);
        $order->items()->create([
            'product_id' => $product->id,
            'name' => $product->name,
            'sku' => $product->sku,
            'unit_price' => 2500,
            'quantity' => 1,
            'line_total' => 2500,
        ]);

        $payment = Payment::query()->create([
            'user_id' => $customer->id,
            'gateway' => 'mock',
            'gateway_reference' => 'mock_ref_admin_'.uniqid(),
            'amount' => 2500,
            'currency' => 'ATT',
            'status' => Payment::STATUS_SUCCEEDED,
            'description' => 'Order payment',
            'paid_at' => now(),
        ]);

        $wallet = Wallet::query()->create([
            'user_id' => $customer->id,
            'balance' => 2500,
            'currency' => 'ATT',
        ]);

        $device = Device::query()->create([
            'user_id' => $customer->id,
            'install_id' => 'install-admin-0001',
            'platform' => 'android',
            'device_name' => 'Pixel 8',
            'device_model' => 'Pixel 8 Pro',
            'manufacturer' => 'Google',
            'os_version' => '15',
            'app_version' => '2.0.0',
            'uninstall_secret' => 'very-secret-value',
            'first_seen_at' => now(),
            'last_seen_at' => now(),
        ]);

        DeviceEvent::query()->create([
            'device_id' => $device->id,
            'user_id' => $customer->id,
            'name' => 'app_open',
            'occurred_at' => now(),
            'created_at' => now(),
        ]);

        DeviceLocation::query()->create([
            'device_id' => $device->id,
            'user_id' => $customer->id,
            'screen' => 'install',
            'latitude' => 16.8409,
            'longitude' => 96.1735,
            'accuracy' => 12,
            'captured_at' => now(),
            'created_at' => now(),
        ]);

        $moment = Moment::query()->create([
            'user_id' => $customer->id,
            'body' => 'Reported moment body',
            'visibility' => Moment::VISIBILITY_PUBLIC,
        ]);

        $report = Report::query()->create([
            'reporter_id' => $customer->id,
            'reportable_type' => Moment::class,
            'reportable_id' => $moment->id,
            'category' => 'spam',
            'description' => 'This looks like spam',
            'status' => Report::STATUS_OPEN,
        ]);

        return compact('category', 'product', 'order', 'payment', 'wallet', 'device', 'moment', 'report');
    }

    public function test_admin_can_browse_every_new_module_page(): void
    {
        $admin = $this->admin();
        $customer = User::factory()->create(['name' => 'Khin Mya']);
        $seed = $this->seedModules($customer);

        $admin->userNotifications()->create([
            'type' => 'report.created',
            'title' => 'New spam report',
            'body' => 'Report #'.$seed['report']->id.' needs review.',
        ]);

        $this->actingAs($admin);

        $this->get(route('admin.dashboard'))->assertOk();

        $this->get(route('admin.analytics.index', ['days' => 30]))
            ->assertOk()
            ->assertSee('Daily active members');

        $this->get(route('admin.devices.index'))
            ->assertOk()
            ->assertSee('Pixel 8');

        $this->get(route('admin.devices.installs', ['q' => 'Pixel']))
            ->assertOk()
            ->assertSee('install-admin-0001')
            ->assertSee('16.8409, 96.1735');

        $this->get(route('admin.devices.show', $seed['device']))
            ->assertOk()
            ->assertSee('app_open')
            ->assertSee('16.84090, 96.17350');

        $this->get(route('admin.payments.index'))
            ->assertOk()
            ->assertSee('Order payment');

        $this->get(route('admin.payments.show', $seed['payment']))
            ->assertOk()
            ->assertSee('mock_ref_admin_', false);

        $this->get(route('admin.shop.products.index'))
            ->assertOk()
            ->assertSee('Canvas Bag');

        $this->get(route('admin.shop.products.create'))->assertOk();

        $this->get(route('admin.shop.products.edit', $seed['product']))
            ->assertOk()
            ->assertSee('Canvas Bag');

        $this->get(route('admin.shop.orders.index'))
            ->assertOk()
            ->assertSee($seed['order']->number);

        $this->get(route('admin.shop.orders.show', $seed['order']))
            ->assertOk()
            ->assertSee($seed['order']->number);

        $this->get(route('admin.moments.index'))
            ->assertOk()
            ->assertSee('Reported moment body');

        $this->get(route('admin.moments.show', $seed['moment']->id))
            ->assertOk()
            ->assertSee('Reported moment body');

        $this->get(route('admin.wallets.index'))
            ->assertOk()
            ->assertSee('Khin Mya');

        $this->get(route('admin.wallets.show', $seed['wallet']))
            ->assertOk()
            ->assertSee('Khin Mya')
            ->assertSee('2,500 ATT')
            ->assertSee('Ledger');

        $this->get(route('admin.notifications.index'))
            ->assertOk()
            ->assertSee('New spam report');

        $this->get(route('admin.reports.index', ['status' => 'all']))
            ->assertOk()
            ->assertSee('spam');

        $this->get(route('admin.reports.show', $seed['report']))
            ->assertOk()
            ->assertSee('This looks like spam');
    }

    public function test_admin_can_manage_the_catalog_wallet_orders_payments_and_moments(): void
    {
        $admin = $this->admin();
        $customer = User::factory()->create(['name' => 'Khin Mya']);

        $this->actingAs($admin);

        $this->post(route('admin.shop.categories.store'), [
            'name' => 'Gadgets',
            'position' => 2,
            'is_active' => true,
        ])->assertRedirect();

        $category = ShopCategory::query()->where('slug', 'gadgets')->sole();

        $this->post(route('admin.shop.products.store'), [
            'shop_category_id' => $category->id,
            'name' => 'Smart Watch',
            'sku' => 'WATCH-1',
            'price' => 45000,
            'currency' => 'att',
            'stock_quantity' => 8,
            'is_active' => true,
        ])->assertRedirect(route('admin.shop.products.index'));

        $product = Product::query()->where('name', 'Smart Watch')->sole();

        $this->assertSame('smart-watch', $product->slug);
        $this->assertSame('ATT', $product->currency);

        $this->put(route('admin.shop.products.update', $product), [
            'shop_category_id' => $category->id,
            'name' => 'Smart Watch Pro',
            'price' => 52000,
            'currency' => 'ATT',
            'stock_quantity' => 3,
            'is_active' => true,
        ])->assertRedirect(route('admin.shop.products.index'));

        $product->refresh();

        $this->assertSame('Smart Watch Pro', $product->name);
        $this->assertSame(52000, $product->price);

        $this->delete(route('admin.shop.products.destroy', $product))->assertRedirect();
        $this->assertSoftDeleted('products', ['id' => $product->id]);

        $emptyCategory = ShopCategory::query()->create([
            'name' => 'Temporary',
            'slug' => 'temporary',
            'position' => 3,
            'is_active' => true,
        ]);

        $this->delete(route('admin.shop.categories.destroy', $emptyCategory))->assertRedirect();
        $this->assertDatabaseMissing('shop_categories', ['id' => $emptyCategory->id]);

        $wallet = Wallet::query()->create([
            'user_id' => $customer->id,
            'balance' => 500,
            'currency' => 'ATT',
        ]);

        $this->post(route('admin.wallets.adjust', $wallet), [
            'type' => 'credit',
            'amount' => 2500,
            'description' => 'Goodwill credit',
        ])->assertRedirect();

        $this->assertSame(3000, $wallet->fresh()->balance);

        $this->post(route('admin.wallets.adjust', $wallet), [
            'type' => 'debit',
            'amount' => 1000,
            'description' => 'Correction',
        ])->assertRedirect();

        $this->assertSame(2000, $wallet->fresh()->balance);

        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $customer->id,
            'type' => 'wallet.adjusted',
        ]);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'admin.wallet_adjusted',
            'subject_id' => $wallet->id,
        ]);

        $shippingProduct = $this->product(['name' => 'Shipping Bag']);

        $order = $this->order($customer);
        $order->items()->create([
            'product_id' => $shippingProduct->id,
            'name' => $shippingProduct->name,
            'sku' => $shippingProduct->sku,
            'unit_price' => 2500,
            'quantity' => 2,
            'line_total' => 5000,
        ]);

        $this->post(route('admin.shop.orders.status', $order), [
            'status' => Order::STATUS_PROCESSING,
            'note' => 'Packing now',
        ])->assertRedirect();

        $this->assertSame(Order::STATUS_PROCESSING, $order->fresh()->status);
        $this->assertDatabaseHas('order_events', [
            'order_id' => $order->id,
            'status' => Order::STATUS_PROCESSING,
            'note' => 'Packing now',
        ]);
        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $customer->id,
            'type' => 'order.status',
        ]);

        $cancelProduct = $this->product(['name' => 'Cancelled Bag', 'stock_quantity' => 5]);

        $cancelledOrder = $this->order($customer);
        $cancelledOrder->items()->create([
            'product_id' => $cancelProduct->id,
            'name' => $cancelProduct->name,
            'sku' => $cancelProduct->sku,
            'unit_price' => 2500,
            'quantity' => 2,
            'line_total' => 5000,
        ]);

        $this->post(route('admin.shop.orders.status', $cancelledOrder), [
            'status' => Order::STATUS_CANCELLED,
        ])->assertRedirect();

        $this->assertSame(Order::STATUS_CANCELLED, $cancelledOrder->fresh()->status);
        $this->assertSame(7, $cancelProduct->fresh()->stock_quantity);
        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $customer->id,
            'type' => 'order.cancelled',
        ]);

        $payment = Payment::query()->create([
            'user_id' => $customer->id,
            'gateway' => 'mock',
            'gateway_reference' => 'mock_ref_refund_'.uniqid(),
            'amount' => 2500,
            'currency' => 'ATT',
            'status' => Payment::STATUS_SUCCEEDED,
            'description' => 'Refund me',
            'paid_at' => now(),
        ]);

        $this->post(route('admin.payments.refund', $payment), [
            'reason' => 'Customer request',
        ])->assertRedirect();

        $payment->refresh();

        $this->assertTrue($payment->isRefunded());
        $this->assertNotNull($payment->refunded_at);
        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $customer->id,
            'type' => 'payment.refunded',
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'admin.payment_refunded',
            'subject_id' => $payment->id,
        ]);

        $moment = Moment::query()->create([
            'user_id' => $customer->id,
            'body' => 'Moderation target',
            'visibility' => Moment::VISIBILITY_PUBLIC,
        ]);

        $this->delete(route('admin.moments.destroy', $moment->id))
            ->assertRedirect(route('admin.moments.index'));

        $this->assertSoftDeleted('moments', ['id' => $moment->id]);
        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $customer->id,
            'type' => 'moment.removed',
        ]);

        $this->post(route('admin.moments.restore', $moment->id))->assertRedirect();

        $this->assertDatabaseHas('moments', [
            'id' => $moment->id,
            'deleted_at' => null,
        ]);

        $this->assertDatabaseHas('audit_logs', ['action' => 'admin.moment_restored']);
    }

    public function test_admin_product_detail_exposes_insights_and_quick_actions(): void
    {
        $admin = $this->admin();
        $customer = User::factory()->create(['name' => 'Khin Mya']);

        $this->actingAs($admin);

        $category = ShopCategory::query()->create([
            'name' => 'Lighting',
            'slug' => 'lighting',
            'position' => 0,
            'is_active' => true,
        ]);

        $product = $this->product([
            'name' => 'Table Lamp',
            'shop_category_id' => $category->id,
            'price' => 22000,
            'stock_quantity' => 3,
        ]);

        $this->product([
            'name' => 'Floor Lamp',
            'shop_category_id' => $category->id,
            'price' => 48000,
            'stock_quantity' => 12,
        ]);

        $order = $this->order($customer);
        $order->items()->create([
            'product_id' => $product->id,
            'name' => $product->name,
            'sku' => $product->sku,
            'unit_price' => 22000,
            'quantity' => 2,
            'line_total' => 44000,
            'commission_amount' => 4400,
            'vendor_amount' => 39600,
            'payout_status' => 'credited',
        ]);

        ProductReview::query()->create([
            'product_id' => $product->id,
            'user_id' => $customer->id,
            'rating' => 5,
            'comment' => 'Warm and bright',
        ]);

        $this->get(route('admin.shop.products.show', $product))
            ->assertOk()
            ->assertSee('Ks 22,000')
            ->assertSee('Quick actions')
            ->assertSee('Stock &amp; margin', false)
            ->assertSee('Units sold · 14 days')
            ->assertSee('Rating breakdown')
            ->assertSee('Warm and bright')
            ->assertSee('Floor Lamp')
            ->assertSee('44,000');

        $this->post(route('admin.shop.products.toggle', $product))->assertRedirect();
        $this->assertFalse($product->refresh()->is_active);

        $this->post(route('admin.shop.products.stock', $product), ['stock_quantity' => 0])->assertRedirect();
        $this->assertSame(0, $product->refresh()->stock_quantity);

        $this->post(route('admin.shop.products.price', $product), ['price' => 25000])->assertRedirect();
        $this->assertSame(25000, $product->refresh()->price);

        $this->post(route('admin.shop.products.duplicate', $product))->assertRedirect();

        $copy = Product::query()->where('slug', 'table-lamp-copy')->sole();

        $this->assertSame('Table Lamp (copy)', $copy->name);
        $this->assertFalse($copy->is_active);
        $this->assertSame(25000, $copy->price);
        $this->assertSame(0, $copy->stock_quantity);
        $this->assertSame($product->shop_category_id, $copy->shop_category_id);
        $this->assertNotSame($product->sku, $copy->sku);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'admin.product_created',
            'subject_id' => $copy->id,
        ]);
    }

    public function test_wallet_adjustment_rejects_overdrafts_keeps_input_and_audits_details(): void
    {
        $admin = $this->admin();
        $customer = User::factory()->create(['name' => 'Su Su']);
        $wallet = Wallet::query()->create([
            'user_id' => $customer->id,
            'balance' => 500,
            'currency' => 'ATT',
        ]);

        $this->actingAs($admin);

        $this->post(route('admin.wallets.adjust', $wallet), [
            'type' => 'debit',
            'amount' => 800,
            'description' => 'Too much',
        ])->assertSessionHasErrors('wallet');

        $this->assertSame(500, $wallet->fresh()->balance);
        $this->assertDatabaseCount('wallet_transactions', 0);
        $this->assertDatabaseCount('user_notifications', 0);

        $this->from(route('admin.wallets.show', $wallet))
            ->post(route('admin.wallets.adjust', $wallet), [
                'type' => 'credit',
                'amount' => 0,
                'description' => 'Zero',
            ])
            ->assertRedirect(route('admin.wallets.show', $wallet))
            ->assertSessionHasErrors('amount')
            ->assertSessionHasInput('description', 'Zero');

        $this->post(route('admin.wallets.adjust', $wallet), [
            'type' => 'credit',
            'amount' => 1500,
            'description' => 'Goodwill credit',
        ])->assertRedirect();

        $this->assertSame(2000, $wallet->fresh()->balance);

        $log = AuditLog::query()->where('action', 'admin.wallet_adjusted')->latest('id')->firstOrFail();

        $this->assertSame('Goodwill credit', $log->metadata['description']);
        $this->assertSame(500, $log->metadata['balance_before']);
        $this->assertSame(2000, $log->metadata['balance_after']);
        $this->assertSame($customer->id, $log->metadata['customer_id']);
        $this->assertSame($admin->id, $log->actor_id);

        $transaction = WalletTransaction::query()->where('wallet_id', $wallet->id)->latest('id')->firstOrFail();

        $this->assertSame($admin->id, $transaction->metadata['admin_id']);
        $this->assertSame($admin->email, $transaction->metadata['admin_email']);

        $customer->delete();

        $this->post(route('admin.wallets.adjust', $wallet), [
            'type' => 'credit',
            'amount' => 100,
            'description' => 'Rejected',
        ])->assertSessionHasErrors('wallet');

        $this->assertSame(2000, $wallet->fresh()->balance);
    }

    public function test_wallet_page_renders_adjustment_preview_and_quick_amounts(): void
    {
        $admin = $this->admin();
        $customer = User::factory()->create();
        $wallet = Wallet::query()->create([
            'user_id' => $customer->id,
            'balance' => 5000,
            'currency' => 'ATT',
        ]);

        $this->actingAs($admin)
            ->get(route('admin.wallets.show', $wallet))
            ->assertOk()
            ->assertSee('Adjust balance')
            ->assertSee('New balance')
            ->assertSee('Debit all')
            ->assertSee('data-adjust-all', false)
            ->assertSee('data-balance="5000"', false);
    }
}
