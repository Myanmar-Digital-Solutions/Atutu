<?php

namespace Tests\Feature;

use App\Modules\HireMe\Models\HireBid;
use App\Modules\Memberships\Models\LoyaltyAccount;
use App\Modules\Memberships\Models\LoyaltyTransaction;
use App\Modules\HireMe\Models\HireInvoice;
use App\Modules\HireMe\Models\HireProfile;
use App\Modules\HireMe\Models\HireServiceRequest;
use App\Modules\Notifications\Models\UserNotification;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\Wallet;
use App\Modules\Wallet\Models\WalletTransaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class HireMeTest extends TestCase
{
    use RefreshDatabase;

    private function profilePayload(array $attributes = []): array
    {
        return array_merge([
            'provider_type' => HireProfile::PROVIDER_FREELANCE,
            'profession' => HireProfile::PROFESSION_TEACHER,
            'headline' => 'Maths and physics tutor for grades 9-12',
            'bio' => 'Ten years of exam-focused tutoring around Yangon.',
            'hourly_rate' => 8000,
            'experience_years' => 10,
            'service_radius_km' => 20,
            'base_address' => 'Hlaing Township, Yangon',
            'latitude' => 16.8409,
            'longitude' => 96.1735,
        ], $attributes);
    }

    private function requestPayload(array $attributes = []): array
    {
        return array_merge([
            'profession' => HireProfile::PROFESSION_TEACHER,
            'title' => 'Maths tutor needed this evening',
            'description' => 'Grade 10 trigonometry for 90 minutes at home.',
            'budget_type' => HireServiceRequest::BUDGET_FIXED,
            'budget_min' => 8000,
            'budget_max' => 12000,
            'urgency' => HireServiceRequest::URGENCY_TODAY,
            'address' => 'Bahan Township, Yangon',
            'latitude' => 16.8060,
            'longitude' => 96.1560,
        ], $attributes);
    }

    private function fundWallet(User $user, int $amount): void
    {
        Sanctum::actingAs($user);

        $methodId = (int) $this->postJson('/api/payment-methods', [
            'type' => 'card',
            'card_number' => '4242424242424242',
            'exp_month' => 12,
            'exp_year' => now()->year + 2,
            'cvv' => '123',
        ])->assertCreated()->json('id');

        $this->postJson('/api/wallet/topups', [
            'amount' => $amount,
            'payment_method_id' => $methodId,
        ])->assertCreated();
    }

    private function createProfessional(array $attributes = []): User
    {
        $user = User::factory()->create();

        Sanctum::actingAs($user);

        $this->putJson('/api/v1/hire/profile', $this->profilePayload($attributes))
            ->assertCreated()
            ->assertJsonPath('data.status', HireProfile::STATUS_APPROVED);

        return $user->refresh();
    }

    private function createRequest(User $customer, array $attributes = []): int
    {
        Sanctum::actingAs($customer);

        return (int) $this->postJson('/api/v1/hire/requests', $this->requestPayload($attributes))
            ->assertCreated()
            ->json('data.id');
    }

    public function test_professionals_create_profiles_become_visible_and_can_go_online(): void
    {
        $teacher = $this->createProfessional();

        $profile = HireProfile::query()->where('user_id', $teacher->id)->firstOrFail();

        $this->assertTrue($profile->isApproved());
        $this->assertSame(HireProfile::PROFESSION_TEACHER, $profile->profession);

        Sanctum::actingAs($teacher);

        $this->postJson('/api/v1/hire/availability', [
            'online' => true,
            'latitude' => 16.8409,
            'longitude' => 96.1735,
        ])
            ->assertOk()
            ->assertJsonPath('data.is_online', true);

        $viewer = User::factory()->create();
        Sanctum::actingAs($viewer);

        $this->getJson('/api/v1/hire/professionals?profession=teacher&online=1&latitude=16.81&longitude=96.16')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $profile->id)
            ->assertJsonPath('data.0.user.id', $teacher->id)
            ->assertJsonPath('data.0.license_number', null)
            ->assertJsonPath('data.0.total_earnings', null);

        // The owner sees private fields and their own statistics.
        Sanctum::actingAs($teacher);

        $this->getJson('/api/v1/hire/profile')
            ->assertOk()
            ->assertJsonPath('data.is_mine', true)
            ->assertJsonPath('data.total_earnings', 0);

        $this->getJson('/api/v1/hire/meta')
            ->assertOk()
            ->assertJsonPath('data.commission_percent', 10)
            ->assertJsonPath('data.currency', 'MMK')
            ->assertJsonPath('data.profile_status', HireProfile::STATUS_APPROVED)
            ->assertJsonCount(count(HireProfile::PROFESSIONS), 'data.professions');
    }

    public function test_customer_posts_a_gps_request_and_nearby_professionals_are_alerted(): void
    {
        $teacher = $this->createProfessional();

        Sanctum::actingAs($teacher);
        $this->postJson('/api/v1/hire/availability', [
            'online' => true,
            'latitude' => 16.8409,
            'longitude' => 96.1735,
        ])->assertOk();

        $customer = User::factory()->create();
        $requestId = $this->createRequest($customer);

        $serviceRequest = HireServiceRequest::query()->findOrFail($requestId);

        $this->assertStringStartsWith('HM-', $serviceRequest->code);
        $this->assertSame(HireServiceRequest::STATUS_OPEN, $serviceRequest->status);
        $this->assertNotNull($serviceRequest->bidding_closes_at);

        $this->assertTrue(UserNotification::query()
            ->where('user_id', $teacher->id)
            ->where('type', 'hire.request_nearby')
            ->exists());

        // The customer sees the exact address on their own request.
        Sanctum::actingAs($customer);
        $this->getJson('/api/v1/hire/requests/'.$requestId)
            ->assertOk()
            ->assertJsonPath('data.is_mine', true)
            ->assertJsonPath('data.address', 'Bahan Township, Yangon');

        // A random user without a professional profile does not see the address.
        Sanctum::actingAs(User::factory()->create());
        $this->getJson('/api/v1/hire/requests/'.$requestId)
            ->assertOk()
            ->assertJsonPath('data.address', null)
            ->assertJsonPath('data.latitude', null);

        // Approved professionals can browse the request in their service radius,
        // but the exact address stays hidden until they are assigned.
        Sanctum::actingAs($teacher);
        $this->getJson('/api/v1/hire/requests?profession=teacher')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $requestId)
            ->assertJsonPath('data.0.address', null)
            ->assertJsonPath('data.0.latitude', null)
            ->assertJsonPath('data.0.can_bid', true)
            ->assertJsonPath('data.0.distance_km', fn ($distance) => $distance > 0 && $distance < 20);

        $this->getJson('/api/v1/hire/requests/mine')
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_bids_are_accepted_into_escrow_and_completion_pays_the_professional(): void
    {
        $teacher = $this->createProfessional();
        $customer = User::factory()->create();

        $this->fundWallet($customer, 50000);

        Sanctum::actingAs($customer);
        $requestId = $this->createRequest($customer);

        Sanctum::actingAs($teacher);

        $bidId = (int) $this->postJson('/api/v1/hire/requests/'.$requestId.'/bids', [
            'amount' => 5000,
            'eta_minutes' => 45,
            'message' => 'I can be there within the hour.',
        ])
            ->assertCreated()
            ->assertJsonPath('data.status', HireBid::STATUS_PENDING)
            ->assertJsonPath('data.is_mine', true)
            ->json('data.id');

        // A second professional cannot accept someone else's request.
        $otherTeacher = $this->createProfessional();
        Sanctum::actingAs($otherTeacher);
        $this->postJson('/api/v1/hire/bids/'.$bidId.'/accept')->assertForbidden();

        Sanctum::actingAs($customer);

        $this->getJson('/api/v1/hire/requests/'.$requestId)
            ->assertOk()
            ->assertJsonPath('data.bids.0.id', $bidId)
            ->assertJsonPath('data.bids.0.amount', 5000)
            ->assertJsonPath('data.can_bid', false);

        $this->postJson('/api/v1/hire/bids/'.$bidId.'/accept')
            ->assertOk()
            ->assertJsonPath('data.status', HireServiceRequest::STATUS_ASSIGNED)
            ->assertJsonPath('data.payment_status', HireServiceRequest::PAYMENT_HELD)
            ->assertJsonPath('data.agreed_amount', 5000)
            ->assertJsonPath('data.professional.id', $teacher->id);

        $this->assertSame(45000, (int) Wallet::query()->where('user_id', $customer->id)->value('balance'));

        $this->assertDatabaseHas('wallet_transactions', [
            'user_id' => $customer->id,
            'reason' => WalletTransaction::REASON_HIRE_FARE,
            'type' => WalletTransaction::TYPE_DEBIT,
            'amount' => 5000,
        ]);

        // The customer cannot move the job forward on behalf of the professional.
        $this->postJson('/api/v1/hire/requests/'.$requestId.'/status', [
            'status' => HireServiceRequest::STATUS_EN_ROUTE,
        ])->assertForbidden();

        Sanctum::actingAs($teacher);

        $this->getJson('/api/v1/hire/requests/jobs')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $requestId)
            ->assertJsonPath('data.0.is_assigned_to_me', true);

        foreach ([
            HireServiceRequest::STATUS_EN_ROUTE,
            HireServiceRequest::STATUS_ARRIVED,
            HireServiceRequest::STATUS_IN_PROGRESS,
        ] as $status) {
            $this->postJson('/api/v1/hire/requests/'.$requestId.'/status', [
                'status' => $status,
                'latitude' => 16.81,
                'longitude' => 96.16,
            ])
                ->assertOk()
                ->assertJsonPath('data.status', $status);
        }

        // Completion releases escrow, issues the invoice and pays the net amount.
        Sanctum::actingAs($customer);

        $this->postJson('/api/v1/hire/requests/'.$requestId.'/status', [
            'status' => HireServiceRequest::STATUS_COMPLETED,
        ])
            ->assertOk()
            ->assertJsonPath('data.status', HireServiceRequest::STATUS_COMPLETED)
            ->assertJsonPath('data.payment_status', HireServiceRequest::PAYMENT_PAID)
            ->assertJsonPath('data.invoice.number', 'HINV-'.str_pad((string) $requestId, 6, '0', STR_PAD_LEFT))
            ->assertJsonPath('data.invoice.total', 5000)
            ->assertJsonPath('data.invoice.platform_fee', 500)
            ->assertJsonPath('data.invoice.professional_payout', null);

        $invoice = HireInvoice::query()->where('service_request_id', $requestId)->firstOrFail();

        $this->assertSame(HireInvoice::STATUS_PAID, $invoice->status);
        $this->assertSame(4500, (int) $invoice->professional_payout);

        $this->assertSame(4500, (int) Wallet::query()->where('user_id', $teacher->id)->value('balance'));

        $this->assertDatabaseHas('wallet_transactions', [
            'user_id' => $teacher->id,
            'reason' => WalletTransaction::REASON_HIRE_EARNING,
            'type' => WalletTransaction::TYPE_CREDIT,
            'amount' => 4500,
        ]);

        $this->assertSame(2, WalletTransaction::query()
            ->where('reason', WalletTransaction::REASON_HIRE_COMMISSION)
            ->where('amount', 500)
            ->count());

        $teacherProfile = HireProfile::query()->where('user_id', $teacher->id)->firstOrFail();
        $this->assertSame(1, (int) $teacherProfile->jobs_completed);
        $this->assertSame(4500, (int) $teacherProfile->total_earnings);

        $loyalty = LoyaltyAccount::query()->where('user_id', $customer->id)->firstOrFail();
        $this->assertSame(5, (int) $loyalty->points_balance);
        $this->assertSame(5000, (int) $loyalty->lifetime_spend);
        $this->assertSame(1, LoyaltyTransaction::query()
            ->where('user_id', $customer->id)
            ->where('source', LoyaltyTransaction::SOURCE_HIRE_INVOICE)
            ->count());

        // Invoices are visible only to the two parties; the payout is hidden
        // from the customer.
        Sanctum::actingAs($teacher);
        $this->getJson('/api/v1/hire/invoices')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $invoice->id)
            ->assertJsonPath('data.0.professional_payout', 4500);

        Sanctum::actingAs($customer);
        $this->getJson('/api/v1/hire/invoices/'.$invoice->id)
            ->assertOk()
            ->assertJsonPath('data.professional_payout', null);

        Sanctum::actingAs(User::factory()->create());
        $this->getJson('/api/v1/hire/invoices/'.$invoice->id)->assertForbidden();

        // The customer rates the completed job once.
        Sanctum::actingAs($customer);

        $this->postJson('/api/v1/hire/requests/'.$requestId.'/review', [
            'rating' => 4,
            'comment' => 'On time and very clear.',
        ])
            ->assertCreated()
            ->assertJsonPath('data.review.rating', 4)
            ->assertJsonPath('data.request.has_review', true);

        $this->postJson('/api/v1/hire/requests/'.$requestId.'/review', [
            'rating' => 5,
        ])->assertUnprocessable();

        $teacherProfile->refresh();
        $this->assertSame(4.0, (float) $teacherProfile->rating_avg);
        $this->assertSame(1, (int) $teacherProfile->ratings_count);
    }

    public function test_accepting_a_bid_without_wallet_funds_leaves_the_request_open(): void
    {
        $teacher = $this->createProfessional();
        $customer = User::factory()->create();

        $requestId = $this->createRequest($customer);

        Sanctum::actingAs($teacher);
        $bidId = (int) $this->postJson('/api/v1/hire/requests/'.$requestId.'/bids', [
            'amount' => 5000,
        ])->assertCreated()->json('data.id');

        Sanctum::actingAs($customer);

        $response = $this->postJson('/api/v1/hire/bids/'.$bidId.'/accept')
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'validation_error');

        $this->assertArrayHasKey('wallet', (array) $response->json('error.details'));

        $this->assertSame(
            HireServiceRequest::STATUS_OPEN,
            HireServiceRequest::query()->whereKey($requestId)->value('status'),
        );
        $this->assertSame(
            HireBid::STATUS_PENDING,
            HireBid::query()->whereKey($bidId)->value('status'),
        );
    }

    public function test_cancelling_an_assigned_request_refunds_the_customer(): void
    {
        $teacher = $this->createProfessional();
        $customer = User::factory()->create();

        $this->fundWallet($customer, 20000);

        Sanctum::actingAs($customer);
        $requestId = $this->createRequest($customer);

        Sanctum::actingAs($teacher);
        $bidId = (int) $this->postJson('/api/v1/hire/requests/'.$requestId.'/bids', [
            'amount' => 5000,
        ])->assertCreated()->json('data.id');

        Sanctum::actingAs($customer);
        $this->postJson('/api/v1/hire/bids/'.$bidId.'/accept')->assertOk();

        $this->assertSame(15000, (int) Wallet::query()->where('user_id', $customer->id)->value('balance'));

        $this->postJson('/api/v1/hire/requests/'.$requestId.'/status', [
            'status' => HireServiceRequest::STATUS_CANCELLED,
            'reason' => 'Tutor could not make it.',
        ])
            ->assertOk()
            ->assertJsonPath('data.status', HireServiceRequest::STATUS_CANCELLED)
            ->assertJsonPath('data.payment_status', HireServiceRequest::PAYMENT_REFUNDED)
            ->assertJsonPath('data.cancelled_by', 'customer');

        $this->assertSame(20000, (int) Wallet::query()->where('user_id', $customer->id)->value('balance'));

        $this->assertDatabaseHas('wallet_transactions', [
            'user_id' => $customer->id,
            'reason' => WalletTransaction::REASON_HIRE_REFUND,
            'type' => WalletTransaction::TYPE_CREDIT,
            'amount' => 5000,
        ]);
    }

    public function test_bid_rules_and_request_limits_are_enforced(): void
    {
        $teacher = $this->createProfessional();
        $customer = User::factory()->create();

        $requestId = $this->createRequest($customer);

        // A professional may not bid on a request outside their profession.
        Sanctum::actingAs($teacher);
        $this->postJson('/api/v1/hire/requests/'.$requestId.'/bids', [
            'amount' => 5000,
        ])->assertCreated();

        $electrician = $this->createProfessional(['profession' => HireProfile::PROFESSION_ELECTRICIAN]);
        Sanctum::actingAs($electrician);
        $this->postJson('/api/v1/hire/requests/'.$requestId.'/bids', [
            'amount' => 5000,
        ])->assertUnprocessable();

        // A professional cannot bid on the request they posted themselves.
        $selfRequestId = $this->createRequest($teacher);
        $this->postJson('/api/v1/hire/requests/'.$selfRequestId.'/bids', [
            'amount' => 5000,
        ])->assertUnprocessable();

        // Only the owning bidder can withdraw a bid.
        $bidId = (int) HireBid::query()
            ->where('service_request_id', $requestId)
            ->where('professional_id', $teacher->id)
            ->value('id');

        Sanctum::actingAs($electrician);
        $this->deleteJson('/api/v1/hire/bids/'.$bidId)->assertForbidden();

        Sanctum::actingAs($teacher);
        $this->deleteJson('/api/v1/hire/bids/'.$bidId)
            ->assertOk()
            ->assertJsonPath('data.status', HireBid::STATUS_WITHDRAWN);

        // Users without an approved professional profile cannot browse jobs.
        Sanctum::actingAs($customer);
        $this->getJson('/api/v1/hire/requests')->assertUnprocessable();
        $this->getJson('/api/v1/hire/profile')->assertOk()->assertJsonPath('data', null);

        // The open request cap comes from configuration.
        config(['atutu.hire_me.max_open_requests' => 2]);

        $this->createRequest($customer, ['title' => 'Second request']);

        $this->postJson('/api/v1/hire/requests', $this->requestPayload(['title' => 'Third request']))
            ->assertUnprocessable();
    }

    public function test_profession_matches_are_strict_and_exclude_the_caller(): void
    {
        $doctorA = $this->createProfessional([
            'profession' => HireProfile::PROFESSION_DOCTOR,
            'license_number' => 'MD-0001',
        ]);
        $doctorB = $this->createProfessional([
            'profession' => HireProfile::PROFESSION_DOCTOR,
            'license_number' => 'MD-0002',
        ]);
        $electrician = $this->createProfessional([
            'profession' => HireProfile::PROFESSION_ELECTRICIAN,
        ]);

        $doctorAProfile = HireProfile::query()->where('user_id', $doctorA->id)->firstOrFail();
        $doctorBProfile = HireProfile::query()->where('user_id', $doctorB->id)->firstOrFail();

        Sanctum::actingAs($doctorA);

        $this->getJson('/api/v1/hire/matches')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $doctorBProfile->id)
            ->assertJsonPath('data.0.profession', HireProfile::PROFESSION_DOCTOR)
            ->assertJsonPath('meta.profession', HireProfile::PROFESSION_DOCTOR)
            ->assertJsonPath('meta.profession_label', 'Doctor')
            ->assertJsonPath('meta.requires_profile', false)
            ->assertJsonPath('meta.total', 1);

        // A conflicting profession filter cannot widen the strict match set.
        $this->getJson('/api/v1/hire/matches?profession=electrician')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $doctorBProfile->id);

        Sanctum::actingAs($doctorB);

        $this->getJson('/api/v1/hire/matches')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $doctorAProfile->id);

        Sanctum::actingAs($electrician);

        $this->getJson('/api/v1/hire/matches')
            ->assertOk()
            ->assertJsonCount(0, 'data')
            ->assertJsonPath('meta.profession', HireProfile::PROFESSION_ELECTRICIAN)
            ->assertJsonPath('meta.total', 0);
    }

    public function test_earner_matches_work_and_a_profile_is_required(): void
    {
        $earnerA = $this->createProfessional(['profession' => HireProfile::PROFESSION_EARNER]);
        $earnerB = $this->createProfessional(['profession' => HireProfile::PROFESSION_EARNER]);

        $earnerBProfile = HireProfile::query()->where('user_id', $earnerB->id)->firstOrFail();

        Sanctum::actingAs($earnerA);

        $this->getJson('/api/v1/hire/matches')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $earnerBProfile->id)
            ->assertJsonPath('meta.profession_label', 'Earner');

        $this->getJson('/api/v1/hire/meta')
            ->assertOk()
            ->assertJsonFragment(['value' => HireProfile::PROFESSION_EARNER, 'label' => 'Earner']);

        $outsider = User::factory()->create();
        Sanctum::actingAs($outsider);

        $this->getJson('/api/v1/hire/matches')
            ->assertOk()
            ->assertJsonCount(0, 'data')
            ->assertJsonPath('meta.requires_profile', true)
            ->assertJsonPath('meta.profession', null);
    }

    public function test_hire_endpoints_require_authentication(): void
    {
        $this->getJson('/api/v1/hire/meta')->assertUnauthorized();
        $this->getJson('/api/v1/hire/matches')->assertUnauthorized();
        $this->getJson('/api/v1/hire/professionals')->assertUnauthorized();
        $this->getJson('/api/v1/hire/requests')->assertUnauthorized();
        $this->postJson('/api/v1/hire/requests')->assertUnauthorized();
        $this->getJson('/api/v1/hire/invoices')->assertUnauthorized();
    }
}
