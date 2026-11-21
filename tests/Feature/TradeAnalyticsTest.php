<?php

namespace Tests\Feature;

use App\Modules\Trade\Models\TradeNegotiation;
use App\Modules\Trade\Models\TradeOrder;
use App\Modules\Trade\Models\TradeOrganization;
use App\Modules\Trade\Models\TradeOrganizationMember;
use App\Modules\Trade\Models\TradeQuote;
use App\Modules\Trade\Models\TradeRfq;
use App\Modules\Trade\Models\TradeRfqInvite;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TradeAnalyticsTest extends TestCase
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

    private function rfq(TradeOrganization $buyer, User $buyerUser, array $attributes = []): TradeRfq
    {
        return TradeRfq::query()->create(array_merge([
            'buyer_org_id' => $buyer->id,
            'buyer_user_id' => $buyerUser->id,
            'title' => 'Rice procurement',
            'category' => 'agriculture',
            'currency' => 'ATT',
            'currency_exponent' => 0,
            'visibility' => TradeRfq::VISIBILITY_PUBLIC,
            'status' => TradeRfq::STATUS_OPEN,
            'deadline_at' => now()->addDays(14),
        ], $attributes));
    }

    private function quote(TradeRfq $rfq, TradeOrganization $supplier, User $creator, array $attributes = []): TradeQuote
    {
        return TradeQuote::query()->create(array_merge([
            'rfq_id' => $rfq->id,
            'supplier_org_id' => $supplier->id,
            'created_by' => $creator->id,
            'currency' => 'ATT',
            'currency_exponent' => 0,
            'subtotal' => 1200000,
            'total_amount' => 1200000,
            'status' => TradeQuote::STATUS_SENT,
            'sent_at' => now(),
        ], $attributes));
    }

    private function order(TradeOrganization $buyer, TradeOrganization $seller, User $buyerUser, array $attributes = []): TradeOrder
    {
        return TradeOrder::query()->create(array_merge([
            'number' => 'TO-'.uniqid(),
            'mode' => TradeOrder::MODE_B2B,
            'buyer_org_id' => $buyer->id,
            'seller_org_id' => $seller->id,
            'buyer_user_id' => $buyerUser->id,
            'currency' => 'ATT',
            'currency_exponent' => 0,
            'subtotal' => 1200000,
            'total' => 1200000,
            'commission_bps' => 200,
            'commission_amount' => 24000,
            'status' => TradeOrder::STATUS_COMPLETED,
            'payment_status' => TradeOrder::PAYMENT_RELEASED,
            'escrow_status' => TradeOrder::ESCROW_RELEASED,
            'completed_at' => now(),
            'destination_country' => 'MM',
        ], $attributes));
    }

    public function test_organization_analytics_summarises_the_windowed_funnel(): void
    {
        $buyerUser = User::factory()->create();
        $sellerUser = User::factory()->create();
        $buyer = $this->organization($buyerUser, ['name' => 'Buyer Co']);
        $seller = $this->organization($sellerUser, ['name' => 'Seller Co']);

        $this->travel(-5)->days();

        $rfq = $this->rfq($buyer, $buyerUser, ['status' => TradeRfq::STATUS_AWARDED]);
        TradeRfqInvite::query()->create([
            'rfq_id' => $rfq->id,
            'supplier_org_id' => $seller->id,
            'invited_by' => $buyerUser->id,
            'status' => TradeRfqInvite::STATUS_QUOTED,
        ]);
        $quote = $this->quote($rfq, $seller, $sellerUser, [
            'status' => TradeQuote::STATUS_ACCEPTED,
            'accepted_at' => now(),
        ]);
        TradeNegotiation::query()->create([
            'rfq_id' => $rfq->id,
            'quote_id' => $quote->id,
            'buyer_org_id' => $buyer->id,
            'supplier_org_id' => $seller->id,
            'subject' => TradeNegotiation::SUBJECT_PRICE,
            'status' => TradeNegotiation::STATUS_OPEN,
            'opened_by' => $buyerUser->id,
            'opened_at' => now(),
        ]);
        $this->order($buyer, $seller, $buyerUser, ['quote_id' => $quote->id]);

        $this->travelBack();

        $this->travel(-90)->days();
        $this->rfq($buyer, $buyerUser, ['title' => 'Old RFQ']);
        $this->travelBack();

        Sanctum::actingAs($buyerUser);

        $response = $this->getJson('/api/v1/trade/analytics')->assertOk();

        $response
            ->assertJsonPath('data.buyer.rfqs', 1)
            ->assertJsonPath('data.buyer.quotes_received', 1)
            ->assertJsonPath('data.buyer.awards', 1)
            ->assertJsonPath('data.buyer.awarded_value.ATT', 1200000)
            ->assertJsonPath('data.buyer.rfq_quote_rate', 100)
            ->assertJsonPath('data.buyer.rfq_award_rate', 100)
            ->assertJsonPath('data.orders.total', 1)
            ->assertJsonPath('data.orders.completed', 1)
            ->assertJsonPath('data.orders.gmv.ATT', 1200000)
            ->assertJsonPath('data.orders.commission.ATT', 24000)
            ->assertJsonPath('data.orders.completion_rate', 100)
            ->assertJsonPath('data.top.counterparties.0.name', 'Seller Co')
            ->assertJsonPath('data.top.counterparties.0.orders', 1)
            ->assertJsonPath('data.top.categories.0.category', 'agriculture');

        $this->assertCount(30, $response->json('data.series'));

        Sanctum::actingAs($sellerUser);

        $this->getJson('/api/v1/trade/analytics')
            ->assertOk()
            ->assertJsonPath('data.seller.invites', 1)
            ->assertJsonPath('data.seller.quotes_sent', 1)
            ->assertJsonPath('data.seller.quotes_accepted', 1)
            ->assertJsonPath('data.seller.quote_win_rate', 100)
            ->assertJsonPath('data.seller.invite_response_rate', 100)
            ->assertJsonPath('data.seller.orders_won', 1)
            ->assertJsonPath('data.seller.won_value.ATT', 1200000)
            ->assertJsonPath('data.buyer.rfqs', 0);
    }

    public function test_analytics_rejects_foreign_organizations_and_invalid_windows(): void
    {
        $owner = User::factory()->create();
        $buyer = $this->organization($owner);

        $stranger = User::factory()->create();
        $this->organization($stranger);

        Sanctum::actingAs($stranger);

        $this->getJson('/api/v1/trade/analytics?organization_id='.$buyer->id)->assertForbidden();

        Sanctum::actingAs($owner);

        $this->getJson('/api/v1/trade/analytics?from=2026-02-10&to=2026-02-01')
            ->assertUnprocessable();

        $this->getJson('/api/v1/trade/analytics?from=2020-01-01&to=2026-02-01')
            ->assertUnprocessable();
    }

    public function test_admin_analytics_page_and_order_csv_export(): void
    {
        $admin = User::factory()->admin()->create();
        $buyerUser = User::factory()->create();
        $sellerUser = User::factory()->create();
        $buyer = $this->organization($buyerUser, ['name' => 'Buyer Co']);
        $seller = $this->organization($sellerUser, ['name' => 'Seller Co']);
        $order = $this->order($buyer, $seller, $buyerUser, ['number' => 'TO-ANALYTICS-1']);

        $this->actingAs($admin);

        $this->get(route('admin.trades.analytics'))
            ->assertOk()
            ->assertSee('Funnel conversion')
            ->assertSee('Seller Co')
            ->assertSee('Export orders CSV');

        $export = $this->get(route('admin.trades.analytics.export', [
            'from' => now()->subDays(7)->toDateString(),
            'to' => now()->toDateString(),
        ]));

        $export->assertOk();
        $this->assertStringContainsString('text/csv', (string) $export->headers->get('content-type'));
        $this->assertStringContainsString($order->number, $export->streamedContent());
    }
}
