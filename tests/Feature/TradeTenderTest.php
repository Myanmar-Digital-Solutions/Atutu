<?php

namespace Tests\Feature;

use App\Modules\Trade\Models\TradeContract;
use App\Modules\Trade\Models\TradeOrder;
use App\Modules\Trade\Models\TradeOrganization;
use App\Modules\Trade\Models\TradeOrganizationMember;
use App\Modules\Trade\Models\TradeTender;
use App\Modules\Trade\Models\TradeTenderBid;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TradeTenderTest extends TestCase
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

    /**
     * @param  array<string, bool>  $capabilities
     */
    private function addMember(TradeOrganization $organization, User $user, string $role, array $capabilities = []): TradeOrganizationMember
    {
        return $organization->members()->create([
            'user_id' => $user->id,
            'role' => $role,
            'capabilities' => $capabilities === [] ? null : $capabilities,
            'status' => TradeOrganizationMember::STATUS_ACTIVE,
            'joined_at' => now(),
        ]);
    }

    /**
     * @param  list<array<string, mixed>>|null  $lots
     * @param  array<string, mixed>  $overrides
     * @return array{id: int, lots: list<int>}
     */
    private function createTender(User $actor, TradeOrganization $agency, ?array $lots = null, array $overrides = []): array
    {
        Sanctum::actingAs($actor);

        $response = $this->postJson('/api/v1/trade/tenders', array_merge([
            'organization_id' => $agency->id,
            'title' => 'Relief supplies '.uniqid(),
            'description' => 'Framework procurement for relief camps.',
            'method' => TradeTender::METHOD_OPEN,
            'category' => 'humanitarian',
            'budget' => 500_000,
            'currency' => 'ATT',
            'submission_deadline_at' => now()->addDays(10)->toIso8601String(),
            'opening_at' => now()->addDays(11)->toIso8601String(),
            'evaluation_method' => TradeTender::EVALUATION_WEIGHTED,
            'evaluation_criteria' => ['technical' => 60, 'price' => 40],
            'lots' => $lots ?? [
                ['lot_no' => 1, 'title' => 'Wool blankets', 'quantity' => 100, 'unit' => 'piece', 'budget' => 300_000],
                ['lot_no' => 2, 'title' => 'Mosquito nets', 'quantity' => 200, 'unit' => 'piece', 'budget' => 200_000],
            ],
        ], $overrides))->assertCreated();

        return [
            'id' => (int) $response->json('data.id'),
            'lots' => collect($response->json('data.lots'))->pluck('id')->map(fn ($id) => (int) $id)->all(),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $items
     */
    private function placeBid(User $supplierUser, TradeOrganization $supplierOrg, int $tenderId, array $items): int
    {
        Sanctum::actingAs($supplierUser);

        return (int) $this->postJson("/api/v1/trade/tenders/{$tenderId}/bids", [
            'organization_id' => $supplierOrg->id,
            'lead_time_days' => 14,
            'items' => $items,
        ])->assertCreated()->json('data.id');
    }

    public function test_tender_lifecycle_seals_bids_until_opening_and_awards_a_government_order(): void
    {
        $agencyOwner = User::factory()->create();
        $procurement = User::factory()->create();
        $approver = User::factory()->create();
        $committee = User::factory()->create();
        $finance = User::factory()->create();

        $agency = $this->agency($agencyOwner);
        $this->addMember($agency, $procurement, TradeOrganizationMember::ROLE_PROCUREMENT);
        $this->addMember($agency, $approver, TradeOrganizationMember::ROLE_APPROVER);
        $this->addMember($agency, $committee, TradeOrganizationMember::ROLE_VIEWER, [
            TradeOrganizationMember::CAPABILITY_COMMITTEE => true,
        ]);
        $this->addMember($agency, $finance, TradeOrganizationMember::ROLE_FINANCE);

        $supplierAUser = User::factory()->create();
        $supplierBUser = User::factory()->create();
        $supplierA = $this->organization($supplierAUser);
        $supplierB = $this->organization($supplierBUser);

        $tender = $this->createTender($procurement, $agency);
        $tenderId = $tender['id'];
        [$lotOne, $lotTwo] = $tender['lots'];

        $this->postJson("/api/v1/trade/tenders/{$tenderId}/publish")->assertForbidden();

        Sanctum::actingAs($approver);
        $this->postJson("/api/v1/trade/tenders/{$tenderId}/publish")
            ->assertOk()
            ->assertJsonPath('data.status', TradeTender::STATUS_PUBLISHED);

        $bidA = $this->placeBid($supplierAUser, $supplierA, $tenderId, [
            ['lot_id' => $lotOne, 'quantity' => 100, 'unit_price' => 1_000],
            ['lot_id' => $lotTwo, 'quantity' => 200, 'unit_price' => 500],
        ]);
        $bidB = $this->placeBid($supplierBUser, $supplierB, $tenderId, [
            ['lot_id' => $lotOne, 'quantity' => 100, 'unit_price' => 1_200],
            ['lot_id' => $lotTwo, 'quantity' => 200, 'unit_price' => 600],
        ]);

        $this->assertDatabaseHas('trade_tender_bids', [
            'id' => $bidA,
            'status' => TradeTenderBid::STATUS_DRAFT,
            'total_amount' => 200_000,
        ]);
        $this->assertDatabaseHas('trade_tender_bids', [
            'id' => $bidB,
            'total_amount' => 240_000,
        ]);

        Sanctum::actingAs($supplierAUser);
        $this->getJson("/api/v1/trade/tender-bids/{$bidB}")->assertForbidden();
        $this->postJson("/api/v1/trade/tender-bids/{$bidA}/submit")->assertOk()
            ->assertJsonPath('data.status', TradeTenderBid::STATUS_SUBMITTED);

        Sanctum::actingAs($supplierBUser);
        $this->postJson("/api/v1/trade/tender-bids/{$bidB}/submit")->assertOk();

        Sanctum::actingAs($procurement);
        $this->getJson("/api/v1/trade/tenders/{$tenderId}/bids")->assertForbidden();

        $this->travelTo(now()->addDays(11)->addMinute());

        $this->postJson("/api/v1/trade/tenders/{$tenderId}/open")
            ->assertOk()
            ->assertJsonPath('data.status', TradeTender::STATUS_EVALUATING)
            ->assertJsonPath('data.is_opened', true)
            ->assertJsonPath('data.sealed', false);

        $this->assertDatabaseHas('trade_tenders', [
            'id' => $tenderId,
            'status' => TradeTender::STATUS_EVALUATING,
        ]);

        $this->getJson("/api/v1/trade/tenders/{$tenderId}/bids")
            ->assertOk()
            ->assertJsonCount(2, 'data');

        Sanctum::actingAs($committee);
        $this->postJson("/api/v1/trade/tenders/{$tenderId}/evaluations", [
            'bid_id' => $bidA,
            'technical_score' => 80,
            'financial_score' => 100,
            'comments' => 'Compliant but slower delivery.',
        ])->assertCreated();

        $this->postJson("/api/v1/trade/tenders/{$tenderId}/evaluations", [
            'bid_id' => $bidB,
            'technical_score' => 95,
            'financial_score' => 90,
        ])->assertCreated();

        $this->assertDatabaseHas('trade_tender_bids', [
            'id' => $bidA,
            'total_score' => 88,
        ]);
        $this->assertDatabaseHas('trade_tender_bids', [
            'id' => $bidB,
            'total_score' => 93,
        ]);

        Sanctum::actingAs($approver);
        $award = $this->postJson("/api/v1/trade/tenders/{$tenderId}/award", ['bid_id' => $bidB])
            ->assertOk()
            ->assertJsonPath('data.tender.status', TradeTender::STATUS_AWARDED)
            ->assertJsonPath('data.tender.awarded_bid_id', $bidB)
            ->assertJsonPath('data.contract.type', TradeContract::TYPE_TENDER_AWARD)
            ->assertJsonPath('data.contract.value', 240_000)
            ->assertJsonPath('data.order.mode', TradeOrder::MODE_G2B)
            ->assertJsonPath('data.order.status', TradeOrder::STATUS_PENDING_APPROVAL)
            ->assertJsonPath('data.order.escrow_status', TradeOrder::ESCROW_NONE)
            ->assertJsonPath('data.order.commission_amount', 0);

        $orderId = (int) $award->json('data.order.id');

        $this->assertDatabaseHas('trade_tender_bids', ['id' => $bidB, 'status' => TradeTenderBid::STATUS_WON]);
        $this->assertDatabaseHas('trade_tender_bids', ['id' => $bidA, 'status' => TradeTenderBid::STATUS_LOST]);
        $this->assertDatabaseCount('trade_orders', 1);
        $this->assertDatabaseCount('trade_escrow_holds', 0);

        $this->postJson("/api/v1/trade/orders/{$orderId}/approve")
            ->assertOk()
            ->assertJsonPath('data.status', TradeOrder::STATUS_PROCESSING)
            ->assertJsonPath('data.is_government', true);

        Sanctum::actingAs($supplierBUser);

        $this->postJson("/api/v1/trade/orders/{$orderId}/ready-to-ship")
            ->assertOk()
            ->assertJsonPath('data.status', TradeOrder::STATUS_READY_TO_SHIP);

        $shipmentId = (int) $this->postJson("/api/v1/trade/orders/{$orderId}/shipments", [
            'carrier' => 'Myanmar Rail',
            'mode' => 'land',
            'tracking_number' => 'TRK-'.uniqid(),
        ])->assertCreated()->json('data.id');

        $this->postJson("/api/v1/trade/shipments/{$shipmentId}/status", ['status' => 'in_transit'])
            ->assertOk();
        $this->assertDatabaseHas('trade_orders', ['id' => $orderId, 'status' => TradeOrder::STATUS_SHIPPED]);

        $this->postJson("/api/v1/trade/shipments/{$shipmentId}/status", ['status' => 'delivered'])
            ->assertOk();
        $this->assertDatabaseHas('trade_orders', ['id' => $orderId, 'status' => TradeOrder::STATUS_DELIVERED]);

        Sanctum::actingAs($procurement);

        $this->postJson("/api/v1/trade/orders/{$orderId}/complete")->assertUnprocessable();

        $this->postJson("/api/v1/trade/orders/{$orderId}/grn", ['note' => 'All 300 units received in good order.'])
            ->assertOk()
            ->assertJsonPath('data.status', TradeOrder::STATUS_DELIVERED);

        $this->assertNotNull(
            TradeOrder::query()->whereKey($orderId)->value('grn_recorded_at'),
            'The GRN timestamp should be recorded.',
        );

        Sanctum::actingAs($finance);

        $this->postJson("/api/v1/trade/orders/{$orderId}/treasury-payment", [
            'treasury_reference' => 'TREAS-'.uniqid(),
        ])
            ->assertOk()
            ->assertJsonPath('data.payment_status', TradeOrder::PAYMENT_EXTERNAL);

        Sanctum::actingAs($procurement);

        $this->postJson("/api/v1/trade/orders/{$orderId}/complete")
            ->assertOk()
            ->assertJsonPath('data.status', TradeOrder::STATUS_COMPLETED);

        $this->assertDatabaseCount('wallet_transactions', 0);

        $this->assertDatabaseHas('trade_audit_events', [
            'subject_type' => TradeTender::class,
            'subject_id' => $tenderId,
            'action' => 'tender.awarded',
        ]);
        $this->assertDatabaseHas('trade_audit_events', [
            'subject_type' => TradeOrder::class,
            'subject_id' => $orderId,
            'action' => 'order.grn_recorded',
        ]);
        $this->assertDatabaseHas('trade_audit_events', [
            'subject_type' => TradeOrder::class,
            'subject_id' => $orderId,
            'action' => 'order.treasury_paid',
        ]);
    }

    public function test_bid_bond_must_be_verified_before_submission(): void
    {
        $agencyOwner = User::factory()->create();
        $procurement = User::factory()->create();
        $approver = User::factory()->create();

        $agency = $this->agency($agencyOwner);
        $this->addMember($agency, $procurement, TradeOrganizationMember::ROLE_PROCUREMENT);
        $this->addMember($agency, $approver, TradeOrganizationMember::ROLE_APPROVER);

        $supplierUser = User::factory()->create();
        $supplier = $this->organization($supplierUser);

        $tender = $this->createTender($procurement, $agency, null, [
            'requires_bid_bond' => true,
            'bid_bond_amount' => 50_000,
        ]);

        Sanctum::actingAs($approver);
        $this->postJson("/api/v1/trade/tenders/{$tender['id']}/publish")->assertOk();

        Sanctum::actingAs($supplierUser);

        $bidId = (int) $this->postJson("/api/v1/trade/tenders/{$tender['id']}/bids", [
            'organization_id' => $supplier->id,
            'items' => [
                ['lot_id' => $tender['lots'][0], 'quantity' => 100, 'unit_price' => 1_000],
                ['lot_id' => $tender['lots'][1], 'quantity' => 200, 'unit_price' => 500],
            ],
        ])
            ->assertCreated()
            ->assertJsonPath('data.bid_bond_status', TradeTenderBid::BOND_REQUIRED)
            ->json('data.id');

        $this->assertFieldError(
            $this->postJson("/api/v1/trade/tender-bids/{$bidId}/submit"),
            'bid_bond',
        );

        $this->postJson("/api/v1/trade/tender-bids/{$bidId}/bond")->assertForbidden();

        Sanctum::actingAs($procurement);

        $this->postJson("/api/v1/trade/tender-bids/{$bidId}/bond")
            ->assertOk()
            ->assertJsonPath('data.bid_bond_status', TradeTenderBid::BOND_VERIFIED);

        Sanctum::actingAs($supplierUser);

        $this->postJson("/api/v1/trade/tender-bids/{$bidId}/submit")
            ->assertOk()
            ->assertJsonPath('data.status', TradeTenderBid::STATUS_SUBMITTED);
    }

    public function test_tender_publication_guards_the_agency_and_the_approver(): void
    {
        $owner = User::factory()->create();
        $agency = $this->agency($owner);

        $tender = $this->createTender($owner, $agency);

        $this->assertFieldError(
            $this->postJson("/api/v1/trade/tenders/{$tender['id']}/publish"),
            'approver',
        );

        $companyOwner = User::factory()->create();
        $company = $this->organization($companyOwner);

        Sanctum::actingAs($companyOwner);
        $this->postJson('/api/v1/trade/tenders', [
            'organization_id' => $company->id,
            'title' => 'Not a public tender',
            'submission_deadline_at' => now()->addDays(5)->toIso8601String(),
            'opening_at' => now()->addDays(6)->toIso8601String(),
            'lots' => [
                ['title' => 'Widgets', 'quantity' => 10],
            ],
        ])->assertStatus(422);
    }

    public function test_tender_requires_balanced_evaluation_criteria(): void
    {
        $owner = User::factory()->create();
        $agency = $this->agency($owner);

        Sanctum::actingAs($owner);

        $this->assertFieldError(
            $this->postJson('/api/v1/trade/tenders', [
                'organization_id' => $agency->id,
                'title' => 'Unbalanced weights',
                'submission_deadline_at' => now()->addDays(5)->toIso8601String(),
                'opening_at' => now()->addDays(6)->toIso8601String(),
                'evaluation_method' => TradeTender::EVALUATION_WEIGHTED,
                'evaluation_criteria' => ['technical' => 70, 'price' => 20],
                'lots' => [
                    ['title' => 'Widgets', 'quantity' => 10],
                ],
            ]),
            'evaluation_criteria',
        );
    }
}
