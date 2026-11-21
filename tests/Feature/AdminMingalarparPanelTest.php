<?php

namespace Tests\Feature;

use App\Modules\Memberships\Models\MembershipPlan;
use App\Modules\Memberships\Models\MembershipSubscription;
use App\Modules\Mingalarpar\Models\MarketCategory;
use App\Modules\Mingalarpar\Models\MarketMerchant;
use App\Modules\Mingalarpar\Models\MarketOffer;
use App\Modules\Mingalarpar\Models\MarketRedemption;
use App\Modules\Mingalarpar\Models\MingalarparCard;
use App\Modules\Mingalarpar\Models\MingalarparOffer;
use App\Modules\Mingalarpar\Models\MingalarparPartner;
use App\Modules\Mingalarpar\Models\MingalarparTier;
use App\Modules\MiniApps\Models\Business;
use App\Modules\MiniApps\Models\Promotion;
use App\Modules\Settings\Services\SettingsConfigurator;
use App\Modules\Settings\Services\SettingsRepository;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminMingalarparPanelTest extends TestCase
{
    use RefreshDatabase;

    private function merchant(string $name = 'Golden Spoon'): MarketMerchant
    {
        return MarketMerchant::query()->create([
            'owner_user_id' => User::factory()->create()->id,
            'name' => $name,
            'slug' => Str::slug($name),
            'status' => MarketMerchant::STATUS_APPROVED,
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

    private function offer(MarketMerchant $merchant): MarketOffer
    {
        return MarketOffer::query()->create([
            'merchant_id' => $merchant->id,
            'title' => '20% off dinner',
            'slug' => 'dinner-'.Str::lower(Str::random(6)),
            'discount_type' => MarketOffer::DISCOUNT_PERCENT,
            'discount_value' => 20,
            'min_spend' => 5000,
            'redemption_method' => MarketOffer::METHOD_QR,
            'per_member_limit' => 1,
            'requires_membership' => true,
            'status' => MarketOffer::STATUS_PUBLISHED,
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addMonth(),
            'published_at' => now(),
        ]);
    }

    private function memberCard(): MingalarparCard
    {
        $tier = MingalarparTier::query()->create([
            'key' => 'gold',
            'name' => 'Gold',
            'rank' => 2,
            'discount_percent' => 10,
            'yearly_price' => 50000,
        ]);

        $plan = MingalarparOffer::query()->create([
            'tier_id' => $tier->id,
            'name' => 'Gold annual',
            'slug' => 'gold-annual-'.Str::lower(Str::random(5)),
            'price' => 50000,
            'duration_days' => 365,
            'is_active' => true,
        ]);

        return MingalarparCard::query()->create([
            'user_id' => User::factory()->create(['name' => 'Daw Hla'])->id,
            'offer_id' => $plan->id,
            'tier_id' => $tier->id,
            'card_number' => 'MP'.Str::upper(Str::random(12)),
            'status' => MingalarparCard::STATUS_ACTIVE,
            'price_paid' => 50000,
            'currency' => 'ATT',
            'starts_at' => now()->subDay(),
            'expires_at' => now()->addYear(),
        ]);
    }

    private function redemption(MarketMerchant $merchant, MarketOffer $offer): MarketRedemption
    {
        return MarketRedemption::query()->create([
            'reference' => (string) Str::ulid(),
            'user_id' => User::factory()->create(['name' => 'U Aung'])->id,
            'merchant_id' => $merchant->id,
            'offer_id' => $offer->id,
            'tier_key' => 'gold',
            'tier_name' => 'Gold',
            'sequence' => 1,
            'status' => MarketRedemption::STATUS_COMPLETED,
            'bill_amount' => 20000,
            'discount_amount' => 4000,
            'final_amount' => 16000,
            'currency' => 'ATT',
            'token_hash' => hash('sha256', Str::random(16)),
            'expires_at' => now()->addMinutes(15),
            'validated_at' => now(),
            'completed_at' => now(),
        ]);
    }

    public function test_mingalarpar_console_renders_all_tabs_with_filters(): void
    {
        $admin = User::factory()->admin()->create();
        $merchant = $this->merchant();
        $offer = $this->offer($merchant);
        $this->memberCard();
        $this->redemption($merchant, $offer);

        MarketCategory::query()->create([
            'slug' => 'food-dining',
            'name' => 'Food & Dining',
            'is_active' => true,
        ]);

        $this->actingAs($admin);

        $this->get(route('admin.mingalarpar.index'))->assertOk()->assertSee('Mingalarpar');
        $this->get(route('admin.mingalarpar.cards'))->assertOk()->assertSee('MP');
        $this->get(route('admin.mingalarpar.cards', ['q' => 'Daw', 'status' => 'active', 'sort' => 'expires']))->assertOk();
        $this->get(route('admin.mingalarpar.merchants'))->assertOk()->assertSee('Golden Spoon');
        $this->get(route('admin.mingalarpar.merchants', ['q' => 'Golden', 'status' => 'approved', 'sort' => 'name']))->assertOk();
        $this->get(route('admin.mingalarpar.offers'))->assertOk()->assertSee('20% off dinner');
        $this->get(route('admin.mingalarpar.offers', ['q' => 'dinner', 'status' => 'published', 'sort' => 'redemptions']))->assertOk();
        $this->get(route('admin.mingalarpar.redemptions'))->assertOk()->assertSee('Gold');
        $this->get(route('admin.mingalarpar.redemptions', [
            'q' => 'U Aung',
            'status' => 'completed',
            'sort' => 'savings',
            'from' => Carbon::now()->subDays(7)->toDateString(),
            'to' => Carbon::now()->toDateString(),
        ]))->assertOk();
    }

    public function test_mingalarpar_console_links_from_the_admin_sidebar(): void
    {
        $this->actingAs(User::factory()->admin()->create());

        $this->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSee(route('admin.mingalarpar.index'), false)
            ->assertSee('Mingalarpar');
    }

    public function test_mingalarpar_console_requires_an_admin(): void
    {
        $this->actingAs(User::factory()->create());

        $this->get(route('admin.mingalarpar.index'))->assertForbidden();
    }

    private function pendingMerchant(string $name = 'Pending Cafe'): MarketMerchant
    {
        $merchant = $this->merchant($name);

        $merchant->forceFill([
            'status' => MarketMerchant::STATUS_PENDING,
            'verification_status' => MarketMerchant::VERIFICATION_PENDING,
            'approved_at' => null,
        ])->save();

        return $merchant->refresh();
    }

    private function pendingOffer(MarketMerchant $merchant, string $title = 'Pending dinner deal'): MarketOffer
    {
        $offer = $this->offer($merchant);

        $offer->forceFill([
            'title' => $title,
            'status' => MarketOffer::STATUS_PENDING,
            'published_at' => null,
        ])->save();

        return $offer->refresh();
    }

    public function test_merchant_detail_page_renders_profile_offers_and_branches(): void
    {
        $merchant = $this->merchant();
        $offer = $this->offer($merchant);
        $this->redemption($merchant, $offer);

        $merchant->locations()->create([
            'name' => 'Downtown branch',
            'address' => 'No. 12, Merchant Street',
            'status' => 'active',
            'is_primary' => true,
        ]);

        $this->actingAs(User::factory()->admin()->create())
            ->get(route('admin.mingalarpar.merchants.show', $merchant))
            ->assertOk()
            ->assertSee('Golden Spoon')
            ->assertSee('Downtown branch')
            ->assertSee('20% off dinner')
            ->assertSee($offer->slug);
    }

    public function test_merchant_lifecycle_actions_update_status_and_notify_the_owner(): void
    {
        $admin = User::factory()->admin()->create();
        $merchant = $this->pendingMerchant();

        $this->actingAs($admin);

        $this->post(route('admin.mingalarpar.merchants.approve', $merchant))->assertRedirect();
        $this->assertSame(MarketMerchant::STATUS_APPROVED, $merchant->refresh()->status);
        $this->assertNotNull($merchant->approved_at);
        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $merchant->owner_user_id,
            'type' => 'mingalarpar.merchant_approved',
        ]);

        $this->post(route('admin.mingalarpar.merchants.suspend', $merchant), ['note' => 'Late settlements'])
            ->assertRedirect();
        $merchant->refresh();
        $this->assertSame(MarketMerchant::STATUS_SUSPENDED, $merchant->status);
        $this->assertSame('Late settlements', $merchant->review_note);

        $this->post(route('admin.mingalarpar.merchants.reactivate', $merchant))->assertRedirect();
        $this->assertSame(MarketMerchant::STATUS_APPROVED, $merchant->refresh()->status);

        $this->post(route('admin.mingalarpar.merchants.reject', $merchant), ['note' => 'Missing licence'])
            ->assertRedirect();
        $merchant->refresh();
        $this->assertSame(MarketMerchant::STATUS_REJECTED, $merchant->status);
        $this->assertSame('Missing licence', $merchant->review_note);

        $this->post(route('admin.mingalarpar.merchants.reject', $merchant), [])
            ->assertSessionHasErrors('note');

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'mingalarpar.merchant_approved',
            'subject_id' => $merchant->id,
        ]);
    }

    public function test_offer_detail_page_renders_terms_and_moderation_controls(): void
    {
        $merchant = $this->merchant();
        $offer = $this->offer($merchant);
        $offer->forceFill(['terms' => 'Dine in only. One coupon per table.'])->save();

        $this->actingAs(User::factory()->admin()->create())
            ->get(route('admin.mingalarpar.offers.show', $offer))
            ->assertOk()
            ->assertSee('20% off dinner')
            ->assertSee('Dine in only. One coupon per table.')
            ->assertSee('Golden Spoon');
    }

    public function test_offer_review_feature_and_rejection_actions(): void
    {
        $admin = User::factory()->admin()->create();
        $merchant = $this->merchant();
        $offer = $this->pendingOffer($merchant);

        $this->actingAs($admin);

        $this->post(route('admin.mingalarpar.offers.review', $offer), ['action' => 'approve'])
            ->assertRedirect();
        $offer->refresh();
        $this->assertSame(MarketOffer::STATUS_PUBLISHED, $offer->status);
        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $merchant->owner_user_id,
            'type' => 'mingalarpar.offer_published',
        ]);

        $this->post(route('admin.mingalarpar.offers.feature', $offer))->assertRedirect();
        $this->assertTrue($offer->refresh()->is_featured);

        $this->post(route('admin.mingalarpar.offers.review', $offer), ['action' => 'reject', 'note' => 'Prices unclear'])
            ->assertRedirect();
        $offer->refresh();
        $this->assertSame(MarketOffer::STATUS_DRAFT, $offer->status);
        $this->assertSame('Prices unclear', $offer->review_note);

        $this->post(route('admin.mingalarpar.offers.review', $offer), ['action' => 'suspend', 'note' => 'Complaint'])
            ->assertRedirect();
        $this->assertSame(MarketOffer::STATUS_SUSPENDED, $offer->refresh()->status);

        $this->post(route('admin.mingalarpar.offers.review', $offer), ['action' => 'reject'])
            ->assertSessionHasErrors('note');
    }

    public function test_categories_can_be_created_updated_and_deleted(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->get(route('admin.mingalarpar.categories'))
            ->assertOk()
            ->assertSee('Create a category');

        $this->post(route('admin.mingalarpar.categories.store'), [
            'name' => 'Food & Dining',
            'description' => 'Restaurants and tea shops',
            'position' => 1,
            'is_active' => '1',
            'is_featured' => '1',
        ])->assertRedirect(route('admin.mingalarpar.categories'));

        $category = MarketCategory::query()->firstWhere('name', 'Food & Dining');
        $this->assertNotNull($category);
        $this->assertSame('food-dining', $category->slug);
        $this->assertTrue($category->is_active);
        $this->assertTrue($category->is_featured);

        $this->patch(route('admin.mingalarpar.categories.update', $category), [
            'name' => 'Dining',
            'position' => 3,
        ])->assertRedirect(route('admin.mingalarpar.categories'));

        $category->refresh();
        $this->assertSame('Dining', $category->name);
        $this->assertSame('dining', $category->slug);
        $this->assertSame(3, $category->position);

        $this->delete(route('admin.mingalarpar.categories.destroy', $category))
            ->assertRedirect(route('admin.mingalarpar.categories'));

        $this->assertDatabaseMissing('mingalarpar_market_categories', ['id' => $category->id]);
    }

    public function test_categories_in_use_cannot_be_deleted(): void
    {
        $admin = User::factory()->admin()->create();
        $category = MarketCategory::query()->create([
            'slug' => 'beauty-spa',
            'name' => 'Beauty & Spa',
            'is_active' => true,
        ]);
        $merchant = $this->merchant();
        $offer = $this->offer($merchant);
        $offer->forceFill(['category_id' => $category->id])->save();

        $this->actingAs($admin)
            ->delete(route('admin.mingalarpar.categories.destroy', $category))
            ->assertSessionHasErrors('category');

        $this->assertDatabaseHas('mingalarpar_market_categories', ['id' => $category->id]);
    }

    public function test_category_filters_toggles_reordering_and_tree_view(): void
    {
        $admin = User::factory()->admin()->create();

        $food = MarketCategory::query()->create([
            'slug' => 'food-dining',
            'name' => 'Food & Dining',
            'position' => 0,
            'is_active' => true,
        ]);
        $cafes = MarketCategory::query()->create([
            'slug' => 'cafes',
            'name' => 'Cafes',
            'parent_id' => $food->id,
            'position' => 0,
            'is_active' => true,
        ]);
        $retail = MarketCategory::query()->create([
            'slug' => 'retail',
            'name' => 'Retail',
            'position' => 1,
            'is_active' => true,
        ]);
        $nightlife = MarketCategory::query()->create([
            'slug' => 'nightlife',
            'name' => 'Nightlife',
            'position' => 2,
            'is_active' => false,
        ]);

        $this->actingAs($admin);

        $this->get(route('admin.mingalarpar.categories', ['q' => 'cafe']))
            ->assertOk()
            ->assertViewHas('visible', fn ($visible) => $visible->pluck('id')->all() === [$cafes->id]);

        $this->get(route('admin.mingalarpar.categories', ['status' => 'hidden']))
            ->assertOk()
            ->assertViewHas('visible', fn ($visible) => $visible->pluck('id')->all() === [$nightlife->id]);

        $this->get(route('admin.mingalarpar.categories'))
            ->assertOk()
            ->assertViewHas('hierarchy', true)
            ->assertViewHas('rows', fn ($rows) => $rows->pluck('category.id')->all() === [
                $food->id,
                $cafes->id,
                $retail->id,
                $nightlife->id,
            ] && $rows->pluck('depth')->all() === [0, 1, 0, 0])
            ->assertSee('data-depth="1"', false);

        $this->patch(route('admin.mingalarpar.categories.toggle', $retail), ['field' => 'active'])
            ->assertRedirect();
        $this->assertFalse($retail->refresh()->is_active);

        $this->patch(route('admin.mingalarpar.categories.toggle', $retail), ['field' => 'featured'])
            ->assertRedirect();
        $this->assertTrue($retail->refresh()->is_featured);

        $this->post(route('admin.mingalarpar.categories.move', $nightlife), ['direction' => 'up'])
            ->assertRedirect();

        $this->assertSame(
            ['food-dining', 'nightlife', 'retail'],
            MarketCategory::query()->whereNull('parent_id')->ordered()->pluck('slug')->all(),
        );

        $this->post(route('admin.mingalarpar.categories.move', $food), ['direction' => 'up'])
            ->assertRedirect();

        $this->assertSame(0, $food->refresh()->position);

        $this->patch(route('admin.mingalarpar.categories.update', $food), ['parent_id' => $cafes->id])
            ->assertSessionHasErrors('parent_id');

        $this->assertNull($food->refresh()->parent_id);
    }

    public function test_admin_approves_and_rejects_pending_bills(): void
    {
        $admin = User::factory()->admin()->create();
        $merchant = $this->merchant();
        $offer = $this->offer($merchant);

        $approve = $this->redemption($merchant, $offer);
        $approve->forceFill([
            'status' => MarketRedemption::STATUS_PENDING,
            'completed_at' => null,
            'bill_submitted_at' => now(),
            'bill_proof_path' => 'mingalarpar/bills/demo.jpg',
        ])->save();

        $this->actingAs($admin)
            ->get(route('admin.mingalarpar.redemptions.show', $approve))
            ->assertOk()
            ->assertSee('Awaiting approval')
            ->assertSee('Approve bill')
            ->assertSee('Reject bill');

        $this->post(route('admin.mingalarpar.redemptions.bill.approve', $approve), ['note' => 'Looks correct'])
            ->assertRedirect();

        $approve->refresh();
        $this->assertSame(MarketRedemption::STATUS_COMPLETED, $approve->status);
        $this->assertSame($admin->id, (int) $approve->bill_reviewed_by);

        $reject = $this->redemption($merchant, $offer);
        $reject->forceFill([
            'status' => MarketRedemption::STATUS_PENDING,
            'completed_at' => null,
            'bill_submitted_at' => now(),
            'bill_proof_path' => 'mingalarpar/bills/demo-2.jpg',
        ])->save();

        $this->post(route('admin.mingalarpar.redemptions.bill.reject', $reject), ['note' => 'Total is unreadable'])
            ->assertRedirect();

        $reject->refresh();
        $this->assertSame(MarketRedemption::STATUS_ACTIVE, $reject->status);
        $this->assertSame('Total is unreadable', $reject->bill_review_note);
    }

    public function test_redemption_detail_and_csv_export(): void
    {
        $admin = User::factory()->admin()->create();
        $merchant = $this->merchant();
        $offer = $this->offer($merchant);
        $redemption = $this->redemption($merchant, $offer);

        $this->actingAs($admin)
            ->get(route('admin.mingalarpar.redemptions.show', $redemption))
            ->assertOk()
            ->assertSee($redemption->reference)
            ->assertSee('Golden Spoon')
            ->assertSee('20% off dinner');

        $response = $this->get(route('admin.mingalarpar.redemptions.export', ['status' => 'completed']))
            ->assertOk();

        $this->assertStringContainsString('text/csv', (string) $response->headers->get('content-type'));
        $content = $response->streamedContent();
        $this->assertStringContainsString($redemption->reference, $content);
        $this->assertStringContainsString('Golden Spoon', $content);
    }

    public function test_settings_page_renders_inside_the_console(): void
    {
        $this->actingAs(User::factory()->admin()->create())
            ->get(route('admin.mingalarpar.settings'))
            ->assertOk()
            ->assertSee('Marketplace enabled')
            ->assertSee('Coupon lifetime (days)')
            ->assertSee('Save changes')
            ->assertSee(route('admin.mingalarpar.settings.update'), false);
    }

    public function test_settings_are_saved_and_applied_to_runtime_config(): void
    {
        $this->actingAs(User::factory()->admin()->create())
            ->put(route('admin.mingalarpar.settings.update'), [
                'settings' => [
                    'currency' => 'THB',
                    'timezone' => 'Asia/Bangkok',
                    'coupon_ttl_days' => '14',
                    'max_offer_media' => '5',
                    'max_locations' => '10',
                    'image_url_ttl' => '3600',
                    'qr_ttl' => '120',
                    'min_bill' => '1000',
                    'max_bill' => '500000',
                ],
            ])
            ->assertRedirect(route('admin.mingalarpar.settings'))
            ->assertSessionHasNoErrors();

        $settings = app(SettingsRepository::class);

        $this->assertSame('THB', $settings->get('mingalarpar.currency'));
        $this->assertSame('Asia/Bangkok', $settings->get('mingalarpar.timezone'));
        $this->assertFalse($settings->get('mingalarpar.market_enabled'));

        app(SettingsConfigurator::class)->apply();

        $this->assertSame('THB', config('mingalarpar.currency'));
        $this->assertSame(14, config('mingalarpar.market.coupon_ttl_days'));
        $this->assertSame(5, config('mingalarpar.market.max_offer_media'));
        $this->assertSame(10, config('mingalarpar.market.max_locations'));
        $this->assertSame(120, config('mingalarpar.qr_ttl'));
        $this->assertSame(1000, config('mingalarpar.min_bill'));
        $this->assertSame(500000, config('mingalarpar.max_bill'));
        $this->assertFalse(config('mingalarpar.market.enabled'));

        $this->getJson('/api/mingalarpar/market/home')->assertNotFound();

        $this->assertDatabaseHas('audit_logs', ['action' => 'settings.updated']);
    }

    public function test_bill_settings_reject_inverted_ranges(): void
    {
        $this->actingAs(User::factory()->admin()->create())
            ->put(route('admin.mingalarpar.settings.update'), [
                'settings' => [
                    'currency' => 'ATT',
                    'timezone' => 'Asia/Yangon',
                    'coupon_ttl_days' => '30',
                    'max_offer_media' => '8',
                    'max_locations' => '20',
                    'image_url_ttl' => '21600',
                    'qr_ttl' => '300',
                    'min_bill' => '9000',
                    'max_bill' => '100',
                ],
            ])
            ->assertSessionHasErrors('settings.max_bill');

        $this->assertDatabaseMissing('settings', ['key' => 'mingalarpar.min_bill']);
    }

    public function test_market_moderation_actions_require_an_admin(): void
    {
        $merchant = $this->pendingMerchant();

        $this->actingAs(User::factory()->create())
            ->post(route('admin.mingalarpar.merchants.approve', $merchant))
            ->assertForbidden();

        $this->assertSame(MarketMerchant::STATUS_PENDING, $merchant->refresh()->status);
    }

    public function test_members_tab_lists_cardholders_with_membership_and_filters(): void
    {
        $admin = User::factory()->admin()->create();
        $card = $this->memberCard();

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
            'user_id' => $card->user_id,
            'membership_plan_id' => $plan->id,
            'status' => MembershipSubscription::STATUS_ACTIVE,
            'price_paid' => 12000,
            'currency' => 'ATT',
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addDays(30),
        ]);

        $this->actingAs($admin);

        $this->get(route('admin.mingalarpar.members'))
            ->assertOk()
            ->assertSee('Daw Hla')
            ->assertSee($card->card_number)
            ->assertSee('Atutu Pro')
            ->assertSee('Gold');

        $this->get(route('admin.mingalarpar.members', ['membership' => 'without']))
            ->assertOk()
            ->assertDontSee('Daw Hla');

        $this->get(route('admin.mingalarpar.members', [
            'membership' => 'with',
            'card' => 'active',
            'q' => $card->card_number,
        ]))
            ->assertOk()
            ->assertSee('Daw Hla');
    }

    public function test_promotions_tab_scopes_to_merchant_businesses_and_toggles(): void
    {
        $admin = User::factory()->admin()->create();
        $business = $this->business('Golden Spoon Bistro');
        $merchant = $this->merchant();
        $merchant->forceFill(['business_id' => $business->id])->save();

        $promotion = Promotion::query()->create([
            'business_id' => $business->id,
            'title' => 'Weekend brunch',
            'code' => 'BRUNCH',
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addWeek(),
            'is_active' => true,
        ]);

        $otherBusiness = $this->business('Unrelated Bakery');
        Promotion::query()->create([
            'business_id' => $otherBusiness->id,
            'title' => 'Bakery deal',
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addWeek(),
            'is_active' => true,
        ]);

        $this->actingAs($admin);

        $this->get(route('admin.mingalarpar.promotions'))
            ->assertOk()
            ->assertSee('Weekend brunch')
            ->assertDontSee('Bakery deal');

        $this->get(route('admin.mingalarpar.promotions', ['state' => 'active', 'q' => 'brunch']))
            ->assertOk()
            ->assertSee('Weekend brunch');

        $this->patch(route('admin.mingalarpar.promotions.toggle', $promotion))->assertRedirect();
        $this->assertFalse($promotion->refresh()->is_active);

        $this->delete(route('admin.mingalarpar.promotions.destroy', $promotion))
            ->assertRedirect(route('admin.mingalarpar.promotions'));
        $this->assertDatabaseMissing('promotions', ['id' => $promotion->id]);

        $orphan = Promotion::query()->create([
            'business_id' => $otherBusiness->id,
            'title' => 'Orphan deal',
            'is_active' => true,
        ]);

        $this->delete(route('admin.mingalarpar.promotions.destroy', $orphan))->assertNotFound();
        $this->assertDatabaseHas('promotions', ['id' => $orphan->id]);
    }

    public function test_discounts_tab_summarises_tiers_partners_offers_and_plans(): void
    {
        $admin = User::factory()->admin()->create();
        $this->memberCard();
        $this->offer($this->merchant());

        $business = $this->business('Partner Bistro');
        MingalarparPartner::query()->create([
            'business_id' => $business->id,
            'status' => MingalarparPartner::STATUS_ACTIVE,
            'tier_discounts' => ['gold' => 15],
            'max_discount' => 5000,
            'min_spend' => 1000,
            'joined_at' => now(),
            'is_active' => true,
        ]);

        MembershipPlan::query()->create([
            'name' => 'Atutu Pro',
            'slug' => 'atutu-pro',
            'price' => 12000,
            'currency' => 'ATT',
            'duration_days' => 30,
            'discount_percent' => 10,
            'is_active' => true,
        ]);

        $this->actingAs($admin)
            ->get(route('admin.mingalarpar.discounts'))
            ->assertOk()
            ->assertSee('Gold')
            ->assertSee('Partner Bistro')
            ->assertSee('20% off dinner')
            ->assertSee('Atutu Pro')
            ->assertSee('gold 15%');
    }
}
