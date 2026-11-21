<?php

namespace Tests\Feature;

use App\Modules\Trade\Models\TradeOrder;
use App\Modules\Trade\Models\TradeOrganization;
use App\Modules\Trade\Models\TradeOrganizationMember;
use App\Modules\Trade\Models\TradeRiskFlag;
use App\Modules\Trade\Models\TradeSanctionsEntry;
use App\Modules\Trade\Models\TradeScreeningResult;
use App\Modules\Trade\Services\RiskService;
use App\Modules\Trade\Services\SanctionsService;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TradeRiskComplianceTest extends TestCase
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

    private function entry(string $name, array $aliases = []): TradeSanctionsEntry
    {
        return TradeSanctionsEntry::query()->create([
            'name' => $name,
            'normalized_name' => TradeSanctionsEntry::normalize($name),
            'aliases' => $aliases === [] ? null : $aliases,
            'country_code' => 'MM',
            'list_source' => 'Test list',
            'reference' => 'REF-'.$name,
            'is_active' => true,
        ]);
    }

    private function order(TradeOrganization $buyer, TradeOrganization $seller, User $buyerUser, int $total = 100000): TradeOrder
    {
        return TradeOrder::query()->create([
            'number' => 'TO-'.uniqid(),
            'mode' => TradeOrder::MODE_B2B,
            'buyer_org_id' => $buyer->id,
            'seller_org_id' => $seller->id,
            'buyer_user_id' => $buyerUser->id,
            'currency' => 'ATT',
            'currency_exponent' => 0,
            'total' => $total,
            'subtotal' => $total,
            'balance_amount' => $total,
            'status' => TradeOrder::STATUS_PENDING_PAYMENT,
        ]);
    }

    public function test_screening_matches_normalized_names_and_aliases(): void
    {
        $admin = User::factory()->admin()->create();
        $owner = User::factory()->create();
        $organization = $this->organization($owner, ['name' => 'Acme Trading Co., Ltd']);

        $this->entry('ACME TRADING CO', ['Acme Holdings']);

        $result = app(SanctionsService::class)->screenOrganization($admin, $organization);

        $this->assertSame(TradeScreeningResult::STATUS_POTENTIAL, $result->status);
        $this->assertSame(90, $result->score);
        $this->assertNotNull($result->matched_entry_id);
    }

    public function test_screening_clears_unrelated_names(): void
    {
        $admin = User::factory()->admin()->create();
        $owner = User::factory()->create();
        $organization = $this->organization($owner, ['name' => 'Yangon Rice Exporters']);

        $this->entry('ACME TRADING CO');

        $result = app(SanctionsService::class)->screenOrganization($admin, $organization);

        $this->assertSame(TradeScreeningResult::STATUS_CLEAR, $result->status);
        $this->assertNull($result->matched_entry_id);
    }

    public function test_confirming_a_match_raises_a_critical_risk_flag(): void
    {
        $admin = User::factory()->admin()->create();
        $owner = User::factory()->create();
        $organization = $this->organization($owner, ['name' => 'Acme Trading Co., Ltd']);
        $entry = $this->entry('ACME TRADING CO');

        $service = app(SanctionsService::class);
        $result = $service->screenOrganization($admin, $organization);
        $service->review($admin, $result, TradeScreeningResult::STATUS_CONFIRMED, 'Verified against list');

        $flag = TradeRiskFlag::query()
            ->where('subject_type', $organization->getMorphClass())
            ->where('subject_id', $organization->id)
            ->where('signal', TradeRiskFlag::SIGNAL_SANCTIONS_MATCH)
            ->first();

        $this->assertNotNull($flag);
        $this->assertSame(TradeRiskFlag::SEVERITY_CRITICAL, $flag->severity);
        $this->assertSame($entry->id, $flag->details['matched_entry_id']);
        $this->assertSame(TradeScreeningResult::STATUS_CONFIRMED, $result->refresh()->status);
    }

    public function test_order_evaluation_flags_high_value_unverified_and_screening_matches(): void
    {
        config([
            'atutu.trades.risk.high_value_threshold' => 5000000,
            'atutu.trades.risk.new_counterparty_orders' => 1,
        ]);

        $admin = User::factory()->admin()->create();
        $buyerUser = User::factory()->create();
        $sellerUser = User::factory()->create();
        $buyer = $this->organization($buyerUser);
        $seller = $this->organization($sellerUser, [
            'name' => 'ACME TRADING CO',
            'verification_status' => TradeOrganization::VERIFICATION_UNVERIFIED,
        ]);

        $this->entry('ACME TRADING CO');

        $order = $this->order($buyer, $seller, $buyerUser, 9000000);

        $flags = app(RiskService::class)->evaluateOrder($admin, $order);

        $signals = $flags->pluck('signal')->all();
        $this->assertContains(TradeRiskFlag::SIGNAL_HIGH_VALUE, $signals);
        $this->assertContains(TradeRiskFlag::SIGNAL_UNVERIFIED_COUNTERPARTY, $signals);
        $this->assertContains(TradeRiskFlag::SIGNAL_SANCTIONS_MATCH, $signals);

        $second = app(RiskService::class)->evaluateOrder($admin, $order);
        $this->assertCount(0, $second);
    }

    public function test_admin_can_resolve_flags_and_manage_sanctions_entries(): void
    {
        $admin = User::factory()->admin()->create();
        $flag = TradeRiskFlag::query()->create([
            'subject_type' => 'trade_order',
            'subject_id' => 1,
            'signal' => TradeRiskFlag::SIGNAL_HIGH_VALUE,
            'severity' => TradeRiskFlag::SEVERITY_HIGH,
            'status' => TradeRiskFlag::STATUS_OPEN,
            'details' => ['total' => 123],
        ]);

        $this->actingAs($admin);

        $this->get(route('admin.trades.risk'))
            ->assertOk()
            ->assertSee('High value');

        $this->post(route('admin.trades.risk.resolve', $flag), [
            'status' => TradeRiskFlag::STATUS_CLEARED,
            'note' => 'Reviewed with treasury',
        ])->assertRedirect();

        $this->assertSame(TradeRiskFlag::STATUS_CLEARED, $flag->refresh()->status);

        $this->get(route('admin.trades.sanctions'))->assertOk()->assertSee('Add sanctions entry');

        $this->post(route('admin.trades.sanctions.store'), [
            'name' => 'Banned Export Co',
            'aliases' => 'BEC, Banned Exports',
            'country_code' => 'mm',
            'list_source' => 'Test list',
        ])->assertRedirect();

        $entry = TradeSanctionsEntry::query()->where('name', 'Banned Export Co')->firstOrFail();
        $this->assertSame('MM', $entry->country_code);
        $this->assertSame(['BEC', 'Banned Exports'], $entry->aliases);

        $this->post(route('admin.trades.sanctions.toggle', $entry))->assertRedirect();
        $this->assertFalse($entry->refresh()->is_active);
    }

    public function test_verification_approval_records_a_screening_result(): void
    {
        $admin = User::factory()->admin()->create();
        $owner = User::factory()->create();
        $organization = $this->organization($owner, [
            'name' => 'ACME TRADING CO',
            'verification_status' => TradeOrganization::VERIFICATION_PENDING,
        ]);

        $verification = $organization->verifications()->create([
            'level' => 'business',
            'status' => 'pending',
            'submitted_by' => $owner->id,
            'submitted_at' => now(),
        ]);

        $this->entry('ACME TRADING CO');

        app(\App\Modules\Trade\Services\VerificationService::class)->approve($admin, $verification);

        $this->assertDatabaseHas('trade_screening_results', [
            'subject_type' => $organization->getMorphClass(),
            'subject_id' => $organization->id,
            'status' => TradeScreeningResult::STATUS_POTENTIAL,
        ]);
    }
}
