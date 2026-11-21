<?php

namespace Tests\Feature;

use App\Modules\Trade\Models\TradeContract;
use App\Modules\Trade\Models\TradeG2gAgreement;
use App\Modules\Trade\Models\TradeOrder;
use App\Modules\Trade\Models\TradeOrganization;
use App\Modules\Trade\Models\TradeOrganizationMember;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TradeG2gTest extends TestCase
{
    use RefreshDatabase;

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

    private function agency(User $owner): TradeOrganization
    {
        return $this->organization($owner, [
            'kind' => TradeOrganization::KIND_GOVERNMENT,
            'tier' => TradeOrganization::TIER_GOVERNMENT,
            'gov_agency_code' => 'AGY-'.strtoupper(uniqid()),
        ]);
    }

    private function addMember(TradeOrganization $organization, User $user, string $role): TradeOrganizationMember
    {
        return $organization->members()->create([
            'user_id' => $user->id,
            'role' => $role,
            'status' => TradeOrganizationMember::STATUS_ACTIVE,
            'joined_at' => now(),
        ]);
    }

    public function test_g2g_agreement_activates_after_both_agencies_approve_and_controls_drawdowns(): void
    {
        $buyerProcurement = User::factory()->create();
        $buyerApprover = User::factory()->create();
        $sellerApprover = User::factory()->create();
        $buyerFinance = User::factory()->create();
        $sellerSales = User::factory()->create();

        // Build the parties so the full approval chain uses distinct officers.
        $buyerOwner = User::factory()->create();
        $sellerOwner = User::factory()->create();
        $buyer = $this->agency($buyerOwner);
        $seller = $this->agency($sellerOwner);

        $this->addMember($buyer, $buyerProcurement, TradeOrganizationMember::ROLE_PROCUREMENT);
        $this->addMember($buyer, $buyerApprover, TradeOrganizationMember::ROLE_APPROVER);
        $this->addMember($buyer, $buyerFinance, TradeOrganizationMember::ROLE_FINANCE);
        $this->addMember($seller, $sellerApprover, TradeOrganizationMember::ROLE_APPROVER);
        $this->addMember($seller, $sellerSales, TradeOrganizationMember::ROLE_SALES);

        Sanctum::actingAs($buyerProcurement);

        $agreementId = (int) $this->postJson('/api/v1/trade/agreements', [
            'organization_id' => $buyer->id,
            'seller_agency_org_id' => $seller->id,
            'title' => 'Emergency medical supplies',
            'description' => 'Ceiling agreement for emergency procurement.',
            'ceiling_amount' => 500_000,
            'currency' => 'ATT',
            'ends_at' => now()->addYear()->toIso8601String(),
        ])
            ->assertCreated()
            ->assertJsonPath('data.status', TradeG2gAgreement::STATUS_DRAFT)
            ->assertJsonPath('data.remaining_amount', 500_000)
            ->json('data.id');

        Sanctum::actingAs($buyerApprover);

        $buyerApproval = $this->postJson("/api/v1/trade/agreements/{$agreementId}/approve")
            ->assertOk()
            ->assertJsonPath('data.status', TradeG2gAgreement::STATUS_DRAFT)
            ->assertJsonPath('data.is_active', false);

        $this->assertNotNull($buyerApproval->json('data.buyer_approved_at'));

        $this->assertFieldError(
            $this->postJson("/api/v1/trade/agreements/{$agreementId}/approve"),
            'agreement',
        );

        Sanctum::actingAs($sellerApprover);

        $this->postJson("/api/v1/trade/agreements/{$agreementId}/approve")
            ->assertOk()
            ->assertJsonPath('data.status', TradeG2gAgreement::STATUS_ACTIVE)
            ->assertJsonPath('data.is_active', true)
            ->assertJsonPath('data.contract.type', TradeContract::TYPE_G2G)
            ->assertJsonPath('data.contract.value', 500_000);

        $this->assertDatabaseHas('trade_contracts', [
            'source_type' => 'g2g_agreement',
            'source_id' => $agreementId,
            'type' => TradeContract::TYPE_G2G,
            'value' => 500_000,
        ]);

        Sanctum::actingAs($buyerProcurement);

        $this->assertFieldError(
            $this->postJson("/api/v1/trade/agreements/{$agreementId}/orders", [
                'items' => [
                    ['name' => 'Surgical masks', 'quantity' => 1_000, 'unit' => 'box', 'unit_price' => 0],
                ],
            ]),
            'items.0.unit_price',
        );

        $orderId = (int) $this->postJson("/api/v1/trade/agreements/{$agreementId}/orders", [
            'items' => [
                ['name' => 'Surgical masks', 'quantity' => 1_000, 'unit' => 'box', 'unit_price' => 300],
            ],
            'destination_city' => 'Naypyidaw',
        ])
            ->assertCreated()
            ->assertJsonPath('data.mode', TradeOrder::MODE_G2G)
            ->assertJsonPath('data.status', TradeOrder::STATUS_PENDING_APPROVAL)
            ->assertJsonPath('data.is_government', true)
            ->assertJsonPath('data.commission_amount', 0)
            ->assertJsonPath('data.escrow_status', TradeOrder::ESCROW_NONE)
            ->assertJsonPath('data.g2g_agreement_id', $agreementId)
            ->json('data.id');

        $this->assertDatabaseHas('trade_g2g_agreements', [
            'id' => $agreementId,
            'consumed_amount' => 300_000,
        ]);

        $this->assertFieldError(
            $this->postJson("/api/v1/trade/agreements/{$agreementId}/orders", [
                'items' => [
                    ['name' => 'Surgical masks', 'quantity' => 1_000, 'unit' => 'box', 'unit_price' => 300],
                ],
            ]),
            'ceiling_amount',
        );

        $this->assertDatabaseCount('trade_orders', 1);
        $this->assertDatabaseHas('trade_g2g_agreements', [
            'id' => $agreementId,
            'consumed_amount' => 300_000,
        ]);

        Sanctum::actingAs($buyerApprover);

        $this->postJson("/api/v1/trade/orders/{$orderId}/approve")
            ->assertOk()
            ->assertJsonPath('data.status', TradeOrder::STATUS_PENDING_APPROVAL)
            ->assertJsonPath('data.counterparty_approved_at', null);

        Sanctum::actingAs($sellerApprover);

        $this->postJson("/api/v1/trade/orders/{$orderId}/counterparty-approve")
            ->assertOk()
            ->assertJsonPath('data.status', TradeOrder::STATUS_PROCESSING);

        Sanctum::actingAs($sellerSales);

        $this->postJson("/api/v1/trade/orders/{$orderId}/ready-to-ship")
            ->assertOk()
            ->assertJsonPath('data.status', TradeOrder::STATUS_READY_TO_SHIP);

        $shipmentId = (int) $this->postJson("/api/v1/trade/orders/{$orderId}/shipments", [
            'carrier' => 'Defence Logistics',
            'mode' => 'land',
            'tracking_number' => 'TRK-'.uniqid(),
        ])->assertCreated()->json('data.id');

        $this->postJson("/api/v1/trade/shipments/{$shipmentId}/status", ['status' => 'in_transit'])->assertOk();
        $this->postJson("/api/v1/trade/shipments/{$shipmentId}/status", ['status' => 'delivered'])->assertOk();

        Sanctum::actingAs($buyerProcurement);

        $this->postJson("/api/v1/trade/orders/{$orderId}/grn", ['note' => 'Received by stores.'])
            ->assertOk();

        Sanctum::actingAs($buyerFinance);

        $this->postJson("/api/v1/trade/orders/{$orderId}/treasury-payment", [
            'treasury_reference' => 'TREAS-'.uniqid(),
        ])
            ->assertOk()
            ->assertJsonPath('data.payment_status', TradeOrder::PAYMENT_EXTERNAL);

        Sanctum::actingAs($buyerProcurement);

        $this->postJson("/api/v1/trade/orders/{$orderId}/complete")
            ->assertOk()
            ->assertJsonPath('data.status', TradeOrder::STATUS_COMPLETED);

        $this->assertDatabaseCount('trade_escrow_holds', 0);
        $this->assertDatabaseCount('wallet_transactions', 0);

        $this->assertDatabaseHas('trade_audit_events', [
            'subject_type' => TradeG2gAgreement::class,
            'subject_id' => $agreementId,
            'action' => 'g2g.drawdown',
        ]);
    }

    public function test_g2g_agreement_can_be_suspended_resumed_and_terminated(): void
    {
        $buyerProcurement = User::factory()->create();
        $buyerApprover = User::factory()->create();
        $sellerApprover = User::factory()->create();

        Sanctum::actingAs($buyerProcurement);

        $buyer = $this->agency(User::factory()->create());
        $seller = $this->agency(User::factory()->create());
        $this->addMember($buyer, $buyerProcurement, TradeOrganizationMember::ROLE_PROCUREMENT);
        $this->addMember($buyer, $buyerApprover, TradeOrganizationMember::ROLE_APPROVER);
        $this->addMember($seller, $sellerApprover, TradeOrganizationMember::ROLE_APPROVER);

        $agreementId = (int) $this->postJson('/api/v1/trade/agreements', [
            'organization_id' => $buyer->id,
            'seller_agency_org_id' => $seller->id,
            'title' => 'Fuel supply agreement',
            'ceiling_amount' => 1_000_000,
            'ends_at' => now()->addMonths(6)->toIso8601String(),
        ])->assertCreated()->json('data.id');

        Sanctum::actingAs($buyerApprover);
        $this->postJson("/api/v1/trade/agreements/{$agreementId}/approve")->assertOk();

        Sanctum::actingAs($sellerApprover);
        $this->postJson("/api/v1/trade/agreements/{$agreementId}/approve")
            ->assertOk()
            ->assertJsonPath('data.status', TradeG2gAgreement::STATUS_ACTIVE);

        Sanctum::actingAs($buyerApprover);
        $this->postJson("/api/v1/trade/agreements/{$agreementId}/suspend", ['reason' => 'Budget review'])
            ->assertOk()
            ->assertJsonPath('data.status', TradeG2gAgreement::STATUS_SUSPENDED);

        Sanctum::actingAs($buyerProcurement);

        $this->assertFieldError(
            $this->postJson("/api/v1/trade/agreements/{$agreementId}/orders", [
                'items' => [['name' => 'Diesel', 'quantity' => 10, 'unit_price' => 100]],
            ]),
            'agreement',
        );

        Sanctum::actingAs($sellerApprover);
        $this->postJson("/api/v1/trade/agreements/{$agreementId}/resume")
            ->assertOk()
            ->assertJsonPath('data.status', TradeG2gAgreement::STATUS_ACTIVE);

        $this->assertFieldError(
            $this->postJson("/api/v1/trade/agreements/{$agreementId}/terminate"),
            'reason',
        );

        $this->postJson("/api/v1/trade/agreements/{$agreementId}/terminate", ['reason' => 'Programme ended'])
            ->assertOk()
            ->assertJsonPath('data.status', TradeG2gAgreement::STATUS_TERMINATED);
    }

    public function test_g2g_agreement_requires_two_distinct_government_agencies(): void
    {
        $buyerOwner = User::factory()->create();
        $buyer = $this->agency($buyerOwner);

        $companyOwner = User::factory()->create();
        $company = $this->organization($companyOwner);

        Sanctum::actingAs($buyerOwner);

        $this->assertFieldError(
            $this->postJson('/api/v1/trade/agreements', [
                'organization_id' => $buyer->id,
                'seller_agency_org_id' => $company->id,
                'title' => 'Invalid seller',
                'ceiling_amount' => 100_000,
                'ends_at' => now()->addMonth()->toIso8601String(),
            ]),
            'seller_agency_org_id',
        );

        $this->assertFieldError(
            $this->postJson('/api/v1/trade/agreements', [
                'organization_id' => $buyer->id,
                'seller_agency_org_id' => $buyer->id,
                'title' => 'Same agency',
                'ceiling_amount' => 100_000,
                'ends_at' => now()->addMonth()->toIso8601String(),
            ]),
            'seller_agency_org_id',
        );
    }
}
