<?php

namespace Tests\Feature;

use App\Modules\Memberships\Models\LoyaltyAccount;
use App\Modules\Trade\Models\TradeContract;
use App\Modules\Trade\Models\TradeDispute;
use App\Modules\Trade\Models\TradeEscrowHold;
use App\Modules\Trade\Models\TradeOrder;
use App\Modules\Trade\Models\TradeOrganization;
use App\Modules\Trade\Models\TradeOrganizationMember;
use App\Modules\Trade\Models\TradeQuote;
use App\Modules\Trade\Models\TradeRfq;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TradeOrderTest extends TestCase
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

    private function fundWallet(User $user, int $amount): void
    {
        app(WalletService::class)->credit($user, $amount, WalletTransaction::REASON_TOPUP);
    }

    private function balance(User $user): int
    {
        return (int) ($user->wallet()->value('balance') ?? 0);
    }

    /**
     * @return array{order_id: int, quote_id: int, total: int, buyer_org: TradeOrganization, seller_org: TradeOrganization}
     */
    private function awardOrder(
        User $buyer,
        User $supplier,
        ?TradeOrganization $buyerOrg = null,
        ?TradeOrganization $supplierOrg = null,
        int $quantity = 100,
        int $unitPrice = 64000,
    ): array {
        $buyerOrg ??= $this->organization($buyer);
        $supplierOrg ??= $this->organization($supplier);

        $rfq = TradeRfq::query()->create([
            'buyer_org_id' => $buyerOrg->id,
            'buyer_user_id' => $buyer->id,
            'title' => 'Rice procurement '.uniqid(),
            'category' => 'agriculture',
            'currency' => 'MMK',
            'currency_exponent' => 0,
            'visibility' => TradeRfq::VISIBILITY_PUBLIC,
            'status' => TradeRfq::STATUS_OPEN,
            'deadline_at' => now()->addDays(14),
        ]);

        Sanctum::actingAs($supplier);

        $quoteId = (int) $this->postJson("/api/v1/trade/rfqs/{$rfq->id}/quotes", [
            'organization_id' => $supplierOrg->id,
            'lead_time_days' => 7,
            'items' => [
                ['name' => 'Emata rice', 'quantity' => $quantity, 'unit' => 'bag', 'unit_price' => $unitPrice],
            ],
        ])->assertCreated()->json('data.id');

        $this->postJson("/api/v1/trade/quotes/{$quoteId}/send")->assertOk();

        Sanctum::actingAs($buyer);

        $orderId = (int) $this->postJson("/api/v1/trade/quotes/{$quoteId}/accept")
            ->assertOk()
            ->assertJsonPath('data.status', TradeQuote::STATUS_ACCEPTED)
            ->json('data.order.id');

        return [
            'order_id' => $orderId,
            'quote_id' => $quoteId,
            'total' => $quantity * $unitPrice,
            'buyer_org' => $buyerOrg,
            'seller_org' => $supplierOrg,
        ];
    }

    private function fundOrder(User $buyer, int $orderId): TestResponse
    {
        return $this->postJson("/api/v1/trade/orders/{$orderId}/escrow/fund")->assertOk();
    }

    public function test_awarding_a_quote_creates_a_single_order_with_escrow_and_contract(): void
    {
        config(['atutu.trades.orders.contract_threshold' => 1]);

        $buyer = User::factory()->create();
        $supplier = User::factory()->create();

        $award = $this->awardOrder($buyer, $supplier);
        $orderId = $award['order_id'];

        $this->assertDatabaseCount('trade_orders', 1);
        $this->assertDatabaseHas('trade_orders', [
            'id' => $orderId,
            'quote_id' => $award['quote_id'],
            'mode' => TradeOrder::MODE_B2B,
            'status' => TradeOrder::STATUS_PENDING_PAYMENT,
            'payment_status' => TradeOrder::PAYMENT_UNPAID,
            'escrow_status' => TradeOrder::ESCROW_NONE,
            'total' => $award['total'],
            'commission_bps' => 300,
            'commission_amount' => intdiv($award['total'] * 300, 10000),
        ]);

        $this->assertDatabaseHas('trade_escrow_holds', [
            'order_id' => $orderId,
            'amount' => $award['total'],
            'status' => TradeEscrowHold::STATUS_PENDING,
        ]);

        $this->assertDatabaseHas('trade_contracts', [
            'source_type' => 'order',
            'source_id' => $orderId,
            'status' => TradeContract::STATUS_PENDING_SIGNATURE,
        ]);

        $this->assertDatabaseHas('trade_order_items', [
            'order_id' => $orderId,
            'line_total' => $award['total'],
        ]);

        $this->getJson("/api/v1/trade/orders/{$orderId}")
            ->assertOk()
            ->assertJsonPath('data.escrow.amount', $award['total'])
            ->assertJsonPath('data.contract.status', TradeContract::STATUS_PENDING_SIGNATURE);
    }

    public function test_escrow_funding_and_acceptance_move_balances_through_the_ledger(): void
    {
        $buyer = User::factory()->create();
        $supplier = User::factory()->create();
        $this->fundWallet($buyer, 50_000_000);

        $award = $this->awardOrder($buyer, $supplier);
        $orderId = $award['order_id'];
        $total = $award['total'];
        $commission = intdiv($total * 300, 10000);
        $net = $total - $commission;

        $this->fundOrder($buyer, $orderId)
            ->assertJsonPath('data.status', TradeOrder::STATUS_FUNDED)
            ->assertJsonPath('data.escrow.status', TradeEscrowHold::STATUS_FUNDED);

        $this->assertSame(50_000_000 - $total, $this->balance($buyer));
        $this->assertSame($total, (int) app(WalletService::class)->system(WalletService::ACCOUNT_TRADE_CLEARING)->balance);

        Sanctum::actingAs($supplier);

        $this->postJson("/api/v1/trade/orders/{$orderId}/processing")
            ->assertOk()
            ->assertJsonPath('data.status', TradeOrder::STATUS_PROCESSING);
        $this->postJson("/api/v1/trade/orders/{$orderId}/ready-to-ship")
            ->assertOk()
            ->assertJsonPath('data.status', TradeOrder::STATUS_READY_TO_SHIP);

        $shipmentId = (int) $this->postJson("/api/v1/trade/orders/{$orderId}/shipments", [
            'carrier' => 'Evergreen',
            'mode' => 'sea',
            'tracking_number' => 'TRK-'.uniqid(),
        ])->assertCreated()->json('data.id');

        $this->postJson("/api/v1/trade/shipments/{$shipmentId}/status", ['status' => 'in_transit'])
            ->assertOk()
            ->assertJsonPath('data.status', 'in_transit');

        $this->assertDatabaseHas('trade_orders', [
            'id' => $orderId,
            'status' => TradeOrder::STATUS_SHIPPED,
        ]);

        Sanctum::actingAs($buyer);

        $this->postJson("/api/v1/trade/orders/{$orderId}/confirm-delivery")
            ->assertOk()
            ->assertJsonPath('data.status', TradeOrder::STATUS_DELIVERED);

        $this->postJson("/api/v1/trade/orders/{$orderId}/accept")
            ->assertOk()
            ->assertJsonPath('data.status', TradeOrder::STATUS_COMPLETED)
            ->assertJsonPath('data.escrow_status', TradeOrder::ESCROW_RELEASED)
            ->assertJsonPath('data.escrow.status', TradeEscrowHold::STATUS_RELEASED);

        $this->assertSame($net, $this->balance($supplier));
        $this->assertSame(0, (int) app(WalletService::class)->system(WalletService::ACCOUNT_TRADE_CLEARING)->balance);
        $this->assertSame($commission, (int) app(WalletService::class)->system(WalletService::ACCOUNT_PLATFORM_REVENUE)->balance);

        $this->assertDatabaseHas('wallet_transactions', [
            'reason' => WalletTransaction::REASON_TRADE_ESCROW_FUND,
            'amount' => $total,
        ]);
        $this->assertDatabaseHas('wallet_transactions', [
            'reason' => WalletTransaction::REASON_TRADE_ESCROW_RELEASE,
            'amount' => $net,
        ]);
        $this->assertDatabaseHas('wallet_transactions', [
            'reason' => WalletTransaction::REASON_TRADE_COMMISSION,
            'amount' => $commission,
        ]);

        $this->assertDatabaseHas('trade_audit_events', [
            'subject_type' => TradeOrder::class,
            'subject_id' => $orderId,
            'action' => 'order.funded',
        ]);

        $loyalty = LoyaltyAccount::query()->where('user_id', $buyer->id)->firstOrFail();
        $this->assertSame(intdiv($total, 1000), (int) $loyalty->points_balance);
        $this->assertSame($total, (int) $loyalty->lifetime_spend);
        $this->assertSame(0, (int) LoyaltyAccount::query()->where('user_id', $supplier->id)->value('points_balance'));
    }

    public function test_partial_releases_reconcile_the_final_commission_exactly(): void
    {
        $buyer = User::factory()->create();
        $supplier = User::factory()->create();
        $this->fundWallet($buyer, 50_000_000);

        $award = $this->awardOrder($buyer, $supplier);
        $orderId = $award['order_id'];
        $total = $award['total'];
        $commission = intdiv($total * 300, 10000);

        $this->fundOrder($buyer, $orderId);

        $half = intdiv($total, 2);

        $first = $this->postJson("/api/v1/trade/orders/{$orderId}/escrow/release", ['amount' => $half])
            ->assertOk()
            ->assertJsonPath('data.escrow.status', TradeEscrowHold::STATUS_PARTIALLY_RELEASED);

        $firstCommission = intdiv($half * 300, 10000);
        $this->assertSame($firstCommission, (int) $first->json('meta.commission'));
        $this->assertSame(0, (int) LoyaltyAccount::query()->where('user_id', $buyer->id)->value('points_balance'));

        $second = $this->postJson("/api/v1/trade/orders/{$orderId}/escrow/release")
            ->assertOk()
            ->assertJsonPath('data.status', TradeOrder::STATUS_COMPLETED)
            ->assertJsonPath('data.escrow.status', TradeEscrowHold::STATUS_RELEASED);

        $this->assertSame($commission - $firstCommission, (int) $second->json('meta.commission'));

        $this->assertDatabaseHas('trade_escrow_holds', [
            'order_id' => $orderId,
            'status' => TradeEscrowHold::STATUS_RELEASED,
            'released_amount' => $total,
            'refunded_amount' => 0,
        ]);

        $this->assertSame($total - $commission, $this->balance($supplier));
        $this->assertSame($commission, (int) app(WalletService::class)->system(WalletService::ACCOUNT_PLATFORM_REVENUE)->balance);
        $this->assertSame(0, (int) app(WalletService::class)->system(WalletService::ACCOUNT_TRADE_CLEARING)->balance);

        $loyalty = LoyaltyAccount::query()->where('user_id', $buyer->id)->firstOrFail();
        $this->assertSame(intdiv($total, 1000), (int) $loyalty->points_balance);
        $this->assertSame($total, (int) $loyalty->lifetime_spend);
    }

    public function test_cancelling_before_and_after_funding_settles_the_hold(): void
    {
        $buyer = User::factory()->create();
        $supplier = User::factory()->create();
        $this->fundWallet($buyer, 50_000_000);

        $first = $this->awardOrder($buyer, $supplier);

        $this->postJson("/api/v1/trade/orders/{$first['order_id']}/cancel", ['reason' => 'Changed my mind'])
            ->assertOk()
            ->assertJsonPath('data.status', TradeOrder::STATUS_CANCELLED);

        $this->assertDatabaseHas('trade_escrow_holds', [
            'order_id' => $first['order_id'],
            'status' => TradeEscrowHold::STATUS_REFUNDED,
        ]);
        $this->assertSame(50_000_000, $this->balance($buyer));

        $second = $this->awardOrder($buyer, $supplier);
        $this->fundOrder($buyer, $second['order_id']);
        $this->assertSame(50_000_000 - $second['total'], $this->balance($buyer));

        Sanctum::actingAs($supplier);
        $this->postJson("/api/v1/trade/orders/{$second['order_id']}/cancel")->assertForbidden();

        Sanctum::actingAs($buyer);
        $this->postJson("/api/v1/trade/orders/{$second['order_id']}/cancel", ['reason' => 'Out of stock'])
            ->assertOk()
            ->assertJsonPath('data.status', TradeOrder::STATUS_CANCELLED)
            ->assertJsonPath('data.escrow_status', TradeOrder::ESCROW_REFUNDED);

        $this->assertSame(50_000_000, $this->balance($buyer));
        $this->assertSame(0, (int) app(WalletService::class)->system(WalletService::ACCOUNT_TRADE_CLEARING)->balance);
    }

    public function test_dispute_freezes_escrow_and_split_resolution_settles_both_sides(): void
    {
        $buyer = User::factory()->create();
        $supplier = User::factory()->create();
        $this->fundWallet($buyer, 50_000_000);

        $award = $this->awardOrder($buyer, $supplier);
        $orderId = $award['order_id'];
        $total = $award['total'];
        $commission = intdiv($total * 300, 10000);

        $this->fundOrder($buyer, $orderId);

        $disputeId = (int) $this->postJson("/api/v1/trade/orders/{$orderId}/disputes", [
            'reason_code' => TradeDispute::REASON_QUALITY,
            'description' => 'Moisture level above spec.',
            'claimed_amount' => 1_000_000,
        ])
            ->assertCreated()
            ->assertJsonPath('data.status', TradeDispute::STATUS_OPEN)
            ->json('data.id');

        $this->assertDatabaseHas('trade_orders', [
            'id' => $orderId,
            'status' => TradeOrder::STATUS_DISPUTED,
            'escrow_status' => TradeOrder::ESCROW_FROZEN,
        ]);
        $this->assertDatabaseHas('trade_escrow_holds', [
            'order_id' => $orderId,
            'status' => TradeEscrowHold::STATUS_FROZEN,
        ]);

        $this->postJson("/api/v1/trade/disputes/{$disputeId}/evidence", [
            'type' => 'text',
            'body' => 'Lab report attached separately.',
        ])->assertCreated();

        $this->postJson("/api/v1/trade/orders/{$orderId}/disputes", [
            'reason_code' => TradeDispute::REASON_QUANTITY,
        ])->assertUnprocessable();

        $admin = User::factory()->admin()->create();
        Sanctum::actingAs($admin);

        $refund = 1_000_000;

        $this->postJson("/api/v1/trade/disputes/{$disputeId}/resolve", [
            'resolution' => 'split',
            'refund_amount' => $refund,
            'resolution_note' => 'Split settlement agreed.',
        ])
            ->assertOk()
            ->assertJsonPath('data.status', TradeDispute::STATUS_RESOLVED_SPLIT)
            ->assertJsonPath('data.resolution', 'split')
            ->assertJsonPath('data.resolved_by', $admin->id);

        $this->assertSame(50_000_000 - $total + $refund, $this->balance($buyer));
        $this->assertSame($total - $refund - $commission, $this->balance($supplier));
        $this->assertSame($commission, (int) app(WalletService::class)->system(WalletService::ACCOUNT_PLATFORM_REVENUE)->balance);
        $this->assertSame(0, (int) app(WalletService::class)->system(WalletService::ACCOUNT_TRADE_CLEARING)->balance);

        $this->assertDatabaseHas('trade_escrow_holds', [
            'order_id' => $orderId,
            'status' => TradeEscrowHold::STATUS_RELEASED,
            'released_amount' => $total - $refund,
            'refunded_amount' => $refund,
        ]);
        $this->assertDatabaseHas('trade_escrow_entries', [
            'hold_id' => TradeEscrowHold::query()->where('order_id', $orderId)->value('id'),
            'type' => 'refund',
            'amount' => $refund,
        ]);
        $this->assertDatabaseHas('trade_audit_events', [
            'subject_type' => TradeDispute::class,
            'subject_id' => $disputeId,
            'action' => 'dispute.resolved',
        ]);
    }

    public function test_contracts_activate_only_after_both_sides_sign(): void
    {
        config(['atutu.trades.orders.contract_threshold' => 1]);

        $buyer = User::factory()->create();
        $supplier = User::factory()->create();

        $award = $this->awardOrder($buyer, $supplier);
        $contractId = (int) $this->getJson("/api/v1/trade/orders/{$award['order_id']}")
            ->assertOk()
            ->json('data.contract.id');

        Sanctum::actingAs($buyer);

        $this->postJson("/api/v1/trade/contracts/{$contractId}/sign", ['signer_name' => 'Daw Mya'])
            ->assertOk()
            ->assertJsonPath('data.status', TradeContract::STATUS_PENDING_SIGNATURE)
            ->assertJsonPath('data.buyer_signer_name', 'Daw Mya');

        $this->postJson("/api/v1/trade/contracts/{$contractId}/sign")->assertUnprocessable();

        $stranger = User::factory()->create();
        Sanctum::actingAs($stranger);
        $this->postJson("/api/v1/trade/contracts/{$contractId}/sign")->assertForbidden();

        Sanctum::actingAs($supplier);

        $contract = $this->postJson("/api/v1/trade/contracts/{$contractId}/sign", ['signer_name' => 'U Aung'])
            ->assertOk()
            ->assertJsonPath('data.status', TradeContract::STATUS_ACTIVE)
            ->assertJsonPath('data.is_fully_signed', true)
            ->assertJsonPath('data.seller_signer_name', 'U Aung');

        $this->assertSame(64, strlen((string) $contract->json('data.signature_hash')));

        Sanctum::actingAs($buyer);

        $manualId = (int) $this->postJson('/api/v1/trade/contracts', [
            'buyer_org_id' => $award['buyer_org']->id,
            'seller_org_id' => $award['seller_org']->id,
            'type' => 'framework',
            'currency' => 'MMK',
            'value' => 1_000_000,
            'terms' => 'Annual supply framework.',
        ])->assertCreated()->json('data.id');

        Sanctum::actingAs($buyer);

        $this->postJson("/api/v1/trade/contracts/{$manualId}/terminate", ['reason' => 'Renegotiated'])
            ->assertOk()
            ->assertJsonPath('data.status', TradeContract::STATUS_TERMINATED);
    }

    public function test_order_endpoints_enforce_participant_and_role_access(): void
    {
        $buyer = User::factory()->create();
        $supplier = User::factory()->create();
        $this->fundWallet($buyer, 50_000_000);

        $award = $this->awardOrder($buyer, $supplier);
        $orderId = $award['order_id'];

        $stranger = User::factory()->create();
        Sanctum::actingAs($stranger);
        $this->getJson("/api/v1/trade/orders/{$orderId}")->assertForbidden();
        $this->getJson('/api/v1/trade/orders')->assertOk()->assertJsonCount(0, 'data');

        Sanctum::actingAs($supplier);
        $this->postJson("/api/v1/trade/orders/{$orderId}/escrow/fund")->assertForbidden();

        $this->getJson('/api/v1/trade/orders?role=selling')
            ->assertOk()
            ->assertJsonPath('data.0.id', $orderId);

        Sanctum::actingAs($buyer);
        $this->postJson("/api/v1/trade/orders/{$orderId}/escrow/fund")->assertOk();

        $this->getJson('/api/v1/trade/orders?role=buying')
            ->assertOk()
            ->assertJsonPath('data.0.id', $orderId)
            ->assertJsonPath('data.0.escrow.status', TradeEscrowHold::STATUS_FUNDED);
    }

    public function test_delivered_orders_can_be_reviewed_once_and_replied_to(): void
    {
        $buyer = User::factory()->create();
        $supplier = User::factory()->create();

        $award = $this->awardOrder($buyer, $supplier);
        $orderId = $award['order_id'];

        TradeOrder::query()->whereKey($orderId)->update(['status' => TradeOrder::STATUS_DELIVERED]);

        Sanctum::actingAs($buyer);

        $reviewId = (int) $this->postJson("/api/v1/trade/orders/{$orderId}/reviews", [
            'rating' => 5,
            'quality_rating' => 5,
            'communication_rating' => 4,
            'body' => 'Rice arrived on time and matched the sample.',
        ])
            ->assertCreated()
            ->assertJsonPath('data.rating', 5)
            ->json('data.id');

        $this->assertFieldError(
            $this->postJson("/api/v1/trade/orders/{$orderId}/reviews", ['rating' => 4]),
            'order',
        );

        $sellerOrg = TradeOrganization::query()->findOrFail($award['seller_org']->id);
        $this->assertSame(1, (int) $sellerOrg->rating_count);
        $this->assertSame(5.0, (float) $sellerOrg->rating_avg);

        Sanctum::actingAs($supplier);

        $this->postJson("/api/v1/trade/reviews/{$reviewId}/reply", ['body' => 'Thank you for the order.'])
            ->assertOk()
            ->assertJsonPath('data.reply_body', 'Thank you for the order.');

        $this->assertFieldError(
            $this->postJson("/api/v1/trade/reviews/{$reviewId}/reply", ['body' => 'Again']),
            'review',
        );

        Sanctum::actingAs($buyer);

        $this->postJson("/api/v1/trade/reviews/{$reviewId}/reply", ['body' => 'Not allowed'])
            ->assertForbidden();

        $this->getJson("/api/v1/trade/suppliers/{$award['seller_org']->id}/reviews")
            ->assertOk()
            ->assertJsonPath('data.0.id', $reviewId)
            ->assertJsonPath('data.0.reply_body', 'Thank you for the order.');

        Sanctum::actingAs(User::factory()->admin()->create());

        $this->postJson("/api/v1/trade/reviews/{$reviewId}/hide", ['reason' => 'Policy violation'])
            ->assertOk()
            ->assertJsonPath('data.is_hidden', true);

        $this->getJson("/api/v1/trade/suppliers/{$award['seller_org']->id}/reviews")
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $sellerOrg->refresh();
        $this->assertSame(0, (int) $sellerOrg->rating_count);
    }

    public function test_reconciliation_command_accepts_a_balanced_ledger(): void
    {
        $buyer = User::factory()->create();
        $supplier = User::factory()->create();
        $this->fundWallet($buyer, 50_000_000);

        $award = $this->awardOrder($buyer, $supplier);
        $this->fundOrder($buyer, $award['order_id']);

        Sanctum::actingAs($buyer);
        $this->postJson("/api/v1/trade/orders/{$award['order_id']}/escrow/release")->assertOk();

        $this->assertSame(0, Artisan::call('trade:reconcile'));
    }
}
