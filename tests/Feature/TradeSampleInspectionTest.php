<?php

namespace Tests\Feature;

use App\Modules\Trade\Models\TradeInspection;
use App\Modules\Trade\Models\TradeInspectionProvider;
use App\Modules\Trade\Models\TradeOrder;
use App\Modules\Trade\Models\TradeOrganization;
use App\Modules\Trade\Models\TradeOrganizationMember;
use App\Modules\Trade\Models\TradeProduct;
use App\Modules\Trade\Models\TradeSampleRequest;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TradeSampleInspectionTest extends TestCase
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
            'title' => 'Rice sample lot',
            'slug' => 'sample-'.uniqid(),
            'category' => 'agriculture',
            'currency' => 'ATT',
            'currency_exponent' => 0,
            'channel' => TradeProduct::CHANNEL_B2B,
            'status' => TradeProduct::STATUS_ACTIVE,
            'sample_available' => true,
            'sample_price' => 15000,
            'unit' => 'kg',
            'created_by' => $creator->id,
        ], $attributes));
    }

    private function order(TradeOrganization $buyer, TradeOrganization $seller, User $buyerUser): TradeOrder
    {
        return TradeOrder::query()->create([
            'number' => 'TO-'.uniqid(),
            'mode' => TradeOrder::MODE_B2B,
            'buyer_org_id' => $buyer->id,
            'seller_org_id' => $seller->id,
            'buyer_user_id' => $buyerUser->id,
            'currency' => 'ATT',
            'currency_exponent' => 0,
            'total' => 1000000,
            'subtotal' => 1000000,
            'balance_amount' => 1000000,
            'status' => TradeOrder::STATUS_PENDING_PAYMENT,
            'destination_country' => 'MM',
        ]);
    }

    public function test_sample_request_flows_from_request_to_acceptance_without_wallet_movement(): void
    {
        $buyerUser = User::factory()->create();
        $supplierUser = User::factory()->create();
        $buyer = $this->organization($buyerUser);
        $supplier = $this->organization($supplierUser);
        $product = $this->product($supplier, $supplierUser);

        Sanctum::actingAs($buyerUser);

        $create = $this->postJson('/api/v1/trade/samples', [
            'product_id' => $product->id,
            'quantity' => 5,
            'shipping_address' => 'No. 1, Yangon',
        ])->assertCreated();

        $sampleId = $create->json('data.id');
        $this->assertSame(15000, $create->json('data.sample_price'));
        $this->assertSame(TradeSampleRequest::STATUS_REQUESTED, $create->json('data.status'));

        Sanctum::actingAs($supplierUser);

        $this->postJson('/api/v1/trade/samples/'.$sampleId.'/decide', ['status' => 'approved'])
            ->assertOk()
            ->assertJsonPath('data.status', TradeSampleRequest::STATUS_APPROVED);

        $this->postJson('/api/v1/trade/samples/'.$sampleId.'/ship', [
            'carrier' => 'Myanmar Post',
            'tracking_number' => 'MP-1',
        ])->assertOk()->assertJsonPath('data.status', TradeSampleRequest::STATUS_SHIPPED);

        Sanctum::actingAs($buyerUser);

        $this->postJson('/api/v1/trade/samples/'.$sampleId.'/deliver')
            ->assertOk()
            ->assertJsonPath('data.status', TradeSampleRequest::STATUS_DELIVERED);

        $this->postJson('/api/v1/trade/samples/'.$sampleId.'/accept')
            ->assertOk()
            ->assertJsonPath('data.status', TradeSampleRequest::STATUS_ACCEPTED);

        $this->assertDatabaseCount('wallet_transactions', 0);
    }

    public function test_sample_actions_are_limited_to_the_matching_party(): void
    {
        $buyerUser = User::factory()->create();
        $supplierUser = User::factory()->create();
        $stranger = User::factory()->create();
        $buyer = $this->organization($buyerUser);
        $supplier = $this->organization($supplierUser);
        $this->organization($stranger);
        $product = $this->product($supplier, $supplierUser);

        Sanctum::actingAs($buyerUser);

        $sampleId = $this->postJson('/api/v1/trade/samples', [
            'product_id' => $product->id,
            'quantity' => 2,
        ])->assertCreated()->json('data.id');

        Sanctum::actingAs($stranger);

        $this->postJson('/api/v1/trade/samples/'.$sampleId.'/decide', ['status' => 'approved'])
            ->assertForbidden();

        $this->getJson('/api/v1/trade/samples/'.$sampleId)->assertForbidden();

        Sanctum::actingAs($buyerUser);
        $ownProduct = $this->product($buyer, $buyerUser);

        $this->postJson('/api/v1/trade/samples', [
            'product_id' => $ownProduct->id,
            'quantity' => 1,
        ])->assertUnprocessable();
    }

    public function test_inspection_runs_through_provider_and_never_touches_the_order_total(): void
    {
        $buyerUser = User::factory()->create();
        $sellerUser = User::factory()->create();
        $providerUser = User::factory()->create();
        $buyer = $this->organization($buyerUser);
        $seller = $this->organization($sellerUser);
        $providerOrg = $this->organization($providerUser, ['name' => 'QA Inspect Co']);
        $order = $this->order($buyer, $seller, $buyerUser);

        $provider = TradeInspectionProvider::query()->create([
            'organization_id' => $providerOrg->id,
            'name' => 'QA Inspect Co',
            'coverage' => ['MM'],
            'base_fee' => 25000,
            'currency' => 'ATT',
            'currency_exponent' => 0,
            'is_active' => true,
            'created_by' => $providerUser->id,
        ]);

        Sanctum::actingAs($buyerUser);

        $create = $this->postJson('/api/v1/trade/orders/'.$order->id.'/inspections', [
            'provider_id' => $provider->id,
            'scope' => 'Check moisture and bag weight',
        ])->assertCreated();

        $inspectionId = $create->json('data.id');
        $this->assertSame(25000, $create->json('data.fee'));
        $this->assertSame(TradeInspection::STATUS_REQUESTED, $create->json('data.status'));

        Sanctum::actingAs($providerUser);

        $this->postJson('/api/v1/trade/inspections/'.$inspectionId.'/schedule', [
            'scheduled_at' => now()->addDays(2)->toIso8601String(),
        ])->assertOk()->assertJsonPath('data.status', TradeInspection::STATUS_SCHEDULED);

        $this->postJson('/api/v1/trade/inspections/'.$inspectionId.'/start')
            ->assertOk()
            ->assertJsonPath('data.status', TradeInspection::STATUS_IN_PROGRESS);

        $this->postJson('/api/v1/trade/inspections/'.$inspectionId.'/complete', [
            'result' => TradeInspection::RESULT_FAIL,
            'notes' => 'Moisture above limit',
        ])->assertOk()
            ->assertJsonPath('data.status', TradeInspection::STATUS_FAILED)
            ->assertJsonPath('data.result', TradeInspection::RESULT_FAIL);

        $order->refresh();
        $this->assertSame(0, (int) $order->inspection_fee);
        $this->assertSame(1000000, (int) $order->total);
        $this->assertDatabaseCount('wallet_transactions', 0);
    }

    public function test_admin_quality_page_lists_providers_and_samples(): void
    {
        $admin = User::factory()->admin()->create();
        $owner = User::factory()->create();
        $organization = $this->organization($owner, ['name' => 'QA Inspect Co']);

        TradeInspectionProvider::query()->create([
            'organization_id' => $organization->id,
            'name' => 'QA Inspect Co',
            'base_fee' => 10000,
            'currency' => 'ATT',
            'currency_exponent' => 0,
            'is_active' => true,
            'created_by' => $admin->id,
        ]);

        $this->actingAs($admin);

        $this->get(route('admin.trades.quality'))
            ->assertOk()
            ->assertSee('QA Inspect Co')
            ->assertSee('Inspection providers');
    }
}
