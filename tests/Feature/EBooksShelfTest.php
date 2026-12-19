<?php

namespace Tests\Feature;

use App\Modules\EBooks\Models\EBookAnnotation;
use App\Modules\EBooks\Models\EBookDownload;
use App\Modules\EBooks\Models\EBookEpisode;
use App\Modules\EBooks\Models\EBookFile;
use App\Modules\EBooks\Models\EBookPrintEdition;
use App\Modules\EBooks\Models\EBookPromotion;
use App\Modules\EBooks\Models\EBookRental;
use App\Modules\EBooks\Models\EBookRentalPlan;
use App\Modules\EBooks\Models\EBookSeries;
use App\Modules\Shop\Models\CartItem;
use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Models\ProductGrant;
use App\Modules\Shop\Services\BookLibraryService;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The doors of the e-book shelf, checked the way a reader meets them: the front page rails,
 * the search the tiles sort with, the byline index in Myanmar order, what a visitor may open
 * without paying, what borrowing costs and when the money moves, and the marks a reader leaves
 * behind.
 *
 * The published numbers are part of the contract, so they are asserted as literals here:
 * 37.5 a day, four titles, one collection every fortnight, five hundred and twenty-five kyats
 * for a full cycle, ten saved audio books, and a paper copy delivered free.
 */
class EBooksShelfTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Reading endpoints only hand out a link for bytes that are really on the disk, so the
     * fixtures write them and clean them up like the digital product tests do.
     *
     * @var list<string>
     */
    private array $storedFiles = [];

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        if ($this->storedFiles !== []) {
            Storage::disk($this->digitalDisk())->delete($this->storedFiles);
        }

        parent::tearDown();
    }

    private function digitalDisk(): string
    {
        return (string) config('atutu.shop.digital_disk', 'local');
    }

    private function bytes(string $path, string $contents = '%PDF-1.4 atutu demo'): string
    {
        Storage::disk($this->digitalDisk())->put($path, $contents);
        $this->storedFiles[] = $path;

        return $path;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function book(array $attributes = []): Product
    {
        $uid = uniqid('eb-');

        return Product::query()->create(array_merge([
            'name' => 'မီးပုံးတံတား / The Lantern Bridge',
            'slug' => 'ebook-'.$uid,
            'sku' => 'EB-'.$uid,
            'product_type' => Product::TYPE_EBOOK,
            'description' => 'Three generations under one lamp.',
            'author_name' => 'ကျော်သူ',
            'pages' => 214,
            'language' => 'my',
            'price' => 1200,
            'currency' => 'MMK',
            'digital_path' => $this->bytes('shop-digital/tests/'.$uid.'.pdf'),
            'digital_file_name' => 'The Lantern Bridge.pdf',
            'digital_mime' => 'application/pdf',
            'digital_size' => 4096,
            'is_active' => true,
        ], $attributes));
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function file(Product $product, string $kind, array $attributes = []): EBookFile
    {
        [$ext, $mime] = match ($kind) {
            EBookFile::KIND_AUDIO => ['mp3', 'audio/mpeg'],
            EBookFile::KIND_EPUB => ['epub', 'application/epub+zip'],
            default => ['pdf', 'application/pdf'],
        };

        $path = $this->bytes('shop-digital/tests/'.$kind.'-'.uniqid().'.'.$ext, $kind === EBookFile::KIND_AUDIO ? 'FAKEID3' : 'x');

        return EBookFile::query()->create(array_merge([
            'product_id' => $product->id,
            'kind' => $kind,
            'path' => $path,
            'file_name' => basename($path),
            'mime' => $mime,
            'size_kb' => 1800,
            'position' => 0,
        ], $attributes));
    }

    private function member(string $phone, int $wallet = 0): User
    {
        $user = User::query()->create(['phone' => $phone, 'name' => 'Reader '.substr($phone, -4)]);

        if ($wallet > 0) {
            app(WalletService::class)->credit($user, $wallet, WalletTransaction::REASON_TOPUP);
        }

        return $user;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function plan(array $attributes = []): EBookRentalPlan
    {
        $uid = uniqid('plan-');

        return EBookRentalPlan::query()->create(array_merge([
            'slug' => $uid,
            'name' => 'Borrow by the day',
            'kind' => EBookRentalPlan::KIND_PER_TITLE,
            'daily_rate' => 37.50,
            'period_days' => 14,
            'title_limit' => 1,
            'price' => 0,
            'currency' => 'MMK',
            'position' => 0,
            'is_active' => true,
        ], $attributes));
    }

    private function club(): EBookRentalPlan
    {
        return $this->plan([
            'slug' => 'four-books-fortnight',
            'name' => 'Four books, fortnightly',
            'kind' => EBookRentalPlan::KIND_CLUB,
            'price' => 0,
            'title_limit' => 4,
            'position' => 10,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function series(Product $product, array $attributes = []): EBookSeries
    {
        $uid = uniqid('run-');

        return EBookSeries::query()->create(array_merge([
            'product_id' => $product->id,
            'slug' => $uid,
            'kind' => EBookSeries::KIND_SERIES,
            'cadence' => EBookSeries::CADENCE_DAILY,
            'summary' => 'A novel in parts.',
            'free_episodes' => 2,
            'position' => 0,
            'is_active' => true,
        ], $attributes));
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function episode(EBookSeries $series, int $number, array $attributes = []): EBookEpisode
    {
        return EBookEpisode::query()->create(array_merge([
            'series_id' => $series->id,
            'number' => $number,
            'title' => 'Chapter '.$number,
            'title_my' => 'အခန်း '.$number,
            'format' => EBookEpisode::FORMAT_TEXT,
            'body' => 'The lamp was still lit at chapter '.$number.'.',
            'word_count' => 1200,
            'status' => EBookEpisode::STATUS_PUBLISHED,
            'published_at' => now()->subDays(10 - $number),
            'is_free' => false,
        ], $attributes));
    }

    /**
     * @return array<string, mixed>
     */
    private function wallet(User $user): array
    {
        return app(WalletService::class)->summary($user);
    }

    public function test_home_lists_the_shelves_a_reader_lands_on_and_hides_the_inactive_book(): void
    {
        $reader = $this->member('+959100003001');
        Sanctum::actingAs($reader);

        $pdf = $this->book(['sku' => 'HOME-PDF', 'slug' => 'home-pdf', 'author_name' => 'ကျော်သူ']);
        $audio = $this->book(['sku' => 'HOME-AUD', 'slug' => 'home-audio', 'author_name' => 'Mya Tan']);
        $this->file($audio, EBookFile::KIND_AUDIO, ['duration_seconds' => 900]);
        $hidden = $this->book(['sku' => 'HOME-OFF', 'slug' => 'home-hidden', 'is_active' => false]);

        $home = $this->getJson('/api/ebooks/home')->assertOk();

        $home->assertJsonPath('currency', 'MMK')
            ->assertJsonPath('stats.books', 2)
            ->assertJsonPath('stats.audio', 1)
            ->assertJsonCount(2, 'new_arrivals')
            ->assertJsonPath('new_arrivals.0.id', $audio->id)
            ->assertJsonPath('new_arrivals.0.formats.0', 'audio')
            ->assertJsonPath('new_arrivals.0.has_audio', true)
            ->assertJsonPath('new_arrivals.1.id', $pdf->id)
            ->assertJsonPath('cheap.0.id', $pdf->id)
            ->assertJsonPath('authors.0.letter', 'က')
            ->assertJsonPath('free_day.enabled', true)
            ->assertJsonPath('borrowed', []);

        $this->assertStringNotContainsString($hidden->slug, $home->getContent());

        // The same shelf through the versioned mount arrives wrapped, not flat.
        $this->getJson('/api/v1/ebooks/home')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.stats.audio', 1);
    }

    public function test_search_filters_the_way_the_browse_tiles_sort(): void
    {
        $cheap = $this->book(['sku' => 'S-CHEAP', 'slug' => 's-cheap', 'price' => 200, 'name' => 'မီးပုံးတံတား']);
        $dear = $this->book(['sku' => 'S-DEAR', 'slug' => 's-dear', 'price' => 5000, 'name' => 'Night Train to Mandalay']);
        $gift = $this->book(['sku' => 'S-FREE', 'slug' => 's-free', 'price' => 0, 'name' => 'Dhamma on a Sunday']);
        $spoken = $this->book(['sku' => 'S-AUDIO', 'slug' => 's-audio', 'price' => 900, 'name' => 'Voices of Bagan', 'author_name' => 'Mya Tan']);
        $this->file($spoken, EBookFile::KIND_AUDIO);
        $this->book(['sku' => 'S-OFF', 'slug' => 's-off', 'is_active' => false]);

        $this->getJson('/api/ebooks/search?q=မီးပုံး')
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('items.0.id', $cheap->id);

        $this->getJson('/api/ebooks/search?max_price=250')
            ->assertOk()
            ->assertJsonPath('total', 2)
            ->assertJsonPath('items.0.id', $gift->id);

        $this->getJson('/api/ebooks/search?free=1')
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('items.0.id', $gift->id)
            ->assertJsonPath('items.0.free', true);

        $this->getJson('/api/ebooks/search?format=audio')
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('items.0.id', $spoken->id);

        // A format nobody ships is dropped rather than answering with an empty shelf.
        $this->getJson('/api/ebooks/search?format=djvu')
            ->assertOk()
            ->assertJsonPath('total', 4);

        $this->getJson('/api/ebooks/search?author=Mya')
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('items.0.name', 'Voices of Bagan');

        $this->getJson('/api/ebooks/search?sort=price&limit=2')
            ->assertOk()
            ->assertJsonPath('pages', 2)
            ->assertJsonPath('items.0.id', $gift->id)
            ->assertJsonPath('items.1.id', $cheap->id);
    }

    public function test_the_author_index_files_bylines_in_myanmar_order_not_codepoint_order(): void
    {
        $this->book(['sku' => 'AU-1', 'slug' => 'au-1', 'author_name' => 'Mya Tan']);
        $this->book(['sku' => 'AU-2', 'slug' => 'au-2', 'author_name' => 'နဂါး']);
        $this->book(['sku' => 'AU-3', 'slug' => 'au-3', 'author_name' => 'ဦးပုည']);
        $this->book(['sku' => 'AU-4', 'slug' => 'au-4', 'author_name' => 'ကျော်သူ']);
        $this->book(['sku' => 'AU-5', 'slug' => 'au-5', 'author_name' => 'အေးချမ်း']);
        $this->book(['sku' => 'AU-6', 'slug' => 'au-6', 'author_name' => 'သူရ', 'is_active' => false]);

        $index = $this->getJson('/api/ebooks/authors?fresh=1')->assertOk();

        $index->assertJsonPath('total', 5)
            ->assertJsonPath('groups.0.letter', 'က')
            ->assertJsonPath('groups.0.authors.0', 'ကျော်သူ');

        $this->assertSame(
            ['က', 'န', 'အ', 'ဦ', 'M'],
            array_column($index->json('groups'), 'letter'),
            'the recited alphabet files က before န before အ before ဦ, and Latin names after the native letters',
        );

        $this->getJson('/api/ebooks/authors/'.rawurlencode('ဦးပုည'))
            ->assertOk()
            ->assertJsonPath('author', 'ဦးပုည')
            ->assertJsonPath('letter', 'ဦ')
            ->assertJsonPath('total', 1)
            ->assertJsonPath('items.0.author', 'ဦးပုည')
            ->assertJsonPath('items.0.author_letter', 'ဦ');
    }

    public function test_a_visitor_may_open_the_sample_but_never_the_whole_book(): void
    {
        $locked = $this->book(['sku' => 'OP-PDF', 'slug' => 'op-pdf']);
        $sampled = $this->book(['sku' => 'OP-SAMPLE', 'slug' => 'op-sample']);
        $this->file($sampled, EBookFile::KIND_EPUB, ['position' => 0]);
        $this->file($sampled, EBookFile::KIND_SAMPLE, ['position' => 1, 'pages' => 10]);

        $this->getJson('/api/ebooks/'.$locked->id.'/open')->assertForbidden();

        $open = $this->getJson('/api/ebooks/'.$sampled->id.'/open')->assertOk();

        $open->assertJsonPath('product.id', $sampled->id)
            ->assertJsonPath('access.can_read', false)
            ->assertJsonPath('access.owned', false)
            ->assertJsonPath('access.source', null)
            ->assertJsonPath('access.expires_at', null)
            ->assertJsonPath('access.formats.0', 'epub')
            ->assertJsonPath('file.kind', 'sample')
            ->assertJsonPath('settings', null)
            ->assertJsonPath('marks', null);

        $this->assertSame(null, $open->json('access.files.0.url'), 'the paid file stays unsigned for a visitor');
        $this->assertNotEmpty($open->json('access.files.1.url'), 'the sample link has to be fetchable or the page is blank');
        $this->assertNotEmpty($open->json('file.url'));
        $this->assertSame('epub', $open->json('access.files.0.kind'));
    }

    public function test_a_title_the_member_holds_opens_with_a_signed_link_and_their_page_set(): void
    {
        $reader = $this->member('+959100003002');
        $book = $this->book(['sku' => 'OWN-1', 'slug' => 'own-1']);
        $this->file($book, EBookFile::KIND_EPUB, ['position' => 1]);
        $this->file($book, EBookFile::KIND_PDF, ['position' => 2]);
        ProductGrant::query()->create([
            'user_id' => $reader->id,
            'product_id' => $book->id,
            'source' => ProductGrant::SOURCE_FREE,
        ]);
        Sanctum::actingAs($reader);

        $this->putJson('/api/ebooks/'.$book->id.'/progress', ['page' => 88, 'page_count' => 214])->assertOk();

        $open = $this->getJson('/api/ebooks/'.$book->id.'/open')->assertOk();

        $open->assertJsonPath('access.can_read', true)
            ->assertJsonPath('access.owned', true)
            ->assertJsonPath('access.source', 'owned')
            ->assertJsonPath('file.kind', 'epub')
            ->assertJsonPath('settings.font_family', 'myanmar')
            ->assertJsonPath('settings.per_title', false)
            ->assertJsonPath('progress.page', 88)
            ->assertJsonPath('progress.percent', 41);

        $this->assertNotEmpty($open->json('file.url'));

        // One progress store: the Books tile answers the same page the reader reached here.
        $this->assertSame(88, (int) app(BookLibraryService::class)->progressFor($reader, $book)['page']);
    }

    public function test_free_books_open_only_on_the_day_they_are_scheduled(): void
    {
        $today = $this->book(['sku' => 'FD-1', 'slug' => 'fd-1', 'price' => 800]);
        $otherDay = $this->book(['sku' => 'FD-2', 'slug' => 'fd-2', 'price' => 800]);

        EBookPromotion::query()->create([
            'kind' => EBookPromotion::KIND_FREE_DAY,
            'product_id' => $today->id,
            'weekday' => (int) now()->dayOfWeek,
            'title' => 'Free today',
            'position' => 0,
            'is_active' => true,
        ]);
        EBookPromotion::query()->create([
            'kind' => EBookPromotion::KIND_FREE_DAY,
            'product_id' => $otherDay->id,
            'weekday' => (int) now()->addDay()->dayOfWeek,
            'is_active' => true,
        ]);

        $day = $this->getJson('/api/ebooks/free-day')->assertOk();

        $day->assertJsonPath('enabled', true)
            ->assertJsonPath('weekday', 5)
            ->assertJsonPath('label', 'friday')
            ->assertJsonPath('total', 1)
            ->assertJsonPath('items.0.id', $today->id)
            ->assertJsonPath('items.0.free_today', true)
            ->assertJsonPath('items.0.can_read', true);

        $this->getJson('/api/ebooks/'.$today->id.'/open')
            ->assertOk()
            ->assertJsonPath('access.free_today', true)
            ->assertJsonPath('access.source', 'free_day')
            ->assertJsonPath('file.kind', 'pdf');

        $this->getJson('/api/ebooks/'.$otherDay->id.'/open')->assertForbidden();

        config(['atutu.ebooks.free_day.enabled' => false]);

        $this->getJson('/api/ebooks/free-day')->assertOk()->assertJsonPath('total', 0);
        $this->getJson('/api/ebooks/'.$today->id.'/open')->assertForbidden();
    }

    public function test_a_scheduled_price_replaces_the_listed_one_on_the_shelf(): void
    {
        $book = $this->book(['sku' => 'PR-1', 'slug' => 'pr-1', 'price' => 4500]);

        EBookPromotion::query()->create([
            'kind' => EBookPromotion::KIND_PRICE,
            'product_id' => $book->id,
            'price' => 50,
            'starts_at' => now()->subHour(),
            'ends_at' => now()->addWeek(),
            'is_active' => true,
        ]);

        $this->getJson('/api/ebooks/'.$book->id)
            ->assertOk()
            ->assertJsonPath('book.id', $book->id)
            ->assertJsonPath('book.price', 50)
            ->assertJsonPath('book.listed_price', 4500)
            ->assertJsonPath('price.listed', 4500)
            ->assertJsonPath('price.promo', 50)
            ->assertJsonPath('detail.pages', 214);
    }

    public function test_the_published_borrowing_rate_is_what_the_plans_answer(): void
    {
        $this->plan(['slug' => 'borrow-by-day', 'name' => 'Borrow by the day', 'position' => 0]);
        $this->club();
        $book = $this->book(['sku' => 'RATE-1', 'slug' => 'rate-1']);

        $plans = $this->getJson('/api/ebooks/rental-plans')->assertOk();

        $plans->assertJsonPath('currency', 'MMK')
            ->assertJsonPath('plans.0.daily_rate', 37.5)
            ->assertJsonPath('plans.0.period_days', 14)
            ->assertJsonPath('plans.0.cycle_price', 525)
            ->assertJsonPath('plans.0.club', false)
            ->assertJsonPath('plans.1.kind', 'club')
            ->assertJsonPath('plans.1.title_limit', 4)
            ->assertJsonPath('plans.1.club', true)
            ->assertJsonPath('rules.max_active', 12)
            ->assertJsonPath('rules.refund_partial', true);

        $this->getJson('/api/ebooks/'.$book->id.'/rental-quote?days=3')
            ->assertOk()
            ->assertJsonPath('daily_rate', 37.5)
            ->assertJsonPath('days', 3)
            ->assertJsonPath('amount', 113)
            ->assertJsonPath('club', false)
            ->assertJsonPath('held', null)
            ->assertJsonPath('wallet', null);

        // The title page quotes every open plan, so the reader sees the fortnight beside the day.
        $this->getJson('/api/ebooks/'.$book->id)
            ->assertOk()
            ->assertJsonPath('rental.plans.0.daily_rate', 37.5)
            ->assertJsonPath('rental.plans.0.amount', 525);
    }

    public function test_borrowing_moves_the_wallet_first_and_the_file_opens_after(): void
    {
        $perTitle = $this->plan(['slug' => 'borrow-by-day']);
        $reader = $this->member('+959100003003', 1000);
        $book = $this->book(['sku' => 'BOR-1', 'slug' => 'bor-1']);
        Sanctum::actingAs($reader);

        $this->getJson('/api/ebooks/'.$book->id.'/open')->assertForbidden();

        $borrow = $this->postJson('/api/ebooks/'.$book->id.'/rentals', ['plan_id' => $perTitle->id, 'days' => 3])
            ->assertCreated();

        $borrow->assertJsonPath('rental.status', 'active')
            ->assertJsonPath('rental.days_billed', 3)
            ->assertJsonPath('rental.amount_billed', 113)
            ->assertJsonPath('access.can_read', true)
            ->assertJsonPath('access.source', 'rental')
            ->assertJsonPath('wallet.balance', 887);

        $this->getJson('/api/ebooks/'.$book->id.'/open')
            ->assertOk()
            ->assertJsonPath('access.borrowed', true)
            ->assertJsonPath('access.source', 'rental')
            ->assertJsonPath('file.kind', 'pdf');

        $list = $this->getJson('/api/ebooks/rentals')->assertOk();

        $list->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.product_id', $book->id)
            ->assertJsonPath('data.0.daily_rate', 37.5)
            // The cycle rail is the club collection, and a pay-per-title loan is not in it;
            // the rate shown there is still the advertised one.
            ->assertJsonPath('cycle.titles', 0)
            ->assertJsonPath('cycle.daily_rate', 37.5)
            ->assertJsonPath('wallet.balance', 887);

        // A second borrow of the same title is refused rather than silently paid for twice.
        $this->postJson('/api/ebooks/'.$book->id.'/rentals', ['plan_id' => $perTitle->id, 'days' => 1])
            ->assertStatus(422);
        $this->assertDatabaseCount('ebook_rentals', 1);
    }

    public function test_a_retried_borrow_carries_the_same_key_and_charges_once(): void
    {
        $perTitle = $this->plan(['slug' => 'retry-by-day']);
        $reader = $this->member('+959100003004', 1000);
        $book = $this->book(['sku' => 'IDEM-1', 'slug' => 'idem-1']);
        Sanctum::actingAs($reader);

        $first = $this->postJson(
            '/api/ebooks/'.$book->id.'/rentals',
            ['plan_id' => $perTitle->id, 'days' => 4],
            ['Idempotency-Key' => 'rental-retry-0001'],
        )->assertCreated();

        $second = $this->postJson(
            '/api/ebooks/'.$book->id.'/rentals',
            ['plan_id' => $perTitle->id, 'days' => 4],
            ['Idempotency-Key' => 'rental-retry-0001'],
        )->assertCreated();

        $this->assertSame('true', $second->headers->get('Idempotency-Replayed'));
        $this->assertSame($first->json('rental.id'), $second->json('rental.id'));
        $this->assertSame(850, $this->wallet($reader)['balance']);
        $this->assertDatabaseCount('ebook_rentals', 1);
    }

    public function test_a_wallet_that_is_short_does_not_open_a_book(): void
    {
        $perTitle = $this->plan(['slug' => 'short-by-day']);
        $reader = $this->member('+959100003005', 100);
        $book = $this->book(['sku' => 'SHORT-1', 'slug' => 'short-1']);
        Sanctum::actingAs($reader);

        $this->postJson('/api/ebooks/'.$book->id.'/rentals', ['plan_id' => $perTitle->id])
            ->assertStatus(422);

        $this->assertDatabaseCount('ebook_rentals', 0);
        $this->assertSame(100, $this->wallet($reader)['balance']);
        $this->getJson('/api/ebooks/'.$book->id.'/open')->assertForbidden();
    }

    public function test_the_club_bills_four_titles_as_one_line_when_the_fortnight_closes(): void
    {
        $club = $this->club();
        $reader = $this->member('+959100003006', 5000);
        $titles = [];

        foreach (range(1, 4) as $n) {
            $titles[] = $this->book(['sku' => 'CLUB-'.$n, 'slug' => 'club-'.$n]);
        }

        Sanctum::actingAs($reader);

        foreach ($titles as $book) {
            $this->postJson('/api/ebooks/'.$book->id.'/rentals', ['plan_id' => $club->id])
                ->assertCreated()
                ->assertJsonPath('rental.amount_billed', 0)
                ->assertJsonPath('wallet.balance', 5000);
        }

        // Taking a fifth title on the same plan is the limit, not the wallet, that says no.
        $fifth = $this->book(['sku' => 'CLUB-5', 'slug' => 'club-5']);
        $this->postJson('/api/ebooks/'.$fifth->id.'/rentals', ['plan_id' => $club->id])->assertStatus(422);

        $this->getJson('/api/ebooks/rentals')
            ->assertOk()
            ->assertJsonCount(4, 'data')
            ->assertJsonPath('cycle.titles', 4)
            ->assertJsonPath('cycle.limit', 4)
            ->assertJsonPath('cycle.daily_rate', 37.5);

        // A fortnight passes, and the cycle is collected by the same command the scheduler runs.
        Carbon::setTestNow(now()->addDays(13)->addHours(23));
        EBookRental::query()->update(['next_bill_at' => now()->subMinute()]);

        $this->artisan('ebooks:settle-rentals')->assertSuccessful();

        $debits = WalletTransaction::query()
            ->where('user_id', $reader->id)
            ->where('type', WalletTransaction::TYPE_DEBIT)
            ->get();

        $this->assertCount(1, $debits, 'the club collects one grouped line, not one per title');
        $this->assertSame(2100, (int) $debits[0]->amount);
        $this->assertSame('ebook_rental_cycle', $debits[0]->metadata['purpose'] ?? null);
        $this->assertCount(4, $debits[0]->metadata['rental_ids'] ?? []);
        $this->assertSame(2900, $this->wallet($reader)['balance']);

        $this->getJson('/api/ebooks/rentals')
            ->assertOk()
            ->assertJsonPath('data.0.days_billed', 14)
            ->assertJsonPath('data.0.amount_billed', 525)
            ->assertJsonPath('data.0.open', true);
    }

    public function test_returning_a_book_early_gives_back_the_days_it_was_not_read(): void
    {
        $perTitle = $this->plan(['slug' => 'refund-by-day']);
        $reader = $this->member('+959100003007', 1000);
        $book = $this->book(['sku' => 'RET-1', 'slug' => 'ret-1']);
        Sanctum::actingAs($reader);

        $rental = $this->postJson('/api/ebooks/'.$book->id.'/rentals', ['plan_id' => $perTitle->id])
            ->assertCreated()
            ->json('rental');

        $this->assertSame(525, $rental['amount_billed']);

        // Ten of the fourteen paid days are still ahead of the reader when the book goes back.
        EBookRental::query()->whereKey($rental['id'])->update(['ends_at' => now()->addDays(10)]);

        $returned = $this->deleteJson('/api/ebooks/rentals/'.$rental['id'], ['reason' => 'Finished early'])
            ->assertOk();

        $returned->assertJsonPath('rental.status', 'cancelled')
            ->assertJsonPath('refund', 375)
            ->assertJsonPath('wallet.balance', 850);

        $this->getJson('/api/ebooks/'.$book->id.'/open')->assertForbidden();
        $this->getJson('/api/ebooks/rentals')->assertOk()->assertJsonCount(0, 'data')->assertJsonCount(1, 'history');
    }

    public function test_the_shelf_answers_with_everything_the_member_holds(): void
    {
        $reader = $this->member('+959100003008', 2000);
        $bought = $this->book(['sku' => 'SH-OWN', 'slug' => 'sh-own']);
        $borrowed = $this->book(['sku' => 'SH-ROW', 'slug' => 'sh-row']);
        $listened = $this->book(['sku' => 'SH-AUD', 'slug' => 'sh-aud', 'price' => 0]);
        $this->file($listened, EBookFile::KIND_AUDIO);
        ProductGrant::query()->create([
            'user_id' => $reader->id,
            'product_id' => $bought->id,
            'source' => ProductGrant::SOURCE_FREE,
        ]);
        $plan = $this->plan(['slug' => 'shelf-plan']);

        $this->getJson('/api/ebooks/shelf')->assertUnauthorized();

        Sanctum::actingAs($reader);

        $this->putJson('/api/ebooks/'.$bought->id.'/progress', ['page' => 12])->assertOk();
        $this->putJson('/api/ebooks/'.$listened->id.'/listening', ['position_seconds' => 600, 'duration_seconds' => 1200])->assertOk();
        $this->postJson('/api/ebooks/'.$listened->id.'/offline', ['kind' => 'audio'])->assertSuccessful();
        $this->postJson('/api/ebooks/'.$borrowed->id.'/rentals', ['plan_id' => $plan->id, 'days' => 2])->assertCreated();

        $shelf = $this->getJson('/api/ebooks/shelf')->assertOk();

        $shelf->assertJsonPath('counts.owned', 1)
            ->assertJsonPath('counts.borrowed', 1)
            ->assertJsonPath('counts.listening', 1)
            ->assertJsonPath('counts.offline', 1)
            ->assertJsonPath('owned.0.id', $bought->id)
            ->assertJsonPath('owned.0.read.page', 12)
            ->assertJsonPath('borrowed.0.name', $borrowed->name)
            ->assertJsonPath('continue_reading.0.id', $bought->id)
            ->assertJsonPath('listening.0.percent', 50)
            ->assertJsonPath('offline.0.kind', 'audio');
    }

    public function test_reader_settings_are_clamped_instead_of_refused_and_can_be_per_title(): void
    {
        $reader = $this->member('+959100003009');
        $book = $this->book(['sku' => 'SET-1', 'slug' => 'set-1']);
        Sanctum::actingAs($reader);

        $global = $this->putJson('/api/ebooks/reader/settings', [
            'theme' => 'night',
            'font_family' => 'comic-sans',
            'font_size' => 900,
            'line_height' => 40,
            'margin' => 99,
            'page_turn' => 'swipe',
            'keep_awake' => true,
        ])->assertOk();

        $global->assertJsonPath('settings.theme', 'night')
            ->assertJsonPath('settings.font_family', 'myanmar')
            ->assertJsonPath('settings.font_size', 44)
            ->assertJsonPath('settings.line_height', 100)
            ->assertJsonPath('settings.margin', 64)
            ->assertJsonPath('settings.page_turn', 'swipe')
            ->assertJsonPath('settings.keep_awake', true)
            ->assertJsonPath('settings.per_title', false);

        $this->putJson('/api/ebooks/reader/settings?product_id='.$book->id, ['theme' => 'sepia', 'font_size' => 22])
            ->assertOk()
            ->assertJsonPath('settings.product_id', $book->id)
            ->assertJsonPath('settings.per_title', true);

        $scoped = $this->getJson('/api/ebooks/reader/settings?product_id='.$book->id)->assertOk();

        $scoped->assertJsonPath('settings.theme', 'sepia')
            ->assertJsonPath('settings.font_size', 22)
            ->assertJsonPath('settings.page_turn', 'swipe');

        $this->getJson('/api/ebooks/reader/settings')
            ->assertOk()
            ->assertJsonPath('settings.theme', 'night')
            ->assertJsonPath('settings.per_title', false);
    }

    public function test_a_bookmark_moves_and_notes_stack(): void
    {
        $reader = $this->member('+959100003010');
        $book = $this->book(['sku' => 'MK-1', 'slug' => 'mk-1']);
        Sanctum::actingAs($reader);

        $first = $this->postJson('/api/ebooks/'.$book->id.'/marks', [
            'kind' => 'bookmark', 'page' => 7, 'quote' => 'The lamp was still lit.',
        ])->assertCreated()->json('mark.id');

        $again = $this->postJson('/api/ebooks/'.$book->id.'/marks', ['kind' => 'bookmark', 'page' => 7])
            ->assertCreated()
            ->json('mark.id');

        $this->assertSame($first, $again, 'the same page bookmarked twice is one bookmark, not two');

        $this->postJson('/api/ebooks/'.$book->id.'/marks', ['kind' => 'bookmark', 'page' => 9])->assertCreated();
        $note = $this->postJson('/api/ebooks/'.$book->id.'/marks', [
            'kind' => 'note', 'page' => 9, 'content' => 'Compare the second telling.',
        ])->assertCreated()->json('mark.id');

        $this->postJson('/api/ebooks/'.$book->id.'/marks', [
            'kind' => 'note', 'page' => 9, 'content' => 'And a second thought on the same page.',
        ])->assertCreated();

        $this->getJson('/api/ebooks/'.$book->id.'/marks')
            ->assertOk()
            ->assertJsonPath('count', 4)
            ->assertJsonCount(2, 'bookmarks')
            ->assertJsonCount(2, 'notes');

        $this->patchJson('/api/ebooks/marks/'.$note, ['content' => 'Rewritten in the margin.'])
            ->assertOk()
            ->assertJsonPath('mark.content', 'Rewritten in the margin.');

        $this->deleteJson('/api/ebooks/marks/'.$note)->assertOk()->assertJsonPath('deleted', true);
        $this->getJson('/api/ebooks/'.$book->id.'/marks')->assertOk()->assertJsonPath('count', 3);

        // A mark with no place in the book cannot be drawn by a reader.
        $this->postJson('/api/ebooks/'.$book->id.'/marks', ['kind' => 'highlight'])->assertStatus(422);
    }

    public function test_another_member_cannot_touch_my_marks_or_my_downloads(): void
    {
        $owner = $this->member('+959100003011');
        $other = $this->member('+959100003012');
        $book = $this->book(['sku' => 'MK-PRIV', 'slug' => 'mk-priv']);
        Sanctum::actingAs($owner);

        $mark = $this->postJson('/api/ebooks/'.$book->id.'/marks', ['page' => 3, 'kind' => 'note', 'content' => 'mine'])->json('mark.id');
        $download = $this->postJson('/api/ebooks/'.$book->id.'/offline', ['kind' => 'pdf'])->json('id');

        Sanctum::actingAs($other);

        // Another reader's margin is not merely unwritable, it is not there at all.
        $this->patchJson('/api/ebooks/marks/'.$mark, ['content' => 'not mine'])->assertNotFound();
        $this->deleteJson('/api/ebooks/marks/'.$mark)->assertNotFound();
        $this->deleteJson('/api/ebooks/offline/'.$download)->assertNotFound();

        $this->getJson('/api/ebooks/'.$book->id.'/marks')->assertOk()->assertJsonPath('count', 0);
        $this->getJson('/api/ebooks/offline')->assertOk()->assertJsonPath('items', []);
    }

    public function test_a_listening_position_becomes_the_percent_the_widget_draws(): void
    {
        $reader = $this->member('+959100003013');
        $book = $this->book(['sku' => 'LSN-1', 'slug' => 'lsn-1']);
        $audio = $this->file($book, EBookFile::KIND_AUDIO, ['duration_seconds' => 1200]);
        $other = $this->book(['sku' => 'LSN-2', 'slug' => 'lsn-2']);
        Sanctum::actingAs($reader);

        $this->putJson('/api/ebooks/'.$book->id.'/listening', [
            'file_id' => $audio->id, 'position_seconds' => 900, 'duration_seconds' => 1200,
        ])->assertOk()->assertJsonPath('listening.percent', 75);

        $this->putJson('/api/ebooks/'.$book->id.'/listening', [
            'position_seconds' => 300, 'duration_seconds' => 1200,
        ])->assertOk()->assertJsonPath('listening.percent', 75);

        $this->putJson('/api/ebooks/'.$book->id.'/listening', [
            'position_seconds' => 1200, 'duration_seconds' => 1200,
        ])->assertOk()
            ->assertJsonPath('listening.percent', 100)
            ->assertJsonPath('listening.finished', true)
            ->assertJsonPath('listening.file_id', $audio->id);

        $this->putJson('/api/ebooks/'.$other->id.'/listening', ['file_id' => $audio->id, 'position_seconds' => 10])
            ->assertStatus(422);

        $this->getJson('/api/ebooks/'.$book->id.'/listening')
            ->assertOk()
            ->assertJsonPath('listening.position_seconds', 1200);
    }

    public function test_the_saved_collection_holds_ten_audio_books_and_no_more(): void
    {
        config(['atutu.ebooks.offline.audio_quota' => 2]);

        $reader = $this->member('+959100003014');
        Sanctum::actingAs($reader);

        $titles = [];
        $files = [];

        foreach (range(1, 3) as $n) {
            $book = $this->book(['sku' => 'OFL-'.$n, 'slug' => 'ofl-'.$n]);
            $files[] = $this->file($book, EBookFile::KIND_AUDIO, ['duration_seconds' => 600, 'size_kb' => 5000]);
            $titles[] = $book;
        }

        $this->postJson('/api/ebooks/'.$titles[0]->id.'/offline', ['kind' => 'audio', 'file_id' => $files[0]->id])
            ->assertSuccessful()
            ->assertJsonPath('quota.audio_limit', 2)
            ->assertJsonPath('quota.audio_used', 1)
            ->assertJsonPath('file_id', $files[0]->id)
            ->assertJsonPath('bytes', 5120000);

        $this->postJson('/api/ebooks/'.$titles[1]->id.'/offline', ['kind' => 'audio'])
            ->assertSuccessful()
            ->assertJsonPath('quota.audio_used', 2);

        $this->postJson('/api/ebooks/'.$titles[2]->id.'/offline', ['kind' => 'audio'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('download');

        // Saving the same recording again refreshes the row instead of eating the quota.
        $this->postJson('/api/ebooks/'.$titles[1]->id.'/offline', ['kind' => 'audio'])
            ->assertSuccessful()
            ->assertJsonPath('quota.audio_used', 2);

        $saved = $this->getJson('/api/ebooks/offline')->assertOk();

        $saved->assertJsonCount(2, 'items')->assertJsonPath('quota.audio_limit', 2);

        $dropped = $saved->json('items.0.id');
        $this->deleteJson('/api/ebooks/offline/'.$dropped)->assertOk()->assertJsonPath('deleted', true);
        $this->getJson('/api/ebooks/offline')->assertOk()->assertJsonCount(1, 'items');

        $this->postJson('/api/ebooks/'.$titles[2]->id.'/offline', ['kind' => 'audio'])->assertSuccessful();
    }

    public function test_a_chapter_that_is_not_paid_for_arrives_without_its_text(): void
    {
        $run = $this->book(['sku' => 'SER-RUN', 'slug' => 'ser-run', 'price' => 300]);
        $series = $this->series($run, ['free_episodes' => 2]);
        $this->episode($series, 1);
        $this->episode($series, 2);
        $third = $this->episode($series, 3);

        $page = $this->getJson('/api/ebooks/series/'.$series->id)->assertOk();

        $page->assertJsonPath('cadence', 'daily')
            ->assertJsonPath('episode_count', 3)
            ->assertJsonPath('latest.number', 3)
            ->assertJsonPath('episodes.0.number', 3)
            ->assertJsonPath('following', false)
            ->assertJsonPath('unread', 0);

        $this->assertNotEmpty($page->json('next_update'));

        $this->getJson('/api/ebooks/episodes/'.$third->id)
            ->assertOk()
            ->assertJsonPath('can_read', false)
            ->assertJsonPath('locked', true)
            ->assertJsonMissingPath('body');

        $this->getJson('/api/ebooks/episodes/'.$this->episode($series, 4, ['status' => EBookEpisode::STATUS_DRAFT])->id)
            ->assertNotFound();

        $reader = $this->member('+959100003015');
        ProductGrant::query()->create([
            'user_id' => $reader->id,
            'product_id' => $run->id,
            'source' => ProductGrant::SOURCE_FREE,
        ]);
        Sanctum::actingAs($reader);

        $this->getJson('/api/ebooks/episodes/'.$third->id)
            ->assertOk()
            ->assertJsonPath('can_read', true)
            ->assertJsonPath('body', 'The lamp was still lit at chapter 3.');
    }

    public function test_following_a_run_reports_new_parts_and_the_dawn_command_releases_them(): void
    {
        $run = $this->book(['sku' => 'SER-NIGHT', 'slug' => 'ser-night']);
        $series = $this->series($run, ['free_episodes' => 1]);
        $this->episode($series, 1);
        $this->episode($series, 2);
        $scheduled = $this->episode($series, 3, [
            'status' => EBookEpisode::STATUS_SCHEDULED,
            'published_at' => now()->addMinutes(30),
        ]);

        $reader = $this->member('+959100003016');
        Sanctum::actingAs($reader);

        $this->getJson('/api/ebooks/updates')->assertOk()->assertJsonPath('data', []);

        $this->postJson('/api/ebooks/series/'.$series->id.'/follow')
            ->assertOk()
            ->assertJsonPath('following', true);

        $this->getJson('/api/ebooks/series/'.$series->id)->assertOk()->assertJsonPath('following', true);

        // Nothing new yet: the follow remembers the latest published part.
        $this->getJson('/api/ebooks/updates')->assertOk()->assertJsonPath('data', []);

        Carbon::setTestNow(now()->addHours(6));

        $this->artisan('ebooks:settle-rentals --limit=1')->assertSuccessful();

        $this->assertSame(
            EBookEpisode::STATUS_PUBLISHED,
            (string) $scheduled->refresh()->status,
            'a chapter written last night appears without anyone at a keyboard',
        );

        $updates = $this->getJson('/api/ebooks/updates')->assertOk();

        $updates->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.new_count', 1)
            ->assertJsonPath('data.0.latest.number', 3)
            ->assertJsonPath('data.0.muted', false);

        $this->postJson('/api/ebooks/episodes/'.$scheduled->id.'/read')
            ->assertOk()
            ->assertJsonPath('last_episode_id', $scheduled->id);

        $this->getJson('/api/ebooks/updates')->assertOk()->assertJsonPath('data', []);

        $this->postJson('/api/ebooks/series/'.$series->id.'/mute', ['muted' => true])
            ->assertOk()
            ->assertJsonPath('muted', true);

        $this->deleteJson('/api/ebooks/series/'.$series->id.'/follow')
            ->assertOk()
            ->assertJsonPath('following', false);
    }

    public function test_a_serial_shelf_groups_the_run_and_its_magazine_uses_the_same_rails(): void
    {
        $novel = $this->book(['sku' => 'SER-KIND', 'slug' => 'ser-kind']);
        $series = $this->series($novel, ['slug' => 'nightly-novel']);
        $this->episode($series, 1);

        $journal = $this->book(['sku' => 'SER-MAG', 'slug' => 'ser-mag']);
        $magazine = $this->series($journal, ['kind' => EBookSeries::KIND_MAGAZINE, 'slug' => 'the-faces', 'cadence' => 'monthly']);
        $this->episode($magazine, 1, ['issue_label' => 'December']);

        $this->getJson('/api/ebooks/series')->assertOk()
            ->assertJsonPath('kind', 'series')
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.slug', 'nightly-novel');

        $this->getJson('/api/ebooks/series?kind=magazine')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.kind', 'magazine')
            ->assertJsonPath('data.0.latest.issue_label', 'December');

        $this->getJson('/api/ebooks/'.$novel->id.'/series')
            ->assertOk()
            ->assertJsonPath('id', $series->id)
            ->assertJsonPath('name', $novel->name);

        $this->getJson('/api/ebooks/'.$journal->id.'/series')->assertOk()->assertJsonPath('kind', 'magazine');
    }

    public function test_a_paper_copy_from_the_reading_page_lands_in_the_cart_for_delivery(): void
    {
        $reader = $this->member('+959100003017');
        $book = $this->book(['sku' => 'PRN-1', 'slug' => 'prn-1']);
        $paper = Product::query()->create([
            'name' => 'The Lantern Bridge (hardcover)',
            'slug' => 'prn-1-paper',
            'sku' => 'PRN-1-HC',
            'product_type' => Product::TYPE_PHYSICAL,
            'author_name' => 'ကျော်သူ',
            'price' => 6000,
            'currency' => 'MMK',
            'stock_quantity' => 5,
            'track_stock' => true,
            'is_active' => true,
        ]);
        app(\App\Modules\EBooks\Services\EBookPrintService::class)->link($book, $paper, [
            'note' => 'Hardcover, delivered free.',
            'note_my' => 'အိမ်အရောက်ပို့။',
            'free_delivery' => true,
        ]);
        Sanctum::actingAs($reader);

        $this->getJson('/api/ebooks/'.$book->id.'/print')
            ->assertOk()
            ->assertJsonPath('edition.physical_product_id', $paper->id)
            ->assertJsonPath('edition.free_delivery', true)
            ->assertJsonPath('edition.delivery_fee', 0)
            ->assertJsonPath('edition.in_stock', true)
            ->assertJsonPath('edition.orderable', true)
            ->assertJsonPath('enabled', true);

        $this->getJson('/api/ebooks/print')
            ->assertOk()
            ->assertJsonPath('data.0.digital_id', $book->id)
            ->assertJsonPath('data.0.name', $paper->name)
            ->assertJsonPath('data.0.in_stock', true);

        $order = $this->postJson('/api/ebooks/'.$book->id.'/print/order', ['quantity' => 2])->assertCreated();

        $order->assertJsonPath('added.product_id', $paper->id)
            ->assertJsonPath('added.quantity', 2)
            ->assertJsonPath('added.price', 6000)
            ->assertJsonPath('delivery_fee', 0)
            ->assertJsonPath('free_delivery', true)
            ->assertJsonPath('next', 'shop.checkout');

        $this->assertDatabaseHas('cart_items', [
            'user_id' => $reader->id,
            'product_id' => $paper->id,
            'quantity' => 2,
        ]);

        $this->getJson('/api/ebooks/cart/print')->assertOk()->assertJsonPath('items.0.product_id', $paper->id);

        $paper->forceFill(['stock_quantity' => 1])->save();

        $this->postJson('/api/ebooks/'.$book->id.'/print/order', ['quantity' => 4])
            ->assertStatus(422)
            ->assertJsonValidationErrors('print');
    }

    public function test_a_title_that_is_not_an_e_book_is_not_on_this_shelf(): void
    {
        $mug = Product::query()->create([
            'name' => 'Enamel mug',
            'slug' => 'mug-1',
            'sku' => 'MUG-1',
            'product_type' => Product::TYPE_PHYSICAL,
            'price' => 3000,
            'currency' => 'MMK',
            'is_active' => true,
        ]);
        $missing = $this->book(['sku' => 'GONE-1', 'slug' => 'gone-1', 'is_active' => false]);

        $this->getJson('/api/ebooks/'.$mug->id)->assertNotFound();
        $this->getJson('/api/ebooks/'.$mug->id.'/open')->assertNotFound();
        $this->getJson('/api/ebooks/'.$missing->id.'/rental-quote')->assertNotFound();
    }

    public function test_the_whole_vertical_disappears_when_the_switch_is_off(): void
    {
        $reader = $this->member('+959100003018');
        $book = $this->book(['sku' => 'SW-1', 'slug' => 'sw-1']);
        Sanctum::actingAs($reader);

        config(['atutu.ebooks.enabled' => false]);

        $this->getJson('/api/ebooks/home')->assertNotFound();
        $this->getJson('/api/ebooks/'.$book->id)->assertNotFound();
        $this->getJson('/api/ebooks/shelf')->assertNotFound();
        $this->postJson('/api/ebooks/'.$book->id.'/rentals')->assertNotFound();

        config(['atutu.ebooks.enabled' => true]);

        $this->getJson('/api/ebooks/home')->assertOk();
        $this->getJson('/api/ebooks/'.$book->id)->assertOk();
    }
}
