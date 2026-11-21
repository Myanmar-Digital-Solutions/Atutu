<?php

namespace Tests\Feature;

use App\Modules\Shop\Models\Order;
use App\Modules\Shop\Models\OrderItem;
use App\Modules\Shop\Models\OrderItemRoyaltySplit;
use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Models\ProductRoyaltySplit;
use App\Modules\Shop\Services\VendorEarningsService;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\Wallet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ContributorBookTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake((string) config('atutu.shop.digital_disk', 'local'));
        Storage::fake((string) config('atutu.shop.image_disk', 'public'));
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function createBook(User $contributor, array $attributes = []): Product
    {
        Sanctum::actingAs($contributor);

        $id = (int) $this->postJson('/api/books/submissions', array_merge([
            'name' => 'Rivers of Burma',
            'description' => 'A history of the great rivers.',
            'price' => 1000,
            'currency' => 'ATT',
        ], $attributes))->assertCreated()->json('id');

        return Product::query()->findOrFail($id);
    }

    private function uploadPdf(User $contributor, Product $product): void
    {
        Sanctum::actingAs($contributor);

        $this->post('/api/books/submissions/'.$product->id.'/file', [
            'file' => UploadedFile::fake()->create('rivers.pdf', 20, 'application/pdf'),
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('digital.file_name', 'rivers.pdf');
    }

    private function submitForReview(User $contributor, Product $product): void
    {
        Sanctum::actingAs($contributor);

        $this->postJson('/api/books/submissions/'.$product->id.'/submit')
            ->assertOk()
            ->assertJsonPath('submission_status', Product::SUBMISSION_PENDING);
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
            ->json('id');
    }

    private function balance(User $user): int
    {
        return (int) Wallet::query()->where('user_id', $user->id)->value('balance');
    }

    public function test_contributor_creates_a_draft_book_without_a_seller_account(): void
    {
        $contributor = User::factory()->create();

        Sanctum::actingAs($contributor);
        $response = $this->postJson('/api/books/submissions', [
            'name' => 'Rivers of Burma',
            'price' => 1000,
        ])->assertCreated()
            ->assertJsonPath('vendor_id', null)
            ->assertJsonPath('contributor.id', $contributor->id)
            ->assertJsonPath('submission_status', Product::SUBMISSION_PENDING)
            ->json();

        $book = Product::query()->findOrFail($response['id']);

        $this->assertNull($book->vendor_id);
        $this->assertSame($contributor->id, (int) $book->contributor_id);
        $this->assertSame(Product::TYPE_EBOOK, $book->product_type);
        $this->assertFalse((bool) $book->is_active);
        $this->assertNull($book->submitted_at);
        $this->assertTrue($book->isContributorBook());

        $catalog = $this->getJson('/api/shop/products?type=ebook')->assertOk()->json('data');
        $this->assertNotContains($book->id, array_column($catalog, 'id'));
    }

    public function test_a_book_cannot_be_submitted_before_the_pdf_is_uploaded(): void
    {
        $contributor = User::factory()->create();
        $book = $this->createBook($contributor);

        Sanctum::actingAs($contributor);

        $this->postJson('/api/books/submissions/'.$book->id.'/submit')
            ->assertStatus(422)
            ->assertJsonValidationErrors('file');

        $this->assertNull($book->fresh()->submitted_at);
    }

    public function test_contributor_uploads_a_pdf_and_submits_for_review(): void
    {
        $contributor = User::factory()->create();
        $book = $this->createBook($contributor);

        $this->uploadPdf($contributor, $book);
        $this->submitForReview($contributor, $book);

        $book->refresh();

        $this->assertNotNull($book->submitted_at);
        $this->assertSame(Product::SUBMISSION_PENDING, $book->submission_status);
        $this->assertFalse((bool) $book->is_active);
        $this->assertNotNull($book->digital_path);
        Storage::disk((string) config('atutu.shop.digital_disk', 'local'))->assertExists($book->digital_path);
    }

    public function test_other_users_cannot_edit_a_contributor_submission(): void
    {
        $contributor = User::factory()->create();
        $book = $this->createBook($contributor);

        Sanctum::actingAs(User::factory()->create());

        $this->patchJson('/api/books/submissions/'.$book->id, [
            'name' => 'Hijacked title',
            'price' => 100,
        ])->assertNotFound();

        $this->assertNotSame('Hijacked title', $book->fresh()->name);
    }

    public function test_admin_rejects_a_book_with_a_note_and_the_contributor_can_revise_it(): void
    {
        $contributor = User::factory()->create();
        $admin = User::factory()->admin()->create();
        $book = $this->createBook($contributor);

        $this->uploadPdf($contributor, $book);
        $this->submitForReview($contributor, $book);

        $this->actingAs($admin)
            ->from(route('admin.shop.contributors.index'))
            ->post(route('admin.shop.contributors.reject', $book), [
                'note' => 'The cover image is too low resolution.',
            ])
            ->assertRedirect(route('admin.shop.contributors.index'));

        $book->refresh();

        $this->assertSame(Product::SUBMISSION_REJECTED, $book->submission_status);
        $this->assertFalse((bool) $book->is_active);
        $this->assertSame('The cover image is too low resolution.', $book->review_note);

        Sanctum::actingAs($contributor);

        $this->patchJson('/api/books/submissions/'.$book->id, [
            'name' => 'Rivers of Burma (Revised)',
            'price' => 1200,
        ])->assertOk()
            ->assertJsonPath('name', 'Rivers of Burma (Revised)')
            ->assertJsonPath('review_note', 'The cover image is too low resolution.');

        $this->assertSame(1200, (int) $book->fresh()->price);
    }

    public function test_admin_review_queue_lists_only_submitted_books(): void
    {
        $contributor = User::factory()->create(['name' => 'Ma Thida']);
        $admin = User::factory()->admin()->create();
        $submitted = $this->createBook($contributor, ['name' => 'Submitted Rivers']);
        $draft = $this->createBook($contributor, ['name' => 'Draft Delta']);

        $this->uploadPdf($contributor, $submitted);
        $this->submitForReview($contributor, $submitted);

        $this->actingAs($admin)
            ->get(route('admin.shop.contributors.index'))
            ->assertOk()
            ->assertSee('Submitted Rivers')
            ->assertSee('Ma Thida')
            ->assertDontSee('Draft Delta');

        $this->actingAs($admin)
            ->get(route('admin.shop.contributors.index', ['status' => 'draft']))
            ->assertOk()
            ->assertSee('Draft Delta')
            ->assertDontSee('Submitted Rivers');

        $this->assertNull($draft->fresh()->submitted_at);
    }

    public function test_admin_approval_makes_the_book_orderable_and_pays_the_contributor_royalty(): void
    {
        $contributor = User::factory()->create();
        $admin = User::factory()->admin()->create();
        $book = $this->createBook($contributor, ['price' => 1000]);

        $this->uploadPdf($contributor, $book);
        $this->submitForReview($contributor, $book);

        Sanctum::actingAs($contributor);
        $this->putJson('/api/books/submissions/'.$book->id.'/royalty', [
            'credits' => [
                ['role' => ProductRoyaltySplit::ROLE_AUTHOR, 'user_phone' => $contributor->phone, 'share_percent' => 100],
            ],
        ])->assertOk()
            ->assertJsonPath('data.is_contributor_book', true)
            ->assertJsonPath('data.total_share_percent', 100);

        $this->actingAs($admin)
            ->from(route('admin.shop.contributors.index'))
            ->post(route('admin.shop.contributors.approve', $book))
            ->assertRedirect(route('admin.shop.contributors.index'));

        $book->refresh();

        $this->assertSame(Product::SUBMISSION_APPROVED, $book->submission_status);
        $this->assertTrue((bool) $book->is_active);
        $this->assertSame($admin->id, (int) $book->reviewed_by);

        Sanctum::actingAs(User::factory()->create());
        $this->getJson('/api/shop/products/'.$book->id)->assertOk()->assertJsonPath('id', $book->id);

        $buyer = User::factory()->create();
        $orderId = $this->purchase($buyer, $book);

        // 1000 gross − 10% platform commission = 900 royalty pool, 100% to the author.
        $item = OrderItem::query()->where('order_id', $orderId)->sole();
        $this->assertSame($contributor->id, (int) $item->contributor_id);
        $this->assertNull($item->vendor_id);
        $this->assertSame(100, (int) $item->commission_amount);
        $this->assertSame(900, (int) $item->royalty_total);
        $this->assertSame(0, (int) $item->vendor_amount);

        $this->assertSame(900, $this->balance($contributor));
        $this->assertSame(1, OrderItemRoyaltySplit::query()
            ->where('order_id', $orderId)
            ->where('status', OrderItemRoyaltySplit::STATUS_CREDITED)
            ->count());

        app(VendorEarningsService::class)->reverseForOrder(Order::query()->findOrFail($orderId), 'Order refunded');

        $this->assertSame(0, $this->balance($contributor));
        $this->assertSame(0, OrderItemRoyaltySplit::query()
            ->where('order_id', $orderId)
            ->where('status', OrderItemRoyaltySplit::STATUS_CREDITED)
            ->count());
    }

    public function test_admin_cannot_approve_a_book_that_was_never_submitted(): void
    {
        $contributor = User::factory()->create();
        $admin = User::factory()->admin()->create();
        $book = $this->createBook($contributor);

        $this->actingAs($admin)
            ->from(route('admin.shop.contributors.index'))
            ->post(route('admin.shop.contributors.approve', $book))
            ->assertSessionHasErrors('book');

        $this->assertFalse((bool) $book->fresh()->is_active);
    }

    public function test_contributor_book_controller_only_accepts_contributor_books(): void
    {
        $admin = User::factory()->admin()->create();
        $sellerBook = Product::query()->create([
            'name' => 'Seller Book',
            'slug' => 'seller-book-'.uniqid(),
            'sku' => 'SELL-'.uniqid(),
            'product_type' => Product::TYPE_EBOOK,
            'price' => 1000,
            'currency' => 'ATT',
            'stock_quantity' => 0,
            'is_active' => true,
        ]);

        $this->actingAs($admin)
            ->from(route('admin.shop.contributors.index'))
            ->post(route('admin.shop.contributors.approve', $sellerBook))
            ->assertNotFound();
    }
}
