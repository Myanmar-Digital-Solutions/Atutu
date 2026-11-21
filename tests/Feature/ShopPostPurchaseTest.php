<?php

namespace Tests\Feature;

use App\Modules\Shop\Models\Order;
use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Models\ProductReview;
use App\Modules\Shop\Models\ShopReturnRequest;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\Wallet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ShopPostPurchaseTest extends TestCase
{
    use RefreshDatabase;

    private function product(array $attributes = []): Product
    {
        return Product::query()->create(array_merge([
            'name' => 'Classic Tote',
            'slug' => 'classic-tote-'.uniqid(),
            'sku' => 'SKU-'.uniqid(),
            'price' => 2000,
            'currency' => 'ATT',
            'stock_quantity' => 5,
            'is_active' => true,
        ], $attributes));
    }

    private function vendor(User $user, array $attributes = []): Vendor
    {
        return Vendor::query()->create(array_merge([
            'user_id' => $user->id,
            'name' => 'Yangon Bags',
            'slug' => 'yangon-bags-'.uniqid(),
            'status' => Vendor::STATUS_ACTIVE,
            'commission_rate' => 10,
            'payout_method' => Vendor::PAYOUT_WALLET,
        ], $attributes));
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

    private function walletBalance(User $user): int
    {
        return (int) Wallet::query()->where('user_id', $user->id)->value('balance');
    }

    /**
     * @return array<string, mixed>
     */
    private function paidOrder(User $user, Product $product, int $quantity = 2): array
    {
        $this->fundWallet($user, 10000);
        Sanctum::actingAs($user);

        $this->postJson('/api/shop/cart', ['product_id' => $product->id, 'quantity' => $quantity])->assertOk();

        return $this->postJson('/api/orders', [
            'shipping_address' => $this->shipping(),
            'use_wallet' => true,
        ])->assertCreated()->json();
    }

    public function test_paid_order_return_moves_through_approval_shipping_receipt_and_refund(): void
    {
        $buyer = User::factory()->create();
        $product = $this->product(['stock_quantity' => 5]);

        $order = $this->paidOrder($buyer, $product, 2);

        $this->assertSame(3, $product->refresh()->stock_quantity);

        $tracking = $this->getJson('/api/orders/'.$order['id'].'/tracking')
            ->assertOk()
            ->assertJsonPath('data.can_request_return', true)
            ->json('data');

        $this->assertNotEmpty($tracking['timeline']);

        $item = $order['items'][0];
        $expectedRefund = (int) (($item['meta']['payable'] ?? null) ?? $item['line_total']);

        $created = $this->postJson('/api/orders/'.$order['id'].'/returns', [
            'items' => [['order_item_id' => $item['id'], 'quantity' => 2]],
            'reason' => ShopReturnRequest::REASON_DAMAGED,
            'description' => 'The bag arrived with a torn strap.',
        ])->assertCreated()
            ->assertJsonPath('data.0.status', ShopReturnRequest::STATUS_REQUESTED)
            ->assertJsonPath('data.0.refund_amount', $expectedRefund)
            ->json('data.0');

        $this->postJson('/api/orders/'.$order['id'].'/returns', [
            'items' => [['order_item_id' => $item['id'], 'quantity' => 1]],
            'reason' => ShopReturnRequest::REASON_DAMAGED,
        ])->assertUnprocessable();

        $admin = User::factory()->create(['is_admin' => true]);
        Sanctum::actingAs($admin);

        $this->postJson('/api/admin/shop/returns/'.$created['id'].'/approve')
            ->assertOk()
            ->assertJsonPath('status', ShopReturnRequest::STATUS_APPROVED);

        Sanctum::actingAs($buyer);

        $this->postJson('/api/shop/returns/'.$created['id'].'/ship', [
            'tracking_number' => 'MM-123456',
        ])->assertOk()
            ->assertJsonPath('status', ShopReturnRequest::STATUS_SHIPPED);

        Sanctum::actingAs($admin);

        $this->postJson('/api/admin/shop/returns/'.$created['id'].'/receive')
            ->assertOk()
            ->assertJsonPath('status', ShopReturnRequest::STATUS_RECEIVED);

        $balanceBeforeRefund = $this->walletBalance($buyer);

        $this->postJson('/api/admin/shop/returns/'.$created['id'].'/refund')
            ->assertOk()
            ->assertJsonPath('status', ShopReturnRequest::STATUS_REFUNDED)
            ->assertJsonPath('refund_status', ShopReturnRequest::REFUND_REFUNDED);

        $this->assertSame(5, $product->refresh()->stock_quantity);
        $this->assertSame($balanceBeforeRefund + $expectedRefund, $this->walletBalance($buyer));

        Sanctum::actingAs($buyer);

        $this->getJson('/api/shop/returns/'.$created['id'])
            ->assertOk()
            ->assertJsonPath('status', ShopReturnRequest::STATUS_REFUNDED);
    }

    public function test_returns_and_tracking_are_isolated_to_the_order_owner(): void
    {
        $buyer = User::factory()->create();
        $other = User::factory()->create();
        $product = $this->product();

        $order = $this->paidOrder($buyer, $product, 1);
        $item = $order['items'][0];

        $returnId = $this->postJson('/api/orders/'.$order['id'].'/returns', [
            'items' => [['order_item_id' => $item['id'], 'quantity' => 1]],
            'reason' => ShopReturnRequest::REASON_CHANGED_MIND,
        ])->assertCreated()->json('data.0.id');

        Sanctum::actingAs($other);

        $this->getJson('/api/orders/'.$order['id'].'/tracking')->assertNotFound();
        $this->getJson('/api/orders/'.$order['id'].'/returns')->assertNotFound();
        $this->postJson('/api/orders/'.$order['id'].'/returns', [
            'items' => [['order_item_id' => $item['id'], 'quantity' => 1]],
            'reason' => ShopReturnRequest::REASON_CHANGED_MIND,
        ])->assertNotFound();
        $this->getJson('/api/shop/returns/'.$returnId)->assertNotFound();
        $this->postJson('/api/shop/returns/'.$returnId.'/cancel')->assertNotFound();
        $this->getJson('/api/shop/returns')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_buyers_can_follow_and_unfollow_a_vendor(): void
    {
        $user = User::factory()->create();
        $vendor = $this->vendor(User::factory()->create());

        Sanctum::actingAs($user);

        $this->postJson('/api/shop/vendors/'.$vendor->id.'/follow')
            ->assertCreated()
            ->assertJsonPath('following', true)
            ->assertJsonPath('followers_count', 1);

        $this->postJson('/api/shop/vendors/'.$vendor->id.'/follow')
            ->assertOk()
            ->assertJsonPath('created', false);

        $this->getJson('/api/shop/following')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $vendor->id)
            ->assertJsonPath('data.0.followers_count', 1);

        $this->deleteJson('/api/shop/vendors/'.$vendor->id.'/follow')
            ->assertOk()
            ->assertJsonPath('following', false)
            ->assertJsonPath('followers_count', 0);

        $this->getJson('/api/shop/following')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_review_helpfulness_and_reporting_rules(): void
    {
        $author = User::factory()->create();
        $reader = User::factory()->create();
        $product = $this->product();

        $review = ProductReview::query()->create([
            'product_id' => $product->id,
            'user_id' => $author->id,
            'rating' => 5,
            'comment' => 'Great quality.',
            'status' => ProductReview::STATUS_APPROVED,
        ]);

        Sanctum::actingAs($reader);

        $this->postJson('/api/shop/reviews/'.$review->id.'/helpful')
            ->assertCreated()
            ->assertJsonPath('helpful', true)
            ->assertJsonPath('helpful_count', 1);

        $this->deleteJson('/api/shop/reviews/'.$review->id.'/helpful')
            ->assertOk()
            ->assertJsonPath('helpful_count', 0);

        $this->postJson('/api/shop/reviews/'.$review->id.'/report', [
            'reason' => 'spam',
            'note' => 'Looks like an advertisement.',
        ])->assertCreated()->assertJsonPath('reported', true);

        Sanctum::actingAs($author);

        $this->postJson('/api/shop/reviews/'.$review->id.'/helpful')->assertUnprocessable();
        $this->postJson('/api/shop/reviews/'.$review->id.'/report', ['reason' => 'spam'])->assertUnprocessable();

        $this->getJson('/api/shop/my-reviews')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $review->id);
    }

    public function test_vendors_can_adjust_inventory_and_read_the_ledger(): void
    {
        $owner = User::factory()->create();
        $vendor = $this->vendor($owner);
        $product = $this->product(['vendor_id' => $vendor->id, 'stock_quantity' => 5]);

        $stranger = User::factory()->create();
        $this->vendor($stranger);

        Sanctum::actingAs($stranger);
        $this->postJson('/api/vendor/products/'.$product->id.'/inventory', ['quantity' => 9])->assertNotFound();

        Sanctum::actingAs($owner);

        $this->postJson('/api/vendor/products/'.$product->id.'/inventory', [
            'quantity' => 12,
            'reason' => 'restock',
            'note' => 'New shipment',
        ])->assertOk()
            ->assertJsonPath('product.stock_quantity', 12)
            ->assertJsonPath('transaction.quantity_delta', 7)
            ->assertJsonPath('transaction.quantity_before', 5)
            ->assertJsonPath('transaction.quantity_after', 12);

        $this->getJson('/api/vendor/products/'.$product->id.'/inventory')
            ->assertOk()
            ->assertJsonPath('product.stock_quantity', 12)
            ->assertJsonCount(1, 'history');

        $this->getJson('/api/vendor/products/'.$product->id.'/inventory/history')
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $this->getJson('/api/vendor/inventory?stock=low_stock&limit=10')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->getJson('/api/vendor/analytics?days=30')
            ->assertOk()
            ->assertJsonStructure(['data' => ['summary' => ['orders', 'gross'], 'daily', 'top_products']]);
    }

    public function test_brands_recently_viewed_and_wishlist_move_to_cart(): void
    {
        $user = User::factory()->create();
        $first = $this->product(['name' => 'Tote A', 'brand' => 'Acme']);
        $second = $this->product(['name' => 'Tote B', 'brand' => 'Acme']);
        $this->product(['name' => 'Scarf', 'brand' => 'Lux']);

        Sanctum::actingAs($user);

        $this->getJson('/api/shop/brands')
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Acme')
            ->assertJsonPath('data.0.products_count', 2);

        $this->getJson('/api/shop/products/'.$first->id)->assertOk();

        $this->getJson('/api/shop/recently-viewed')
            ->assertOk()
            ->assertJsonPath('data.0.id', $first->id);

        $this->postJson('/api/shop/wishlist', ['product_id' => $second->id])->assertCreated();

        $cart = $this->postJson('/api/shop/wishlist/'.$second->id.'/move-to-cart')
            ->assertOk()
            ->assertJsonPath('item_count', 1)
            ->assertJsonPath('items.0.product.id', $second->id)
            ->json();

        $this->assertSame(1, count($cart['items']));

        $this->getJson('/api/shop/wishlist')->assertOk()->assertJsonCount(0, 'data');
    }
}
