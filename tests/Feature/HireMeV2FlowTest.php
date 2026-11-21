<?php

namespace Tests\Feature;

use App\Modules\HireMe\Models\HireBid;
use App\Modules\HireMe\Models\HireInvoice;
use App\Modules\HireMe\Models\HireJobSession;
use App\Modules\HireMe\Models\HireOffer;
use App\Modules\HireMe\Models\HireProfile;
use App\Modules\HireMe\Models\HireServiceRequest;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class HireMeV2FlowTest extends TestCase
{
    use RefreshDatabase;

    private function createProfessional(array $attributes = []): User
    {
        $user = User::factory()->create();

        Sanctum::actingAs($user);

        $this->putJson('/api/v1/hire/profile', array_merge([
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
        ], $attributes))
            ->assertCreated()
            ->assertJsonPath('data.status', HireProfile::STATUS_APPROVED);

        return $user->refresh();
    }

    private function createRequest(User $customer, array $attributes = []): HireServiceRequest
    {
        Sanctum::actingAs($customer);

        $id = (int) $this->postJson('/api/v1/hire/requests', array_merge([
            'profession' => HireProfile::PROFESSION_TEACHER,
            'title' => 'Maths tutor needed this evening',
            'description' => 'Grade 10 trigonometry for 90 minutes at home.',
            'budget_type' => HireServiceRequest::BUDGET_FIXED,
            'budget_min' => 1000,
            'budget_max' => 20000,
            'urgency' => HireServiceRequest::URGENCY_FLEXIBLE,
            'address' => 'Bahan Township, Yangon',
            'latitude' => 16.8060,
            'longitude' => 96.1560,
            'job_type' => HireServiceRequest::JOB_TYPE_ONE_OFF,
        ], $attributes))
            ->assertCreated()
            ->json('data.id');

        return HireServiceRequest::query()->findOrFail($id);
    }

    private function apply(User $professional, HireServiceRequest $serviceRequest): HireBid
    {
        Sanctum::actingAs($professional);

        $id = (int) $this->postJson('/api/v1/hire/requests/'.$serviceRequest->id.'/apply', [
            'amount' => 5000,
            'message' => 'I can help tonight.',
        ])
            ->assertCreated()
            ->json('data.id');

        return HireBid::query()->findOrFail($id);
    }

    private function createOffer(User $customer, HireServiceRequest $serviceRequest, User $professional, array $attributes = []): HireOffer
    {
        Sanctum::actingAs($customer);

        $id = (int) $this->postJson('/api/v1/hire/requests/'.$serviceRequest->id.'/offers', array_merge([
            'professional_id' => $professional->id,
            'price' => 5000,
            'scheduled_start_at' => now()->addMinutes(45)->toIso8601String(),
            'session_duration_minutes' => 90,
        ], $attributes))
            ->assertCreated()
            ->json('data.offer.id');

        return HireOffer::query()->findOrFail($id);
    }

    private function acceptOffer(User $professional, HireOffer $offer): HireServiceRequest
    {
        Sanctum::actingAs($professional);

        $id = (int) $this->postJson('/api/v1/hire/offers/'.$offer->id.'/accept')
            ->assertOk()
            ->json('data.request.id');

        return HireServiceRequest::query()->findOrFail($id);
    }

    private function lockedOneOffJob(User $customer, User $professional): HireServiceRequest
    {
        $serviceRequest = $this->createRequest($customer);
        $this->apply($professional, $serviceRequest);
        $offer = $this->createOffer($customer, $serviceRequest, $professional);
        $serviceRequest = $this->acceptOffer($professional, $offer);

        Sanctum::actingAs($professional);
        $session = $serviceRequest->sessions()->firstOrFail();
        $this->postJson('/api/v1/hire/sessions/'.$session->id.'/start')->assertOk();
        $this->postJson('/api/v1/hire/sessions/'.$session->id.'/complete', ['notes' => 'Done.'])->assertOk();

        return $serviceRequest->refresh();
    }

    public function test_one_off_work_completed_issues_invoice_with_timeline(): void
    {
        $teacher = $this->createProfessional();
        $customer = User::factory()->create();
        $outsider = User::factory()->create();

        $serviceRequest = $this->createRequest($customer);
        $this->apply($teacher, $serviceRequest);
        $offer = $this->createOffer($customer, $serviceRequest, $teacher);
        $serviceRequest = $this->acceptOffer($teacher, $offer);
        $session = $serviceRequest->sessions()->firstOrFail();

        Sanctum::actingAs($teacher);
        $this->postJson('/api/v1/hire/sessions/'.$session->id.'/start')->assertOk();

        $completed = $this->postJson('/api/v1/hire/requests/'.$serviceRequest->id.'/work-completed', [
            'notes' => 'Trigonometry covered, homework set.',
            'evidence' => ['/evidence/session.jpg'],
        ])
            ->assertOk()
            ->assertJsonPath('data.session.status', HireJobSession::STATUS_PAYMENT_PENDING)
            ->assertJsonPath('data.request.status', HireServiceRequest::STATUS_AWAITING_PAYMENT)
            ->assertJsonPath('data.request.invoices.0.status', HireInvoice::STATUS_ISSUED);

        $this->assertGreaterThan(0, (int) $completed->json('data.request.invoices.0.id'));

        Sanctum::actingAs($customer);
        $timeline = $this->getJson('/api/v1/hire/requests/'.$serviceRequest->id.'/timeline')
            ->assertOk()
            ->assertJsonStructure(['data' => [['id', 'type', 'message', 'actor', 'created_at']], 'meta' => ['next_before_id']]);

        $this->assertGreaterThanOrEqual(5, count($timeline->json('data')));

        // The invoice already exists, so the legacy approval step is rejected.
        $this->postJson('/api/v1/hire/requests/'.$serviceRequest->id.'/approve', ['note' => 'Looks good.'])
            ->assertStatus(409)
            ->assertJsonPath('error.message', 'invalid_state');

        Sanctum::actingAs($outsider);
        $this->getJson('/api/v1/hire/requests/'.$serviceRequest->id.'/timeline')->assertForbidden();

        $recurring = $this->createRequest($customer, ['job_type' => HireServiceRequest::JOB_TYPE_RECURRING]);

        Sanctum::actingAs($customer);
        $this->postJson('/api/v1/hire/requests/'.$recurring->id.'/work-completed')
            ->assertStatus(409)
            ->assertJsonPath('error.message', 'use_session_endpoint');
    }

    public function test_request_and_invoice_dispute_endpoints_are_participant_scoped(): void
    {
        $teacher = $this->createProfessional();
        $customer = User::factory()->create();
        $outsider = User::factory()->create();

        $serviceRequest = $this->createRequest($customer);

        Sanctum::actingAs($outsider);
        $this->postJson('/api/v1/hire/requests/'.$serviceRequest->id.'/dispute', ['reason' => 'Nope'])
            ->assertForbidden();

        Sanctum::actingAs($customer);
        $this->postJson('/api/v1/hire/requests/'.$serviceRequest->id.'/dispute', [
            'reason' => 'The professional did not arrive.',
        ])
            ->assertOk()
            ->assertJsonPath('data.status', HireServiceRequest::STATUS_DISPUTED);

        $serviceRequest = $this->lockedOneOffJob($customer, $teacher);

        Sanctum::actingAs($customer);
        $invoiceId = (int) $serviceRequest->invoices()->value('id');

        $this->assertGreaterThan(0, $invoiceId);

        Sanctum::actingAs($teacher);
        $this->postJson('/api/v1/hire/invoices/'.$invoiceId.'/dispute', [
            'reason' => 'The customer paid less than agreed.',
            'evidence' => ['/evidence/receipt.jpg'],
        ])
            ->assertOk()
            ->assertJsonPath('data.status', HireInvoice::STATUS_DISPUTED)
            ->assertJsonPath('data.can_confirm', false);

        $this->assertSame(
            HireServiceRequest::STATUS_DISPUTED,
            $serviceRequest->refresh()->status,
        );
    }

    public function test_admin_voids_payable_invoice_and_others_are_rejected(): void
    {
        $teacher = $this->createProfessional();
        $customer = User::factory()->create();
        $admin = User::factory()->admin()->create();

        $serviceRequest = $this->lockedOneOffJob($customer, $teacher);

        Sanctum::actingAs($customer);
        $invoiceId = (int) $serviceRequest->invoices()->value('id');

        $this->postJson('/api/v1/hire/invoices/'.$invoiceId.'/void', ['reason' => 'Wrong amount'])
            ->assertForbidden();

        Sanctum::actingAs($admin);
        $this->postJson('/api/v1/hire/invoices/'.$invoiceId.'/void', ['reason' => 'Issued in error'])
            ->assertOk()
            ->assertJsonPath('data.status', HireInvoice::STATUS_VOID);

        $invoice = HireInvoice::query()->findOrFail($invoiceId);
        $this->assertSame('Issued in error', $invoice->void_reason);

        $this->postJson('/api/v1/hire/invoices/'.$invoiceId.'/void', ['reason' => 'Again'])
            ->assertStatus(409)
            ->assertJsonPath('error.message', 'invalid_state');
    }

    public function test_offers_can_be_superseded_withdrawn_and_rejected(): void
    {
        $teacher = $this->createProfessional();
        $customer = User::factory()->create();

        $serviceRequest = $this->createRequest($customer);
        $this->apply($teacher, $serviceRequest);

        $first = $this->createOffer($customer, $serviceRequest, $teacher);
        $second = $this->createOffer($customer, $serviceRequest, $teacher, ['price' => 5500]);

        $this->assertSame(HireOffer::STATUS_SUPERSEDED, $first->refresh()->status);
        $this->assertSame(HireOffer::STATUS_PENDING, $second->refresh()->status);

        Sanctum::actingAs($teacher);
        $this->postJson('/api/v1/hire/offers/'.$second->id.'/withdraw')
            ->assertForbidden();

        Sanctum::actingAs($customer);
        $this->postJson('/api/v1/hire/offers/'.$second->id.'/withdraw')
            ->assertOk()
            ->assertJsonPath('data.status', HireOffer::STATUS_WITHDRAWN);

        $third = $this->createOffer($customer, $serviceRequest, $teacher, ['price' => 6000]);

        Sanctum::actingAs($customer);
        $this->postJson('/api/v1/hire/offers/'.$third->id.'/reject', ['reason' => 'Self'])
            ->assertForbidden();

        Sanctum::actingAs($teacher);
        $this->postJson('/api/v1/hire/offers/'.$third->id.'/reject', ['reason' => 'Price too low'])
            ->assertOk()
            ->assertJsonPath('data.status', HireOffer::STATUS_REJECTED)
            ->assertJsonPath('data.rejection_reason', 'Price too low');

        Sanctum::actingAs($customer);
        $this->postJson('/api/v1/hire/offers/'.$third->id.'/withdraw')
            ->assertStatus(409)
            ->assertJsonPath('error.message', 'offer_not_pending');
    }

    public function test_standalone_review_endpoint_updates_profile_and_lists_distribution(): void
    {
        $teacher = $this->createProfessional();
        $customer = User::factory()->create();
        $outsider = User::factory()->create();

        $serviceRequest = $this->lockedOneOffJob($customer, $teacher);

        Sanctum::actingAs($customer);
        $invoiceId = (int) $serviceRequest->invoices()->value('id');

        $this->postJson('/api/v1/hire/reviews', ['invoice_id' => $invoiceId, 'rating' => 4])
            ->assertStatus(422)
            ->assertJsonStructure(['error' => ['details' => ['invoice_id']]]);

        $this->postJson('/api/v1/hire/invoices/'.$invoiceId.'/pay', ['channel' => 'cash'])->assertOk();

        Sanctum::actingAs($teacher);
        $this->postJson('/api/v1/hire/invoices/'.$invoiceId.'/confirm')->assertOk();

        Sanctum::actingAs($customer);
        $reviewId = (int) $this->postJson('/api/v1/hire/reviews', [
            'invoice_id' => $invoiceId,
            'rating' => 5,
            'comment' => 'Great work.',
            'tags' => ['punctual'],
            'dimensions' => ['quality' => 5],
        ])
            ->assertCreated()
            ->assertJsonPath('data.review.rating', 5)
            ->json('data.review.id');

        $profile = HireProfile::query()->where('user_id', $teacher->id)->firstOrFail();

        $this->getJson('/api/v1/hire/professionals/'.$profile->id.'/reviews')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.ratings_count', 1)
            ->assertJsonPath('meta.distribution.5', 1);

        Sanctum::actingAs($outsider);
        $this->postJson('/api/v1/hire/reviews/'.$reviewId.'/reply', ['comment' => 'Thanks'])
            ->assertForbidden();

        Sanctum::actingAs($teacher);
        $this->postJson('/api/v1/hire/reviews/'.$reviewId.'/reply', ['comment' => 'Thank you!'])
            ->assertOk()
            ->assertJsonPath('data.professional_reply', 'Thank you!');

        $this->postJson('/api/v1/hire/reviews/'.$reviewId.'/reply', ['comment' => 'Again'])
            ->assertStatus(422);
    }

    private function issuedInvoice(User $customer, User $professional): HireInvoice
    {
        $serviceRequest = $this->lockedOneOffJob($customer, $professional);

        return HireInvoice::query()
            ->where('service_request_id', $serviceRequest->id)
            ->latest('id')
            ->firstOrFail();
    }

    private function disputedInvoice(User $customer, User $professional): HireInvoice
    {
        $invoice = $this->issuedInvoice($customer, $professional);

        Sanctum::actingAs($customer);
        $this->postJson('/api/v1/hire/invoices/'.$invoice->id.'/dispute', [
            'reason' => 'Amount does not match the agreed hourly rate.',
        ])
            ->assertOk()
            ->assertJsonPath('data.status', HireInvoice::STATUS_DISPUTED);

        return $invoice;
    }

    public function test_admin_dispute_queue_is_admin_only_and_lists_open_disputes(): void
    {
        $teacher = $this->createProfessional();
        $customer = User::factory()->create();
        $admin = User::factory()->admin()->create();

        $invoice = $this->disputedInvoice($customer, $teacher);

        Sanctum::actingAs($customer);
        $this->getJson('/api/v1/admin/hire/disputes')->assertForbidden();
        $this->postJson('/api/v1/admin/hire/disputes/'.$invoice->id.'/resolve', ['resolution' => 'release'])
            ->assertForbidden();

        Sanctum::actingAs($admin);
        $this->getJson('/api/v1/admin/hire/disputes')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $invoice->id)
            ->assertJsonPath('data.0.status', HireInvoice::STATUS_DISPUTED)
            ->assertJsonPath('data.0.dispute.reason', 'Amount does not match the agreed hourly rate.')
            ->assertJsonPath('data.0.customer.id', $customer->id);

        $this->getJson('/api/v1/admin/hire/disputes?status=resolved')
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_admin_release_resolves_dispute_and_settles_invoice(): void
    {
        $teacher = $this->createProfessional();
        $customer = User::factory()->create();
        $admin = User::factory()->admin()->create();

        $invoice = $this->disputedInvoice($customer, $teacher);

        Sanctum::actingAs($admin);
        $this->postJson('/api/v1/admin/hire/disputes/'.$invoice->id.'/resolve', ['resolution' => 'release'])
            ->assertOk()
            ->assertJsonPath('data.resolution', 'release')
            ->assertJsonPath('data.invoice.status', HireInvoice::STATUS_PAID)
            ->assertJsonPath('data.invoice.disputed_at', null)
            ->assertJsonPath('data.request.status', HireServiceRequest::STATUS_COMPLETED);

        $invoice->refresh();
        $this->assertNotNull($invoice->paid_at);
        $this->assertNull($invoice->disputed_at);

        $this->postJson('/api/v1/admin/hire/disputes/'.$invoice->id.'/resolve', ['resolution' => 'release'])
            ->assertStatus(409)
            ->assertJsonPath('error.message', 'invalid_state');
    }

    public function test_admin_refund_and_rework_require_a_note(): void
    {
        $teacher = $this->createProfessional();
        $customer = User::factory()->create();
        $admin = User::factory()->admin()->create();

        $invoice = $this->disputedInvoice($customer, $teacher);

        Sanctum::actingAs($admin);
        $this->postJson('/api/v1/admin/hire/disputes/'.$invoice->id.'/resolve', ['resolution' => 'refund'])
            ->assertStatus(422);

        $this->postJson('/api/v1/admin/hire/disputes/'.$invoice->id.'/resolve', ['resolution' => 'rework'])
            ->assertStatus(422);
    }

    public function test_admin_refund_voids_disputed_invoice(): void
    {
        $teacher = $this->createProfessional();
        $customer = User::factory()->create();
        $admin = User::factory()->admin()->create();

        $invoice = $this->disputedInvoice($customer, $teacher);

        Sanctum::actingAs($admin);
        $this->postJson('/api/v1/admin/hire/disputes/'.$invoice->id.'/resolve', [
            'resolution' => 'refund',
            'note' => 'Customer was billed twice.',
        ])
            ->assertOk()
            ->assertJsonPath('data.resolution', 'refund')
            ->assertJsonPath('data.invoice.status', HireInvoice::STATUS_VOID)
            ->assertJsonPath('data.invoice.resolution.type', 'refund');

        $invoice->refresh();
        $this->assertStringContainsString('Refunded: Customer was billed twice.', (string) $invoice->void_reason);
    }

    public function test_admin_rework_reopens_disputed_sessions(): void
    {
        $teacher = $this->createProfessional();
        $customer = User::factory()->create();
        $admin = User::factory()->admin()->create();

        $invoice = $this->disputedInvoice($customer, $teacher);

        Sanctum::actingAs($admin);
        $this->postJson('/api/v1/admin/hire/disputes/'.$invoice->id.'/resolve', [
            'resolution' => 'rework',
            'note' => 'The aircon still leaks.',
        ])
            ->assertOk()
            ->assertJsonPath('data.resolution', 'rework')
            ->assertJsonPath('data.invoice.status', HireInvoice::STATUS_VOID)
            ->assertJsonPath('data.invoice.resolution.type', 'rework');

        $invoice->refresh();
        $this->assertSame(
            [HireJobSession::STATUS_REWORK_REQUESTED],
            $invoice->serviceRequest->sessions()->pluck('status')->all(),
        );
    }

    public function test_admin_void_and_settle_offline_endpoints(): void
    {
        $teacher = $this->createProfessional();
        $customer = User::factory()->create();
        $admin = User::factory()->admin()->create();

        $voidInvoice = $this->issuedInvoice($customer, $teacher);
        $offlineInvoice = $this->issuedInvoice($customer, $teacher);

        Sanctum::actingAs($customer);
        $this->postJson('/api/v1/admin/hire/invoices/'.$voidInvoice->id.'/void', ['reason' => 'Nope'])
            ->assertForbidden();
        $this->postJson('/api/v1/admin/hire/invoices/'.$offlineInvoice->id.'/settle-offline')
            ->assertForbidden();

        Sanctum::actingAs($admin);
        $this->postJson('/api/v1/admin/hire/invoices/'.$voidInvoice->id.'/void')
            ->assertStatus(422);

        $this->postJson('/api/v1/admin/hire/invoices/'.$voidInvoice->id.'/void', [
            'reason' => 'Issued twice',
        ])
            ->assertOk()
            ->assertJsonPath('data.invoice.status', HireInvoice::STATUS_VOID)
            ->assertJsonPath('data.invoice.void_reason', 'Issued twice')
            ->assertJsonPath('data.request.status', HireServiceRequest::STATUS_CANCELLED);

        $this->postJson('/api/v1/admin/hire/invoices/'.$offlineInvoice->id.'/settle-offline', [
            'note' => 'Cash collected at the office.',
        ])
            ->assertOk()
            ->assertJsonPath('data.invoice.status', HireInvoice::STATUS_PAID)
            ->assertJsonPath('data.settlement.mode', 'external')
            ->assertJsonPath('data.request.status', HireServiceRequest::STATUS_COMPLETED);

        $this->postJson('/api/v1/admin/hire/invoices/'.$offlineInvoice->id.'/void', [
            'reason' => 'Too late',
        ])
            ->assertStatus(422);
    }

    public function test_expire_command_closes_stale_offers_applications_and_requests(): void
    {
        $teacher = $this->createProfessional();
        $customer = User::factory()->create();

        $serviceRequest = $this->createRequest($customer);
        $bid = $this->apply($teacher, $serviceRequest);
        $offer = $this->createOffer($customer, $serviceRequest, $teacher);

        $past = now()->subMinutes(5);

        HireOffer::query()->whereKey($offer->id)->update(['expires_at' => $past]);
        HireBid::query()->whereKey($bid->id)->update(['expires_at' => $past]);
        HireServiceRequest::query()->whereKey($serviceRequest->id)->update(['expires_at' => $past]);

        $this->artisan('hire:expire')->assertSuccessful();

        $this->assertSame(HireOffer::STATUS_EXPIRED, $offer->refresh()->status);
        $this->assertSame(HireBid::STATUS_WITHDRAWN, $bid->refresh()->status);
        $this->assertSame(HireServiceRequest::STATUS_EXPIRED, $serviceRequest->refresh()->status);
    }
}
