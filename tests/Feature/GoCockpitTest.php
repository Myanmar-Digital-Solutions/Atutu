<?php

namespace Tests\Feature;

use App\Modules\Economy\Services\GoService;
use App\Modules\Economy\Support\Manifests\GoManifest;
use App\Modules\Jobs\Models\JobApplication;
use App\Modules\Jobs\Models\JobPosting;
use App\Modules\Marketplace\Models\MarketplaceListing;
use App\Modules\Marketplace\Models\MarketplaceOffer;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The on-the-go cockpit answers what a member can act on right now, and only from the
 * rows that already belong to them.
 */
class GoCockpitTest extends TestCase
{
    use RefreshDatabase;

    private function listing(User $seller, array $attributes = []): MarketplaceListing
    {
        return MarketplaceListing::query()->create(array_merge([
            'user_id' => $seller->id,
            'title' => 'Used sewing machine',
            'slug' => 'sewing-'.Str::lower(Str::random(8)),
            'description' => 'Works perfectly, collection only.',
            'listing_type' => MarketplaceListing::TYPE_SELL,
            'category' => MarketplaceListing::CATEGORY_OTHER,
            'condition' => MarketplaceListing::CONDITION_GOOD,
            'price_type' => MarketplaceListing::PRICE_FIXED,
            'price' => 240000,
            'currency' => 'ATT',
            'quantity' => 1,
            'location' => 'Yangon',
            'status' => MarketplaceListing::STATUS_ACTIVE,
            'expires_at' => now()->addDays(30),
        ], $attributes));
    }

    private function posting(User $employer, array $attributes = []): JobPosting
    {
        return JobPosting::query()->create(array_merge([
            'user_id' => $employer->id,
            'title' => 'Warehouse packer',
            'slug' => 'packer-'.Str::lower(Str::random(8)),
            'company' => 'Bago Freight',
            'category' => JobPosting::CATEGORY_LOGISTICS,
            'location' => 'Yangon',
            'employment_type' => JobPosting::TYPE_TEMPORARY,
            'description' => 'Evening shift packing.',
            'currency' => 'ATT',
            'is_active' => true,
        ], $attributes));
    }

    public function test_the_cockpit_needs_a_signed_in_member(): void
    {
        $this->getJson('/api/v1/go/overview')->assertUnauthorized();
    }

    public function test_a_member_without_hats_gets_doors_to_earn_instead_of_empty_counters(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $response = $this->getJson('/api/v1/go/overview')->assertOk();

        $this->assertSame(
            ['seller', 'professional', 'employer', 'trader', 'gig_poster', 'courier'],
            array_keys($response->json('data.roles')),
        );
        $this->assertFalse($response->json('data.roles.seller'));
        $this->assertSame([], $response->json('data.actions'), 'No hat means nothing can be waiting.');
        $this->assertNotEmpty($response->json('data.quick'));
        $this->assertNotEmpty($response->json('data.streams'));
        $this->assertSame(0, $response->json('data.money.pending_payout'));
        $this->assertSame('ATT', $response->json('data.currency'));
    }

    public function test_it_counts_only_the_work_waiting_on_the_member(): void
    {
        $seller = User::factory()->create();
        $employer = User::factory()->create();
        $buyer = User::factory()->create();
        $stranger = User::factory()->create();

        $listing = $this->listing($seller);
        MarketplaceOffer::query()->create([
            'marketplace_listing_id' => $listing->id,
            'user_id' => $buyer->id,
            'amount' => 210000,
            'currency' => 'ATT',
            'status' => MarketplaceOffer::STATUS_PENDING,
        ]);

        // Someone else's listing with its own pending offer must not leak into the count.
        $other = $this->listing($stranger);
        MarketplaceOffer::query()->create([
            'marketplace_listing_id' => $other->id,
            'user_id' => $buyer->id,
            'amount' => 100,
            'currency' => 'ATT',
            'status' => MarketplaceOffer::STATUS_PENDING,
        ]);

        $posting = $this->posting($employer);
        JobApplication::query()->create([
            'job_posting_id' => $posting->id,
            'user_id' => $buyer->id,
            'status' => JobApplication::STATUS_SUBMITTED,
        ]);

        Sanctum::actingAs($seller);
        $mine = $this->getJson('/api/v1/go/overview')->assertOk()->json('data');
        $actions = collect($mine['actions'])->keyBy('key');

        $this->assertTrue($mine['roles']['trader']);
        $this->assertFalse($mine['roles']['employer']);
        $this->assertSame(['market_offers'], array_column($mine['actions'], 'key'));
        $this->assertSame(1, $actions['market_offers']['count']);
        $this->assertSame('market-mine', $actions['market_offers']['screen']);

        Sanctum::actingAs($employer);
        $theirs = $this->getJson('/api/v1/go/overview')->assertOk()->json('data');

        $this->assertSame(1, collect($theirs['actions'])->firstWhere('key', 'job_applicants')['count']);
    }

    public function test_the_money_block_reads_the_same_ledger_as_income(): void
    {
        $user = User::factory()->create();
        app(WalletService::class)->credit($user, 45000, WalletTransaction::REASON_VENDOR_SALE, null, 'Cockpit test sale');

        Sanctum::actingAs($user);
        $data = $this->getJson('/api/v1/go/overview')->assertOk()->json('data');

        $this->assertSame(45000, $data['balance']);
        $this->assertSame(45000, $data['money']['today']);
        $this->assertSame(45000, $data['money']['this_month']);
        $this->assertSame(1, $data['money']['today_payouts']);
        $this->assertSame(0, $data['money']['withdrawals_pending']);
    }

    public function test_the_tile_line_points_at_waiting_work_before_income(): void
    {
        $seller = User::factory()->create();
        $buyer = User::factory()->create();
        $listing = $this->listing($seller);
        MarketplaceOffer::query()->create([
            'marketplace_listing_id' => $listing->id,
            'user_id' => $buyer->id,
            'amount' => 90000,
            'currency' => 'ATT',
            'status' => MarketplaceOffer::STATUS_PENDING,
        ]);

        $manifest = app(GoManifest::class);

        $this->assertSame(['label', 'tone', 'badge'], array_keys($manifest->statusFor($seller)));
        $this->assertSame('1 waiting', $manifest->statusFor($seller)['label']);
        $this->assertSame(1, $manifest->statusFor($seller)['badge']);

        $quiet = User::factory()->create();
        $this->assertSame('Open for business', $manifest->statusFor($quiet)['label']);

        app(WalletService::class)->credit($quiet, 12000, WalletTransaction::REASON_HIRE_EARNING, null, 'Cockpit test');
        $this->assertStringContainsString('this month', $manifest->statusFor($quiet)['label']);
    }

    public function test_the_queue_totals_every_waiting_row(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();

        $this->assertSame(0, app(GoService::class)->queue($user));

        $listing = $this->listing($user);

        foreach ([120000, 115000] as $amount) {
            MarketplaceOffer::query()->create([
                'marketplace_listing_id' => $listing->id,
                'user_id' => $other->id,
                'amount' => $amount,
                'currency' => 'ATT',
                'status' => MarketplaceOffer::STATUS_PENDING,
            ]);
        }

        $this->assertSame(2, app(GoService::class)->queue($user));
    }
}
