<?php

namespace Tests\Feature;

use App\Modules\Shop\Models\Order;
use App\Modules\Shop\Models\OrderItem;
use App\Modules\Shop\Models\OrderItemRoyaltySplit;
use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Models\Publisher;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Shop\Services\VendorEarningsService;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\Wallet;
use App\Modules\Wallet\Models\WalletTransaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ShopRoyaltyTest extends TestCase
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

    private function joinShop(User $user): Vendor
    {
        $slug = 'book-shop-'.Str::lower(Str::random(6));

        return Vendor::query()->create([
            'user_id' => $user->id,
            'name' => 'Book Shop '.$slug,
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

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function ebook(Vendor $shop, array $attributes = []): Product
    {
        $path = 'shop-digital/tests/'.uniqid().'.pdf';
        Storage::disk((string) config('atutu.shop.digital_disk', 'local'))->put($path, 'test-pdf');
        $this->storedFiles[] = $path;

        return Product::query()->create(array_merge([
            'vendor_id' => $shop->id,
            'name' => 'Mandalay Cookbook',
            'slug' => 'royalty-book-'.uniqid(),
            'sku' => 'ROY-'.uniqid(),
            'product_type' => Product::TYPE_EBOOK,
            'price' => 1000,
            'currency' => 'ATT',
            'stock_quantity' => 0,
            'digital_path' => $path,
            'digital_file_name' => 'book.pdf',
            'digital_mime' => 'application/pdf',
            'digital_size' => 20,
            'is_active' => true,
        ], $attributes));
    }

    private function publisher(User $owner, User $creator): Publisher
    {
        $slug = 'publisher-'.Str::lower(Str::random(6));

        return Publisher::query()->create([
            'user_id' => $owner->id,
            'created_by' => $creator->id,
            'name' => 'Golden Peacock Press',
            'slug' => $slug,
            'status' => Publisher::STATUS_ACTIVE,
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

    private function purchase(User $buyer, Product $product): int
    {
        $this->fundWallet($buyer, 5000);
        Sanctum::actingAs($buyer);

        $this->postJson('/api/shop/cart', ['product_id' => $product->id])->assertOk();

        return (int) $this->postJson('/api/orders', ['use_wallet' => true])
            ->assertCreated()
            ->assertJsonPath('payment_status', Order::PAYMENT_PAID)
            ->assertJsonPath('status', Order::STATUS_COMPLETED)
            ->json('id');
    }

    private function balance(User $user): int
    {
        return (int) Wallet::query()->where('user_id', $user->id)->value('balance');
    }

    public function test_seller_can_assign_royalty_shares_to_contributors_and_a_publisher(): void
    {
        $seller = User::factory()->create();
        $shop = $this->joinShop($seller);
        $product = $this->ebook($shop);
        $author = User::factory()->create();
        $owner = User::factory()->create();
        $publisher = $this->publisher($owner, $seller);

        Sanctum::actingAs($seller);

        $payload = $this->putJson('/api/vendor/products/'.$product->id.'/royalty', [
            'publisher_id' => $publisher->id,
            'credits' => [
                ['role' => 'author', 'name' => 'Ma Thida', 'user_phone' => $author->phone, 'share_percent' => 20],
                ['role' => 'publisher', 'publisher_id' => $publisher->id, 'share_percent' => 10],
                ['role' => 'translator', 'name' => 'U Aung Min', 'share_percent' => 0],
            ],
        ])->assertOk()
            ->assertJsonPath('data.publisher.id', $publisher->id)
            ->assertJsonPath('data.total_share_percent', 30)
            ->assertJsonPath('data.seller_share_percent', 70)
            ->assertJsonCount(3, 'data.credits')
            ->assertJsonPath('data.credits.0.user.phone', $author->phone)
            ->json('data');

        $this->assertSame($publisher->id, (int) $product->fresh()->publisher_id);
        $this->assertSame(2000, (int) $product->royaltySplits()->where('role', 'author')->value('share_bps'));
        $this->assertSame('U Aung Min', (string) $payload['credits'][2]['name']);
    }

    public function test_paid_order_pays_contributors_from_the_seller_earnings(): void
    {
        $seller = User::factory()->create();
        $shop = $this->joinShop($seller);
        $product = $this->ebook($shop, ['price' => 1000]);
        $author = User::factory()->create();
        $owner = User::factory()->create();
        $publisher = $this->publisher($owner, $seller);

        Sanctum::actingAs($seller);
        $this->putJson('/api/vendor/products/'.$product->id.'/royalty', [
            'publisher_id' => $publisher->id,
            'credits' => [
                ['role' => 'author', 'user_phone' => $author->phone, 'share_percent' => 20],
                ['role' => 'publisher', 'publisher_id' => $publisher->id, 'share_percent' => 10],
            ],
        ])->assertOk();

        $buyer = User::factory()->create();
        $orderId = $this->purchase($buyer, $product);

        // 1000 gross − 10% commission = 900 for the seller's side.
        // Author 20% = 180, publisher 10% = 90, seller keeps 630.
        $item = OrderItem::query()->where('order_id', $orderId)->sole();
        $this->assertSame(270, (int) $item->royalty_total);
        $this->assertSame(630, (int) $item->vendor_amount);

        $this->assertSame(180, $this->balance($author));
        $this->assertSame(90, $this->balance($owner));
        $this->assertSame(630, $this->balance($seller));

        $this->assertSame(2, OrderItemRoyaltySplit::query()
            ->where('order_id', $orderId)
            ->where('status', OrderItemRoyaltySplit::STATUS_CREDITED)
            ->count());

        $this->assertDatabaseHas('wallet_transactions', [
            'user_id' => $author->id,
            'type' => WalletTransaction::TYPE_CREDIT,
            'reason' => WalletTransaction::REASON_ROYALTY_EARNING,
            'amount' => 180,
        ]);
    }

    public function test_reversing_a_paid_order_reverses_royalty_payouts(): void
    {
        $seller = User::factory()->create();
        $shop = $this->joinShop($seller);
        $product = $this->ebook($shop, ['price' => 1000]);
        $author = User::factory()->create();

        Sanctum::actingAs($seller);
        $this->putJson('/api/vendor/products/'.$product->id.'/royalty', [
            'credits' => [
                ['role' => 'author', 'user_phone' => $author->phone, 'share_percent' => 20],
            ],
        ])->assertOk();

        $buyer = User::factory()->create();
        $orderId = $this->purchase($buyer, $product);

        $this->assertSame(180, $this->balance($author));

        app(VendorEarningsService::class)->reverseForOrder(Order::query()->findOrFail($orderId), 'Order refunded');

        $this->assertSame(0, $this->balance($author));
        $this->assertSame(0, $this->balance($seller));
        $this->assertSame(0, OrderItemRoyaltySplit::query()
            ->where('order_id', $orderId)
            ->where('status', OrderItemRoyaltySplit::STATUS_CREDITED)
            ->count());
        $this->assertDatabaseHas('wallet_transactions', [
            'user_id' => $author->id,
            'type' => WalletTransaction::TYPE_DEBIT,
            'reason' => WalletTransaction::REASON_ROYALTY_REVERSAL,
            'amount' => 180,
        ]);
    }

    public function test_catalog_shows_credit_names_but_never_the_share_percentages(): void
    {
        $seller = User::factory()->create();
        $shop = $this->joinShop($seller);
        $product = $this->ebook($shop);
        $author = User::factory()->create();
        $publisher = $this->publisher(User::factory()->create(), $seller);

        Sanctum::actingAs($seller);
        $this->putJson('/api/vendor/products/'.$product->id.'/royalty', [
            'publisher_id' => $publisher->id,
            'credits' => [
                ['role' => 'author', 'name' => 'Ma Thida', 'user_phone' => $author->phone, 'share_percent' => 20],
                ['role' => 'translator', 'name' => 'U Aung Min', 'share_percent' => 0],
            ],
        ])->assertOk();

        Sanctum::actingAs(User::factory()->create());

        $response = $this->getJson('/api/shop/products?type=ebook')
            ->assertOk()
            ->assertJsonPath('data.0.id', $product->id)
            ->assertJsonPath('data.0.publisher.name', 'Golden Peacock Press')
            ->assertJsonCount(2, 'data.0.credits')
            ->assertJsonPath('data.0.credits.0.role_label', 'Author')
            ->assertJsonPath('data.0.credits.0.name', 'Ma Thida')
            ->json('data.0');

        $this->assertArrayNotHasKey('share_percent', $response['credits'][0]);
        $this->assertArrayNotHasKey('share_bps', $response['credits'][0]);
    }

    public function test_shares_are_capped_at_one_hundred_percent_and_limited_to_ebooks(): void
    {
        $seller = User::factory()->create();
        $shop = $this->joinShop($seller);
        $book = $this->ebook($shop);
        $music = Product::query()->create([
            'vendor_id' => $shop->id,
            'name' => 'Acoustic Sessions',
            'slug' => 'royalty-music-'.uniqid(),
            'sku' => 'MUS-'.uniqid(),
            'product_type' => Product::TYPE_MUSIC,
            'price' => 1000,
            'currency' => 'ATT',
            'stock_quantity' => 0,
            'is_active' => true,
        ]);
        $author = User::factory()->create();

        Sanctum::actingAs($seller);

        $this->putJson('/api/vendor/products/'.$book->id.'/royalty', [
            'credits' => [
                ['role' => 'author', 'user_phone' => $author->phone, 'share_percent' => 60],
                ['role' => 'editor', 'user_phone' => User::factory()->create()->phone, 'share_percent' => 50],
            ],
        ])->assertStatus(422)
            ->assertJsonValidationErrors('credits');

        $this->putJson('/api/vendor/products/'.$music->id.'/royalty', [
            'credits' => [
                ['role' => 'author', 'user_phone' => $author->phone, 'share_percent' => 10],
            ],
        ])->assertStatus(422)
            ->assertJsonValidationErrors('credits');
    }

    public function test_admin_can_create_a_publisher_and_attach_royalties_to_an_ebook(): void
    {
        $admin = User::factory()->admin()->create();
        $seller = User::factory()->create();
        $shop = $this->joinShop($seller);
        $author = User::factory()->create();
        $owner = User::factory()->create();

        $this->actingAs($admin)
            ->post(route('admin.shop.publishers.store'), [
                'name' => 'Irrawaddy Books',
                'owner_phone' => $owner->phone,
                'status' => Publisher::STATUS_ACTIVE,
            ])
            ->assertRedirect(route('admin.shop.publishers.index'));

        $publisher = Publisher::query()->where('name', 'Irrawaddy Books')->sole();
        $this->assertSame($owner->id, (int) $publisher->user_id);

        $this->actingAs($admin)
            ->post(route('admin.shop.products.store'), [
                'name' => 'Rivers of Burma',
                'price' => 1500,
                'product_type' => Product::TYPE_EBOOK,
                'vendor_id' => $shop->id,
                'publisher_id' => $publisher->id,
                'is_active' => 1,
                'credits' => [
                    ['role' => 'author', 'name' => 'Ma Thida', 'user_phone' => $author->phone, 'share_percent' => 25],
                ],
            ])
            ->assertRedirect(route('admin.shop.products.index'));

        $product = Product::query()->where('name', 'Rivers of Burma')->sole();
        $this->assertSame($publisher->id, (int) $product->publisher_id);
        $this->assertSame(2500, (int) $product->royaltySplits()->value('share_bps'));

        $this->actingAs($admin)
            ->get(route('admin.shop.publishers.index'))
            ->assertOk()
            ->assertSee('Irrawaddy Books');

        $this->actingAs($admin)
            ->get(route('admin.shop.publishers.edit', $publisher))
            ->assertOk()
            ->assertSee('Owner phone');

        $this->actingAs($admin)
            ->get(route('admin.shop.products.edit', $product))
            ->assertOk()
            ->assertSee('Credits &amp; royalties', false)
            ->assertSee('Ma Thida');
    }
}
