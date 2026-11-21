<?php

namespace Tests\Feature;

use App\Modules\Trade\Models\TradeFavorite;
use App\Modules\Trade\Models\TradeOrganization;
use App\Modules\Trade\Models\TradeOrganizationMember;
use App\Modules\Trade\Models\TradeProduct;
use App\Modules\Trade\Models\TradeRfq;
use App\Modules\Trade\Models\TradeTender;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TradeSearchRecommendationTest extends TestCase
{
    use RefreshDatabase;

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

    private function product(TradeOrganization $organization, User $creator, array $attributes = []): TradeProduct
    {
        return TradeProduct::query()->create(array_merge([
            'organization_id' => $organization->id,
            'title' => 'Trade product',
            'slug' => 'product-'.uniqid(),
            'category' => 'agriculture',
            'currency' => 'ATT',
            'currency_exponent' => 0,
            'channel' => TradeProduct::CHANNEL_BOTH,
            'status' => TradeProduct::STATUS_ACTIVE,
            'created_by' => $creator->id,
        ], $attributes));
    }

    public function test_search_ranks_title_matches_before_description_matches(): void
    {
        $viewer = User::factory()->create();
        $supplier = User::factory()->create();
        $organization = $this->organization($supplier);
        Sanctum::actingAs($viewer);

        $descriptionOnly = $this->product($organization, $supplier, [
            'title' => 'Fertilizer blend',
            'description' => 'Bulk rice farming input',
        ]);
        $titlePrefix = $this->product($organization, $supplier, ['title' => 'Rice exporter pack']);
        $titleContains = $this->product($organization, $supplier, ['title' => 'Premium rice bag']);

        $response = $this->getJson('/api/v1/trade/search?q=rice&types=products');

        $response->assertOk();
        $ids = array_column($response->json('data.products'), 'id');

        $this->assertSame(
            [$titlePrefix->id, $titleContains->id, $descriptionOnly->id],
            $ids,
        );
    }

    public function test_search_groups_public_rfqs_and_tenders_and_respects_visibility(): void
    {
        $viewer = User::factory()->create();
        $buyer = User::factory()->create();
        $agencyUser = User::factory()->create();
        $buyerOrg = $this->organization($buyer);
        $agency = $this->organization($agencyUser, ['kind' => TradeOrganization::KIND_GOVERNMENT]);
        Sanctum::actingAs($viewer);

        $publicRfq = TradeRfq::query()->create([
            'buyer_org_id' => $buyerOrg->id,
            'buyer_user_id' => $buyer->id,
            'title' => 'Rice procurement public',
            'category' => 'agriculture',
            'currency' => 'ATT',
            'currency_exponent' => 0,
            'visibility' => TradeRfq::VISIBILITY_PUBLIC,
            'status' => TradeRfq::STATUS_OPEN,
            'deadline_at' => now()->addWeek(),
        ]);

        TradeRfq::query()->create([
            'buyer_org_id' => $buyerOrg->id,
            'buyer_user_id' => $buyer->id,
            'title' => 'Rice procurement invited',
            'category' => 'agriculture',
            'currency' => 'ATT',
            'currency_exponent' => 0,
            'visibility' => TradeRfq::VISIBILITY_INVITED,
            'status' => TradeRfq::STATUS_OPEN,
            'deadline_at' => now()->addWeek(),
        ]);

        $tender = TradeTender::query()->create([
            'number' => 'TDR-'.uniqid(),
            'agency_org_id' => $agency->id,
            'created_by' => $agencyUser->id,
            'title' => 'Rice supply tender',
            'method' => TradeTender::METHOD_OPEN,
            'category' => 'agriculture',
            'budget' => 5000000,
            'currency' => 'ATT',
            'currency_exponent' => 0,
            'submission_deadline_at' => now()->addDays(10),
            'opening_at' => now()->addDays(11),
            'evaluation_method' => TradeTender::EVALUATION_LOWEST_PRICE,
            'status' => TradeTender::STATUS_PUBLISHED,
            'published_at' => now(),
        ]);

        $response = $this->getJson('/api/v1/trade/search?q=rice');

        $response->assertOk();
        $this->assertSame([$publicRfq->id], array_column($response->json('data.rfqs'), 'id'));
        $this->assertSame([$tender->id], array_column($response->json('data.tenders'), 'id'));
        $this->assertSame(['products', 'suppliers', 'rfqs', 'tenders'], $response->json('meta.types'));
    }

    public function test_suggestions_are_grouped_and_deduplicated(): void
    {
        $viewer = User::factory()->create();
        $supplier = User::factory()->create();
        $organization = $this->organization($supplier, ['name' => 'Rice Mill Co']);
        $this->product($organization, $supplier, ['title' => 'Rice premium']);
        $this->product($organization, $supplier, ['title' => 'Rice premium']);
        Sanctum::actingAs($viewer);

        $response = $this->getJson('/api/v1/trade/search/suggestions?q=rice');

        $response->assertOk();
        $labels = array_column($response->json('data'), 'label');
        $this->assertContains('Rice Mill Co', $labels);
        $this->assertSame(count($labels), count(array_unique($labels)));
        $this->assertContains('supplier', array_column($response->json('data'), 'type'));
    }

    public function test_recommendations_follow_saved_categories_and_exclude_own_organizations(): void
    {
        $viewer = User::factory()->create();
        $viewerOrg = $this->organization($viewer);

        $supplier = User::factory()->create();
        $supplierOrg = $this->organization($supplier);

        $saved = $this->product($supplierOrg, $supplier, [
            'title' => 'Saved rice lot',
            'category' => 'agriculture',
        ]);

        TradeFavorite::query()->create([
            'user_id' => $viewer->id,
            'favoritable_type' => $saved->getMorphClass(),
            'favoritable_id' => $saved->id,
        ]);

        $matching = $this->product($supplierOrg, $supplier, [
            'title' => 'Fresh rice lot',
            'category' => 'agriculture',
        ]);
        $unrelated = $this->product($supplierOrg, $supplier, [
            'title' => 'Steel pipes',
            'category' => 'construction',
        ]);
        $own = $this->product($viewerOrg, $viewer, [
            'title' => 'My own rice lot',
            'category' => 'agriculture',
        ]);

        Sanctum::actingAs($viewer);

        $response = $this->getJson('/api/v1/trade/recommendations');

        $response->assertOk();
        $productIds = array_column($response->json('data.products'), 'id');

        $this->assertContains($matching->id, $productIds);
        $this->assertNotContains($own->id, $productIds);
        $this->assertNotContains($unrelated->id, $productIds);
        $this->assertSame(['agriculture'], $response->json('meta.preferred_categories'));

        $supplierIds = array_column($response->json('data.suppliers'), 'id');
        $this->assertContains($supplierOrg->id, $supplierIds);
        $this->assertNotContains($viewerOrg->id, $supplierIds);
    }
}
