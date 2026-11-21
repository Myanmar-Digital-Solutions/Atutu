<?php

namespace Tests\Feature;

use App\Modules\Trade\Models\TradeCategory;
use App\Modules\Trade\Models\TradeListing;
use App\Modules\Trade\Models\TradeNegotiation;
use App\Modules\Trade\Models\TradeOrganization;
use App\Modules\Trade\Models\TradeOrganizationMember;
use App\Modules\Trade\Models\TradeProduct;
use App\Modules\Trade\Models\TradeQuote;
use App\Modules\Trade\Models\TradeRfq;
use App\Modules\Trade\Models\TradeVerification;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TradeV2Test extends TestCase
{
    use RefreshDatabase;

    /**
     * Thrown ValidationExceptions land under error.details.<field>, while
     * wrapped 422 responses nest them under error.details.fields.<field>.
     */
    private function assertFieldError(TestResponse $response, string $field): void
    {
        $response->assertUnprocessable();

        $details = (array) $response->json('error.details');
        $fields = isset($details['fields']) && is_array($details['fields']) ? $details['fields'] : $details;

        $this->assertArrayHasKey($field, $fields);
    }

    private function organization(User $owner, array $attributes = []): TradeOrganization
    {
        $organization = TradeOrganization::query()->create(array_merge([
            'kind' => TradeOrganization::KIND_COMPANY,
            'name' => 'Org '.uniqid(),
            'slug' => 'org-'.uniqid(),
            'country_code' => 'MM',
            'verification_status' => TradeOrganization::VERIFICATION_VERIFIED,
            'verified_at' => now(),
            'verification_expires_at' => now()->addYear(),
            'tier' => TradeOrganization::TIER_VERIFIED,
            'status' => TradeOrganization::STATUS_ACTIVE,
            'created_by' => $owner->id,
        ], $attributes));

        $organization->members()->create([
            'user_id' => $owner->id,
            'role' => TradeOrganizationMember::ROLE_OWNER,
            'status' => TradeOrganizationMember::STATUS_ACTIVE,
            'joined_at' => now(),
        ]);

        return $organization;
    }

    private function member(TradeOrganization $organization, User $user, string $role): TradeOrganizationMember
    {
        return $organization->members()->create([
            'user_id' => $user->id,
            'role' => $role,
            'status' => TradeOrganizationMember::STATUS_ACTIVE,
            'joined_at' => now(),
        ]);
    }

    private function product(TradeOrganization $organization, User $creator, array $attributes = []): TradeProduct
    {
        $product = TradeProduct::query()->create(array_merge([
            'organization_id' => $organization->id,
            'title' => 'Premium emata rice',
            'slug' => 'emata-'.uniqid(),
            'category' => 'agriculture',
            'currency' => 'ATT',
            'currency_exponent' => 0,
            'channel' => TradeProduct::CHANNEL_BOTH,
            'status' => TradeProduct::STATUS_ACTIVE,
            'price_min' => 65000,
            'price_max' => 68000,
            'created_by' => $creator->id,
        ], $attributes));

        $product->tiers()->createMany([
            ['min_qty' => 10, 'unit_price' => 68000, 'currency' => 'ATT', 'currency_exponent' => 0],
            ['min_qty' => 100, 'max_qty' => 499, 'unit_price' => 65000, 'currency' => 'ATT', 'currency_exponent' => 0],
        ]);

        return $product;
    }

    private function rfq(array $overrides = []): TradeRfq
    {
        $buyer = $overrides['buyer'] ?? User::factory()->create();
        $organization = $overrides['organization'] ?? $this->organization($buyer);
        unset($overrides['buyer'], $overrides['organization']);

        return TradeRfq::query()->create(array_merge([
            'buyer_org_id' => $organization->id,
            'buyer_user_id' => $buyer->id,
            'title' => 'Rice procurement',
            'category' => 'agriculture',
            'currency' => 'ATT',
            'currency_exponent' => 0,
            'visibility' => TradeRfq::VISIBILITY_PUBLIC,
            'status' => TradeRfq::STATUS_OPEN,
            'deadline_at' => now()->addDays(14),
        ], $overrides));
    }

    public function test_owner_can_create_organization_and_invite_members(): void
    {
        $owner = User::factory()->create();
        Sanctum::actingAs($owner);

        $organizationId = $this->postJson('/api/v1/trade/organizations', [
            'name' => 'Mandalay Rice Trading',
            'kind' => TradeOrganization::KIND_COMPANY,
            'country_code' => 'MM',
            'city' => 'Mandalay',
        ])
            ->assertCreated()
            ->assertJsonPath('data.name', 'Mandalay Rice Trading')
            ->assertJsonPath('data.viewer_role', TradeOrganizationMember::ROLE_OWNER)
            ->json('data.id');

        $this->assertDatabaseHas('trade_organization_members', [
            'organization_id' => $organizationId,
            'user_id' => $owner->id,
            'role' => TradeOrganizationMember::ROLE_OWNER,
            'status' => TradeOrganizationMember::STATUS_ACTIVE,
        ]);

        $invitee = User::factory()->create();
        $memberId = $this->postJson("/api/v1/trade/organizations/{$organizationId}/members", [
            'user_id' => $invitee->id,
            'role' => TradeOrganizationMember::ROLE_SALES,
        ])
            ->assertCreated()
            ->assertJsonPath('data.status', TradeOrganizationMember::STATUS_INVITED)
            ->json('data.id');

        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $invitee->id,
            'type' => 'trade.organization_invite',
        ]);

        Sanctum::actingAs($invitee);

        $this->postJson("/api/v1/trade/memberships/{$memberId}/accept")
            ->assertOk()
            ->assertJsonPath('data.status', TradeOrganizationMember::STATUS_ACTIVE);

        $this->getJson("/api/v1/trade/organizations/{$organizationId}")->assertOk();

        $this->patchJson("/api/v1/trade/organizations/{$organizationId}", ['name' => 'Hijacked'])
            ->assertForbidden();

        $stranger = User::factory()->create();
        Sanctum::actingAs($stranger);
        $this->getJson("/api/v1/trade/organizations/{$organizationId}")->assertForbidden();
    }

    public function test_verification_queue_unlocks_publishing(): void
    {
        $owner = User::factory()->create();
        $organization = $this->organization($owner, [
            'verification_status' => TradeOrganization::VERIFICATION_UNVERIFIED,
            'verified_at' => null,
            'verification_expires_at' => null,
            'tier' => TradeOrganization::TIER_STANDARD,
        ]);

        Sanctum::actingAs($owner);

        $productId = $this->postJson("/api/v1/trade/organizations/{$organization->id}/products", [
            'title' => 'Unverified rice lot',
            'category' => 'agriculture',
            'currency' => 'ATT',
            'tiers' => [
                ['min_qty' => 10, 'unit_price' => 68000],
            ],
        ])->assertCreated()->json('data.id');

        $this->assertFieldError(
            $this->postJson("/api/v1/trade/products/{$productId}/publish"),
            'organization',
        );

        $verificationId = $this->postJson("/api/v1/trade/organizations/{$organization->id}/verifications", [
            'level' => TradeVerification::LEVEL_BUSINESS,
            'documents' => [
                ['label' => 'Trade licence', 'path' => 'trade/kyb/licence.pdf'],
            ],
        ])
            ->assertCreated()
            ->assertJsonPath('data.status', TradeVerification::STATUS_PENDING)
            ->json('data.id');

        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $this->get(route('admin.trades.verifications'))
            ->assertOk()
            ->assertSee($organization->name);

        $this->post(route('admin.trades.verifications.approve', $verificationId), [
            'note' => 'Documents checked.',
        ])->assertRedirect();

        $this->assertDatabaseHas('trade_verifications', [
            'id' => $verificationId,
            'status' => TradeVerification::STATUS_APPROVED,
            'reviewed_by' => $admin->id,
        ]);
        $this->assertDatabaseHas('trade_organizations', [
            'id' => $organization->id,
            'verification_status' => TradeOrganization::VERIFICATION_VERIFIED,
        ]);

        Sanctum::actingAs($owner);

        $this->postJson("/api/v1/trade/products/{$productId}/publish")
            ->assertOk()
            ->assertJsonPath('data.status', TradeProduct::STATUS_ACTIVE);

        $this->getJson('/api/v1/trade/catalog')
            ->assertOk()
            ->assertJsonPath('data.0.id', $productId);

        $this->getJson('/api/v1/trade/catalog/compare?ids='.$productId)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $productId);
    }

    public function test_rfq_quote_award_flow_rejects_duplicate_awards(): void
    {
        $buyer = User::factory()->create();
        $buyerOrg = $this->organization($buyer);
        $supplier = User::factory()->create();
        $supplierOrg = $this->organization($supplier);
        $secondSupplier = User::factory()->create();
        $secondOrg = $this->organization($secondSupplier);

        Sanctum::actingAs($buyer);

        $rfqId = $this->postJson('/api/v1/trade/rfqs', [
            'organization_id' => $buyerOrg->id,
            'title' => '500 bags of emata rice',
            'category' => 'agriculture',
            'currency' => 'ATT',
            'items' => [
                ['name' => 'Emata rice', 'quantity' => 500, 'unit' => 'bag', 'target_unit_price' => 65000],
            ],
        ])
            ->assertCreated()
            ->assertJsonPath('data.status', TradeRfq::STATUS_DRAFT)
            ->json('data.id');

        $this->postJson("/api/v1/trade/rfqs/{$rfqId}/publish")
            ->assertOk()
            ->assertJsonPath('data.status', TradeRfq::STATUS_OPEN);

        $quoteId = $this->quoteFor($supplier, $supplierOrg, $rfqId, 64000);
        $secondQuoteId = $this->quoteFor($secondSupplier, $secondOrg, $rfqId, 66000);

        Sanctum::actingAs($buyer);

        $this->postJson("/api/v1/trade/quotes/{$quoteId}/accept")
            ->assertOk()
            ->assertJsonPath('data.status', TradeQuote::STATUS_ACCEPTED);

        $this->assertDatabaseHas('trade_rfqs', [
            'id' => $rfqId,
            'status' => TradeRfq::STATUS_AWARDED,
            'awarded_quote_id' => $quoteId,
        ]);
        $this->assertDatabaseHas('trade_quotes', [
            'id' => $secondQuoteId,
            'status' => TradeQuote::STATUS_REJECTED,
        ]);

        $this->assertFieldError(
            $this->postJson("/api/v1/trade/quotes/{$secondQuoteId}/accept"),
            'quote',
        );

        $this->postJson("/api/v1/trade/quotes/{$quoteId}/accept")
            ->assertUnprocessable();
    }

    private function quoteFor(User $supplier, TradeOrganization $supplierOrg, int $rfqId, int $unitPrice): int
    {
        Sanctum::actingAs($supplier);

        $quoteId = $this->postJson("/api/v1/trade/rfqs/{$rfqId}/quotes", [
            'organization_id' => $supplierOrg->id,
            'lead_time_days' => 7,
            'items' => [
                ['name' => 'Emata rice', 'quantity' => 500, 'unit' => 'bag', 'unit_price' => $unitPrice],
            ],
        ])
            ->assertCreated()
            ->assertJsonPath('data.status', TradeQuote::STATUS_DRAFT)
            ->assertJsonPath('data.total_amount', 500 * $unitPrice)
            ->json('data.id');

        $this->postJson("/api/v1/trade/quotes/{$quoteId}/send")
            ->assertOk()
            ->assertJsonPath('data.status', TradeQuote::STATUS_SENT);

        return $quoteId;
    }

    public function test_negotiation_counter_offers_follow_turn_rules(): void
    {
        $buyer = User::factory()->create();
        $buyerOrg = $this->organization($buyer);
        $supplier = User::factory()->create();
        $supplierOrg = $this->organization($supplier);

        $rfq = $this->rfq(['buyer' => $buyer, 'organization' => $buyerOrg]);

        $quoteId = $this->quoteFor($supplier, $supplierOrg, $rfq->id, 65000);

        Sanctum::actingAs($buyer);

        $negotiationId = $this->postJson("/api/v1/trade/quotes/{$quoteId}/negotiations", [
            'subject' => 'price',
            'offer' => ['type' => 'counter_offer', 'unit_price' => 62000],
        ])
            ->assertCreated()
            ->assertJsonPath('data.status', TradeNegotiation::STATUS_COUNTER_OFFERED)
            ->json('data.id');

        $buyerOfferId = (int) TradeNegotiation::query()->findOrFail($negotiationId)->last_offer_id;

        $this->assertFieldError(
            $this->postJson("/api/v1/trade/negotiations/{$negotiationId}/offers/{$buyerOfferId}/accept"),
            'offer',
        );

        Sanctum::actingAs($supplier);

        $supplierOfferId = $this->postJson("/api/v1/trade/negotiations/{$negotiationId}/offers", [
            'type' => 'counter_offer',
            'unit_price' => 64000,
            'quantity' => 500,
        ])
            ->assertCreated()
            ->assertJsonPath('meta.offer.side', 'supplier')
            ->json('meta.offer.id');

        $this->assertDatabaseHas('trade_negotiation_offers', [
            'id' => $supplierOfferId,
            'side' => 'supplier',
            'total_amount' => 32000000,
        ]);

        $this->postJson("/api/v1/trade/negotiations/{$negotiationId}/offers/{$buyerOfferId}/accept")
            ->assertUnprocessable();

        Sanctum::actingAs($buyer);

        $this->postJson("/api/v1/trade/negotiations/{$negotiationId}/offers/{$supplierOfferId}/accept")
            ->assertOk()
            ->assertJsonPath('data.status', TradeNegotiation::STATUS_ACCEPTED);

        $this->assertDatabaseHas('trade_negotiations', [
            'id' => $negotiationId,
            'status' => TradeNegotiation::STATUS_ACCEPTED,
            'accepted_offer_id' => $supplierOfferId,
        ]);
    }

    public function test_lead_can_be_converted_once_into_an_rfq(): void
    {
        $leadOwner = User::factory()->create();
        $buyer = User::factory()->create();
        $buyerOrg = $this->organization($buyer);

        $lead = TradeListing::query()->create([
            'user_id' => $leadOwner->id,
            'title' => 'Sun-dried chilli supply',
            'slug' => 'chilli-'.uniqid(),
            'trade_type' => TradeListing::TYPE_B2B,
            'intent' => TradeListing::INTENT_OFFER,
            'category' => TradeListing::CATEGORY_AGRICULTURE,
            'lead_type' => 'sell',
            'quantity' => 800,
            'unit' => 'kg',
            'price' => 9000,
            'currency' => 'ATT',
            'location' => 'Magway',
            'status' => TradeListing::STATUS_ACTIVE,
        ]);

        Sanctum::actingAs($buyer);

        $this->getJson('/api/v1/trade/leads')
            ->assertOk()
            ->assertJsonPath('data.0.id', $lead->id)
            ->assertJsonPath('data.0.is_lead', true);

        $rfqId = $this->postJson("/api/v1/trade/leads/{$lead->id}/convert", [
            'organization_id' => $buyerOrg->id,
            'quantity' => 300,
        ])
            ->assertCreated()
            ->assertJsonPath('data.source_listing.id', $lead->id)
            ->assertJsonPath('data.status', TradeRfq::STATUS_DRAFT)
            ->json('data.id');

        $this->assertDatabaseHas('trade_listings', [
            'id' => $lead->id,
            'converted_rfq_id' => $rfqId,
        ]);
        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $leadOwner->id,
            'type' => 'trade.lead_converted',
        ]);

        $this->assertFieldError(
            $this->postJson("/api/v1/trade/leads/{$lead->id}/convert", [
                'organization_id' => $buyerOrg->id,
            ]),
            'listing',
        );

        Sanctum::actingAs($leadOwner);

        $this->postJson("/api/v1/trade/leads/{$lead->id}/convert", [
            'organization_id' => $this->organization($leadOwner)->id,
        ])
            ->assertUnprocessable();
    }

    public function test_favorites_and_dashboard_reflect_trade_activity(): void
    {
        $owner = User::factory()->create();
        $organization = $this->organization($owner);
        $product = $this->product($organization, $owner);

        Sanctum::actingAs($owner);

        $this->postJson('/api/v1/trade/favorites/toggle', [
            'type' => 'product',
            'id' => $product->id,
        ])
            ->assertOk()
            ->assertJsonPath('data.favorited', true)
            ->assertJsonPath('data.favorites_count', 1);

        $this->getJson('/api/v1/trade/favorites?type=product')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.type', 'product')
            ->assertJsonPath('data.0.favoritable.id', $product->id);

        $this->getJson('/api/v1/trade/dashboard')
            ->assertOk()
            ->assertJsonPath('data.organization.id', $organization->id)
            ->assertJsonPath('data.favorites_count', 1)
            ->assertJsonStructure([
                'data' => [
                    'organization' => ['id', 'name', 'verification_status', 'is_verified'],
                    'currency',
                    'currency_exponent',
                    'buyer' => ['rfqs_total', 'rfqs_open', 'quotes_received', 'negotiations_active'],
                    'supplier' => ['invitations_pending', 'quotes_sent', 'products_active'],
                    'recent_activity',
                ],
            ]);

        $this->postJson('/api/v1/trade/favorites/toggle', [
            'type' => 'product',
            'id' => $product->id,
        ])
            ->assertOk()
            ->assertJsonPath('data.favorited', false)
            ->assertJsonPath('data.favorites_count', 0);
    }

    public function test_admin_can_moderate_products_and_categories(): void
    {
        $admin = User::factory()->admin()->create();
        $owner = User::factory()->create();
        $organization = $this->organization($owner);
        $product = $this->product($organization, $owner, ['title' => 'Moderation rice lot']);

        $this->actingAs($admin);

        $this->get(route('admin.trades.products'))
            ->assertOk()
            ->assertSee('Moderation rice lot');

        $this->post(route('admin.trades.products.status', $product), [
            'status' => TradeProduct::STATUS_PAUSED,
        ])->assertRedirect();
        $this->assertDatabaseHas('trade_products', [
            'id' => $product->id,
            'status' => TradeProduct::STATUS_PAUSED,
        ]);

        $this->post(route('admin.trades.products.feature', $product))->assertRedirect();
        $this->assertDatabaseHas('trade_products', [
            'id' => $product->id,
            'is_featured' => true,
        ]);

        $this->get(route('admin.trades.categories'))
            ->assertOk()
            ->assertSee('Agriculture');

        $this->post(route('admin.trades.categories.store'), [
            'name_en' => 'Agri inputs',
            'name_my' => 'စိုက်ပျိုးရေးသွင်းအားစု',
            'slug' => 'agri-inputs',
            'applies_to' => 'all',
            'position' => 15,
            'is_active' => 1,
        ])->assertRedirect();

        $category = TradeCategory::query()->where('slug', 'agri-inputs')->firstOrFail();

        $this->put(route('admin.trades.categories.update', $category), [
            'name_en' => 'Agricultural inputs',
            'slug' => 'agri-inputs',
            'applies_to' => 'b2b',
            'position' => 16,
            'is_active' => 1,
        ])->assertRedirect();

        $this->assertDatabaseHas('trade_categories', [
            'id' => $category->id,
            'name_en' => 'Agricultural inputs',
            'applies_to' => 'b2b',
        ]);

        $this->post(route('admin.trades.categories.toggle', $category))->assertRedirect();
        $this->assertDatabaseHas('trade_categories', [
            'id' => $category->id,
            'is_active' => false,
        ]);
    }
}
