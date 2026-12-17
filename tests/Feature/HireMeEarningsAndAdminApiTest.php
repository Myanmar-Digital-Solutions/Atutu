<?php

namespace Tests\Feature;

use App\Modules\HireMe\Models\HireInvoice;
use App\Modules\HireMe\Models\HireJobSession;
use App\Modules\HireMe\Models\HireOffer;
use App\Modules\HireMe\Models\HireProfile;
use App\Modules\HireMe\Models\HireReview;
use App\Modules\HireMe\Models\HireServiceRequest;
use App\Modules\HireMe\Services\HireConversationService;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class HireMeEarningsAndAdminApiTest extends TestCase
{
    use RefreshDatabase;

    private function profileFor(User $user, array $attributes = []): HireProfile
    {
        return HireProfile::query()->create(array_merge([
            'user_id' => $user->id,
            'provider_type' => HireProfile::PROVIDER_INDIVIDUAL,
            'profession' => HireProfile::PROFESSION_ENGINEER,
            'headline' => 'Earnings test engineer',
            'hourly_rate' => 12000,
            'experience_years' => 4,
            'service_radius_km' => 20,
            'status' => HireProfile::STATUS_APPROVED,
            'approved_at' => now(),
        ], $attributes));
    }

    private function serviceRequest(User $customer, User $professional): HireServiceRequest
    {
        return HireServiceRequest::query()->create([
            'code' => 'HIR-EARN-'.substr(uniqid(), -8),
            'customer_id' => $customer->id,
            'professional_id' => $professional->id,
            'profession' => HireProfile::PROFESSION_ENGINEER,
            'title' => 'Earnings summary job',
            'description' => 'Check the roof.',
            'budget_type' => HireServiceRequest::BUDGET_FIXED,
            'budget_min' => 5000,
            'budget_max' => 5000,
            'urgency' => HireServiceRequest::URGENCY_FLEXIBLE,
            'address' => 'Mandalay',
            'latitude' => 21.9588,
            'longitude' => 96.0891,
            'status' => HireServiceRequest::STATUS_IN_PROGRESS,
            'payment_status' => HireServiceRequest::PAYMENT_UNPAID,
            'job_type' => HireServiceRequest::JOB_TYPE_ONE_OFF,
            'agreed_amount' => 5000,
            'sessions_total' => 2,
        ]);
    }

    private function invoice(
        HireServiceRequest $request,
        string $number,
        string $status,
        int $total = 5000,
        int $fee = 500,
        ?string $paidAt = null,
        array $overrides = [],
    ): HireInvoice {
        return HireInvoice::query()->create(array_merge([
            'number' => $number,
            'service_request_id' => $request->id,
            'sequence' => 1,
            'customer_id' => $request->customer_id,
            'professional_id' => $request->professional_id,
            'currency' => 'MMK',
            'items' => [['label' => 'Session', 'amount' => $total]],
            'subtotal' => $total,
            'platform_fee' => $fee,
            'total' => $total,
            'professional_payout' => $total - $fee,
            'commission_bps' => 1000,
            'commission_status' => HireInvoice::COMMISSION_PENDING,
            'status' => $status,
            'issued_at' => now()->subDays(2),
            'paid_at' => $paidAt,
        ], $overrides));
    }

    public function test_professional_earnings_summary_reports_payouts_commission_and_reviews(): void
    {
        $customer = User::factory()->create(['name' => 'Earnings Customer']);
        $professional = User::factory()->create(['name' => 'Earnings Professional']);
        $profile = $this->profileFor($professional, [
            'jobs_completed' => 3,
            'rating_avg' => 4.5,
            'ratings_count' => 2,
        ]);
        $request = $this->serviceRequest($customer, $professional);

        $this->invoice($request, 'INV-EARN-PAID', HireInvoice::STATUS_PAID, 5000, 500, now()->toDateTimeString(), [
            'commission_status' => HireInvoice::COMMISSION_COLLECTED,
        ]);
        $this->invoice($request, 'INV-EARN-ISSUED', HireInvoice::STATUS_ISSUED, 5000, 500, null, ['sequence' => 2]);
        $this->invoice($request, 'INV-EARN-SENT', HireInvoice::STATUS_PAYMENT_SENT, 7000, 700, null, ['sequence' => 3]);

        $offer = HireOffer::query()->create([
            'request_id' => $request->id,
            'conversation_id' => app(HireConversationService::class)->between($customer, $professional)->id,
            'created_by' => $customer->id,
            'offered_by' => HireOffer::OFFERED_BY_CUSTOMER,
            'professional_id' => $professional->id,
            'hire_profile_id' => $profile->id,
            'job_type' => HireServiceRequest::JOB_TYPE_ONE_OFF,
            'currency' => 'MMK',
            'price' => 5000,
            'total_amount' => 10000,
            'sessions_count' => 2,
            'settlement_plan' => HireOffer::SETTLEMENT_PER_SESSION,
            'status' => HireOffer::STATUS_ACCEPTED,
            'accepted_at' => now()->subDays(2),
            'expires_at' => now()->addHour(),
        ]);

        HireJobSession::query()->create([
            'request_id' => $request->id,
            'offer_id' => $offer->id,
            'professional_id' => $professional->id,
            'sequence' => 1,
            'status' => HireJobSession::STATUS_SETTLED,
            'scheduled_start_at' => now()->subDays(2),
            'duration_minutes' => 60,
            'hours_worked' => 1,
            'amount' => 5000,
            'currency' => 'MMK',
            'approved_at' => now()->subDays(2),
        ]);
        HireJobSession::query()->create([
            'request_id' => $request->id,
            'offer_id' => $offer->id,
            'professional_id' => $professional->id,
            'sequence' => 2,
            'status' => HireJobSession::STATUS_APPROVED,
            'scheduled_start_at' => now()->subDay(),
            'duration_minutes' => 60,
            'hours_worked' => 1,
            'amount' => 5000,
            'currency' => 'MMK',
            'approved_at' => now()->subDay(),
        ]);

        HireReview::query()->create([
            'service_request_id' => $request->id,
            'customer_id' => $customer->id,
            'professional_id' => $professional->id,
            'rating' => 5,
            'comment' => 'Fast and careful.',
            'tags' => ['on_time', 'thorough'],
            'is_public' => true,
        ]);

        Sanctum::actingAs($professional);

        $response = $this->getJson('/api/v1/hire/earnings')
            ->assertOk()
            ->assertJsonPath('data.has_profile', true)
            ->assertJsonPath('data.profile.id', $profile->id)
            ->assertJsonPath('data.currency', 'MMK')
            ->assertJsonPath('data.totals.lifetime_earnings', 4500)
            ->assertJsonPath('data.totals.gross_settled', 5000)
            ->assertJsonPath('data.totals.commission_paid', 500)
            ->assertJsonPath('data.totals.commission_pending', 1200)
            ->assertJsonPath('data.totals.awaiting_payment', 5000)
            ->assertJsonPath('data.totals.awaiting_confirmation', 7000)
            ->assertJsonPath('data.totals.jobs_completed', 3)
            ->assertJsonPath('data.totals.settled_sessions', 1)
            ->assertJsonPath('data.totals.total_sessions', 2)
            ->assertJsonPath('data.blocked.is_blocked', false)
            ->assertJsonPath('data.blocked.commission_owed', 1200)
            ->assertJsonPath('data.blocked.credit_limit', 50000)
            ->assertJsonPath('data.monthly.5.earnings', 4500)
            ->assertJsonPath('data.monthly.5.commission', 500)
            ->assertJsonPath('data.recent_invoices.0.number', 'INV-EARN-SENT')
            ->assertJsonPath('data.recent_reviews.0.rating', 5)
            ->assertJsonPath('data.recent_reviews.0.customer.name', 'Earnings Customer');

        $this->assertCount(6, $response->json('data.monthly'));
        $this->assertCount(3, $response->json('data.recent_invoices'));
        $this->assertSame(['on_time', 'thorough'], $response->json('data.recent_reviews.0.tags'));
    }

    public function test_earnings_summary_flags_a_blocked_professional(): void
    {
        $professional = User::factory()->create();

        $this->profileFor($professional, [
            'jobs_blocked_at' => now(),
            'jobs_blocked_reason' => 'Commission balance over the limit.',
        ]);

        Sanctum::actingAs($professional);

        $this->getJson('/api/v1/hire/earnings')
            ->assertOk()
            ->assertJsonPath('data.blocked.is_blocked', true)
            ->assertJsonPath('data.blocked.reason', 'Commission balance over the limit.')
            ->assertJsonPath('data.recent_invoices', [])
            ->assertJsonPath('data.recent_reviews', []);
    }

    public function test_earnings_summary_without_a_profile_is_empty_but_valid(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/hire/earnings')
            ->assertOk()
            ->assertJsonPath('data.has_profile', false)
            ->assertJsonPath('data.profile', null)
            ->assertJsonPath('data.totals.lifetime_earnings', 0)
            ->assertJsonPath('data.blocked.is_blocked', false);
    }

    public function test_admin_metrics_endpoint_returns_overview_and_config(): void
    {
        $admin = User::factory()->admin()->create();
        $customer = User::factory()->create();
        $professional = User::factory()->create();
        $this->profileFor($professional);
        $request = $this->serviceRequest($customer, $professional);

        $this->invoice($request, 'INV-METRIC-STUCK', HireInvoice::STATUS_PAID, 5000, 500, now()->toDateTimeString());

        Sanctum::actingAs($admin);

        $this->getJson('/api/v1/admin/hire/metrics')
            ->assertOk()
            ->assertJsonPath('data.overview.profiles', 1)
            ->assertJsonPath('data.overview.approved_profiles', 1)
            ->assertJsonPath('data.stuck_settlements', 1)
            ->assertJsonPath('data.config.currency', 'MMK')
            ->assertJsonPath('data.config.posting_fee', (int) config('atutu.hire_me.posting_fee', 0))
            ->assertJsonStructure([
                'data' => [
                    'overview',
                    'professions',
                    'ratings',
                    'stuck_settlements',
                    'config' => ['currency', 'commission_bps', 'commission_credit_limit', 'posting_fee'],
                ],
            ]);
    }

    public function test_admin_can_adjust_a_professional_wallet_with_audit_and_notification(): void
    {
        $admin = User::factory()->admin()->create();
        $professional = User::factory()->create();
        $profile = $this->profileFor($professional);

        Sanctum::actingAs($admin);

        $this->postJson('/api/v1/admin/hire/professionals/'.$profile->id.'/adjust', [
            'type' => 'credit',
            'amount' => 7500,
            'description' => 'Goodwill credit for a delayed payout.',
        ])
            ->assertOk()
            ->assertJsonPath('data.wallet.balance', 7500)
            ->assertJsonPath('data.transaction.type', 'credit')
            ->assertJsonPath('data.transaction.amount', 7500)
            ->assertJsonPath('data.profile.id', $profile->id);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'admin.hire_profile_wallet_adjusted',
            'subject_id' => $profile->id,
        ]);
        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $professional->id,
            'type' => 'wallet.adjusted',
        ]);

        $this->postJson('/api/v1/admin/hire/professionals/'.$profile->id.'/adjust', [
            'type' => 'debit',
            'amount' => 2500,
            'description' => 'Correction for duplicate credit.',
        ])
            ->assertOk()
            ->assertJsonPath('data.wallet.balance', 5000);

        $this->postJson('/api/v1/admin/hire/professionals/'.$profile->id.'/adjust', [
            'type' => 'debit',
            'amount' => 900000,
            'description' => 'Too much.',
        ])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'validation_error')
            ->assertJsonStructure(['error' => ['details' => ['wallet']]]);

        $this->postJson('/api/v1/admin/hire/professionals/'.$profile->id.'/adjust', [
            'type' => 'gift',
            'amount' => 100,
            'description' => 'Bad type.',
        ])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'validation_error')
            ->assertJsonStructure(['error' => ['details' => ['type']]]);
    }

    public function test_admin_can_override_commission_and_unblock_jobs(): void
    {
        $admin = User::factory()->admin()->create();
        $professional = User::factory()->create();
        $profile = $this->profileFor($professional, [
            'jobs_blocked_at' => now(),
            'jobs_blocked_reason' => 'Commission debt.',
        ]);

        Sanctum::actingAs($admin);

        $this->patchJson('/api/v1/admin/hire/professionals/'.$profile->id.'/commission', [
            'commission_bps' => 750,
        ])
            ->assertOk()
            ->assertJsonPath('data.profile.commission_bps', 750)
            ->assertJsonPath('data.profile.effective_commission_bps', 750);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'admin.hire_profile_commission_updated',
            'subject_id' => $profile->id,
        ]);

        $this->patchJson('/api/v1/admin/hire/professionals/'.$profile->id.'/commission', [
            'commission_bps' => null,
        ])
            ->assertOk()
            ->assertJsonPath('data.profile.commission_bps', null);

        $this->postJson('/api/v1/admin/hire/professionals/'.$profile->id.'/unblock', [
            'reason' => 'Settlement cleared.',
        ])
            ->assertOk()
            ->assertJsonPath('data.profile.jobs_blocked_at', null)
            ->assertJsonPath('data.profile.jobs_blocked_reason', null);

        $profile->refresh();
        $this->assertNull($profile->jobs_blocked_at);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'admin.hire_profile_unblocked',
            'subject_id' => $profile->id,
        ]);
        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $professional->id,
            'type' => 'hire.profile_unblocked',
        ]);
    }

    public function test_non_admins_cannot_use_admin_hire_endpoints(): void
    {
        $user = User::factory()->create();
        $profile = $this->profileFor(User::factory()->create());

        Sanctum::actingAs($user);

        $this->getJson('/api/v1/admin/hire/metrics')->assertForbidden();
        $this->postJson('/api/v1/admin/hire/professionals/'.$profile->id.'/adjust', [
            'type' => 'credit',
            'amount' => 100,
            'description' => 'Nope.',
        ])->assertForbidden();
        $this->patchJson('/api/v1/admin/hire/professionals/'.$profile->id.'/commission', [
            'commission_bps' => 100,
        ])->assertForbidden();
        $this->postJson('/api/v1/admin/hire/professionals/'.$profile->id.'/unblock')->assertForbidden();
    }
}
