<?php

namespace Tests\Feature;

use App\Modules\Notifications\Models\UserNotification;
use App\Modules\Trade\Models\TradeAuditEvent;
use App\Modules\Trade\Models\TradeOrganization;
use App\Modules\Trade\Models\TradeOrganizationMember;
use App\Modules\Trade\Models\TradeVerification;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TradeVerificationLifecycleTest extends TestCase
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
            'verified_at' => now()->subYear(),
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

    private function verification(TradeOrganization $organization, User $reviewer, array $attributes = []): TradeVerification
    {
        return TradeVerification::query()->create(array_merge([
            'organization_id' => $organization->id,
            'level' => TradeVerification::LEVEL_BUSINESS,
            'status' => TradeVerification::STATUS_APPROVED,
            'submitted_at' => now()->subYear(),
            'reviewed_by' => $reviewer->id,
            'reviewed_at' => now()->subYear(),
            'expires_at' => now()->addYear(),
        ], $attributes));
    }

    public function test_sweep_expires_lapsed_verifications_once_and_notifies_members(): void
    {
        $owner = User::factory()->create();
        $reviewer = User::factory()->admin()->create();

        $organization = $this->organization($owner, [
            'verification_expires_at' => now()->subDay(),
        ]);
        $verification = $this->verification($organization, $reviewer, [
            'expires_at' => now()->subDay(),
        ]);

        $this->artisan('trade:expire-verifications')->assertExitCode(0);

        $this->assertDatabaseHas('trade_organizations', [
            'id' => $organization->id,
            'verification_status' => TradeOrganization::VERIFICATION_EXPIRED,
        ]);
        $this->assertDatabaseHas('trade_verifications', [
            'id' => $verification->id,
            'status' => TradeVerification::STATUS_EXPIRED,
        ]);
        $this->assertDatabaseHas('trade_audit_events', [
            'subject_id' => $organization->id,
            'action' => 'organization.verification_expired',
        ]);
        $this->assertSame(1, UserNotification::query()
            ->where('user_id', $owner->id)
            ->where('type', 'trade.verification_expired')
            ->count());
        $this->assertFalse($organization->refresh()->isVerified());

        $this->artisan('trade:expire-verifications')->assertExitCode(0);

        $this->assertSame(1, UserNotification::query()
            ->where('user_id', $owner->id)
            ->where('type', 'trade.verification_expired')
            ->count());
    }

    public function test_sweep_reminds_expiring_organizations_within_the_window_once(): void
    {
        $owner = User::factory()->create();

        $organization = $this->organization($owner, [
            'verification_expires_at' => now()->addDays(10),
        ]);

        $this->artisan('trade:expire-verifications')->assertExitCode(0);
        $this->artisan('trade:expire-verifications')->assertExitCode(0);

        $this->assertSame(1, UserNotification::query()
            ->where('user_id', $owner->id)
            ->where('type', 'trade.verification_expiring')
            ->count());
        $this->assertSame(1, TradeAuditEvent::query()
            ->where('subject_id', $organization->id)
            ->where('action', 'organization.verification_expiring')
            ->count());
        $this->assertDatabaseHas('trade_organizations', [
            'id' => $organization->id,
            'verification_status' => TradeOrganization::VERIFICATION_VERIFIED,
        ]);
    }

    public function test_expiry_keeps_a_pending_renewal_visible(): void
    {
        $owner = User::factory()->create();
        $reviewer = User::factory()->admin()->create();

        $organization = $this->organization($owner, [
            'verification_expires_at' => now()->subDay(),
        ]);
        $approved = $this->verification($organization, $reviewer, [
            'expires_at' => now()->subDay(),
        ]);
        $pending = $this->verification($organization, $reviewer, [
            'status' => TradeVerification::STATUS_PENDING,
            'submitted_at' => now()->subDay(),
            'reviewed_by' => null,
            'reviewed_at' => null,
            'expires_at' => null,
        ]);

        $this->artisan('trade:expire-verifications')->assertExitCode(0);

        $this->assertDatabaseHas('trade_organizations', [
            'id' => $organization->id,
            'verification_status' => TradeOrganization::VERIFICATION_PENDING,
        ]);
        $this->assertDatabaseHas('trade_verifications', [
            'id' => $approved->id,
            'status' => TradeVerification::STATUS_EXPIRED,
        ]);
        $this->assertDatabaseHas('trade_verifications', [
            'id' => $pending->id,
            'status' => TradeVerification::STATUS_PENDING,
        ]);
    }

    public function test_expired_organization_can_submit_a_renewal(): void
    {
        $owner = User::factory()->create();
        $organization = $this->organization($owner, [
            'verification_status' => TradeOrganization::VERIFICATION_EXPIRED,
            'verification_expires_at' => now()->subDay(),
        ]);

        Sanctum::actingAs($owner);

        $this->postJson("/api/v1/trade/organizations/{$organization->id}/verifications", [
            'level' => TradeVerification::LEVEL_BUSINESS,
            'documents' => [
                ['label' => 'Trade licence', 'path' => 'trade/kyb/licence.pdf'],
            ],
        ])
            ->assertCreated()
            ->assertJsonPath('data.status', TradeVerification::STATUS_PENDING);

        $this->assertDatabaseHas('trade_organizations', [
            'id' => $organization->id,
            'verification_status' => TradeOrganization::VERIFICATION_PENDING,
        ]);
    }

    public function test_admin_console_lists_expiring_approvals_and_runs_the_sweep(): void
    {
        $owner = User::factory()->create();

        $organization = $this->organization($owner, [
            'name' => 'Lapsing Exporters',
            'verification_expires_at' => now()->addDays(5),
        ]);

        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->get(route('admin.trades.verifications'))
            ->assertOk()
            ->assertSee('Expiring verifications')
            ->assertSee('Lapsing Exporters')
            ->assertSee('Run reminder &amp; expiry sweep', false);

        $this->actingAs($admin)
            ->post(route('admin.trades.verifications.sweep'))
            ->assertRedirect()
            ->assertSessionHas('status');

        $this->assertDatabaseHas('audit_logs', ['action' => 'admin.trade_verification_sweep']);
        $this->assertSame(1, UserNotification::query()
            ->where('user_id', $owner->id)
            ->where('type', 'trade.verification_expiring')
            ->count());
    }
}
