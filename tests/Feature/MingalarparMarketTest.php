<?php

namespace Tests\Feature;

use App\Modules\Memberships\Models\MembershipPlan;
use App\Modules\Memberships\Models\MembershipSubscription;
use App\Modules\Mingalarpar\Models\MarketCategory;
use App\Modules\Mingalarpar\Models\MarketCoupon;
use App\Modules\Mingalarpar\Models\MarketFavorite;
use App\Modules\Mingalarpar\Models\MarketLocation;
use App\Modules\Mingalarpar\Models\MarketMerchant;
use App\Modules\Mingalarpar\Models\MarketOffer;
use App\Modules\Mingalarpar\Models\MarketOfferView;
use App\Modules\Mingalarpar\Models\MarketRedemption;
use App\Modules\Mingalarpar\Models\MarketSavings;
use App\Modules\Mingalarpar\Models\MingalarparCard;
use App\Modules\Mingalarpar\Models\MingalarparOffer;
use App\Modules\Mingalarpar\Models\MingalarparTier;
use App\Modules\MiniApps\Models\Business;
use App\Modules\MiniApps\Models\Promotion;
use App\Modules\Users\Models\User;
use Database\Seeders\MingalarparSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MingalarparMarketTest extends TestCase
{
    use RefreshDatabase;

    private MarketCategory $category;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake((string) config('mingalarpar.market.image_disk', 'local'));

        $this->seed(MingalarparSeeder::class);

        $this->category = MarketCategory::query()->create([
            'slug' => 'food-dining',
            'name' => 'Food & Dining',
            'position' => 0,
            'is_active' => true,
        ]);
    }

    private function merchant(
        string $name = 'Golden Spoon',
        string $status = MarketMerchant::STATUS_APPROVED,
        ?User $owner = null,
    ): MarketMerchant {
        $owner ??= User::factory()->create();

        return MarketMerchant::query()->create([
            'owner_user_id' => $owner->id,
            'name' => $name,
            'slug' => Str::slug($name).'-'.Str::lower(Str::random(5)),
            'status' => $status,
            'verification_status' => MarketMerchant::VERIFICATION_VERIFIED,
            'approved_at' => now(),
        ]);
    }

    private function business(string $name): Business
    {
        return Business::query()->create([
            'name' => $name,
            'slug' => Str::slug($name).'-'.Str::lower(Str::random(4)),
            'category' => Business::CATEGORY_RESTAURANT,
            'is_active' => true,
        ]);
    }

    private function promotion(Business $business, string $title): Promotion
    {
        return Promotion::query()->create([
            'business_id' => $business->id,
            'title' => $title,
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addWeek(),
            'is_active' => true,
        ]);
    }

    private function location(MarketMerchant $merchant): MarketLocation
    {
        return MarketLocation::query()->create([
            'merchant_id' => $merchant->id,
            'name' => $merchant->name.' — Main',
            'address' => 'No. 21, Pansodan Street',
            'city' => 'Yangon',
            'latitude' => 16.7760,
            'longitude' => 96.1580,
            'is_primary' => true,
            'status' => MarketLocation::STATUS_ACTIVE,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function offer(MarketMerchant $merchant, array $overrides = []): MarketOffer
    {
        return MarketOffer::query()->create(array_merge([
            'merchant_id' => $merchant->id,
            'category_id' => $this->category->id,
            'title' => '20% off dinner',
            'slug' => 'dinner-'.Str::lower(Str::random(6)),
            'description' => 'Twenty percent off your dinner bill.',
            'discount_type' => MarketOffer::DISCOUNT_PERCENT,
            'discount_value' => 20,
            'original_price' => 20000,
            'discounted_price' => 16000,
            'max_discount' => 5000,
            'min_spend' => 5000,
            'redemption_method' => MarketOffer::METHOD_QR,
            'max_redemptions' => null,
            'per_member_limit' => 1,
            'requires_membership' => true,
            'min_tier_rank' => 2,
            'status' => MarketOffer::STATUS_PUBLISHED,
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addMonth(),
            'published_at' => now(),
        ], $overrides));
    }

    private function member(string $tierKey = 'gold', ?Carbon $expiresAt = null): User
    {
        $user = User::factory()->create();
        $tier = MingalarparTier::query()->where('key', $tierKey)->firstOrFail();
        $cardOffer = MingalarparOffer::query()->where('tier_id', $tier->id)->firstOrFail();

        MingalarparCard::query()->create([
            'user_id' => $user->id,
            'offer_id' => $cardOffer->id,
            'tier_id' => $tier->id,
            'card_number' => 'MP'.Str::upper(Str::random(12)),
            'status' => MingalarparCard::STATUS_ACTIVE,
            'price_paid' => (int) $cardOffer->price,
            'currency' => 'ATT',
            'starts_at' => now()->subDay(),
            'expires_at' => $expiresAt ?? now()->addYear(),
        ]);

        return $user;
    }

    /**
     * @return array{0: MarketRedemption, 1: string}
     */
    private function redeem(User $member, MarketOffer $offer): array
    {
        Sanctum::actingAs($member);

        $response = $this->postJson("/api/mingalarpar/market/offers/{$offer->id}/redeem")
            ->assertCreated();

        $redemption = MarketRedemption::query()
            ->where('reference', $response->json('data.redemption.reference'))
            ->firstOrFail();

        return [$redemption, (string) $response->json('data.coupon_code')];
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function submitBill(MarketRedemption $redemption, int $billAmount, array $extra = [])
    {
        return $this->post("/api/mingalarpar/market/merchant/redemptions/{$redemption->reference}/complete", [
            'bill_amount' => $billAmount,
            'bill_proof' => UploadedFile::fake()->image('bill.jpg', 800, 1200),
            ...$extra,
        ]);
    }

    private function approveBill(MarketRedemption $redemption, ?User $admin = null): User
    {
        $admin ??= User::factory()->admin()->create();
        Sanctum::actingAs($admin);

        $this->postJson("/api/mingalarpar/admin/market/redemptions/{$redemption->id}/bill/approve")
            ->assertOk();

        return $admin;
    }

    private function rejectBill(MarketRedemption $redemption, string $note = 'Bill photo is unreadable', ?User $admin = null): User
    {
        $admin ??= User::factory()->admin()->create();
        Sanctum::actingAs($admin);

        $this->postJson("/api/mingalarpar/admin/market/redemptions/{$redemption->id}/bill/reject", ['note' => $note])
            ->assertOk();

        return $admin;
    }

    public function test_catalog_lists_only_available_offers_and_supports_filters(): void
    {
        $merchant = $this->merchant();
        $available = $this->offer($merchant);
        $this->offer($merchant, ['title' => 'Draft offer', 'status' => MarketOffer::STATUS_DRAFT]);

        $suspended = $this->merchant('Suspended Cafe', MarketMerchant::STATUS_SUSPENDED);
        $this->offer($suspended, ['title' => 'Suspended offer']);

        $response = $this->getJson('/api/mingalarpar/market/offers')->assertOk();

        $this->assertSame([$available->id], collect($response->json('data'))->pluck('id')->all());

        $filtered = $this->getJson('/api/mingalarpar/market/offers?category=food-dining&discount_type=percent')
            ->assertOk();

        $this->assertCount(1, $filtered->json('data'));

        $this->getJson('/api/mingalarpar/market/offers?q=no-such-offer')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->getJson("/api/mingalarpar/market/offers/{$available->slug}")
            ->assertOk()
            ->assertJsonPath('data.title', '20% off dinner');
    }

    public function test_catalog_home_and_merchant_pages_are_public(): void
    {
        $merchant = $this->merchant();
        $offer = $this->offer($merchant, ['is_featured' => true]);
        $this->location($merchant);

        $this->getJson('/api/mingalarpar/market/home')
            ->assertOk()
            ->assertJsonPath('data.featured_offers.0.id', $offer->id);

        $this->getJson("/api/mingalarpar/market/merchants/{$merchant->slug}")
            ->assertOk()
            ->assertJsonPath('data.name', $merchant->name);

        $this->getJson("/api/mingalarpar/market/merchants/{$merchant->slug}/locations")
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }

    public function test_merchants_can_be_filtered_by_city_and_distance(): void
    {
        $yangon = $this->merchant('Yangon Grocer');
        $this->location($yangon);

        $mandalay = $this->merchant('Mandalay Grocer');
        MarketLocation::query()->create([
            'merchant_id' => $mandalay->id,
            'name' => 'Mandalay Grocer — Main',
            'address' => 'No. 26, 78th Street',
            'city' => 'Mandalay',
            'latitude' => 21.9750,
            'longitude' => 96.0836,
            'is_primary' => true,
            'status' => MarketLocation::STATUS_ACTIVE,
        ]);

        $this->getJson('/api/mingalarpar/market/merchants?city=Mandalay')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $mandalay->id);

        $nearby = $this->getJson('/api/mingalarpar/market/merchants?latitude=16.7746&longitude=96.1594&radius_km=2')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $yangon->id);

        $this->assertLessThan(2, (float) $nearby->json('data.0.distance_km'));

        Sanctum::actingAs(User::factory()->create(['location_city' => 'Mandalay']));

        $this->getJson('/api/mingalarpar/market/merchants')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $mandalay->id);
    }

    public function test_active_atutu_membership_counts_as_membership_for_member_only_offers(): void
    {
        $offer = $this->offer($this->merchant(), ['min_tier_rank' => 0]);
        $user = User::factory()->create();

        $plan = MembershipPlan::query()->create([
            'name' => 'Atutu Pro',
            'slug' => 'atutu-pro',
            'price' => 12000,
            'currency' => 'ATT',
            'duration_days' => 30,
            'discount_percent' => 10,
            'is_active' => true,
        ]);

        MembershipSubscription::query()->create([
            'user_id' => $user->id,
            'membership_plan_id' => $plan->id,
            'status' => MembershipSubscription::STATUS_ACTIVE,
            'price_paid' => 12000,
            'currency' => 'ATT',
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addDays(30),
        ]);

        Sanctum::actingAs($user);

        $this->getJson("/api/mingalarpar/market/offers/{$offer->id}/eligibility")
            ->assertOk()
            ->assertJsonPath('data.eligible', true)
            ->assertJsonPath('data.membership.via', 'plan')
            ->assertJsonPath('data.membership.plan_name', 'Atutu Pro');

        config(['mingalarpar.market.accept_atutu_membership' => false]);

        $this->getJson("/api/mingalarpar/market/offers/{$offer->id}/eligibility")
            ->assertOk()
            ->assertJsonPath('data.eligible', false)
            ->assertJsonFragment(['membership_required']);
    }

    public function test_eligibility_reports_membership_tier_and_availability_problems(): void
    {
        $offer = $this->offer($this->merchant());

        $guest = User::factory()->create();
        Sanctum::actingAs($guest);

        $this->getJson("/api/mingalarpar/market/offers/{$offer->id}/eligibility")
            ->assertOk()
            ->assertJsonPath('data.eligible', false)
            ->assertJsonFragment(['membership_required']);

        $member = $this->member('gold');
        Sanctum::actingAs($member);

        $this->getJson("/api/mingalarpar/market/offers/{$offer->id}/eligibility")
            ->assertOk()
            ->assertJsonPath('data.eligible', true)
            ->assertJsonPath('data.remaining_for_member', 1)
            ->assertJsonPath('data.membership.tier_key', 'gold');

        $expiredOffer = $this->offer($this->merchant('Closed Kitchen'), [
            'ends_at' => now()->subDay(),
        ]);

        $this->getJson("/api/mingalarpar/market/offers/{$expiredOffer->id}/eligibility")
            ->assertOk()
            ->assertJsonPath('data.eligible', false)
            ->assertJsonFragment(['offer_not_available']);

        $suspendedOffer = $this->offer($this->merchant('Suspended Cafe', MarketMerchant::STATUS_SUSPENDED), []);

        $this->getJson("/api/mingalarpar/market/offers/{$suspendedOffer->id}/eligibility")
            ->assertOk()
            ->assertJsonPath('data.eligible', false)
            ->assertJsonFragment(['merchant_not_approved']);
    }

    public function test_expired_membership_cannot_redeem(): void
    {
        $offer = $this->offer($this->merchant());
        $member = $this->member('gold', now()->subDay());
        Sanctum::actingAs($member);

        $this->postJson("/api/mingalarpar/market/offers/{$offer->id}/redeem")
            ->assertStatus(422)
            ->assertJsonValidationErrors('offer');

        $this->assertSame(0, MarketRedemption::query()->count());
    }

    public function test_member_redeems_once_and_receives_a_secure_single_use_coupon(): void
    {
        $merchant = $this->merchant();
        $location = $this->location($merchant);
        $offer = $this->offer($merchant);
        $member = $this->member('gold');
        Sanctum::actingAs($member);

        $response = $this->postJson("/api/mingalarpar/market/offers/{$offer->id}/redeem", [
            'location_id' => $location->id,
        ])->assertCreated();

        $code = (string) $response->json('data.coupon_code');
        $token = (string) $response->json('data.token');

        $this->assertMatchesRegularExpression('/^MP-[A-Z0-9]{4}-[A-Z0-9]{4}$/', $code);
        $this->assertSame(48, strlen($token));
        $this->assertSame(26, strlen((string) $response->json('data.redemption.reference')));

        $redemption = MarketRedemption::query()->firstOrFail();
        $this->assertSame($member->id, $redemption->user_id);
        $this->assertSame($location->id, $redemption->location_id);
        $this->assertSame('gold', $redemption->tier_key);
        $this->assertSame(hash('sha256', $token), $redemption->token_hash);

        $this->assertDatabaseHas('mingalarpar_market_coupons', [
            'redemption_id' => $redemption->id,
            'code' => $code,
            'status' => MarketCoupon::STATUS_ACTIVE,
        ]);
        $this->assertDatabaseHas('mingalarpar_market_redemption_events', [
            'redemption_id' => $redemption->id,
            'event' => 'created',
        ]);

        $this->postJson("/api/mingalarpar/market/offers/{$offer->id}/redeem")
            ->assertStatus(422)
            ->assertJsonValidationErrors('offer');

        $this->assertSame(1, MarketRedemption::query()->count());
    }

    public function test_window_limited_offer_rejects_a_fourth_redemption(): void
    {
        $offer = $this->offer($this->merchant(), ['per_member_limit' => 3]);
        $member = $this->member('black');

        foreach (range(1, 3) as $expected) {
            [$redemption] = $this->redeem($member, $offer);
            $this->assertSame($expected, $redemption->sequence);
        }

        Sanctum::actingAs($member);
        $this->postJson("/api/mingalarpar/market/offers/{$offer->id}/redeem")
            ->assertStatus(422)
            ->assertJsonValidationErrors('offer');

        $this->assertSame(3, MarketRedemption::query()->count());
    }

    public function test_merchant_bill_submission_waits_for_admin_approval_before_savings(): void
    {
        $owner = User::factory()->create();
        $merchant = $this->merchant('Golden Spoon', MarketMerchant::STATUS_APPROVED, $owner);
        $offer = $this->offer($merchant);
        $member = $this->member('gold');

        [$redemption, $code] = $this->redeem($member, $offer);

        Sanctum::actingAs($owner);

        $this->postJson('/api/mingalarpar/market/merchant/redemptions/validate', ['code' => $code])
            ->assertOk()
            ->assertJsonPath('data.reference', $redemption->reference)
            ->assertJsonPath('data.offer.id', $offer->id);

        $this->submitBill($redemption, 20000)
            ->assertOk()
            ->assertJsonPath('data.savings', 0)
            ->assertJsonPath('data.pending_savings', 4000)
            ->assertJsonPath('data.redemption.status', MarketRedemption::STATUS_PENDING)
            ->assertJsonPath('data.redemption.discount_amount', 4000)
            ->assertJsonPath('data.redemption.final_amount', 16000)
            ->assertJsonPath('data.redemption.bill_amount', 20000);

        $this->assertDatabaseHas('mingalarpar_market_coupons', [
            'redemption_id' => $redemption->id,
            'status' => MarketCoupon::STATUS_USED,
        ]);
        $this->assertDatabaseMissing('mingalarpar_market_savings_transactions', [
            'redemption_id' => $redemption->id,
        ]);
        $this->assertSame(0, (int) $offer->refresh()->redemption_count);
        $this->assertSame(0, (int) MarketSavings::query()->where('user_id', $member->id)->value('lifetime_saved'));

        $this->submitBill($redemption, 20000)->assertStatus(422);

        $this->approveBill($redemption);

        $redemption->refresh();
        $this->assertSame(MarketRedemption::STATUS_COMPLETED, $redemption->status);
        $this->assertNotNull($redemption->bill_reviewed_at);
        $this->assertSame(1, (int) $offer->refresh()->redemption_count);
        $this->assertSame(4000, (int) MarketSavings::query()->where('user_id', $member->id)->value('lifetime_saved'));
        $this->assertDatabaseHas('mingalarpar_market_savings_transactions', [
            'user_id' => $member->id,
            'redemption_id' => $redemption->id,
            'amount' => 4000,
        ]);

        Sanctum::actingAs($member);
        $this->getJson('/api/mingalarpar/market/savings')
            ->assertOk()
            ->assertJsonPath('data.lifetime_saved', 4000)
            ->assertJsonPath('data.month_saved', 4000)
            ->assertJsonPath('data.completed_redemptions', 1);
    }

    public function test_bill_proof_is_required_and_admin_can_reject_it(): void
    {
        $owner = User::factory()->create();
        $merchant = $this->merchant('Golden Spoon', MarketMerchant::STATUS_APPROVED, $owner);
        $offer = $this->offer($merchant);
        $member = $this->member('gold');

        [$redemption, $code] = $this->redeem($member, $offer);
        Sanctum::actingAs($owner);
        $this->postJson('/api/mingalarpar/market/merchant/redemptions/validate', ['code' => $code])->assertOk();

        $this->post("/api/mingalarpar/market/merchant/redemptions/{$redemption->reference}/complete", [
            'bill_amount' => 20000,
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('bill_proof');

        $this->assertSame(MarketRedemption::STATUS_ACTIVE, $redemption->refresh()->status);

        $this->submitBill($redemption, 20000)->assertOk();

        Sanctum::actingAs(User::factory()->admin()->create());
        $this->postJson("/api/mingalarpar/admin/market/redemptions/{$redemption->id}/bill/reject", [])
            ->assertStatus(422)
            ->assertJsonValidationErrors('note');

        $this->rejectBill($redemption, 'The photo does not show the total.');

        $redemption->refresh()->load('coupon');
        $this->assertSame(MarketRedemption::STATUS_ACTIVE, $redemption->status);
        $this->assertSame('The photo does not show the total.', $redemption->bill_review_note);
        $this->assertNull($redemption->bill_amount);
        $this->assertSame(MarketCoupon::STATUS_ACTIVE, $redemption->coupon?->status);
        $this->assertNull($redemption->coupon?->used_at);
        $this->assertSame(0, MarketSavings::query()->count());
        $this->assertDatabaseHas('mingalarpar_market_redemption_events', [
            'redemption_id' => $redemption->id,
            'event' => 'bill_rejected',
        ]);

        Sanctum::actingAs($owner);
        $this->submitBill($redemption, 20000)->assertOk();
        $this->assertSame(MarketRedemption::STATUS_PENDING, $redemption->refresh()->status);
    }

    public function test_only_admins_can_review_a_bill(): void
    {
        $owner = User::factory()->create();
        $merchant = $this->merchant('Golden Spoon', MarketMerchant::STATUS_APPROVED, $owner);
        $offer = $this->offer($merchant);
        $member = $this->member('gold');

        [$redemption, $code] = $this->redeem($member, $offer);
        Sanctum::actingAs($owner);
        $this->postJson('/api/mingalarpar/market/merchant/redemptions/validate', ['code' => $code])->assertOk();
        $this->submitBill($redemption, 20000)->assertOk();

        $this->postJson("/api/mingalarpar/admin/market/redemptions/{$redemption->id}/bill/approve")
            ->assertForbidden();

        $this->postJson("/api/mingalarpar/admin/market/redemptions/{$redemption->id}/bill/reject", ['note' => 'No'])
            ->assertForbidden();

        $this->assertSame(MarketRedemption::STATUS_PENDING, $redemption->refresh()->status);
    }

    public function test_discount_is_capped_and_respects_minimum_spend(): void
    {
        $owner = User::factory()->create();
        $merchant = $this->merchant('Golden Spoon', MarketMerchant::STATUS_APPROVED, $owner);
        $offer = $this->offer($merchant, ['max_discount' => 3000, 'min_spend' => 10000]);
        $member = $this->member('gold');

        [$redemption, $code] = $this->redeem($member, $offer);
        Sanctum::actingAs($owner);

        $this->postJson('/api/mingalarpar/market/merchant/redemptions/validate', ['code' => $code])->assertOk();

        $this->submitBill($redemption, 9000)
            ->assertStatus(422)
            ->assertJsonValidationErrors('bill_amount');

        $this->submitBill($redemption, 50000)
            ->assertOk()
            ->assertJsonPath('data.pending_savings', 3000)
            ->assertJsonPath('data.redemption.final_amount', 47000);

        $this->approveBill($redemption);
        $this->assertSame(3000, (int) MarketSavings::query()->where('user_id', $member->id)->value('lifetime_saved'));
    }

    public function test_another_merchant_cannot_use_the_coupon(): void
    {
        $offer = $this->offer($this->merchant());
        $member = $this->member('gold');

        [, $code] = $this->redeem($member, $offer);

        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/mingalarpar/market/merchant/redemptions/validate', ['code' => $code])
            ->assertForbidden();
    }

    public function test_expired_coupon_cannot_be_validated(): void
    {
        $owner = User::factory()->create();
        $merchant = $this->merchant('Golden Spoon', MarketMerchant::STATUS_APPROVED, $owner);
        $offer = $this->offer($merchant);
        $member = $this->member('gold');

        [$redemption, $code] = $this->redeem($member, $offer);

        $redemption->forceFill(['expires_at' => now()->subMinute()])->save();
        $redemption->coupon?->forceFill(['expires_at' => now()->subMinute()])->save();

        Sanctum::actingAs($owner);

        $this->postJson('/api/mingalarpar/market/merchant/redemptions/validate', ['code' => $code])
            ->assertStatus(422)
            ->assertJsonValidationErrors('code');

        $this->assertSame(MarketRedemption::STATUS_EXPIRED, $redemption->refresh()->status);
    }

    public function test_member_can_favorite_and_unfavorite_an_offer(): void
    {
        $offer = $this->offer($this->merchant());
        $member = $this->member('gold');
        Sanctum::actingAs($member);

        $this->postJson('/api/mingalarpar/market/favorites', ['offer_id' => $offer->id])
            ->assertCreated()
            ->assertJsonPath('data.saved', true);

        $this->getJson('/api/mingalarpar/market/favorites')
            ->assertOk()
            ->assertJsonPath('data.0.id', $offer->id)
            ->assertJsonPath('data.0.is_favorite', true);

        $this->assertSame(1, MarketFavorite::query()->where('user_id', $member->id)->count());

        $this->deleteJson("/api/mingalarpar/market/favorites/{$offer->id}")->assertOk();

        $this->assertSame(0, MarketFavorite::query()->where('user_id', $member->id)->count());
    }

    public function test_merchant_portal_offer_submission_and_admin_approval_flow(): void
    {
        $owner = User::factory()->create();
        $merchant = $this->merchant('Golden Spoon', MarketMerchant::STATUS_APPROVED, $owner);
        Sanctum::actingAs($owner);

        $created = $this->postJson('/api/mingalarpar/market/merchant/offers', [
            'title' => 'Lunch set discount',
            'category_id' => $this->category->id,
            'discount_type' => MarketOffer::DISCOUNT_FIXED,
            'discount_value' => 2500,
            'min_spend' => 10000,
            'per_member_limit' => 2,
            'starts_at' => now()->subHour()->toIso8601String(),
            'ends_at' => now()->addWeeks(2)->toIso8601String(),
        ])
            ->assertCreated()
            ->assertJsonPath('data.status', MarketOffer::STATUS_DRAFT);

        $offerId = (int) $created->json('data.id');

        $this->postJson("/api/mingalarpar/market/merchant/offers/{$offerId}/submit")
            ->assertOk()
            ->assertJsonPath('data.status', MarketOffer::STATUS_PENDING);

        $admin = User::factory()->create(['is_admin' => true]);
        Sanctum::actingAs($admin);

        $this->postJson("/api/mingalarpar/admin/market/offers/{$offerId}/review", [
            'action' => 'approve',
        ])
            ->assertOk()
            ->assertJsonPath('data.status', MarketOffer::STATUS_PUBLISHED);

        $this->postJson("/api/mingalarpar/admin/market/offers/{$offerId}/feature", [
            'featured' => true,
        ])
            ->assertOk()
            ->assertJsonPath('data.is_featured', true);

        $this->getJson('/api/mingalarpar/admin/market/stats')
            ->assertOk()
            ->assertJsonPath('data.offers.published', 1);
    }

    public function test_non_admin_cannot_open_the_market_admin_api(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/mingalarpar/admin/market/stats')->assertForbidden();
    }

    public function test_admin_approves_a_pending_merchant(): void
    {
        $merchant = $this->merchant('New Cafe', MarketMerchant::STATUS_PENDING);
        Sanctum::actingAs(User::factory()->create(['is_admin' => true]));

        $this->postJson("/api/mingalarpar/admin/market/merchants/{$merchant->id}/approve")
            ->assertOk()
            ->assertJsonPath('data.status', MarketMerchant::STATUS_APPROVED);
    }

    public function test_offer_views_drive_recently_viewed_and_recommendations(): void
    {
        $merchant = $this->merchant();
        $viewed = $this->offer($merchant, ['title' => 'Viewed offer']);
        $recommended = $this->offer($merchant, ['title' => 'Recommended offer']);
        $member = $this->member('gold');
        Sanctum::actingAs($member);

        $this->getJson("/api/mingalarpar/market/offers/{$viewed->slug}")->assertOk();
        $this->getJson("/api/mingalarpar/market/offers/{$viewed->slug}")->assertOk();

        $this->assertSame(1, MarketOfferView::query()
            ->where('user_id', $member->id)
            ->where('offer_id', $viewed->id)
            ->count());

        $this->getJson('/api/mingalarpar/market/recently-viewed')
            ->assertOk()
            ->assertJsonPath('data.0.id', $viewed->id);

        $home = $this->getJson('/api/mingalarpar/market/home')->assertOk();

        $home->assertJsonPath('data.recently_viewed_offers.0.id', $viewed->id);

        $recommendedIds = collect($home->json('data.recommended_offers'))->pluck('id')->all();
        $this->assertContains($recommended->id, $recommendedIds);
        $this->assertNotContains($viewed->id, $recommendedIds);
    }

    public function test_wallet_groups_coupons_by_state_and_reports_counts(): void
    {
        $owner = User::factory()->create();
        $merchant = $this->merchant('Golden Spoon', MarketMerchant::STATUS_APPROVED, $owner);
        $member = $this->member('gold');

        $activeOffer = $this->offer($merchant, ['title' => 'Active offer']);
        $usedOffer = $this->offer($merchant, ['title' => 'Used offer']);
        $pendingOffer = $this->offer($merchant, ['title' => 'Pending offer']);
        $cancelledOffer = $this->offer($merchant, ['title' => 'Cancelled offer']);
        $expiredOffer = $this->offer($merchant, ['title' => 'Expired offer']);

        [$activeRedemption] = $this->redeem($member, $activeOffer);

        [$usedRedemption, $usedCode] = $this->redeem($member, $usedOffer);
        Sanctum::actingAs($owner);
        $this->postJson('/api/mingalarpar/market/merchant/redemptions/validate', ['code' => $usedCode])->assertOk();
        $this->submitBill($usedRedemption, 20000)->assertOk();
        $this->approveBill($usedRedemption);

        [$pendingRedemption, $pendingCode] = $this->redeem($member, $pendingOffer);
        Sanctum::actingAs($owner);
        $this->postJson('/api/mingalarpar/market/merchant/redemptions/validate', ['code' => $pendingCode])->assertOk();
        $this->submitBill($pendingRedemption, 20000)->assertOk();

        [$cancelledRedemption] = $this->redeem($member, $cancelledOffer);
        Sanctum::actingAs($member);
        $this->postJson("/api/mingalarpar/market/redemptions/{$cancelledRedemption->reference}/cancel")->assertOk();

        [$expiredRedemption] = $this->redeem($member, $expiredOffer);
        $expiredRedemption->forceFill(['expires_at' => now()->subMinute()])->save();

        $wallet = $this->getJson('/api/mingalarpar/market/wallet')->assertOk();

        $wallet->assertJsonPath('data.counts.active', 1)
            ->assertJsonPath('data.counts.pending', 1)
            ->assertJsonPath('data.counts.redeemed', 1)
            ->assertJsonPath('data.counts.cancelled', 1)
            ->assertJsonPath('data.counts.expired', 1)
            ->assertJsonPath('data.active.0.reference', $activeRedemption->reference)
            ->assertJsonPath('data.pending.0.reference', $pendingRedemption->reference)
            ->assertJsonPath('data.redeemed.0.reference', $usedRedemption->reference)
            ->assertJsonPath('data.redeemed.0.coupon.code', $usedCode)
            ->assertJsonPath('data.cancelled.0.reference', $cancelledRedemption->reference)
            ->assertJsonPath('data.expired.0.reference', $expiredRedemption->reference)
            ->assertJsonPath('data.savings.lifetime_saved', 4000)
            ->assertJsonPath('data.membership.tier_key', 'gold');
    }

    public function test_savings_reports_monthly_category_and_recent_breakdowns(): void
    {
        $owner = User::factory()->create();
        $merchant = $this->merchant('Golden Spoon', MarketMerchant::STATUS_APPROVED, $owner);
        $member = $this->member('gold');

        $foodOffer = $this->offer($merchant, ['title' => 'Dinner discount']);

        $travelCategory = MarketCategory::query()->create([
            'slug' => 'travel',
            'name' => 'Travel',
            'position' => 1,
            'is_active' => true,
        ]);

        $travelOffer = $this->offer($merchant, [
            'title' => 'Hotel discount',
            'category_id' => $travelCategory->id,
            'discount_type' => MarketOffer::DISCOUNT_FIXED,
            'discount_value' => 1500,
            'max_discount' => null,
        ]);

        foreach ([[$foodOffer, 20000, 4000], [$travelOffer, 10000, 1500]] as [$offer, $bill, $expected]) {
            [$redemption, $code] = $this->redeem($member, $offer);
            Sanctum::actingAs($owner);
            $this->postJson('/api/mingalarpar/market/merchant/redemptions/validate', ['code' => $code])->assertOk();
            $this->submitBill($redemption, $bill)
                ->assertOk()
                ->assertJsonPath('data.pending_savings', $expected);
            $this->approveBill($redemption);
        }

        Sanctum::actingAs($member);

        $savings = $this->getJson('/api/mingalarpar/market/savings')->assertOk();

        $savings->assertJsonPath('data.lifetime_saved', 5500)
            ->assertJsonPath('data.month_saved', 5500)
            ->assertJsonPath('data.completed_redemptions', 2)
            ->assertJsonPath('data.monthly.5.month', now()->format('Y-m'))
            ->assertJsonPath('data.monthly.5.saved', 5500)
            ->assertJsonPath('data.by_category.0.name', 'Food & Dining')
            ->assertJsonPath('data.by_category.0.saved', 4000)
            ->assertJsonCount(2, 'data.by_category')
            ->assertJsonCount(2, 'data.recent');
    }

    public function test_maintenance_command_publishes_scheduled_offers_and_expires_finished_ones(): void
    {
        $merchant = $this->merchant();

        $scheduled = $this->offer($merchant, [
            'status' => MarketOffer::STATUS_SCHEDULED,
            'starts_at' => now()->subMinute(),
        ]);

        $finished = $this->offer($merchant, [
            'status' => MarketOffer::STATUS_PUBLISHED,
            'ends_at' => now()->subMinute(),
        ]);

        $member = $this->member('gold');
        [$redemption] = $this->redeem($member, $this->offer($merchant));
        $redemption->forceFill(['expires_at' => now()->subMinute()])->save();

        $this->artisan('mingalarpar:market:maintain')->assertSuccessful();

        $this->assertSame(MarketOffer::STATUS_PUBLISHED, $scheduled->refresh()->status);
        $this->assertSame(MarketOffer::STATUS_EXPIRED, $finished->refresh()->status);
        $this->assertSame(MarketRedemption::STATUS_EXPIRED, $redemption->refresh()->status);
    }

    public function test_promotions_endpoint_scopes_to_approved_merchant_businesses(): void
    {
        $business = $this->business('Golden Spoon Bistro');
        $merchant = $this->merchant();
        $merchant->forceFill(['business_id' => $business->id])->save();

        $visible = $this->promotion($business, 'Weekend brunch');

        $this->promotion($this->business('Unrelated Bakery'), 'Bakery deal');

        $pendingMerchant = $this->merchant('Pending Spot', MarketMerchant::STATUS_PENDING);
        $pendingBusiness = $this->business('Pending Spot Café');
        $pendingMerchant->forceFill(['business_id' => $pendingBusiness->id])->save();
        $this->promotion($pendingBusiness, 'Opening week');

        $response = $this->getJson('/api/mingalarpar/market/promotions?limit=5')->assertOk();

        $response->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $visible->id)
            ->assertJsonPath('data.0.business.name', 'Golden Spoon Bistro');
    }
}
