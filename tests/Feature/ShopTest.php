<?php

namespace Tests\Feature;

use App\Modules\Shop\Models\Order;
use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Models\ShopCategory;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\Wallet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ShopTest extends TestCase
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

    private function purchase(User $user, Product $product, int $quantity = 1): void
    {
        $this->fundWallet($user, max(10000, $product->price * $quantity));

        Sanctum::actingAs($user);

        $this->postJson('/api/shop/cart', [
            'product_id' => $product->id,
            'quantity' => $quantity,
        ])->assertOk();

        $this->postJson('/api/orders', [
            'shipping_address' => $this->shipping(),
            'use_wallet' => true,
        ])->assertCreated();
    }

    public function test_the_catalog_lists_active_products_and_filters_by_category(): void
    {
        $user = User::factory()->create();
        $category = ShopCategory::query()->create([
            'name' => 'Bags',
            'slug' => 'bags',
            'position' => 0,
            'is_active' => true,
        ]);

        $visible = $this->product(['shop_category_id' => $category->id, 'name' => 'Canvas Bag']);
        $this->product(['is_active' => false, 'name' => 'Hidden Bag']);

        Sanctum::actingAs($user);

        $this->getJson('/api/shop/categories')
            ->assertOk()
            ->assertJsonPath('data.0.slug', 'bags');

        $this->getJson('/api/shop/products')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $visible->id);

        $this->getJson('/api/shop/products?category=bags')
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $this->getJson('/api/shop/products/'.$visible->id)->assertOk();
    }

    public function test_cart_lines_are_capped_by_stock_and_can_be_updated_or_cleared(): void
    {
        $user = User::factory()->create();
        $product = $this->product(['stock_quantity' => 3]);

        Sanctum::actingAs($user);

        $cart = $this->postJson('/api/shop/cart', [
            'product_id' => $product->id,
            'quantity' => 10,
        ])->assertOk()->json();

        $this->assertSame(3, $cart['items'][0]['quantity']);
        $this->assertSame(6000, $cart['subtotal']);

        $this->patchJson('/api/shop/cart/'.$cart['items'][0]['id'], ['quantity' => 1])
            ->assertOk()
            ->assertJsonPath('subtotal', 2000);

        $this->deleteJson('/api/shop/cart')->assertOk()->assertJsonPath('item_count', 0);
    }

    public function test_checkout_from_the_wallet_debits_balance_and_stock(): void
    {
        $user = User::factory()->create();
        $product = $this->product();

        $this->fundWallet($user, 10000);

        Sanctum::actingAs($user);

        $this->postJson('/api/shop/cart', [
            'product_id' => $product->id,
            'quantity' => 2,
        ])->assertOk();

        $order = $this->postJson('/api/orders', [
            'shipping_address' => $this->shipping(),
            'use_wallet' => true,
        ])->assertCreated()
            ->assertJsonPath('status', Order::STATUS_PROCESSING)
            ->assertJsonPath('payment_status', Order::PAYMENT_PAID)
            ->assertJsonPath('total', 4000)
            ->assertJsonPath('payment.gateway', 'wallet')
            ->json();

        $this->assertSame(6000, Wallet::query()->where('user_id', $user->id)->value('balance'));
        $this->assertSame(3, $product->refresh()->stock_quantity);

        $this->getJson('/api/shop/cart')->assertOk()->assertJsonPath('item_count', 0);

        $this->getJson('/api/orders')
            ->assertOk()
            ->assertJsonPath('data.0.id', $order['id']);

        $this->getJson('/api/orders/'.$order['id'])->assertOk();
    }

    public function test_cancelling_a_paid_order_restores_stock_and_refunds_the_wallet(): void
    {
        $user = User::factory()->create();
        $product = $this->product();

        $this->fundWallet($user, 10000);

        Sanctum::actingAs($user);

        $this->postJson('/api/shop/cart', ['product_id' => $product->id, 'quantity' => 2])->assertOk();

        $orderId = $this->postJson('/api/orders', [
            'shipping_address' => $this->shipping(),
            'use_wallet' => true,
        ])->assertCreated()->json('id');

        $this->postJson('/api/orders/'.$orderId.'/cancel')
            ->assertOk()
            ->assertJsonPath('status', Order::STATUS_CANCELLED)
            ->assertJsonPath('payment_status', Order::PAYMENT_REFUNDED);

        $this->assertSame(5, $product->refresh()->stock_quantity);
        $this->assertSame(10000, Wallet::query()->where('user_id', $user->id)->value('balance'));
    }

    public function test_orders_can_be_paid_later_with_a_saved_card(): void
    {
        $user = User::factory()->create();
        $product = $this->product();
        $methodId = $this->paymentMethod($user);

        Sanctum::actingAs($user);

        $this->postJson('/api/shop/cart', ['product_id' => $product->id, 'quantity' => 1])->assertOk();

        $orderId = $this->postJson('/api/orders', [
            'shipping_address' => $this->shipping(),
        ])->assertCreated()
            ->assertJsonPath('payment_status', Order::PAYMENT_UNPAID)
            ->json('id');

        $this->postJson('/api/orders/'.$orderId.'/pay', [
            'payment_method_id' => $methodId,
        ])->assertOk()
            ->assertJsonPath('payment_status', Order::PAYMENT_PAID)
            ->assertJsonPath('payment.status', 'succeeded');

        $this->postJson('/api/orders/'.$orderId.'/pay', [
            'payment_method_id' => $methodId,
        ])->assertUnprocessable();
    }

    public function test_checkout_fails_when_stock_runs_out_after_adding_to_cart(): void
    {
        $user = User::factory()->create();
        $product = $this->product(['stock_quantity' => 2]);

        Sanctum::actingAs($user);

        $this->postJson('/api/shop/cart', ['product_id' => $product->id, 'quantity' => 1])->assertOk();

        $product->forceFill(['stock_quantity' => 0])->save();

        $this->postJson('/api/orders', [
            'shipping_address' => $this->shipping(),
        ])->assertUnprocessable();
    }

    public function test_products_can_be_sorted_and_filtered_by_stock(): void
    {
        $cheap = $this->product(['name' => 'Cheap Bag', 'price' => 1000, 'stock_quantity' => 4]);
        $premium = $this->product(['name' => 'Premium Bag', 'price' => 9000, 'stock_quantity' => 2]);
        $this->product(['name' => 'Sold Out Bag', 'price' => 500, 'stock_quantity' => 0]);

        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/shop/products?sort=price_asc&in_stock=1')
            ->assertOk()
            ->assertJsonPath('data.0.id', $cheap->id);

        $this->getJson('/api/shop/products?sort=price_desc')
            ->assertOk()
            ->assertJsonPath('data.0.id', $premium->id);

        $this->getJson('/api/shop/products?in_stock=1')
            ->assertOk()
            ->assertJsonCount(2, 'data');
    }

    public function test_an_order_can_be_reordered_into_the_cart(): void
    {
        $user = User::factory()->create();
        $product = $this->product(['stock_quantity' => 5]);

        $this->fundWallet($user, 10000);

        Sanctum::actingAs($user);
        $this->postJson('/api/shop/cart', ['product_id' => $product->id, 'quantity' => 2])->assertOk();
        $orderId = $this->postJson('/api/orders', [
            'shipping_address' => $this->shipping(),
            'use_wallet' => true,
        ])->assertCreated()->json('id');

        $this->postJson('/api/orders/'.$orderId.'/reorder')
            ->assertOk()
            ->assertJsonPath('item_count', 2)
            ->assertJsonPath('items.0.product.id', $product->id)
            ->assertJsonPath('items.0.quantity', 2);

        $other = User::factory()->create();
        Sanctum::actingAs($other);
        $this->postJson('/api/orders/'.$orderId.'/reorder')->assertNotFound();
    }

    public function test_orders_and_cart_lines_are_private_to_their_owner(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $product = $this->product();

        $this->fundWallet($owner, 10000);

        Sanctum::actingAs($owner);
        $this->postJson('/api/shop/cart', ['product_id' => $product->id, 'quantity' => 1])->assertOk();
        $orderId = $this->postJson('/api/orders', [
            'shipping_address' => $this->shipping(),
            'use_wallet' => true,
        ])->assertCreated()->json('id');

        Sanctum::actingAs($other);

        $this->getJson('/api/orders/'.$orderId)->assertNotFound();
        $this->postJson('/api/orders/'.$orderId.'/cancel')->assertNotFound();
    }

    public function test_product_reviews_are_summarised_and_upserted_per_user(): void
    {
        $product = $this->product();
        $alice = User::factory()->create();
        $bob = User::factory()->create();

        $this->purchase($alice, $product);
        $this->purchase($bob, $product);

        Sanctum::actingAs($alice);

        $this->postJson('/api/shop/products/'.$product->id.'/reviews', [
            'rating' => 5,
            'comment' => 'Great tote',
        ])
            ->assertCreated()
            ->assertJsonPath('rating', 5)
            ->assertJsonPath('is_mine', true)
            ->assertJsonPath('rating_count', 1);

        $this->postJson('/api/shop/products/'.$product->id.'/reviews', [
            'rating' => 3,
            'comment' => '   ',
        ])
            ->assertOk()
            ->assertJsonPath('rating', 3)
            ->assertJsonPath('comment', null);

        Sanctum::actingAs($bob);

        $this->postJson('/api/shop/products/'.$product->id.'/reviews', ['rating' => 4])
            ->assertCreated();

        $this->getJson('/api/shop/products/'.$product->id.'/reviews')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('rating_count', 2)
            ->assertJsonPath('average_rating', 3.5)
            ->assertJsonPath('my_review.rating', 4)
            ->assertJsonPath('data.0.is_mine', true);

        $this->postJson('/api/shop/products/'.$product->id.'/reviews', ['rating' => 6])
            ->assertUnprocessable();

        $this->postJson('/api/shop/products/'.$product->id.'/reviews', [
            'rating' => 1,
            'comment' => str_repeat('x', 1001),
        ])->assertUnprocessable();

        $this->getJson('/api/shop/products/'.$product->id)
            ->assertOk()
            ->assertJsonPath('rating_count', 2)
            ->assertJsonPath('rating_average', 3.5);

        $this->deleteJson('/api/shop/products/'.$product->id.'/reviews')->assertNoContent();

        $this->getJson('/api/shop/products/'.$product->id.'/reviews')
            ->assertOk()
            ->assertJsonPath('rating_count', 1)
            ->assertJsonPath('my_review', null);

        $this->assertDatabaseMissing('product_reviews', [
            'product_id' => $product->id,
            'user_id' => $bob->id,
        ]);
    }

    public function test_related_products_share_the_category_and_exclude_the_product(): void
    {
        $category = ShopCategory::query()->create([
            'name' => 'Bags',
            'slug' => 'bags',
            'position' => 0,
            'is_active' => true,
        ]);

        $product = $this->product(['shop_category_id' => $category->id]);
        $sibling = $this->product(['shop_category_id' => $category->id]);
        $other = $this->product(['name' => 'Other item']);

        Sanctum::actingAs(User::factory()->create());

        $ids = array_column(
            $this->getJson('/api/shop/products/'.$product->id.'/related?limit=5')
                ->assertOk()
                ->json('data'),
            'id',
        );

        $this->assertContains($sibling->id, $ids);
        $this->assertContains($other->id, $ids);
        $this->assertNotContains($product->id, $ids);
    }

    public function test_catalog_sorts_by_rating(): void
    {
        $plain = $this->product(['name' => 'Plain Bag']);
        $top = $this->product(['name' => 'Top Bag']);
        $buyer = User::factory()->create();

        $this->purchase($buyer, $top);

        Sanctum::actingAs($buyer);

        $this->postJson('/api/shop/products/'.$top->id.'/reviews', ['rating' => 5])->assertCreated();

        $this->getJson('/api/shop/products?sort=rating')
            ->assertOk()
            ->assertJsonPath('data.0.id', $top->id);

        $this->getJson('/api/shop/products/'.$plain->id)
            ->assertOk()
            ->assertJsonPath('rating_count', 0);
    }
}
