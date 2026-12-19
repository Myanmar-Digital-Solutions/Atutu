<?php

namespace Tests\Feature;

use App\Modules\EBooks\Models\EBookRental;
use App\Modules\EBooks\Models\EBookRentalEarning;
use App\Modules\EBooks\Models\EBookRentalPlan;
use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Models\ProductRoyaltySplit;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\Wallet;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The creator's side of a borrowed book. Every collected rental charge splits the shop's
 * clearing account the way a sale does: `author_share_bps` of the money goes to the title's
 * royalty credits (with the seller taking what no credit claims), the rest is platform
 * revenue, and an early return claws back each recipient in the same proportion it pays out.
 */
class EBookRentalEarningsTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @var list<string>
     */
    private array $storedFiles = [];

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        if ($this->storedFiles !== []) {
            Storage::disk((string) config('atutu.shop.digital_disk', 'local'))->delete($this->storedFiles);
        }

        parent::tearDown();
    }

    private function bytes(): string
    {
        $path = 'shop-digital/tests/'.uniqid('rent-earn-').'.pdf';
        Storage::disk((string) config('atutu.shop.digital_disk', 'local'))->put($path, '%PDF-1.4 test');
        $this->storedFiles[] = $path;

        return $path;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function book(array $attributes = []): Product
    {
        $uid = uniqid('eb-earn-');

        return Product::query()->create(array_merge([
            'name' => 'Rental Title',
            'slug' => 'ebook-'.$uid,
            'sku' => 'EB-'.$uid,
            'product_type' => Product::TYPE_EBOOK,
            'price' => 1200,
            'currency' => 'MMK',
            'digital_path' => $this->bytes(),
            'digital_file_name' => 'Rental Title.pdf',
            'digital_mime' => 'application/pdf',
            'digital_size' => 1024,
            'is_active' => true,
        ], $attributes));
    }

    private function member(string $phone, int $wallet = 0): User
    {
        $user = User::query()->create(['phone' => $phone, 'name' => 'Member '.substr($phone, -4)]);

        if ($wallet > 0) {
            app(WalletService::class)->credit($user, $wallet, WalletTransaction::REASON_TOPUP);
        }

        return $user;
    }

    private function shop(User $seller): Vendor
    {
        $slug = 'earn-shop-'.uniqid();

        return Vendor::query()->create([
            'user_id' => $seller->id,
            'name' => 'Earn Shop '.$slug,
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
            'slug' => 'earn-four-books-fortnight',
            'kind' => EBookRentalPlan::KIND_CLUB,
            'title_limit' => 4,
            'position' => 10,
        ]);
    }

    private function split(Product $product, User $user, string $role, int $bps, int $position): void
    {
        ProductRoyaltySplit::query()->create([
            'product_id' => $product->id,
            'role' => $role,
            'user_id' => $user->id,
            'share_bps' => $bps,
            'position' => $position,
        ]);
    }

    private function balance(User $user): int
    {
        return (int) Wallet::query()->where('user_id', $user->id)->value('balance');
    }

    private function systemBalance(string $account): int
    {
        return (int) Wallet::query()
            ->where('type', Wallet::TYPE_SYSTEM)
            ->where('code', $account)
            ->value('balance');
    }

    public function test_a_vendor_rental_pays_royalty_credits_the_seller_and_the_platform(): void
    {
        $seller = $this->member('+959200000101');
        $shop = $this->shop($seller);
        $author = $this->member('+959200000102');
        $translator = $this->member('+959200000103');
        $book = $this->book(['vendor_id' => $shop->id]);

        $this->split($book, $author, ProductRoyaltySplit::ROLE_AUTHOR, 6000, 0);
        $this->split($book, $translator, ProductRoyaltySplit::ROLE_TRANSLATOR, 2000, 1);

        $plan = $this->plan();
        $reader = $this->member('+959200000104', 1000);
        Sanctum::actingAs($reader);

        // 3 days at 37.5 = 113. 70% creator pool = 79: author 60% = 47, translator 20% = 15,
        // seller takes the unclaimed 17, platform keeps 34.
        $this->postJson('/api/ebooks/'.$book->id.'/rentals', ['plan_id' => $plan->id, 'days' => 3])
            ->assertCreated()
            ->assertJsonPath('rental.amount_billed', 113);

        $this->assertSame(887, $this->balance($reader));
        $this->assertSame(47, $this->balance($author));
        $this->assertSame(15, $this->balance($translator));
        $this->assertSame(17, $this->balance($seller));

        $this->assertSame(0, $this->systemBalance(WalletService::ACCOUNT_SHOP_CLEARING));
        $this->assertSame(34, $this->systemBalance(WalletService::ACCOUNT_PLATFORM_REVENUE));

        $rows = EBookRentalEarning::query()->orderBy('id')->get();

        $this->assertCount(3, $rows);
        $this->assertSame(['author', 'translator', 'seller'], $rows->pluck('role')->all());
        $this->assertSame([47, 15, 17], $rows->pluck('amount')->map(fn ($amount): int => (int) $amount)->all());
        $this->assertSame(3, WalletTransaction::query()
            ->where('reason', WalletTransaction::REASON_EBOOK_RENTAL_EARNING)
            ->where('type', WalletTransaction::TYPE_CREDIT)
            ->count());
        $this->assertSame(1, WalletTransaction::query()
            ->where('reason', WalletTransaction::REASON_PLATFORM_FEE)
            ->where('type', WalletTransaction::TYPE_DEBIT)
            ->count());
    }

    public function test_a_title_without_credits_pays_its_seller_or_contributor_the_whole_pool(): void
    {
        $seller = $this->member('+959200000111');
        $shop = $this->shop($seller);
        $vendorBook = $this->book(['vendor_id' => $shop->id]);
        $contributor = $this->member('+959200000112');
        $contributorBook = $this->book(['contributor_id' => $contributor->id]);
        $plan = $this->plan();

        $firstReader = $this->member('+959200000113', 1000);
        Sanctum::actingAs($firstReader);

        // 2 days at 37.5 = 75; 70% pool = 52 goes to the seller in full, platform 23.
        $this->postJson('/api/ebooks/'.$vendorBook->id.'/rentals', ['plan_id' => $plan->id, 'days' => 2])
            ->assertCreated();

        $this->assertSame(52, $this->balance($seller));
        $this->assertSame(23, $this->systemBalance(WalletService::ACCOUNT_PLATFORM_REVENUE));

        $secondReader = $this->member('+959200000114', 1000);
        Sanctum::actingAs($secondReader);

        $this->postJson('/api/ebooks/'.$contributorBook->id.'/rentals', ['plan_id' => $plan->id, 'days' => 2])
            ->assertCreated();

        $this->assertSame(52, $this->balance($contributor));
        $this->assertSame(46, $this->systemBalance(WalletService::ACCOUNT_PLATFORM_REVENUE));
        $this->assertSame(0, $this->systemBalance(WalletService::ACCOUNT_SHOP_CLEARING));

        $this->assertDatabaseHas('ebook_rental_earnings', [
            'user_id' => $contributor->id,
            'role' => ProductRoyaltySplit::ROLE_AUTHOR,
            'share_bps' => 10000,
            'amount' => 52,
        ]);
    }

    public function test_renewing_credits_the_creator_again_for_the_added_cycle(): void
    {
        $contributor = $this->member('+959200000121');
        $book = $this->book(['contributor_id' => $contributor->id]);
        $plan = $this->plan();
        $reader = $this->member('+959200000122', 2000);
        Sanctum::actingAs($reader);

        // One day at 37.5 = 38 → pool 26.
        $rental = $this->postJson('/api/ebooks/'.$book->id.'/rentals', ['plan_id' => $plan->id, 'days' => 1])
            ->assertCreated()
            ->json('rental');

        $this->assertSame(26, $this->balance($contributor));

        // Renewal buys the 14-day cycle at 525 → pool 367.
        $this->postJson('/api/ebooks/rentals/'.$rental['id'].'/renew')
            ->assertOk()
            ->assertJsonPath('rental.days_billed', 15)
            ->assertJsonPath('wallet.balance', 1437);

        $this->assertSame(393, $this->balance($contributor));

        $rows = EBookRentalEarning::query()->where('rental_id', $rental['id'])->orderBy('id')->get();
        $this->assertCount(2, $rows);
        $this->assertSame([26, 367], $rows->pluck('amount')->map(fn ($amount): int => (int) $amount)->all());

        // Clearing holds nothing after both charges settle.
        $this->assertSame(0, $this->systemBalance(WalletService::ACCOUNT_SHOP_CLEARING));
        $this->assertSame(170, $this->systemBalance(WalletService::ACCOUNT_PLATFORM_REVENUE));
    }

    public function test_returning_early_reverses_the_creator_share_and_the_matching_platform_fee(): void
    {
        $contributor = $this->member('+959200000131');
        $book = $this->book(['contributor_id' => $contributor->id]);
        $plan = $this->plan();
        $reader = $this->member('+959200000132', 1000);
        Sanctum::actingAs($reader);

        // 14 days = 525 → creator 367, platform 158.
        $rental = $this->postJson('/api/ebooks/'.$book->id.'/rentals', ['plan_id' => $plan->id])
            ->assertCreated()
            ->assertJsonPath('rental.amount_billed', 525)
            ->json('rental');

        $this->assertSame(367, $this->balance($contributor));
        $this->assertSame(158, $this->systemBalance(WalletService::ACCOUNT_PLATFORM_REVENUE));

        // Ten unused days refund 375; the creator returns intdiv(367 * 375, 525) = 262 and the
        // platform gives back the remaining 113.
        EBookRental::query()->whereKey($rental['id'])->update(['ends_at' => now()->addDays(10)]);

        $this->deleteJson('/api/ebooks/rentals/'.$rental['id'], ['reason' => 'Finished early'])
            ->assertOk()
            ->assertJsonPath('refund', 375)
            ->assertJsonPath('wallet.balance', 850);

        $this->assertSame(105, $this->balance($contributor));
        $this->assertSame(0, $this->systemBalance(WalletService::ACCOUNT_SHOP_CLEARING));
        $this->assertSame(45, $this->systemBalance(WalletService::ACCOUNT_PLATFORM_REVENUE));

        $earning = EBookRentalEarning::query()->where('rental_id', $rental['id'])->sole();
        $this->assertSame(367, (int) $earning->amount);
        $this->assertSame(262, (int) $earning->reversed_amount);
        $this->assertSame(105, $earning->netAmount());

        $this->assertDatabaseHas('wallet_transactions', [
            'user_id' => $contributor->id,
            'type' => WalletTransaction::TYPE_DEBIT,
            'reason' => WalletTransaction::REASON_EBOOK_RENTAL_REVERSAL,
            'amount' => 262,
        ]);
        $this->assertDatabaseHas('wallet_transactions', [
            'type' => WalletTransaction::TYPE_DEBIT,
            'reason' => WalletTransaction::REASON_PLATFORM_FEE_REVERSAL,
            'amount' => 113,
        ]);
    }

    public function test_a_club_collection_credits_each_held_title_on_the_fortnight_cycle(): void
    {
        $club = $this->club();
        $first = $this->member('+959200000141');
        $second = $this->member('+959200000142');
        $bookA = $this->book(['contributor_id' => $first->id]);
        $bookB = $this->book(['contributor_id' => $second->id]);
        $reader = $this->member('+959200000143', 5000);
        Sanctum::actingAs($reader);

        foreach ([$bookA, $bookB] as $book) {
            $this->postJson('/api/ebooks/'.$book->id.'/rentals', ['plan_id' => $club->id])
                ->assertCreated()
                ->assertJsonPath('rental.amount_billed', 0);
        }

        // Nothing has been charged yet, so nobody has been paid yet.
        $this->assertSame(0, EBookRentalEarning::query()->count());
        $this->assertSame(0, $this->balance($first));

        Carbon::setTestNow(now()->addDays(13)->addHours(23));
        EBookRental::query()->update(['next_bill_at' => now()->subMinute()]);

        $this->artisan('ebooks:settle-rentals')->assertSuccessful();

        // Both titles bill a full fortnight at 525; each creator gets 367 and the platform 158.
        $this->assertSame(3950, $this->balance($reader));
        $this->assertSame(367, $this->balance($first));
        $this->assertSame(367, $this->balance($second));
        $this->assertSame(0, $this->systemBalance(WalletService::ACCOUNT_SHOP_CLEARING));
        $this->assertSame(316, $this->systemBalance(WalletService::ACCOUNT_PLATFORM_REVENUE));
        $this->assertSame(2, EBookRentalEarning::query()->count());
    }

    public function test_the_income_hub_counts_rental_earnings_and_subtracts_reversals(): void
    {
        $contribution = $this->member('+959200000151');
        $book = $this->book(['contributor_id' => $contribution->id]);
        $plan = $this->plan();
        $reader = $this->member('+959200000152', 1000);
        Sanctum::actingAs($reader);

        $rental = $this->postJson('/api/ebooks/'.$book->id.'/rentals', ['plan_id' => $plan->id])
            ->assertCreated()
            ->json('rental');

        Sanctum::actingAs($contribution);

        $summary = $this->getJson('/api/v1/income/summary')->assertOk();
        $categories = collect($summary->json('data.categories'))->keyBy('key');

        $this->assertSame(367, $categories['creator']['amount']);
        $this->assertSame('eBook rental earning', collect($summary->json('data.recent'))->first()['label']);

        EBookRental::query()->whereKey($rental['id'])->update(['ends_at' => now()->addDays(10)]);
        Sanctum::actingAs($reader);
        $this->deleteJson('/api/ebooks/rentals/'.$rental['id'])->assertOk();

        Sanctum::actingAs($contribution);
        $after = collect($this->getJson('/api/v1/income/summary')->assertOk()->json('data.categories'))->keyBy('key');

        $this->assertSame(105, $after['creator']['amount']);
    }
}
