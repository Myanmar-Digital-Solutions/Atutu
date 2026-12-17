<?php

namespace Tests\Feature;

use App\Modules\Shop\Models\BookProgress;
use App\Modules\Shop\Models\BookShelf;
use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Models\ProductGrant;
use App\Modules\Shop\Models\ShopCategory;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The doors a reader uses: the shelved front page, a shelf seen in full, an author,
 * one book, the free claim, the bookmark and the recent strip — plus the catalogue
 * filters the Books screens sort with.
 */
class BooksLibraryTest extends TestCase
{
    use RefreshDatabase;

    /**
     * A reader endpoint only hands out a URL for a file that is really there, so the
     * fixtures write the bytes and clean them up like the digital product tests do.
     *
     * @var list<string>
     */
    private array $storedFiles = [];

    protected function tearDown(): void
    {
        Storage::disk((string) config('atutu.shop.digital_disk', 'local'))->delete($this->storedFiles);

        parent::tearDown();
    }

    private function shelf(string $slug = 'newest', string $kind = BookShelf::KIND_NEWEST, ?string $reference = null): BookShelf
    {
        return BookShelf::query()->create([
            'name' => 'Newest arrivals',
            'name_my' => 'နောက်ဆုံးထွက်',
            'slug' => $slug,
            'blurb' => 'Fresh off the press.',
            'kind' => $kind,
            'reference' => $reference,
            'item_limit' => 12,
            'position' => 0,
            'is_active' => true,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function book(array $attributes = []): Product
    {
        $disk = Storage::disk((string) config('atutu.shop.digital_disk', 'local'));
        $file = 'shop-digital/tests/'.uniqid('book-').'.pdf';
        $sample = 'shop-previews/tests/'.uniqid('sample-').'.pdf';

        $disk->put($file, '%PDF-1.4 atutu demo excerpt');
        $disk->put($sample, '%PDF-1.4 atutu demo sample');
        $this->storedFiles[] = $file;
        $this->storedFiles[] = $sample;

        $product = Product::query()->create(array_merge([
            'name' => 'မီးပုံးတံတား / The Lantern Bridge',
            'slug' => 'book-'.uniqid(),
            'sku' => 'BK-'.uniqid(),
            'product_type' => Product::TYPE_EBOOK,
            'description' => 'Three generations under one lamp.',
            'author_name' => 'Thiri Maynandi',
            'pages' => 214,
            'language' => 'my',
            'price' => 4500,
            'currency' => 'MMK',
            'digital_path' => $file,
            'digital_file_name' => 'The Lantern Bridge.pdf',
            'digital_mime' => 'application/pdf',
            'digital_size' => 4096,
            'preview_path' => $sample,
            'preview_mime' => 'application/pdf',
            'preview_size' => 512,
            'tags' => ['fiction', 'yangon'],
            'is_active' => true,
        ], $attributes));

        return $product;
    }

    public function test_home_returns_stats_shelves_and_categories_grouped_for_the_front_page(): void
    {
        $user = User::query()->create(['phone' => '+959100002001', 'name' => 'Reader One']);
        Sanctum::actingAs($user);

        $category = ShopCategory::query()->create([
            'name' => 'Fiction',
            'slug' => 'fiction',
            'description' => 'Novels.',
            'position' => 0,
            'is_active' => true,
        ]);

        $free = $this->book(['price' => 0, 'name' => 'How to Sit / အခမဲ့', 'slug' => 'free-book', 'sku' => 'FREE-1', 'shop_category_id' => $category->id]);
        $paid = $this->book(['shop_category_id' => $category->id, 'sku' => 'PAID-1', 'slug' => 'paid-book', 'author_name' => 'Tin Ko']);
        $inactive = $this->book(['is_active' => false, 'sku' => 'OFF-1', 'slug' => 'off-book']);

        $this->shelf();
        $this->shelf('free', BookShelf::KIND_FREE);
        $this->shelf('empty-category', BookShelf::KIND_CATEGORY, 'no-such-genre');

        $response = $this->getJson('/api/books/home');

        $response->assertOk()
            ->assertJsonPath('stats.books', 2)
            ->assertJsonPath('stats.free', 1)
            ->assertJsonPath('stats.authors', 2)
            ->assertJsonPath('categories.0.slug', 'fiction')
            ->assertJsonPath('categories.0.books', 2)
            ->assertJsonPath('shelves.0.slug', 'newest')
            ->assertJsonPath('shelves.0.name_my', 'နောက်ဆုံးထွက်')
            ->assertJsonPath('shelves.1.slug', 'free')
            ->assertJsonCount(2, 'shelves.0.items')
            ->assertJsonPath('shelves.0.items.0.id', $paid->id)
            ->assertJsonPath('shelves.0.items.0.author', 'Tin Ko')
            ->assertJsonPath('shelves.0.items.0.pages', 214)
            ->assertJsonPath('shelves.0.items.1.is_free', true);

        $this->assertStringNotContainsString($inactive->slug, $response->getContent());
    }

    public function test_shelf_endpoint_pages_a_generated_rail_and_authors_group_the_catalogue(): void
    {
        $user = User::query()->create(['phone' => '+959100002002', 'name' => 'Reader Two']);
        Sanctum::actingAs($user);

        $this->shelf('dhamma', BookShelf::KIND_CATEGORY, 'dhamma');
        $category = ShopCategory::query()->create(['name' => 'Dhamma', 'slug' => 'dhamma', 'position' => 1, 'is_active' => true]);

        foreach (['One Way of Attending', 'The Arithmetic of Anger', 'Room to Move'] as $index => $title) {
            $this->book([
                'name' => $title,
                'slug' => 'dhamma-'.uniqid(),
                'sku' => 'DH-'.$index,
                'shop_category_id' => $category->id,
                'author_name' => $index === 2 ? 'Nandar Ye Linn' : 'Thiri Maynandi',
            ]);
        }

        $this->getJson('/api/books/shelves/dhamma?limit=2')
            ->assertOk()
            ->assertJsonPath('shelf.kind', 'category')
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('has_more', true)
            ->assertJsonPath('page', 1);

        $this->getJson('/api/books/authors')
            ->assertOk()
            ->assertJsonPath('total', 2)
            ->assertJsonPath('data.0.author_name', 'Thiri Maynandi')
            ->assertJsonPath('data.0.books', 2)
            ->assertJsonPath('data.0.slug', rawurlencode('Thiri Maynandi'));

        $this->getJson('/api/books/authors?q=nandar')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.author_name', 'Nandar Ye Linn');

        $this->getJson('/api/books/authors/'.rawurlencode('Thiri Maynandi'))
            ->assertOk()
            ->assertJsonPath('author.books', 2)
            ->assertJsonCount(2, 'data');

        $this->getJson('/api/books/authors/Nobody%20Here')->assertNotFound();
    }

    public function test_book_detail_describes_the_file_and_the_readers_own_place_in_it(): void
    {
        $user = User::query()->create(['phone' => '+959100002003', 'name' => 'Reader Three']);
        Sanctum::actingAs($user);

        $product = $this->book();
        $other = $this->book(['name' => 'Kitchen Songs', 'slug' => 'kitchen', 'sku' => 'KS-1']);

        $response = $this->getJson('/api/books/'.$product->id);

        $response->assertOk()
            ->assertJsonPath('book.format', 'pdf')
            ->assertJsonPath('book.pages', 214)
            ->assertJsonPath('book.author', 'Thiri Maynandi')
            ->assertJsonPath('book.free', false)
            ->assertJsonPath('access.owned', false)
            ->assertJsonPath('access.can_read', false)
            ->assertJsonPath('access.is_free', false)
            ->assertJsonPath('progress', null)
            ->assertJsonCount(1, 'related');

        $this->assertNotNull($response->json('sample_url'));

        $this->assertDatabaseHas('product_views', ['user_id' => $user->id, 'product_id' => $product->id]);
        $this->assertEquals($other->id, $response->json('related.0.id'));
    }

    public function test_detail_rejects_a_product_that_is_not_a_book(): void
    {
        Sanctum::actingAs(User::query()->create(['phone' => '+959100002004', 'name' => 'Reader Four']));

        $track = $this->book(['product_type' => Product::TYPE_MUSIC, 'slug' => 'track-1', 'sku' => 'TR-1']);
        $hidden = $this->book(['is_active' => false, 'slug' => 'hidden-1', 'sku' => 'HD-1']);

        $this->getJson('/api/books/'.$track->id)->assertNotFound();
        $this->getJson('/api/books/'.$hidden->id)->assertNotFound();
    }

    public function test_claiming_a_free_title_puts_it_in_the_library_without_an_order(): void
    {
        $user = User::query()->create(['phone' => '+959100002005', 'name' => 'Reader Five']);
        Sanctum::actingAs($user);

        $free = $this->book(['price' => 0, 'slug' => 'free-claim', 'sku' => 'FC-1']);
        $paid = $this->book(['slug' => 'paid-claim', 'sku' => 'PC-1']);

        $this->postJson('/api/books/'.$paid->id.'/claim')
            ->assertStatus(422)
            ->assertJsonPath('message', 'This title is not free, so it has to be bought before it can be read.');

        $this->postJson('/api/books/'.$free->id.'/claim')
            ->assertOk()
            ->assertJsonPath('granted', true)
            ->assertJsonPath('access.owned', true)
            ->assertJsonPath('access.can_read', true);

        $this->assertDatabaseCount('product_grants', 1);
        $this->postJson('/api/books/'.$free->id.'/claim')->assertOk();
        $this->assertDatabaseCount('product_grants', 1);

        $library = $this->getJson('/api/shop/library')->assertOk();
        $library->assertJsonPath('data.0.product.id', $free->id);

        $this->getJson('/api/books/'.$free->id)
            ->assertOk()
            ->assertJsonPath('access.can_read', true)
            ->assertJsonPath('book.free', true);
    }

    public function test_granted_books_are_readable_through_the_access_endpoint(): void
    {
        $user = User::query()->create(['phone' => '+959100002006', 'name' => 'Reader Six']);
        Sanctum::actingAs($user);

        $free = $this->book(['price' => 0, 'slug' => 'free-file', 'sku' => 'FF-1']);
        $unclaimed = $this->book(['slug' => 'paid-file', 'sku' => 'PF-1']);
        ProductGrant::query()->create(['user_id' => $user->id, 'product_id' => $free->id, 'source' => ProductGrant::SOURCE_FREE]);

        $this->getJson('/api/shop/products/'.$free->id.'/access')
            ->assertOk()
            ->assertJsonPath('owned', true)
            ->assertJsonPath('granted', true)
            ->assertJsonPath('can_read', true)
            ->assertJsonPath('file.mime', 'application/pdf');

        $this->getJson('/api/shop/products/'.$unclaimed->id.'/access')
            ->assertOk()
            ->assertJsonPath('granted', false)
            ->assertJsonPath('can_read', false);
    }

    public function test_a_bookmark_remembers_the_page_and_drives_continue_reading(): void
    {
        $user = User::query()->create(['phone' => '+959100002007', 'name' => 'Reader Seven']);
        Sanctum::actingAs($user);

        $product = $this->book(['slug' => 'bookmark-1', 'sku' => 'BM-1']);
        $untouched = $this->book(['slug' => 'bookmark-2', 'sku' => 'BM-2']);

        $this->getJson('/api/books/'.$product->id.'/progress')
            ->assertOk()
            ->assertJsonPath('progress', null);

        $this->putJson('/api/books/'.$product->id.'/progress', ['page' => 60, 'page_count' => 240])
            ->assertOk()
            ->assertJsonPath('progress.page', 60)
            ->assertJsonPath('progress.percent', 25)
            ->assertJsonPath('progress.completed', false);

        $this->getJson('/api/books/'.$product->id)
            ->assertOk()
            ->assertJsonPath('progress.page', 60);

        $this->putJson('/api/books/'.$product->id.'/progress', ['page' => 240, 'page_count' => 240])
            ->assertOk()
            ->assertJsonPath('progress.percent', 100)
            ->assertJsonPath('progress.completed', true);

        $record = BookProgress::query()->firstOrFail();
        $this->assertNotNull($record->completed_at);

        // A finished book is not "continue reading", but it still counts as opened.
        $this->putJson('/api/books/'.$untouched->id.'/progress', ['page' => 3, 'page_count' => 40])->assertOk();

        $home = $this->getJson('/api/books/home')->assertOk();
        $home->assertJsonCount(1, 'continue_reading')
            ->assertJsonPath('continue_reading.0.progress.page', 3)
            ->assertJsonPath('continue_reading.0.progress.percent', 7);

        // My library shows the whole shelf at once, so it asks for every bookmark —
        // finished ones included — in a single read instead of one per row.
        $marks = collect($this->getJson('/api/books/progress')->assertOk()->json('data'))->keyBy('product_id');
        $this->assertCount(2, $marks);
        $this->assertSame(100, $marks[$product->id]['percent']);
        $this->assertTrue($marks[$product->id]['completed']);
        $this->assertSame(3, $marks[$untouched->id]['page']);
        $this->assertFalse($marks[$untouched->id]['completed']);

        $this->putJson('/api/books/'.$product->id.'/progress', ['page' => 0])->assertStatus(422);
    }

    public function test_recently_viewed_follows_the_reader_and_can_be_cleared(): void
    {
        $user = User::query()->create(['phone' => '+959100002008', 'name' => 'Reader Eight']);
        Sanctum::actingAs($user);

        $first = $this->book(['slug' => 'recent-1', 'sku' => 'RC-1']);
        $second = $this->book(['slug' => 'recent-2', 'sku' => 'RC-2', 'name' => 'Kitchen Songs']);
        $off = $this->book(['slug' => 'recent-3', 'sku' => 'RC-3', 'is_active' => false]);

        DB::table('product_views')->insert([
            'user_id' => $user->id,
            'product_id' => $off->id,
            'viewed_at' => now()->subMinutes(30),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->getJson('/api/books/'.$first->id)->assertOk();
        $this->getJson('/api/books/'.$second->id)->assertOk();

        $this->getJson('/api/books/recent')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $second->id);

        $this->deleteJson('/api/books/recent')->assertOk()->assertJsonPath('cleared', 3);
        $this->getJson('/api/books/recent')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_the_catalogue_sorts_and_filters_the_way_the_books_screen_asks(): void
    {
        $user = User::query()->create(['phone' => '+959100002009', 'name' => 'Reader Nine']);
        Sanctum::actingAs($user);

        $small = $this->book(['slug' => 'size-small', 'sku' => 'SZ-1', 'digital_size' => 1024, 'name' => 'Thin Read']);
        $large = $this->book(['slug' => 'size-large', 'sku' => 'SZ-2', 'digital_size' => 102400, 'name' => 'Heavy Read']);
        $epub = $this->book([
            'slug' => 'size-epub',
            'sku' => 'SZ-3',
            'name' => 'Pocket Read',
            'digital_mime' => 'application/epub+zip',
            'digital_file_name' => 'Pocket Read.epub',
            'digital_size' => 2048,
        ]);
        $free = $this->book(['slug' => 'size-free', 'sku' => 'SZ-4', 'name' => 'Free Read', 'price' => 0]);

        $this->getJson('/api/shop/products?type=ebook&sort=size_asc')
            ->assertOk()
            ->assertJsonPath('data.0.id', $small->id)
            ->assertJsonPath('data.3.id', $large->id);

        $this->getJson('/api/shop/products?type=ebook&sort=size_desc')
            ->assertOk()
            ->assertJsonPath('data.0.id', $large->id);

        $this->getJson('/api/shop/products?type=ebook&free=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $free->id);

        $this->getJson('/api/shop/products?type=ebook&format=epub')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $epub->id);

        $this->getJson('/api/shop/products?type=ebook&format=pdf')
            ->assertOk()
            ->assertJsonCount(3, 'data');

        $this->getJson('/api/shop/products?q=Pocket')->assertOk()->assertJsonPath('data.0.id', $epub->id);
    }

    public function test_reads_by_others_rank_a_popular_shelf_without_leaking_their_libraries(): void
    {
        $reader = User::query()->create(['phone' => '+959100002010', 'name' => 'Reader Ten']);
        $other = User::query()->create(['phone' => '+959100002011', 'name' => 'Reader Eleven']);
        Sanctum::actingAs($reader);

        $quiet = $this->book(['slug' => 'quiet-1', 'sku' => 'QT-1']);
        $busy = $this->book(['slug' => 'busy-1', 'sku' => 'BY-1', 'name' => 'Busy Read']);

        foreach ([[$reader->id, $quiet->id, 1], [$other->id, $busy->id, 2], [$reader->id, $busy->id, 3]] as [$userId, $productId, $id]) {
            DB::table('product_views')->insert([
                'id' => $id,
                'user_id' => $userId,
                'product_id' => $productId,
                'viewed_at' => now()->subMinutes($id),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $this->shelf('popular', BookShelf::KIND_POPULAR);
        $this->shelf('manual-picks', BookShelf::KIND_MANUAL);

        $response = $this->getJson('/api/books/home')->assertOk();

        // The second shelf is manual with nothing attached, so it drops out entirely.
        $response->assertJsonCount(1, 'shelves')
            ->assertJsonPath('shelves.0.items.0.id', $busy->id)
            ->assertJsonCount(2, 'recently_viewed')
            ->assertJsonPath('recently_viewed.0.id', $quiet->id);
    }
}
