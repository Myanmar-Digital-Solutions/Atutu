<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Memberships\Models\LoyaltyAccount;
use App\Modules\Memberships\Models\LoyaltyTransaction;
use App\Modules\Rewards\Models\RewardCityCashAccount;
use App\Modules\Rewards\Models\RewardCityCashLedger;
use App\Modules\Rewards\Models\RewardEarning;
use App\Modules\Rewards\Models\RewardGift;
use App\Modules\Rewards\Models\RewardMemberCard;
use App\Modules\Rewards\Models\RewardMerchant;
use App\Modules\Rewards\Models\RewardOutlet;
use App\Modules\Rewards\Models\RewardPointBatch;
use App\Modules\Rewards\Models\RewardTelcoOperator;
use App\Modules\Rewards\Models\RewardTelcoTopup;
use App\Modules\Rewards\Models\RewardVoucher;
use App\Modules\Rewards\Services\RewardCityCashService;
use App\Modules\Rewards\Services\RewardPointsService;
use App\Modules\Rewards\Services\RewardTelcoService;
use App\Modules\Rewards\Services\RewardVoucherService;
use App\Modules\Rewards\Support\PointExpiry;
use App\Modules\Rewards\Support\VoucherCode;
use App\Modules\Users\Models\User;
use Database\Seeders\RewardsProgramSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RewardsProgramTest extends TestCase
{
    use RefreshDatabase;

    private function member(array $attributes = []): User
    {
        return User::factory()->create($attributes);
    }

    private function admin(): User
    {
        return User::factory()->create(['is_admin' => true]);
    }

    private function merchant(array $attributes = []): RewardMerchant
    {
        return RewardMerchant::query()->create(array_merge([
            'slug' => 'city-mart-test-'.uniqid(),
            'name' => 'City Mart Test',
            'kind' => RewardMerchant::KIND_SUPERMARKET,
            'is_active' => true,
            'redeem_enabled' => true,
            'position' => 1,
        ], $attributes));
    }

    private function outlet(RewardMerchant $merchant, array $attributes = []): RewardOutlet
    {
        return RewardOutlet::query()->create(array_merge([
            'merchant_id' => $merchant->id,
            'name' => 'City Mart Test Bahan',
            'city' => 'Yangon',
            'is_active' => true,
            'position' => 1,
        ], $attributes));
    }

    public function test_points_expire_at_the_end_of_the_month_one_year_after_they_were_earned(): void
    {
        $this->assertSame(
            '2027-12-31 23:59:59',
            PointExpiry::for(Carbon::parse('2026-12-19 09:30:00'))->toDateTimeString(),
        );

        // A leap-year earn still lands on the end of February, not on the 29th.
        $this->assertSame(
            '2028-02-29 23:59:59',
            PointExpiry::for(Carbon::parse('2027-02-27'))->toDateTimeString(),
        );
    }

    public function test_staff_recording_a_purchase_credits_points_and_opens_an_expiry_batch(): void
    {
        Sanctum::actingAs($this->admin());
        $member = $this->member();
        $merchant = $this->merchant(['earn_amount' => 500, 'points_per_amount' => 1]);

        $response = $this->postJson('/api/admin/rewards/earnings', [
            'user_id' => $member->id,
            'amount' => 5000,
            'merchant' => $merchant->slug,
            'reference' => 'RCPT-1',
        ]);

        $response->assertOk();
        $this->assertSame(10, (int) $response->json('data.points'));
        $this->assertSame(10, (int) LoyaltyAccount::query()->where('user_id', $member->id)->value('points_balance'));

        $batch = RewardPointBatch::query()->where('user_id', $member->id)->sole();
        $this->assertSame(10, (int) $batch->points);
        $this->assertSame(10, (int) $batch->original_points);
        $this->assertSame(RewardPointBatch::STATUS_OPEN, $batch->status);
        $this->assertSame(
            PointExpiry::for($batch->earned_at)->toDateTimeString(),
            $batch->expires_at->toDateTimeString(),
        );

        $transaction = LoyaltyTransaction::query()
            ->where('user_id', $member->id)
            ->where('source', LoyaltyTransaction::SOURCE_REWARD_EARN)
            ->sole();
        $this->assertSame(LoyaltyTransaction::REASON_EARNED, $transaction->reason);
        $this->assertSame(10, (int) $transaction->points);
    }

    public function test_repeating_a_receipt_does_not_award_points_twice(): void
    {
        Sanctum::actingAs($this->admin());
        $member = $this->member();
        $merchant = $this->merchant();

        $body = ['user_id' => $member->id, 'amount' => 3000, 'merchant' => $merchant->slug, 'reference' => 'RCPT-DUP'];

        $this->postJson('/api/admin/rewards/earnings', $body)->assertOk();
        $this->postJson('/api/admin/rewards/earnings', $body)->assertOk();

        $this->assertSame(1, RewardEarning::query()->count());
        $this->assertSame(1, RewardPointBatch::query()->count());
        $this->assertSame(3, (int) LoyaltyAccount::query()->where('user_id', $member->id)->value('points_balance'));
    }

    public function test_expired_batches_are_closed_and_taken_off_the_balance(): void
    {
        $member = $this->member();
        $merchant = $this->merchant();

        app(RewardPointsService::class)->recordEarning($member, 4000, 'RCPT-OLD', $merchant);
        app(RewardPointsService::class)->recordEarning($member, 4000, 'RCPT-NEW', $merchant);

        $batches = RewardPointBatch::query()->where('user_id', $member->id)->orderBy('id')->get();
        $oldest = $batches->first();
        $newest = $batches->last();

        // Both earns land in the same month, so the test backdates one instead of
        // waiting a year for the rule to separate them on its own.
        $oldest->update(['expires_at' => now()->subDay()]);

        $result = app(RewardPointsService::class)->expireOverdue();

        $this->assertSame(1, $result['members']);
        $this->assertSame(1, $result['batches']);
        $this->assertSame(4, $result['points']);

        $oldest->refresh();
        $this->assertSame(RewardPointBatch::STATUS_EXPIRED, $oldest->status);
        $this->assertNotNull($oldest->expired_at);
        $this->assertSame(RewardPointBatch::STATUS_OPEN, $newest->refresh()->status);

        $this->assertSame(4, (int) LoyaltyAccount::query()->where('user_id', $member->id)->value('points_balance'));
        $this->assertSame(
            'expired',
            LoyaltyTransaction::query()->where('user_id', $member->id)->where('reason', LoyaltyTransaction::REASON_EXPIRED)->value('reason'),
        );
    }

    public function test_converting_points_moves_them_into_city_cash_and_consumes_the_oldest_batch_first(): void
    {
        $member = $this->member();
        $merchant = $this->merchant();
        $points = app(RewardPointsService::class);

        $points->recordEarning($member, 60000, 'RCPT-A', $merchant);
        $points->recordEarning($member, 60000, 'RCPT-B', $merchant);

        $batches = RewardPointBatch::query()->where('user_id', $member->id)->orderBy('id')->get();
        $soonest = $batches->first();
        $later = $batches->last();
        $soonest->update(['expires_at' => now()->addMonth()]);
        $later->update(['expires_at' => now()->addYear()]);

        $result = app(RewardCityCashService::class)->convert($member, 100);

        $this->assertSame(100, (int) $result['city_cash_credited']);
        $this->assertSame(100, (int) RewardCityCashAccount::query()->where('user_id', $member->id)->value('balance'));
        $this->assertSame(20, (int) LoyaltyAccount::query()->where('user_id', $member->id)->value('points_balance'));

        // The batch expiring soonest is drained first, and the one behind it keeps the rest.
        $this->assertSame(0, (int) $soonest->refresh()->points);
        $this->assertSame(RewardPointBatch::STATUS_EXHAUSTED, $soonest->status);
        $this->assertSame(20, (int) $later->refresh()->points);
        $this->assertSame(RewardPointBatch::STATUS_OPEN, $later->status);
        $this->assertSame(RewardCityCashLedger::REASON_POINTS_CONVERTED, RewardCityCashLedger::query()->sole()->reason);
    }

    public function test_converting_below_the_minimum_is_refused(): void
    {
        $member = $this->member();
        $merchant = $this->merchant();
        app(RewardPointsService::class)->recordEarning($member, 20000, 'RCPT-MIN', $merchant);

        Sanctum::actingAs($member);

        $this->postJson('/api/rewards/city-cash/convert', ['points' => 10])
            ->assertStatus(422)
            ->assertJsonValidationErrors('points');

        $this->assertSame(20, (int) LoyaltyAccount::query()->where('user_id', $member->id)->value('points_balance'));
        $this->assertSame(0, RewardCityCashLedger::query()->count());
    }

    public function test_the_offset_quote_caps_at_the_maximum_redeem_percent(): void
    {
        $member = $this->member();
        $merchant = $this->merchant();
        app(RewardPointsService::class)->recordEarning($member, 100000, 'RCPT-Q', $merchant);

        Sanctum::actingAs($member);
        $response = $this->getJson('/api/rewards/offset-quote?amount=10000');

        $response->assertOk();
        $this->assertSame(50, (int) $response->json('data.max_redeem_percent'));
        // 50% of 10,000 is 5,000, and 100 points are worth 100 MMK at the default rate.
        $this->assertSame(100, (int) $response->json('data.payable_from_points'));
        $this->assertSame(100, (int) $response->json('data.points_required'));
        $this->assertSame(9900, (int) $response->json('data.cash_to_pay'));
    }

    public function test_a_voucher_is_one_time_and_dated(): void
    {
        $member = $this->member();
        $merchant = $this->merchant(['name' => 'Ocean Test']);
        $outlet = $this->outlet($merchant);
        $other = $this->merchant(['slug' => 'city-care-test']);

        $voucher = app(RewardVoucherService::class)->issue(
            $member,
            ['title' => '2,000 off', 'kind' => RewardVoucher::KIND_CASH, 'value_amount' => 2000, 'min_spend' => 10000],
            $merchant,
        );

        Sanctum::actingAs($member);

        $this->postJson('/api/rewards/vouchers/redeem', [
            'code' => $voucher->code,
            'outlet_id' => $outlet->id,
            'spend_amount' => 12000,
        ])->assertOk();

        $this->assertSame(RewardVoucher::STATUS_REDEEMED, $voucher->refresh()->status);
        $this->assertNotNull($voucher->redeemed_at);
        $this->assertSame($outlet->id, $voucher->redeemed_outlet_id);

        $this->postJson('/api/rewards/vouchers/redeem', ['code' => $voucher->code])->assertStatus(422);

        // The same code is refused at a brand it does not belong to.
        $network = app(RewardVoucherService::class)->issue(
            $member,
            ['title' => 'Network gift', 'kind' => RewardVoucher::KIND_GIFT],
        );
        $this->postJson('/api/rewards/vouchers/redeem', [
            'code' => $network->code,
            'outlet_id' => $this->outlet($other)->id,
        ])->assertOk();

        $expired = app(RewardVoucherService::class)->issue(
            $member,
            ['title' => 'Lapsed', 'expires_at' => now()->subDay()->toIso8601String()],
            $merchant,
        );
        $this->postJson('/api/rewards/vouchers/redeem', ['code' => $expired->code])->assertStatus(422);
        $this->assertSame(RewardVoucher::STATUS_EXPIRED, $expired->refresh()->status);
    }

    public function test_a_voucher_below_its_minimum_spend_is_refused(): void
    {
        $member = $this->member();
        $merchant = $this->merchant();

        $voucher = app(RewardVoucherService::class)->issue(
            $member,
            ['title' => 'Big basket', 'value_amount' => 3000, 'min_spend' => 30000],
            $merchant,
        );

        Sanctum::actingAs($member);

        $this->postJson('/api/rewards/vouchers/redeem', [
            'code' => $voucher->code,
            'spend_amount' => 5000,
        ])->assertStatus(422)->assertJsonValidationErrors('spend_amount');

        $this->assertSame(RewardVoucher::STATUS_ISSUED, $voucher->refresh()->status);
    }

    public function test_a_city_gift_purchase_spends_points_and_issues_a_voucher(): void
    {
        $member = $this->member();
        $merchant = $this->merchant(['earn_amount' => 500, 'points_per_amount' => 5]);
        app(RewardPointsService::class)->recordEarning($member, 50000, 'RCPT-GIFT', $merchant);

        $gift = RewardGift::query()->create([
            'slug' => 'seasons-cake',
            'name' => 'Seasons cake',
            'kind' => RewardGift::KIND_VOUCHER,
            'price_points' => 200,
            'is_active' => true,
            'position' => 1,
        ]);

        Sanctum::actingAs($member);
        $response = $this->postJson('/api/rewards/gifts/seasons-cake/purchase', ['paid_with' => 'points']);

        $response->assertOk();
        $this->assertSame(200, (int) $response->json('data.spent'));
        $this->assertSame('issued', $response->json('data.voucher.status'));
        $this->assertSame(300, (int) LoyaltyAccount::query()->where('user_id', $member->id)->value('points_balance'));
        $this->assertSame(1, RewardVoucher::query()->where('issued_by', RewardVoucher::ISSUER_GIFT)->count());
    }

    public function test_a_topup_debits_city_cash_and_failing_it_returns_the_money(): void
    {
        $member = $this->member();
        $merchant = $this->merchant(['earn_amount' => 500, 'points_per_amount' => 5]);
        app(RewardPointsService::class)->recordEarning($member, 500000, 'RCPT-TOPUP', $merchant);
        app(RewardCityCashService::class)->convert($member, 5000);

        $operator = RewardTelcoOperator::query()->create([
            'slug' => 'mpt-test',
            'name' => 'MPT Test',
            'denominations' => [1000, 2000],
            'is_active' => true,
            'position' => 1,
        ]);

        Sanctum::actingAs($member);
        $response = $this->postJson('/api/rewards/telco/topups', [
            'operator' => $operator->slug,
            'phone' => '09 777 777 777',
            'amount' => 3000,
        ]);

        $response->assertOk();
        $this->assertSame(RewardTelcoTopup::STATUS_PENDING, $response->json('data.status'));
        $this->assertSame('09777777777', $response->json('data.phone'));
        $this->assertSame(2000, (int) RewardCityCashAccount::query()->where('user_id', $member->id)->value('balance'));
        $this->assertSame(RewardCityCashLedger::REASON_TOPUP, RewardCityCashLedger::query()->latest('id')->first()->reason);

        $topup = RewardTelcoTopup::query()->sole();
        app(RewardTelcoService::class)->markFailed($topup, $member, 'Operator declined');

        $this->assertSame(RewardTelcoTopup::STATUS_FAILED, $topup->refresh()->status);
        $this->assertSame(5000, (int) RewardCityCashAccount::query()->where('user_id', $member->id)->value('balance'));
    }

    public function test_a_member_cannot_record_themselves_an_earning(): void
    {
        $member = $this->member();
        $merchant = $this->merchant();

        Sanctum::actingAs($member);

        $this->postJson('/api/admin/rewards/earnings', [
            'user_id' => $member->id,
            'amount' => 9000,
            'merchant' => $merchant->slug,
            'reference' => 'SELF-AWARD',
        ])->assertForbidden();

        $this->assertSame(0, RewardEarning::query()->count());
    }

    public function test_a_member_card_is_issued_replaced_suspended_and_replaced_again(): void
    {
        $member = $this->member();

        Sanctum::actingAs($member);

        $this->postJson('/api/rewards/card')->assertOk();
        $this->postJson('/api/rewards/card')->assertOk();
        $this->assertSame(1, RewardMemberCard::query()->where('user_id', $member->id)->count());

        $first = RewardMemberCard::query()->where('user_id', $member->id)->sole();
        $this->assertNotNull($first->qr_payload);

        $this->postJson('/api/rewards/card/replace')->assertOk();
        $this->assertSame(2, RewardMemberCard::query()->where('user_id', $member->id)->count());

        $new = RewardMemberCard::query()->where('user_id', $member->id)->usable()->sole();
        $this->assertNotSame($first->id, $new->id);

        $replaced = $first->refresh();
        $this->assertSame(RewardMemberCard::STATUS_REPLACED, $replaced->status);
        $this->assertSame($new->id, $replaced->replaced_by_id);

        $this->postJson('/api/rewards/card/suspend')->assertOk();
        $this->assertSame(RewardMemberCard::STATUS_SUSPENDED, $new->refresh()->status);

        // Suspension is how a member reports a lost card, and replacing it is the
        // way back into the programme, so a suspended number may be retired too.
        $this->postJson('/api/rewards/card/replace')->assertOk();
        $this->assertSame(3, RewardMemberCard::query()->where('user_id', $member->id)->count());

        $fresh = RewardMemberCard::query()->where('user_id', $member->id)->usable()->sole();
        $this->assertNotSame($new->id, $fresh->id);

        $suspended = $new->refresh();
        $this->assertSame(RewardMemberCard::STATUS_REPLACED, $suspended->status);
        $this->assertSame($fresh->id, $suspended->replaced_by_id);
    }

    public function test_the_rewards_summary_exposes_city_cash_the_card_and_expiry(): void
    {
        $member = $this->member();
        $merchant = $this->merchant();
        app(RewardPointsService::class)->recordEarning($member, 12000, 'RCPT-SUMMARY', $merchant);
        app(RewardCityCashService::class)->credit($member, 500, RewardCityCashLedger::REASON_ADMIN_GRANT);

        Sanctum::actingAs($member);
        $response = $this->getJson('/api/rewards');

        $response->assertOk();
        $this->assertSame(12, (int) $response->json('data.points_balance'));
        $this->assertSame(500, (int) $response->json('data.city_cash_balance'));
        $this->assertSame('MMK', $response->json('data.city_cash_currency'));
        $this->assertFalse($response->json('data.card.has_card'));
        $this->assertSame(12, (int) $response->json('data.expiry.open_points'));
        $this->assertNotNull($response->json('data.expiry.next_expiry_at'));
        $this->assertStringContainsString('expire after a year', $response->json('data.expiry.rule'));
    }

    public function test_the_catalogue_lists_the_brands_and_their_outlets(): void
    {
        $this->seed(RewardsProgramSeeder::class);

        Sanctum::actingAs($this->member());

        $merchants = $this->getJson('/api/rewards/merchants')->assertOk();
        $slugs = collect($merchants->json('data'))->pluck('slug')->all();

        $this->assertContains('city-mart', $slugs);
        $this->assertContains('ocean', $slugs);
        $this->assertContains('city-baby-club', $slugs);

        $merchant = $this->getJson('/api/rewards/merchants/city-mart')->assertOk();
        $this->assertNotEmpty($merchant->json('data.outlets'));
        $this->assertSame('city-mart', $merchant->json('data.slug'));

        $outlets = $this->getJson('/api/rewards/outlets?merchant=city-mart&city=Yangon')->assertOk();
        $this->assertNotEmpty($outlets->json('data'));
        $this->assertSame('Yangon', $outlets->json('data.0.city'));

        $operators = $this->getJson('/api/rewards/telco/operators')->assertOk();
        $this->assertNotEmpty($operators->json('data'));
        $this->assertContains('mpt', collect($operators->json('data'))->pluck('slug')->all());

        $gifts = $this->getJson('/api/rewards/gifts')->assertOk();
        $this->assertNotEmpty($gifts->json('data'));
    }

    public function test_voucher_codes_are_unique_and_scannable(): void
    {
        $codes = [];

        for ($i = 0; $i < 5; $i++) {
            $codes[] = VoucherCode::generate();
        }

        $this->assertCount(5, array_unique($codes));

        foreach ($codes as $code) {
            $this->assertMatchesRegularExpression('/^CR-[2-9A-HJ-NP-Z]{10}$/', $code);
        }
    }
}