<?php

namespace Tests\Feature;

use App\Modules\EBooks\Models\EBookEpisode;
use App\Modules\EBooks\Models\EBookFile;
use App\Modules\EBooks\Models\EBookPrintEdition;
use App\Modules\EBooks\Models\EBookPromotion;
use App\Modules\EBooks\Models\EBookRental;
use App\Modules\EBooks\Models\EBookRentalPlan;
use App\Modules\EBooks\Models\EBookSeries;
use App\Modules\Shop\Models\Product;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * The Books desk behind the admin panel: the borrowing rates the store advertises, the Friday
 * shelf, the chapter runs, the files a title ships and the paper copy. These screens are where
 * a wrong number becomes a member's bill, so the checks are about what the desk refuses to do
 * as much as what it saves.
 */
class AdminEBooksDeskTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Storage::disk($this->digitalDisk())->deleteDirectory('ebook-files');

        parent::tearDown();
    }

    private function digitalDisk(): string
    {
        return (string) config('atutu.shop.digital_disk', 'local');
    }

    private function admin(): User
    {
        return User::factory()->admin()->create();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function book(array $attributes = []): Product
    {
        $uid = uniqid('ad-');

        return Product::query()->create(array_merge([
            'name' => 'နေဝင်တောင် / Sunset Hill',
            'slug' => 'ebook-'.$uid,
            'sku' => 'EB-'.$uid,
            'product_type' => Product::TYPE_EBOOK,
            'author_name' => 'သிရီပိန်',
            'pages' => 180,
            'language' => 'my',
            'price' => 900,
            'currency' => 'MMK',
            'is_active' => true,
        ], $attributes));
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function paperBook(array $attributes = []): Product
    {
        $uid = uniqid('pb-');

        return Product::query()->create(array_merge([
            'name' => 'Sunset Hill — hardcover',
            'slug' => 'paper-'.$uid,
            'sku' => 'PB-'.$uid,
            'product_type' => Product::TYPE_PHYSICAL,
            'price' => 14000,
            'currency' => 'MMK',
            'stock_quantity' => 40,
            'is_active' => true,
        ], $attributes));
    }

    private function member(string $phone): User
    {
        return User::query()->create(['phone' => $phone, 'name' => 'Borrower '.substr($phone, -4)]);
    }

    public function test_the_desk_counts_the_vertical_the_store_advertises(): void
    {
        $this->actingAs($this->admin());

        $this->book();
        $this->book(['name' => 'မိုး / Rain', 'slug' => 'ebook-b', 'sku' => 'EB-B', 'price' => 50]);

        EBookFile::query()->create([
            'product_id' => Product::query()->where('slug', 'ebook-b')->value('id'),
            'kind' => EBookFile::KIND_AUDIO,
            'path' => 'ebook-files/test-audio.mp3',
            'size_kb' => 2048,
            'duration_seconds' => 5400,
        ]);

        $page = $this->get(route('admin.ebooks.index'))->assertOk();

        $page->assertSee('eBooks desk')
            ->assertSee('Borrowing plans')
            ->assertSee('Friday shelf')
            ->assertSee('Wun Zinn to Home');

        $page->assertSee('1.5', false);   // 5400 seconds of narration, shown as hours
    }

    public function test_a_guest_and_a_member_are_both_turned_away(): void
    {
        $this->get(route('admin.ebooks.index'))->assertRedirect();

        $this->actingAs($this->member('09770000111'))
            ->get(route('admin.ebooks.index'))
            ->assertForbidden();
    }

    public function test_a_club_plan_derives_its_cycle_from_the_published_day_rate(): void
    {
        $this->actingAs($this->admin());

        $this->post(route('admin.ebooks.plans.store'), [
            'name' => 'Four books, fortnightly',
            'name_my' => 'လေးအုပ်၊ နှစ်ပတ်',
            'kind' => EBookRentalPlan::KIND_CLUB,
            'daily_rate' => 37.5,
            'period_days' => 14,
            'title_limit' => 4,
            'price' => 0,
            'is_active' => '1',
        ])->assertRedirect(route('admin.ebooks.plans'));

        $plan = EBookRentalPlan::query()->firstWhere('kind', EBookRentalPlan::KIND_CLUB);
        $this->assertNotNull($plan);

        // The advertised arithmetic: 37.5 a title, four titles, collected every fourteen days.
        $this->assertSame(4, $plan->titleLimit());
        $this->assertSame(2100, $plan->cyclePrice());
        $this->assertSame('MMK', $plan->currency);

        $this->post(route('admin.ebooks.plans.toggle', $plan))
            ->assertRedirect()
            ->assertSessionHas('status');

        $this->assertFalse((bool) $plan->refresh()->is_active);
    }

    public function test_a_per_title_plan_never_claims_to_open_more_than_one_book(): void
    {
        $this->actingAs($this->admin());

        $this->post(route('admin.ebooks.plans.store'), [
            'name' => 'Borrow by the day',
            'kind' => EBookRentalPlan::KIND_PER_TITLE,
            'daily_rate' => 37.5,
            'period_days' => 14,
            'title_limit' => 9,
            'is_active' => '1',
        ])->assertRedirect();

        $this->assertSame(1, EBookRentalPlan::query()->firstWhere('kind', EBookRentalPlan::KIND_PER_TITLE)->title_limit);
    }

    public function test_closing_a_loan_at_the_desk_moves_no_money(): void
    {
        $member = $this->member('09770000222');
        $wallets = app(WalletService::class);
        $wallets->credit($member, 800, WalletTransaction::REASON_TOPUP);
        $before = $wallets->wallet($member)->balance;

        $plan = EBookRentalPlan::query()->create([
            'slug' => 'desk-per-title',
            'name' => 'Borrow by the day',
            'kind' => EBookRentalPlan::KIND_PER_TITLE,
            'daily_rate' => 37.50,
            'period_days' => 14,
            'title_limit' => 1,
            'currency' => 'MMK',
            'is_active' => true,
        ]);

        $rental = EBookRental::query()->create([
            'user_id' => $member->id,
            'product_id' => $this->book()->id,
            'plan_id' => $plan->id,
            'status' => EBookRental::STATUS_ACTIVE,
            'daily_rate' => 37.50,
            'days_billed' => 14,
            'amount_billed' => 525,
            'started_at' => now()->subDays(3),
            'ends_at' => now()->addDays(11),
            'next_bill_at' => now()->addDays(11),
        ]);

        $this->actingAs($this->admin())
            ->post(route('admin.ebooks.rentals.close', $rental), ['reason' => 'Member asked by chat'])
            ->assertRedirect()
            ->assertSessionHas('status');

        $this->assertStringContainsString('No refund was moved', (string) session('status'));

        $rental->refresh();
        $this->assertSame(EBookRental::STATUS_CANCELLED, $rental->status);
        $this->assertSame('Member asked by chat', $rental->cancel_reason);
        $this->assertNull($rental->next_bill_at);
        $this->assertFalse($rental->auto_renew);
        $this->assertSame($before, $wallets->wallet($member)->refresh()->balance);
        $this->assertSame(525, (int) $rental->amount_billed);
    }

    public function test_the_friday_shelf_names_a_title_and_a_weekday(): void
    {
        $book = $this->book();

        $this->actingAs($this->admin())->post(route('admin.ebooks.promotions.store'), [
            'kind' => EBookPromotion::KIND_FREE_DAY,
            'product_id' => $book->id,
            'weekday' => 5,
            'title' => 'Free Friday',
            'title_my' => 'သောကာရိုက် အခမဲ့',
            'is_active' => '1',
        ])->assertRedirect(route('admin.ebooks.promotions'));

        $offer = EBookPromotion::query()->firstWhere('kind', EBookPromotion::KIND_FREE_DAY);
        $this->assertNotNull($offer);
        $this->assertSame(5, (int) $offer->weekday);
        $this->assertNull($offer->price);
        $this->assertTrue($offer->isOn(5));
        $this->assertFalse($offer->isOn(6));
        $this->assertSame([$book->id], EBookPromotion::openIds([$book->id], 5));
        $this->assertSame([], EBookPromotion::openIds([$book->id], 6));
    }

    public function test_an_offer_price_has_to_actually_be_a_discount(): void
    {
        $book = $this->book(['price' => 900]);

        $this->actingAs($this->admin())->post(route('admin.ebooks.promotions.store'), [
            'kind' => EBookPromotion::KIND_PRICE,
            'product_id' => $book->id,
            'price' => 1200,
            'title' => 'Festival',
            'is_active' => '1',
        ])->assertSessionHasErrors('price');

        $this->assertSame(0, EBookPromotion::query()->where('kind', EBookPromotion::KIND_PRICE)->count());
    }

    public function test_the_desk_writes_a_chapter_and_publishes_it_later(): void
    {
        $this->actingAs($this->admin());

        $book = $this->book();

        $this->post(route('admin.ebooks.series.store'), [
            'product_id' => $book->id,
            'name' => 'Sky Over the City',
            'kind' => EBookSeries::KIND_SERIES,
            'cadence' => EBookSeries::CADENCE_DAILY,
            'free_episodes' => 2,
            'is_active' => '1',
        ])->assertRedirect();

        $series = EBookSeries::query()->firstOrFail();
        $this->assertSame('sky-over-the-city', $series->slug);

        $body = str_repeat('The lamp swung once and the ferry answered. ', 12);

        $this->post(route('admin.ebooks.episodes.store', $series), [
            'number' => 1,
            'title' => 'The crossing',
            'title_my' => 'ကူးကြို',
            'format' => EBookEpisode::FORMAT_TEXT,
            'status' => EBookEpisode::STATUS_SCHEDULED,
            'published_at' => now()->addHours(9)->format('Y-m-d\TH:i'),
            'body' => $body,
            'is_free' => '1',
        ])->assertRedirect(route('admin.ebooks.series.show', $series));

        $episode = EBookEpisode::query()->firstOrFail();
        $this->assertSame(EBookEpisode::STATUS_SCHEDULED, $episode->status);
        $this->assertGreaterThan(40, $episode->word_count);
        $this->assertTrue($episode->is_free);

        // A scheduled chapter keeps its dawn time in published_at; the reader only opens it once
        // that moment passes, which is how a daily novel ships without anyone pressing a button.
        $this->assertNotNull($episode->published_at);
        $this->assertTrue($episode->published_at->isFuture());
        $this->assertFalse($episode->isPublished());

        // A repeat number would silently overwrite the run's ordering for readers.
        $this->post(route('admin.ebooks.episodes.store', $series), [
            'number' => 1,
            'title' => 'Clash',
            'format' => EBookEpisode::FORMAT_TEXT,
            'status' => EBookEpisode::STATUS_DRAFT,
        ])->assertSessionHasErrors('number');

        $this->post(route('admin.ebooks.episodes.publish', $episode))
            ->assertRedirect()
            ->assertSessionHas('status');

        $this->assertStringContainsString('is live', (string) session('status'));

        $episode->refresh();
        $this->assertSame(EBookEpisode::STATUS_PUBLISHED, $episode->status);
        $this->assertTrue($episode->isPublished());
    }

    public function test_attaching_a_file_keeps_one_primary_per_kind(): void
    {
        $this->actingAs($this->admin());
        $book = $this->book();

        $this->post(route('admin.ebooks.files.store'), [
            'product_id' => $book->id,
            'kind' => EBookFile::KIND_PDF,
            'label' => 'Reading copy',
            'language' => 'my',
            'pages' => 180,
            'is_primary' => '1',
            'file' => UploadedFile::fake()->create('sunset-hill.pdf', 24, 'application/pdf'),
        ])->assertRedirect()->assertSessionHas('status');

        $first = EBookFile::query()->firstWhere('kind', EBookFile::KIND_PDF);
        $this->assertNotNull($first);
        $this->assertTrue((bool) $first->is_primary);
        Storage::disk($this->digitalDisk())->assertExists($first->path);

        $this->post(route('admin.ebooks.files.store'), [
            'product_id' => $book->id,
            'kind' => EBookFile::KIND_PDF,
            'is_primary' => '1',
            'file' => UploadedFile::fake()->create('second.pdf', 12, 'application/pdf'),
        ])->assertRedirect();

        $second = EBookFile::query()->where('kind', EBookFile::KIND_PDF)->latest('id')->firstOrFail();

        $this->assertTrue((bool) $second->is_primary);
        $this->assertFalse((bool) $first->refresh()->is_primary);

        // Deleting from the desk takes the bytes with it, not just the row.
        $this->delete(route('admin.ebooks.files.destroy', $second))->assertRedirect();
        Storage::disk($this->digitalDisk())->assertMissing($second->path);
        $this->assertSame(0, EBookFile::query()->where('id', $second->id)->count());
    }

    public function test_a_paper_copy_is_a_pointer_at_a_shop_product(): void
    {
        $this->actingAs($this->admin());
        $book = $this->book();
        $paper = $this->paperBook();

        $this->post(route('admin.ebooks.print.store'), [
            'product_id' => $book->id,
            'physical_product_id' => $paper->id,
            'note' => 'Hardcover, shipped in two days',
            'note_my' => 'အိမ်အရောက်ပို့',
            'free_delivery' => '1',
            'is_available' => '1',
        ])->assertRedirect()->assertSessionHas('status');

        $edition = EBookPrintEdition::query()->firstOrFail();
        $this->assertTrue((bool) $edition->free_delivery);
        $this->assertNull($edition->delivery_fee);
        $this->assertSame(0, $edition->deliveryCost());

        // One paper copy per e-book, otherwise the book page would show two order buttons.
        $this->post(route('admin.ebooks.print.store'), [
            'product_id' => $book->id,
            'physical_product_id' => $this->paperBook()->id,
            'is_available' => '1',
        ])->assertSessionHasErrors('product_id');

        $this->post(route('admin.ebooks.print.toggle', $edition))->assertRedirect();
        $this->assertFalse((bool) $edition->refresh()->is_available);
        $this->assertSame(0, EBookPrintEdition::query()->orderable()->count());
    }

    public function test_every_desk_screen_renders_with_an_empty_vertical(): void
    {
        $this->actingAs($this->admin());

        foreach ([
            'admin.ebooks.index',
            'admin.ebooks.plans',
            'admin.ebooks.rentals',
            'admin.ebooks.promotions',
            'admin.ebooks.series',
            'admin.ebooks.files',
            'admin.ebooks.print',
        ] as $name) {
            $this->get(route($name))->assertOk();
        }
    }
}
