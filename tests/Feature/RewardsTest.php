<?php

namespace Tests\Feature;

use App\Modules\Chat\Models\Conversation;
use App\Modules\Donations\Models\DonationCampaign;
use App\Modules\Memberships\Models\LoyaltyAccount;
use App\Modules\Memberships\Models\LoyaltyTransaction;
use App\Modules\Memberships\Models\MembershipPlan;
use App\Modules\Memberships\Services\LoyaltyService;
use App\Modules\Shop\Models\Product;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RewardsTest extends TestCase
{
    use RefreshDatabase;

    private function product(array $attributes = []): Product
    {
        return Product::query()->create(array_merge([
            'name' => 'Reward Tote',
            'slug' => 'reward-tote-'.uniqid(),
            'sku' => 'RW-'.uniqid(),
            'price' => 2000,
            'currency' => 'ATT',
            'stock_quantity' => 10,
            'is_active' => true,
        ], $attributes));
    }

    private function fund(User $user, int $amount): void
    {
        app(WalletService::class)->credit(
            $user,
            $amount,
            WalletTransaction::REASON_TOPUP,
            null,
            'Top up',
        );
    }

    /**
     * @return array<string, string>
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

    private function plan(array $attributes = []): MembershipPlan
    {
        return MembershipPlan::query()->create(array_merge([
            'name' => 'Atutu Pro',
            'slug' => 'atutu-pro-'.uniqid(),
            'price' => 5000,
            'currency' => 'ATT',
            'duration_days' => 30,
            'discount_percent' => 10,
            'free_shipping' => true,
            'points_multiplier' => 2,
            'perks' => ['10% off'],
            'position' => 0,
            'is_active' => true,
        ], $attributes));
    }

    private function account(User $user): LoyaltyAccount
    {
        return LoyaltyAccount::query()->firstOrCreate(
            ['user_id' => $user->id],
            ['points_balance' => 0, 'lifetime_points' => 0, 'lifetime_spend' => 0],
        );
    }

    public function test_rewards_summary_starts_at_bronze_with_earning_rules(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->getJson('/api/rewards')
            ->assertOk()
            ->assertJsonPath('data.points_balance', 0)
            ->assertJsonPath('data.lifetime_spend', 0)
            ->assertJsonPath('data.earn_amount', 1000)
            ->assertJsonPath('data.tier.key', 'bronze')
            ->assertJsonPath('data.next_tier.key', 'silver')
            ->assertJsonPath('data.tier_progress', 0)
            ->assertJsonPath('data.spend_to_next', 100000)
            ->assertJsonPath('data.tiers.0.key', 'bronze')
            ->assertJsonPath('data.tiers.3.key', 'platinum')
            ->assertJsonPath('data.sources.0.source', 'order')
            ->assertJsonPath('data.sources.0.label', 'Shop, restaurants, music & books')
            ->assertJsonPath('data.sources.0.enabled', true)
            ->assertJsonFragment(['source' => 'taxi_ride', 'label' => 'Taxi rides'])
            ->assertJsonFragment(['source' => 'bill_payment', 'label' => 'Mobile & bill payments']);
    }

    public function test_source_specific_rates_can_be_tuned_or_disabled(): void
    {
        config([
            'atutu.loyalty.sources.taxi_ride' => ['enabled' => true, 'earn_amount' => 500, 'points_per_amount' => 2],
            'atutu.loyalty.sources.delivery' => ['enabled' => false],
        ]);

        $user = User::factory()->create();
        $loyalty = app(LoyaltyService::class);

        $this->assertSame(8, $loyalty->pointsForSpend($user, 2000, false, 0, LoyaltyTransaction::SOURCE_TAXI_RIDE));
        $this->assertSame(0, $loyalty->pointsForSpend($user, 2000, false, 0, LoyaltyTransaction::SOURCE_DELIVERY));

        $this->assertNull($loyalty->awardSpend($user, 2000, LoyaltyTransaction::SOURCE_DELIVERY, 7, 'Disabled source'));
        $this->assertSame(0, $loyalty->balance($user));
    }

    public function test_shop_spend_awards_points_and_raises_the_tier_multiplier(): void
    {
        $user = User::factory()->create();
        $this->fund($user, 200000);

        $expensive = $this->product(['price' => 120000, 'stock_quantity' => 3]);
        $regular = $this->product(['price' => 5000, 'stock_quantity' => 5]);

        Sanctum::actingAs($user);

        $this->postJson('/api/shop/cart', ['product_id' => $expensive->id, 'quantity' => 1])->assertOk();
        $this->postJson('/api/orders', [
            'shipping_address' => $this->shipping(),
            'use_wallet' => true,
        ])->assertCreated();

        $account = $this->account($user);
        $this->assertSame(120, (int) $account->points_balance);
        $this->assertSame(120000, (int) $account->lifetime_spend);

        $this->getJson('/api/rewards')
            ->assertOk()
            ->assertJsonPath('data.tier.key', 'silver')
            ->assertJsonPath('data.next_tier.key', 'gold');

        $this->postJson('/api/shop/cart', ['product_id' => $regular->id, 'quantity' => 2])->assertOk();

        $this->postJson('/api/shop/checkout/quote')
            ->assertOk()
            ->assertJsonPath('data.points_earned', 11);

        $orderId = $this->postJson('/api/orders', [
            'shipping_address' => $this->shipping(),
            'use_wallet' => true,
        ])->assertCreated()->json('id');

        $this->assertSame(131, (int) $user->loyaltyAccount()->first()->points_balance);
        $this->assertSame(130000, (int) $user->loyaltyAccount()->first()->lifetime_spend);

        $this->postJson('/api/orders/'.$orderId.'/cancel')->assertOk();

        $account = $this->account($user);
        $this->assertSame(120000, (int) $account->lifetime_spend);
        $this->assertSame(120, (int) $account->points_balance);
    }

    public function test_donations_award_points_and_are_not_double_counted(): void
    {
        $user = User::factory()->create();
        $this->fund($user, 10000);

        $campaign = DonationCampaign::query()->create([
            'title' => 'Clean water',
            'slug' => 'clean-water-'.uniqid(),
            'organization' => 'Mingalar Foundation',
            'category' => DonationCampaign::CATEGORY_EDUCATION,
            'goal_amount' => 10000,
            'currency' => 'ATT',
            'is_active' => true,
        ]);

        Sanctum::actingAs($user);

        $donationId = $this->postJson('/api/donations', [
            'donation_campaign_id' => $campaign->id,
            'amount' => 2500,
        ])->assertCreated()->json('donation.id');

        $account = $this->account($user);
        $this->assertSame(2, (int) $account->points_balance);
        $this->assertSame(2500, (int) $account->lifetime_spend);

        app(LoyaltyService::class)->awardSpend(
            $user,
            2500,
            LoyaltyTransaction::SOURCE_DONATION,
            (int) $donationId,
            'Duplicate',
        );

        $this->assertSame(2, (int) $this->account($user)->points_balance);
        $this->assertSame(1, LoyaltyTransaction::query()
            ->where('user_id', $user->id)
            ->where('source', LoyaltyTransaction::SOURCE_DONATION)
            ->where('source_id', $donationId)
            ->count());
    }

    public function test_membership_purchase_awards_points_without_its_own_multiplier(): void
    {
        $user = User::factory()->create();
        $this->fund($user, 10000);

        $plan = $this->plan();

        Sanctum::actingAs($user);

        $this->postJson('/api/membership/subscribe', [
            'membership_plan_id' => $plan->id,
            'billing_cycle' => 'monthly',
        ])->assertCreated();

        $account = $this->account($user);
        $this->assertSame(5, (int) $account->points_balance);
        $this->assertSame(5000, (int) $account->lifetime_spend);
    }

    public function test_wallet_qr_payment_awards_points_to_the_payer(): void
    {
        config(['atutu.wallet.min_balance' => 0]);
        $payer = User::factory()->create();
        $recipient = User::factory()->create();
        $this->fund($payer, 10000);

        Sanctum::actingAs($recipient);
        $token = $this->getJson('/api/wallet/pay-code')->assertOk()->json('token');

        Sanctum::actingAs($payer);
        $this->postJson('/api/wallet/pay', [
            'token' => $token,
            'amount' => 3000,
        ])->assertCreated();

        $this->assertSame(3, (int) $this->account($payer)->points_balance);
        $this->assertSame(0, (int) $this->account($recipient)->points_balance);
    }

    public function test_wallet_transfer_awards_points_only_after_acceptance(): void
    {
        $sender = User::factory()->create();
        $recipient = User::factory()->create();
        $this->fund($sender, 20000);

        $conversation = Conversation::query()->create([
            'type' => 'direct',
            'direct_key' => Conversation::directKeyFor($sender->id, $recipient->id),
            'created_by' => $sender->id,
        ]);
        $conversation->participants()->attach([$sender->id, $recipient->id]);

        Sanctum::actingAs($sender);

        $transferId = $this->postJson('/api/wallet/transfers', [
            'recipient_id' => $recipient->id,
            'conversation_id' => $conversation->id,
            'amount' => 5000,
        ])->assertCreated()->json('transfer.id');

        $this->assertSame(0, (int) $this->account($sender)->points_balance);

        Sanctum::actingAs($recipient);
        $this->postJson('/api/wallet/transfers/'.$transferId.'/accept')->assertOk();

        $this->assertSame(5, (int) $this->account($sender)->points_balance);

        Sanctum::actingAs($sender);
        $returnedId = $this->postJson('/api/wallet/transfers', [
            'recipient_id' => $recipient->id,
            'conversation_id' => $conversation->id,
            'amount' => 4000,
        ])->assertCreated()->json('transfer.id');

        $this->postJson('/api/wallet/transfers/'.$returnedId.'/return')->assertOk();

        $this->assertSame(5, (int) $this->account($sender)->points_balance);
    }

    public function test_reward_history_is_paginated_and_filterable(): void
    {
        $user = User::factory()->create();
        $loyalty = app(LoyaltyService::class);
        $loyalty->awardSpend($user, 5000, LoyaltyTransaction::SOURCE_DONATION, 1, 'First');
        $loyalty->awardSpend($user, 6000, LoyaltyTransaction::SOURCE_DONATION, 2, 'Second');

        Sanctum::actingAs($user);

        $firstPage = $this->getJson('/api/rewards/history?limit=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.note', 'Second')
            ->json();

        $this->assertNotNull($firstPage['next_before_id']);

        $this->getJson('/api/rewards/history?before_id='.$firstPage['next_before_id'])
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.note', 'First')
            ->assertJsonPath('next_before_id', null);

        $this->getJson('/api/rewards/history?reason=redeemed')
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_reversing_a_spend_takes_back_points_and_lifetime_spend_once(): void
    {
        $user = User::factory()->create();
        $loyalty = app(LoyaltyService::class);

        $loyalty->awardSpend($user, 4000, LoyaltyTransaction::SOURCE_DONATION, 77, 'Donation');
        $this->assertSame(4, $loyalty->balance($user));
        $this->assertSame(4000, (int) $this->account($user)->lifetime_spend);

        $loyalty->reverseSpend($user, LoyaltyTransaction::SOURCE_DONATION, 77, 'Donation refunded');

        $this->assertSame(0, $loyalty->balance($user));
        $this->assertSame(0, (int) $this->account($user)->lifetime_spend);
        $this->assertDatabaseHas('loyalty_transactions', [
            'user_id' => $user->id,
            'source' => 'donation_refund',
            'source_id' => 77,
            'reason' => LoyaltyTransaction::REASON_REVERSED,
            'points' => -4,
            'balance_after' => 0,
        ]);

        $loyalty->reverseSpend($user, LoyaltyTransaction::SOURCE_DONATION, 77, 'Donation refunded again');

        $this->assertSame(0, $loyalty->balance($user));
        $this->assertSame(1, LoyaltyTransaction::query()
            ->where('user_id', $user->id)
            ->where('reason', LoyaltyTransaction::REASON_REVERSED)
            ->count());

        Sanctum::actingAs($user);
        $this->getJson('/api/rewards/history?reason=reversed')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.points', -4);
    }

    public function test_debiting_more_points_than_held_is_refused_and_adjustments_may_correct_a_balance(): void
    {
        $user = User::factory()->create();
        $loyalty = app(LoyaltyService::class);

        $loyalty->credit($user, 10, LoyaltyTransaction::REASON_ADJUSTMENT, null, 'Grant');

        try {
            $loyalty->debit($user, 11, LoyaltyTransaction::REASON_REDEEMED, null, 'Too many');
            $this->fail('Debiting past the balance should have failed.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('points_redeemed', $error->errors());
        }

        $this->assertSame(10, $loyalty->balance($user));

        $loyalty->adjust($user, -15, 'Correction');
        $this->assertSame(-5, $loyalty->balance($user));

        $loyalty->adjust($user, 5, 'Correction back');
        $this->assertSame(0, $loyalty->balance($user));
    }

    public function test_source_scoped_debits_and_credits_replay_without_moving_the_balance(): void
    {
        $user = User::factory()->create();
        $loyalty = app(LoyaltyService::class);

        $credit = $loyalty->creditWithSource(
            $user,
            20,
            LoyaltyTransaction::REASON_POINTBID_PAYOUT,
            LoyaltyTransaction::SOURCE_POINTBID_PAYOUT,
            9,
            'Stake won',
        );
        $this->assertSame(20, $loyalty->balance($user));

        $replayedCredit = $loyalty->creditWithSource(
            $user,
            20,
            LoyaltyTransaction::REASON_POINTBID_PAYOUT,
            LoyaltyTransaction::SOURCE_POINTBID_PAYOUT,
            9,
            'Stake won again',
        );
        $this->assertSame($credit->id, $replayedCredit->id);
        $this->assertSame(20, $loyalty->balance($user));

        $debit = $loyalty->debitWithSource(
            $user,
            15,
            LoyaltyTransaction::REASON_POINTBID_STAKE,
            LoyaltyTransaction::SOURCE_POINTBID_STAKE,
            4,
            'Stake placed',
        );
        $this->assertSame(5, $loyalty->balance($user));

        $replayedDebit = $loyalty->debitWithSource(
            $user,
            15,
            LoyaltyTransaction::REASON_POINTBID_STAKE,
            LoyaltyTransaction::SOURCE_POINTBID_STAKE,
            4,
            'Stake placed again',
        );
        $this->assertSame($debit->id, $replayedDebit->id);
        $this->assertSame(5, $loyalty->balance($user));

        try {
            $loyalty->debitWithSource(
                $user,
                6,
                LoyaltyTransaction::REASON_POINTBID_STAKE,
                LoyaltyTransaction::SOURCE_POINTBID_STAKE,
                5,
                'One stake too many',
            );
            $this->fail('A stake past the balance should have failed.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('points', $error->errors());
        }

        $this->assertSame(5, $loyalty->balance($user));
    }
}
