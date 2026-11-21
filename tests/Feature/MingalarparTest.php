<?php

namespace Tests\Feature;

use App\Modules\Mingalarpar\Models\MingalarparCard;
use App\Modules\Mingalarpar\Models\MingalarparOffer;
use App\Modules\Mingalarpar\Models\MingalarparPartner;
use App\Modules\Mingalarpar\Models\MingalarparRedemption;
use App\Modules\Mingalarpar\Services\MingalarparService;
use App\Modules\Mingalarpar\Services\MingalarparTokenService;
use App\Modules\MiniApps\Models\Business;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\Wallet;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use Database\Seeders\MingalarparSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MingalarparTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(MingalarparSeeder::class);
    }

    private function offer(string $slug): MingalarparOffer
    {
        return MingalarparOffer::query()->where('slug', $slug)->firstOrFail();
    }

    private function fund(User $user, int $amount): void
    {
        app(WalletService::class)->credit($user, $amount, WalletTransaction::REASON_TOPUP);
    }

    private function issueCard(User $user, string $slug = 'gold-annual'): MingalarparCard
    {
        $offer = $this->offer($slug);
        $this->fund($user, (int) $offer->price);

        return app(MingalarparService::class)->purchase($user, $offer);
    }

    private function token(MingalarparCard $card): string
    {
        return app(MingalarparTokenService::class)->issue($card)['token'];
    }

    /**
     * @return array{0: Business, 1: User, 2: MingalarparPartner}
     */
    private function partner(array $partnerAttributes = []): array
    {
        $business = Business::query()->create([
            'name' => 'Golden Spoon',
            'slug' => 'golden-spoon-'.uniqid(),
            'category' => Business::CATEGORY_RESTAURANT,
            'is_active' => true,
        ]);

        $merchant = User::factory()->create();

        $vendor = Vendor::query()->create([
            'user_id' => $merchant->id,
            'name' => 'Golden Spoon',
            'slug' => 'golden-spoon-vendor-'.uniqid(),
            'status' => Vendor::STATUS_ACTIVE,
            'commission_rate' => 10,
        ]);

        $vendor->businesses()->attach($business->id);

        $partner = MingalarparPartner::query()->create(array_merge([
            'business_id' => $business->id,
            'status' => MingalarparPartner::STATUS_ACTIVE,
            'daily_limit_per_user' => 1,
            'joined_at' => now(),
            'is_active' => true,
        ], $partnerAttributes));

        return [$business, $merchant, $partner];
    }

    public function test_member_can_list_annual_and_seasonal_offers(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $offers = collect(
            $this->getJson('/api/mingalarpar/offers')->assertOk()->json('data'),
        );

        $this->assertCount(6, $offers);
        $this->assertSame(
            ['silver', 'gold', 'platinum', 'diamond', 'black'],
            $offers->where('is_standard', true)->pluck('tier.key')->values()->all(),
        );

        $seasonal = $offers->firstWhere('slug', 'festival-gold-card');

        $this->assertNotNull($seasonal);
        $this->assertTrue($seasonal['is_seasonal']);
        $this->assertSame(5, $seasonal['bonus_discount_percent']);
        $this->assertSame(25000, $seasonal['price']);
        $this->assertSame('gold', $seasonal['tier']['key']);
    }

    public function test_member_buys_an_annual_card_from_the_wallet(): void
    {
        $user = User::factory()->create();
        $this->fund($user, 100000);
        Sanctum::actingAs($user);

        $response = $this->postJson('/api/mingalarpar/cards', [
            'offer_id' => $this->offer('gold-annual')->id,
        ])
            ->assertCreated()
            ->assertJsonPath('data.tier.key', 'gold')
            ->assertJsonPath('data.status', MingalarparCard::STATUS_ACTIVE)
            ->assertJsonPath('data.price_paid', 60000)
            ->assertJsonPath('data.granted', false);

        $expiresAt = Carbon::parse($response->json('data.expires_at'));
        $this->assertTrue($expiresAt->between(now()->addDays(364), now()->addDays(366)));

        $this->assertSame(40000, (int) Wallet::query()->where('user_id', $user->id)->value('balance'));
        $this->assertDatabaseHas('wallet_transactions', [
            'user_id' => $user->id,
            'reason' => WalletTransaction::REASON_MEMBERSHIP,
            'amount' => 60000,
        ]);
        $this->assertDatabaseHas('mingalarpar_cards', [
            'user_id' => $user->id,
            'status' => MingalarparCard::STATUS_ACTIVE,
            'price_paid' => 60000,
        ]);

        $this->getJson('/api/mingalarpar/overview')
            ->assertOk()
            ->assertJsonCount(1, 'data.cards')
            ->assertJsonPath('data.benefit.tier_key', 'gold')
            ->assertJsonPath('data.benefit.discount_percent', 10)
            ->assertJsonPath('data.benefit.monthly_limit', 3);
    }

    public function test_purchase_is_rejected_without_enough_wallet_balance(): void
    {
        $user = User::factory()->create();
        $this->fund($user, 1000);
        Sanctum::actingAs($user);

        $this->postJson('/api/mingalarpar/cards', [
            'offer_id' => $this->offer('gold-annual')->id,
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('wallet');

        $this->assertSame(1000, (int) Wallet::query()->where('user_id', $user->id)->value('balance'));
    }

    public function test_buying_another_standard_tier_switches_the_current_card(): void
    {
        $member = User::factory()->create();
        $this->fund($member, 200000);
        Sanctum::actingAs($member);

        $goldId = $this->postJson('/api/mingalarpar/cards', [
            'offer_id' => $this->offer('gold-annual')->id,
        ])->assertCreated()->json('data.id');

        $this->postJson('/api/mingalarpar/cards', [
            'offer_id' => $this->offer('platinum-annual')->id,
        ])
            ->assertCreated()
            ->assertJsonPath('data.tier.key', 'platinum');

        $this->assertSame(
            MingalarparCard::STATUS_CANCELLED,
            MingalarparCard::query()->findOrFail($goldId)->status,
        );
        $this->assertSame(20000, (int) Wallet::query()->where('user_id', $member->id)->value('balance'));
    }

    public function test_merchant_quote_and_redeem_apply_the_tier_discount(): void
    {
        [$business, $merchant, $partner] = $this->partner();
        $member = User::factory()->create();
        $card = $this->issueCard($member);

        Sanctum::actingAs($member);

        $this->getJson('/api/mingalarpar/partners')
            ->assertOk()
            ->assertJsonPath('data.0.business.name', 'Golden Spoon')
            ->assertJsonPath('data.0.business_id', $business->id);

        $token = $this->postJson("/api/mingalarpar/cards/{$card->id}/qr")
            ->assertOk()
            ->assertJsonStructure(['data' => ['token', 'expires_at', 'ttl', 'card']])
            ->json('data.token');

        Sanctum::actingAs($merchant);

        $this->postJson('/api/mingalarpar/partner/quote', [
            'token' => $token,
            'bill_amount' => 20000,
        ])
            ->assertOk()
            ->assertJsonPath('data.eligible', true)
            ->assertJsonPath('data.discount_percent', 10)
            ->assertJsonPath('data.discount_amount', 2000)
            ->assertJsonPath('data.final_amount', 18000);

        $this->postJson('/api/mingalarpar/partner/redeem', [
            'token' => $token,
            'bill_amount' => 20000,
            'note' => 'Table 4',
        ])
            ->assertCreated()
            ->assertJsonPath('data.discount_amount', 2000)
            ->assertJsonPath('data.final_amount', 18000)
            ->assertJsonPath('data.business.id', $business->id)
            ->assertJsonPath('data.member_name', $member->displayName());

        $this->assertDatabaseHas('mingalarpar_redemptions', [
            'card_id' => $card->id,
            'partner_id' => $partner->id,
            'status' => MingalarparRedemption::STATUS_CONFIRMED,
            'discount_amount' => 2000,
            'final_amount' => 18000,
        ]);

        Sanctum::actingAs($member);

        $this->getJson('/api/mingalarpar/overview')
            ->assertOk()
            ->assertJsonPath('data.stats.visits_total', 1)
            ->assertJsonPath('data.stats.savings_total', 2000);
    }

    public function test_card_can_only_be_used_once_per_partner_per_day(): void
    {
        [, $merchant] = $this->partner();
        $member = User::factory()->create();
        $card = $this->issueCard($member);
        $token = $this->token($card);

        Sanctum::actingAs($merchant);

        $this->postJson('/api/mingalarpar/partner/redeem', [
            'token' => $token,
            'bill_amount' => 20000,
        ])->assertCreated();

        $this->postJson('/api/mingalarpar/partner/quote', [
            'token' => $token,
            'bill_amount' => 20000,
        ])
            ->assertOk()
            ->assertJsonPath('data.eligible', false)
            ->assertJsonPath('data.usage.partner_daily_used', 1)
            ->assertJsonPath('data.usage.partner_daily_remaining', 0);

        $this->postJson('/api/mingalarpar/partner/redeem', [
            'token' => $token,
            'bill_amount' => 20000,
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('card');
    }

    public function test_daily_limit_is_tracked_per_card(): void
    {
        [, $merchant] = $this->partner();
        $member = User::factory()->create();
        $gold = $this->issueCard($member, 'gold-annual');
        $seasonal = $this->issueCard($member, 'festival-gold-card');

        Sanctum::actingAs($merchant);

        $this->postJson('/api/mingalarpar/partner/redeem', [
            'token' => $this->token($gold),
            'bill_amount' => 20000,
        ])->assertCreated();

        $this->postJson('/api/mingalarpar/partner/quote', [
            'token' => $this->token($gold),
            'bill_amount' => 20000,
        ])
            ->assertOk()
            ->assertJsonPath('data.eligible', false)
            ->assertJsonPath('data.usage.partner_daily_used', 1);

        $this->postJson('/api/mingalarpar/partner/quote', [
            'token' => $this->token($seasonal),
            'bill_amount' => 20000,
        ])
            ->assertOk()
            ->assertJsonPath('data.eligible', true)
            ->assertJsonPath('data.usage.partner_daily_used', 0)
            ->assertJsonPath('data.usage.partner_daily_remaining', 1);

        $this->postJson('/api/mingalarpar/partner/redeem', [
            'token' => $this->token($seasonal),
            'bill_amount' => 20000,
        ])->assertCreated();
    }

    public function test_partner_monthly_limit_is_tracked_per_card(): void
    {
        [, $merchant] = $this->partner([
            'daily_limit_per_user' => null,
            'monthly_limit_per_user' => 1,
        ]);
        $member = User::factory()->create();
        $gold = $this->issueCard($member, 'gold-annual');
        $seasonal = $this->issueCard($member, 'festival-gold-card');

        Sanctum::actingAs($merchant);

        $this->postJson('/api/mingalarpar/partner/redeem', [
            'token' => $this->token($gold),
            'bill_amount' => 20000,
        ])->assertCreated();

        $this->postJson('/api/mingalarpar/partner/quote', [
            'token' => $this->token($gold),
            'bill_amount' => 20000,
        ])
            ->assertOk()
            ->assertJsonPath('data.eligible', false)
            ->assertJsonPath('data.usage.partner_monthly_used', 1);

        $this->postJson('/api/mingalarpar/partner/quote', [
            'token' => $this->token($seasonal),
            'bill_amount' => 20000,
        ])
            ->assertOk()
            ->assertJsonPath('data.eligible', true)
            ->assertJsonPath('data.usage.partner_monthly_used', 0)
            ->assertJsonPath('data.usage.partner_monthly_remaining', 1);

        $this->postJson('/api/mingalarpar/partner/redeem', [
            'token' => $this->token($seasonal),
            'bill_amount' => 20000,
        ])->assertCreated();
    }

    public function test_tier_monthly_limit_is_tracked_per_card(): void
    {
        [, $merchant] = $this->partner([
            'daily_limit_per_user' => null,
            'monthly_limit_per_user' => null,
        ]);
        $member = User::factory()->create();
        $gold = $this->issueCard($member, 'gold-annual');
        $seasonal = $this->issueCard($member, 'festival-gold-card');
        $goldToken = $this->token($gold);

        Sanctum::actingAs($merchant);

        foreach (range(1, 3) as $_) {
            $this->postJson('/api/mingalarpar/partner/redeem', [
                'token' => $goldToken,
                'bill_amount' => 20000,
            ])->assertCreated();
        }

        $this->postJson('/api/mingalarpar/partner/quote', [
            'token' => $goldToken,
            'bill_amount' => 20000,
        ])
            ->assertOk()
            ->assertJsonPath('data.eligible', false)
            ->assertJsonPath('data.usage.monthly_used', 3);

        $this->postJson('/api/mingalarpar/partner/quote', [
            'token' => $this->token($seasonal),
            'bill_amount' => 20000,
        ])
            ->assertOk()
            ->assertJsonPath('data.eligible', true)
            ->assertJsonPath('data.usage.monthly_used', 0)
            ->assertJsonPath('data.usage.monthly_remaining', 3);
    }

    public function test_zero_partner_limits_mean_unlimited(): void
    {
        [, $merchant] = $this->partner([
            'daily_limit_per_user' => 0,
            'monthly_limit_per_user' => 0,
        ]);
        $member = User::factory()->create();
        $card = $this->issueCard($member, 'black-annual');
        $token = $this->token($card);

        Sanctum::actingAs($merchant);

        foreach (range(1, 3) as $_) {
            $this->postJson('/api/mingalarpar/partner/redeem', [
                'token' => $token,
                'bill_amount' => 40000,
            ])->assertCreated();
        }

        $this->postJson('/api/mingalarpar/partner/quote', [
            'token' => $token,
            'bill_amount' => 40000,
        ])
            ->assertOk()
            ->assertJsonPath('data.eligible', true)
            ->assertJsonPath('data.usage.partner_daily_limit', null)
            ->assertJsonPath('data.usage.partner_monthly_limit', null);
    }

    public function test_monthly_limit_blocks_usage_and_voiding_releases_it(): void
    {
        [, $merchant] = $this->partner(['daily_limit_per_user' => null]);
        $member = User::factory()->create();
        $card = $this->issueCard($member);
        $token = $this->token($card);

        Sanctum::actingAs($merchant);

        $firstId = $this->postJson('/api/mingalarpar/partner/redeem', [
            'token' => $token,
            'bill_amount' => 20000,
        ])->assertCreated()->json('data.id');

        $this->postJson('/api/mingalarpar/partner/redeem', [
            'token' => $token,
            'bill_amount' => 20000,
        ])->assertCreated();

        $this->postJson('/api/mingalarpar/partner/redeem', [
            'token' => $token,
            'bill_amount' => 20000,
        ])->assertCreated();

        $this->postJson('/api/mingalarpar/partner/quote', [
            'token' => $token,
            'bill_amount' => 20000,
        ])
            ->assertOk()
            ->assertJsonPath('data.eligible', false)
            ->assertJsonPath('data.usage.monthly_used', 3)
            ->assertJsonPath('data.usage.monthly_remaining', 0);

        $this->postJson("/api/mingalarpar/partner/redemptions/{$firstId}/void", [
            'reason' => 'Duplicate entry',
        ])
            ->assertOk()
            ->assertJsonPath('data.status', MingalarparRedemption::STATUS_VOIDED);

        $this->postJson('/api/mingalarpar/partner/redeem', [
            'token' => $token,
            'bill_amount' => 20000,
        ])->assertCreated();

        $this->assertSame(
            3,
            MingalarparRedemption::query()->where('card_id', $card->id)->confirmed()->count(),
        );
    }

    public function test_voiding_releases_the_partner_monthly_slot(): void
    {
        [, $merchant] = $this->partner([
            'daily_limit_per_user' => null,
            'monthly_limit_per_user' => 1,
        ]);
        $member = User::factory()->create();
        $card = $this->issueCard($member);
        $token = $this->token($card);

        Sanctum::actingAs($merchant);

        $redemptionId = $this->postJson('/api/mingalarpar/partner/redeem', [
            'token' => $token,
            'bill_amount' => 20000,
        ])->assertCreated()->json('data.id');

        $this->postJson('/api/mingalarpar/partner/quote', [
            'token' => $token,
            'bill_amount' => 20000,
        ])
            ->assertOk()
            ->assertJsonPath('data.eligible', false)
            ->assertJsonPath('data.usage.partner_monthly_used', 1);

        $this->postJson("/api/mingalarpar/partner/redemptions/{$redemptionId}/void", [
            'reason' => 'Duplicate entry',
        ])->assertOk();

        $this->postJson('/api/mingalarpar/partner/quote', [
            'token' => $token,
            'bill_amount' => 20000,
        ])
            ->assertOk()
            ->assertJsonPath('data.eligible', true)
            ->assertJsonPath('data.usage.partner_monthly_used', 0)
            ->assertJsonPath('data.usage.partner_monthly_remaining', 1);
    }

    public function test_overview_reports_primary_card_usage_and_member_wide_stats(): void
    {
        [, $merchant] = $this->partner();
        $member = User::factory()->create();
        $gold = $this->issueCard($member, 'gold-annual');
        $seasonal = $this->issueCard($member, 'festival-gold-card');

        Sanctum::actingAs($merchant);

        $this->postJson('/api/mingalarpar/partner/redeem', [
            'token' => $this->token($gold),
            'bill_amount' => 20000,
        ])->assertCreated();

        Sanctum::actingAs($member);

        $this->getJson('/api/mingalarpar/overview')
            ->assertOk()
            ->assertJsonPath('data.benefit.card_id', $seasonal->id)
            ->assertJsonPath('data.usage.monthly_used', 0)
            ->assertJsonPath('data.stats.visits_this_month', 1);
    }

    public function test_seasonal_offer_adds_bonus_discount_but_respects_the_cap(): void
    {
        [, $merchant] = $this->partner();
        $member = User::factory()->create();
        $card = $this->issueCard($member, 'festival-gold-card');

        $this->assertSame(25000, $card->price_paid);
        $this->assertTrue($card->expires_at->between(now()->addDays(89), now()->addDays(91)));

        $token = $this->token($card);
        Sanctum::actingAs($merchant);

        $this->postJson('/api/mingalarpar/partner/quote', [
            'token' => $token,
            'bill_amount' => 20000,
        ])
            ->assertOk()
            ->assertJsonPath('data.base_discount_percent', 10)
            ->assertJsonPath('data.bonus_discount_percent', 5)
            ->assertJsonPath('data.discount_percent', 15)
            ->assertJsonPath('data.discount_amount', 3000)
            ->assertJsonPath('data.final_amount', 17000);

        $this->postJson('/api/mingalarpar/partner/quote', [
            'token' => $token,
            'bill_amount' => 100000,
        ])
            ->assertOk()
            ->assertJsonPath('data.discount_amount', 10000)
            ->assertJsonPath('data.final_amount', 90000);

        $this->postJson('/api/mingalarpar/partner/redeem', [
            'token' => $token,
            'bill_amount' => 20000,
        ])
            ->assertCreated()
            ->assertJsonPath('data.bonus_discount_percent', 5)
            ->assertJsonPath('data.discount_amount', 3000);
    }

    public function test_annual_cards_expire_and_the_scheduled_command_updates_them(): void
    {
        $member = User::factory()->create();
        $card = $this->issueCard($member);

        $this->travel(366)->days();

        $this->artisan('mingalarpar:expire')->assertSuccessful();

        $this->assertSame(
            MingalarparCard::STATUS_EXPIRED,
            $card->refresh()->status,
        );

        Sanctum::actingAs($member);

        $this->postJson("/api/mingalarpar/cards/{$card->id}/qr")
            ->assertStatus(422)
            ->assertJsonValidationErrors('card');
    }

    public function test_member_renews_an_annual_card_for_another_year(): void
    {
        $member = User::factory()->create();
        $this->fund($member, 120000);
        Sanctum::actingAs($member);

        $purchase = $this->postJson('/api/mingalarpar/cards', [
            'offer_id' => $this->offer('gold-annual')->id,
        ])->assertCreated();

        $cardId = $purchase->json('data.id');
        $originalExpiry = Carbon::parse($purchase->json('data.expires_at'));

        $this->travel(10)->days();

        $renewed = $this->postJson("/api/mingalarpar/cards/{$cardId}/renew")
            ->assertOk()
            ->assertJsonPath('data.status', MingalarparCard::STATUS_ACTIVE);

        $expiry = Carbon::parse($renewed->json('data.expires_at'));

        $this->assertSame($originalExpiry->copy()->addDays(365)->timestamp, $expiry->timestamp);
        $this->assertSame(0, (int) Wallet::query()->where('user_id', $member->id)->value('balance'));
    }

    public function test_admin_grants_a_card_without_charging_the_member(): void
    {
        $admin = User::factory()->admin()->create();
        $member = User::factory()->create();
        $offer = $this->offer('gold-annual');

        Sanctum::actingAs($member);

        $this->postJson('/api/mingalarpar/admin/cards', [
            'user_id' => $member->id,
            'offer_id' => $offer->id,
        ])->assertForbidden();

        Sanctum::actingAs($admin);

        $this->postJson('/api/mingalarpar/admin/cards', [
            'user_id' => $member->id,
            'offer_id' => $offer->id,
        ])
            ->assertCreated()
            ->assertJsonPath('data.granted', true)
            ->assertJsonPath('data.price_paid', 0)
            ->assertJsonPath('data.status', MingalarparCard::STATUS_ACTIVE)
            ->assertJsonPath('data.tier.key', 'gold');

        $this->assertSame(
            0,
            WalletTransaction::query()->where('user_id', $member->id)->count(),
        );
    }

    public function test_admin_can_override_partner_tier_discounts(): void
    {
        $business = Business::query()->create([
            'name' => 'Golden Spoon',
            'slug' => 'golden-spoon-'.uniqid(),
            'category' => Business::CATEGORY_RESTAURANT,
            'is_active' => true,
        ]);

        $admin = User::factory()->admin()->create();
        Sanctum::actingAs($admin);

        $this->postJson('/api/mingalarpar/admin/partners', [
            'business_id' => $business->id,
            'tier_discounts' => ['gold' => 20],
        ])
            ->assertCreated()
            ->assertJsonPath('data.tier_discounts.gold', 20);

        $merchant = User::factory()->create();

        $vendor = Vendor::query()->create([
            'user_id' => $merchant->id,
            'name' => 'Golden Spoon',
            'slug' => 'golden-spoon-vendor-'.uniqid(),
            'status' => Vendor::STATUS_ACTIVE,
            'commission_rate' => 10,
        ]);

        $vendor->businesses()->attach($business->id);

        $member = User::factory()->create();
        $card = $this->issueCard($member);
        $token = $this->token($card);

        Sanctum::actingAs($merchant);

        $this->postJson('/api/mingalarpar/partner/quote', [
            'token' => $token,
            'bill_amount' => 30000,
        ])
            ->assertOk()
            ->assertJsonPath('data.base_discount_percent', 20)
            ->assertJsonPath('data.discount_amount', 6000)
            ->assertJsonPath('data.final_amount', 24000);

        Sanctum::actingAs($admin);

        $this->postJson('/api/mingalarpar/admin/partners', [
            'business_id' => $business->id,
            'tier_discounts' => ['bronze' => 5],
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('tier_discounts');
    }

    public function test_admin_partner_upsert_keeps_omitted_fields_and_zero_limits(): void
    {
        $business = Business::query()->create([
            'name' => 'Golden Spoon',
            'slug' => 'golden-spoon-'.uniqid(),
            'category' => Business::CATEGORY_RESTAURANT,
            'is_active' => true,
        ]);

        $admin = User::factory()->admin()->create();
        Sanctum::actingAs($admin);

        $this->postJson('/api/mingalarpar/admin/partners', [
            'business_id' => $business->id,
            'status' => MingalarparPartner::STATUS_SUSPENDED,
            'tier_discounts' => ['gold' => 20],
            'monthly_limit_per_user' => 0,
            'daily_limit_per_user' => 0,
            'note' => 'Quiet hours only',
        ])
            ->assertCreated()
            ->assertJsonPath('data.status', MingalarparPartner::STATUS_SUSPENDED)
            ->assertJsonPath('data.monthly_limit_per_user', 0)
            ->assertJsonPath('data.daily_limit_per_user', 0);

        $this->postJson('/api/mingalarpar/admin/partners', [
            'business_id' => $business->id,
            'daily_limit_per_user' => 2,
        ])
            ->assertCreated()
            ->assertJsonPath('data.status', MingalarparPartner::STATUS_SUSPENDED)
            ->assertJsonPath('data.tier_discounts.gold', 20)
            ->assertJsonPath('data.monthly_limit_per_user', 0)
            ->assertJsonPath('data.daily_limit_per_user', 2)
            ->assertJsonPath('data.note', 'Quiet hours only');

        $this->assertDatabaseHas('mingalarpar_partners', [
            'business_id' => $business->id,
            'status' => MingalarparPartner::STATUS_SUSPENDED,
            'monthly_limit_per_user' => 0,
            'daily_limit_per_user' => 2,
            'note' => 'Quiet hours only',
        ]);
    }

    public function test_member_without_a_partner_business_cannot_quote(): void
    {
        $member = User::factory()->create();
        $card = $this->issueCard($member);

        Sanctum::actingAs($member);

        $this->postJson('/api/mingalarpar/partner/quote', [
            'token' => $this->token($card),
            'bill_amount' => 20000,
        ])->assertForbidden();
    }
}
