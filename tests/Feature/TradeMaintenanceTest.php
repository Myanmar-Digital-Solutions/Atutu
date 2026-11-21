<?php

namespace Tests\Feature;

use App\Modules\Trade\Models\TradeAuditEvent;
use App\Modules\Trade\Models\TradeG2gAgreement;
use App\Modules\Trade\Models\TradeOrganization;
use App\Modules\Trade\Models\TradeOrganizationMember;
use App\Modules\Trade\Models\TradeTender;
use App\Modules\Trade\Models\TradeTenderBid;
use App\Modules\Trade\Services\TradeAuditService;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TradeMaintenanceTest extends TestCase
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

    private function tender(TradeOrganization $agency, User $creator, array $attributes = []): TradeTender
    {
        return TradeTender::query()->create(array_merge([
            'number' => 'TRD-'.strtoupper(uniqid()),
            'agency_org_id' => $agency->id,
            'created_by' => $creator->id,
            'title' => 'Tender '.uniqid(),
            'method' => TradeTender::METHOD_OPEN,
            'budget' => 100000,
            'currency' => 'ATT',
            'submission_deadline_at' => now()->subDay(),
            'opening_at' => now()->addDay(),
            'status' => TradeTender::STATUS_PUBLISHED,
        ], $attributes));
    }

    public function test_close_due_tenders_closes_only_elapsed_submissions(): void
    {
        $owner = User::factory()->create();
        $agency = $this->organization($owner, ['kind' => TradeOrganization::KIND_GOVERNMENT]);

        $due = $this->tender($agency, $owner, [
            'submission_deadline_at' => now()->subMinute(),
            'opening_at' => now()->addDay(),
        ]);
        $future = $this->tender($agency, $owner, [
            'submission_deadline_at' => now()->addDay(),
            'opening_at' => now()->addDays(2),
        ]);

        $this->artisan('trade:close-tenders')->assertExitCode(0);

        $this->assertSame(TradeTender::STATUS_CLOSED, $due->refresh()->status);
        $this->assertNotNull($due->closed_at);
        $this->assertSame(TradeTender::STATUS_PUBLISHED, $future->refresh()->status);
        $this->assertDatabaseHas('trade_audit_events', [
            'subject_type' => $due->getMorphClass(),
            'subject_id' => $due->id,
            'action' => 'tender.closed',
            'actor_user_id' => null,
        ]);
    }

    public function test_open_due_tenders_opens_bids_at_the_scheduled_time(): void
    {
        $owner = User::factory()->create();
        $supplierOwner = User::factory()->create();
        $agency = $this->organization($owner, ['kind' => TradeOrganization::KIND_GOVERNMENT]);
        $supplier = $this->organization($supplierOwner);

        $tender = $this->tender($agency, $owner, [
            'submission_deadline_at' => now()->subDay(),
            'opening_at' => now()->subMinute(),
            'status' => TradeTender::STATUS_CLOSED,
            'closed_at' => now()->subDay(),
        ]);

        $bid = TradeTenderBid::query()->create([
            'tender_id' => $tender->id,
            'supplier_org_id' => $supplier->id,
            'submitted_by' => $supplierOwner->id,
            'status' => TradeTenderBid::STATUS_SUBMITTED,
            'total_amount' => 90000,
            'submitted_at' => now()->subDays(2),
        ]);

        $this->artisan('trade:open-tenders')->assertExitCode(0);

        $tender->refresh();
        $this->assertSame(TradeTender::STATUS_EVALUATING, $tender->status);
        $this->assertNotNull($tender->opened_at);
        $this->assertNotNull($bid->refresh()->opened_at);
        $this->assertDatabaseHas('trade_audit_events', [
            'subject_type' => $tender->getMorphClass(),
            'subject_id' => $tender->id,
            'action' => 'tender.opened',
            'actor_user_id' => null,
        ]);
    }

    public function test_expire_agreements_expires_only_active_agreements_past_their_end(): void
    {
        $buyerOwner = User::factory()->create();
        $sellerOwner = User::factory()->create();
        $buyer = $this->organization($buyerOwner, ['kind' => TradeOrganization::KIND_GOVERNMENT]);
        $seller = $this->organization($sellerOwner, ['kind' => TradeOrganization::KIND_GOVERNMENT]);

        $agreement = fn (string $suffix, array $attributes) => TradeG2gAgreement::query()->create(array_merge([
            'number' => 'G2G-'.strtoupper(uniqid()),
            'buyer_agency_org_id' => $buyer->id,
            'seller_agency_org_id' => $seller->id,
            'title' => 'Framework '.$suffix,
            'currency' => 'ATT',
            'ceiling_amount' => 500000,
            'starts_at' => now()->subMonth(),
            'created_by' => $buyerOwner->id,
            'status' => TradeG2gAgreement::STATUS_ACTIVE,
        ], $attributes));

        $past = $agreement('past', ['ends_at' => now()->subDay()]);
        $future = $agreement('future', ['ends_at' => now()->addYear()]);
        $suspended = $agreement('suspended', [
            'ends_at' => now()->subDay(),
            'status' => TradeG2gAgreement::STATUS_SUSPENDED,
        ]);

        $this->artisan('trade:expire-agreements')->assertExitCode(0);

        $this->assertSame(TradeG2gAgreement::STATUS_EXPIRED, $past->refresh()->status);
        $this->assertSame(TradeG2gAgreement::STATUS_ACTIVE, $future->refresh()->status);
        $this->assertSame(TradeG2gAgreement::STATUS_SUSPENDED, $suspended->refresh()->status);
    }

    public function test_trade_audit_verification_detects_tampering(): void
    {
        $owner = User::factory()->create();
        $agency = $this->organization($owner, ['kind' => TradeOrganization::KIND_GOVERNMENT]);
        $tender = $this->tender($agency, $owner);

        $audit = app(TradeAuditService::class);
        $audit->record($tender, 'tender.created', $owner, $agency->id, null, $tender->status, null, ['lots' => 1]);
        $audit->record($tender, 'tender.published', $owner, $agency->id, TradeTender::STATUS_DRAFT, TradeTender::STATUS_PUBLISHED);

        $this->artisan('trade:verify-audit')->assertExitCode(0);

        TradeAuditEvent::query()
            ->where('action', 'tender.published')
            ->update(['reason' => 'tampered']);

        $this->artisan('trade:verify-audit')->assertExitCode(1);
    }

    public function test_admin_can_browse_tenders_and_the_audit_trail(): void
    {
        $admin = User::factory()->admin()->create();
        $owner = User::factory()->create();
        $agency = $this->organization($owner, ['kind' => TradeOrganization::KIND_GOVERNMENT]);
        $tender = $this->tender($agency, $owner);

        app(TradeAuditService::class)->record($tender, 'tender.created', $admin, $agency->id);

        $this->actingAs($admin);

        $this->get(route('admin.trades.tenders'))
            ->assertOk()
            ->assertSee($tender->title)
            ->assertSee($agency->name);

        $this->get(route('admin.trades.audit'))
            ->assertOk()
            ->assertSee('tender.created')
            ->assertSee($admin->displayName());

        $export = $this->get(route('admin.trades.audit.export'))->assertOk();
        $this->assertSame('text/csv; charset=UTF-8', $export->headers->get('content-type'));
        $this->assertStringContainsString('tender.created', $export->streamedContent());
    }
}
