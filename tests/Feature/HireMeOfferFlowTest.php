<?php

namespace Tests\Feature;

use App\Modules\HireMe\Models\HireBid;
use App\Modules\HireMe\Models\HireInvoice;
use App\Modules\HireMe\Models\HireJobSession;
use App\Modules\HireMe\Models\HireOffer;
use App\Modules\HireMe\Models\HireProfile;
use App\Modules\HireMe\Models\HireServiceRequest;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\Wallet;
use App\Modules\Wallet\Models\WalletTransaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class HireMeOfferFlowTest extends TestCase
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
            'budget_min' => 1000,
            'budget_max' => 20000,
            'urgency' => HireServiceRequest::URGENCY_FLEXIBLE,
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

    private function createPostpaidRequest(User $customer, array $attributes = []): HireServiceRequest
    {
        Sanctum::actingAs($customer);

        $id = (int) $this->postJson('/api/v1/hire/requests', $this->requestPayload(array_merge([
            'job_type' => HireServiceRequest::JOB_TYPE_ONE_OFF,
        ], $attributes)))
            ->assertCreated()
            ->assertJsonPath('data.payment_timing', HireServiceRequest::PAYMENT_TIMING_POSTPAID)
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
            ->assertJsonPath('data.status', HireBid::STATUS_PENDING)
            ->json('data.id');

        return HireBid::query()->findOrFail($id);
    }

    private function createOffer(User $customer, HireServiceRequest $serviceRequest, User $professional, array $attributes = []): HireOffer
    {
        Sanctum::actingAs($customer);

        $payload = array_merge([
            'professional_id' => $professional->id,
            'price' => 5000,
            'scheduled_start_at' => now()->addMinutes(45)->toIso8601String(),
            'session_duration_minutes' => 90,
        ], $attributes);

        $id = (int) $this->postJson('/api/v1/hire/requests/'.$serviceRequest->id.'/offers', $payload)
            ->assertCreated()
            ->assertJsonPath('data.offer.status', HireOffer::STATUS_PENDING)
            ->json('data.offer.id');

        return HireOffer::query()->findOrFail($id);
    }

    private function createProfessionalOffer(User $professional, HireServiceRequest $serviceRequest, array $attributes = []): HireOffer
    {
        Sanctum::actingAs($professional);

        $payload = array_merge([
            'price' => 6000,
            'scheduled_start_at' => now()->addMinutes(50)->toIso8601String(),
            'session_duration_minutes' => 90,
        ], $attributes);

        $id = (int) $this->postJson('/api/v1/hire/requests/'.$serviceRequest->id.'/offers', $payload)
            ->assertCreated()
            ->assertJsonPath('data.offer.status', HireOffer::STATUS_PENDING)
            ->assertJsonPath('data.offer.offered_by', HireOffer::OFFERED_BY_PROFESSIONAL)
            ->json('data.offer.id');

        return HireOffer::query()->findOrFail($id);
    }

    private function acceptOffer(User $professional, HireOffer $offer): HireServiceRequest
    {
        Sanctum::actingAs($professional);

        $requestId = (int) $this->postJson('/api/v1/hire/offers/'.$offer->id.'/accept')
            ->assertOk()
            ->assertJsonPath('data.offer.status', HireOffer::STATUS_ACCEPTED)
            ->assertJsonPath('data.request.is_locked', true)
            ->json('data.request.id');

        return HireServiceRequest::query()->findOrFail($requestId);
    }

    private function startAndCompleteSession(User $professional, HireJobSession $session, array $attributes = []): void
    {
        Sanctum::actingAs($professional);

        $this->postJson('/api/v1/hire/sessions/'.$session->id.'/start')
            ->assertOk()
            ->assertJsonPath('data.session.status', HireJobSession::STATUS_IN_PROGRESS);

        $status = $this->postJson('/api/v1/hire/sessions/'.$session->id.'/complete', $attributes)
            ->assertOk()
            ->json('data.session.status');

        $this->assertContains($status, [
            HireJobSession::STATUS_PAYMENT_PENDING,
            HireJobSession::STATUS_APPROVED,
        ]);
    }

    private function invoiceForSession(HireJobSession $session): ?HireInvoice
    {
        return $session->invoices()->latest('hire_invoices.id')->first();
    }

    public function test_offers_are_sent_in_chat_and_accepting_locks_the_request(): void
    {
        $teacher = $this->createProfessional();
        $otherTeacher = $this->createProfessional();
        $customer = User::factory()->create();

        $serviceRequest = $this->createPostpaidRequest($customer);

        $winningBid = $this->apply($teacher, $serviceRequest);
        $losingBid = $this->apply($otherTeacher, $serviceRequest);

        $offer = $this->createOffer($customer, $serviceRequest, $teacher);
        $losingOffer = $this->createProfessionalOffer($otherTeacher, $serviceRequest);

        $this->assertSame($winningBid->conversation_id, $offer->conversation_id);
        $this->assertNotNull($winningBid->conversation_id);

        $serviceRequest = $this->acceptOffer($teacher, $offer);

        $this->assertSame($offer->id, $serviceRequest->accepted_offer_id);
        $this->assertSame($teacher->id, $serviceRequest->professional_id);
        $this->assertSame(HireServiceRequest::STATUS_IN_PROGRESS, $serviceRequest->status);
        $this->assertSame(1, $serviceRequest->sessions()->count());

        $this->assertSame(HireBid::STATUS_ACCEPTED, $winningBid->refresh()->status);
        $this->assertSame(HireBid::STATUS_REJECTED, $losingBid->refresh()->status);
        $this->assertSame(HireOffer::STATUS_ACCEPTED, $offer->refresh()->status);
        $this->assertSame(HireOffer::STATUS_REJECTED, $losingOffer->refresh()->status);

        // The offer card lives in the conversation feed for both parties.
        Sanctum::actingAs($teacher);
        $this->getJson('/api/v1/hire/requests/'.$serviceRequest->id.'/offers')
            ->assertOk()
            ->assertJsonCount(2, 'data');
    }

    public function test_wallet_settlement_pays_the_professional_and_collects_commission(): void
    {
        $teacher = $this->createProfessional();
        $customer = User::factory()->create();
        $this->fundWallet($customer, 50000);

        $serviceRequest = $this->createPostpaidRequest($customer);
        $this->apply($teacher, $serviceRequest);
        $offer = $this->createOffer($customer, $serviceRequest, $teacher, ['price' => 5000]);
        $serviceRequest = $this->acceptOffer($teacher, $offer);

        $session = $serviceRequest->sessions()->firstOrFail();
        $this->startAndCompleteSession($teacher, $session, ['notes' => 'Trigonometry done.']);

        $invoice = $this->invoiceForSession($session);

        $this->assertNotNull($invoice);
        $this->assertSame(5000, (int) $invoice->total);
        $this->assertSame(500, (int) $invoice->platform_fee);
        $this->assertSame(4500, (int) $invoice->professional_payout);
        $this->assertSame(HireInvoice::STATUS_ISSUED, $invoice->status);
        $this->assertSame(HireServiceRequest::STATUS_AWAITING_PAYMENT, $serviceRequest->refresh()->status);

        Sanctum::actingAs($customer);
        $this->postJson('/api/v1/hire/invoices/'.$invoice->id.'/pay', ['channel' => 'wallet'])
            ->assertOk()
            ->assertJsonPath('data.status', HireInvoice::STATUS_PAYMENT_SENT)
            ->assertJsonPath('data.can_confirm', false);

        $this->assertSame(45000, (int) Wallet::query()->where('user_id', $customer->id)->value('balance'));

        Sanctum::actingAs($teacher);
        $this->postJson('/api/v1/hire/invoices/'.$invoice->id.'/confirm')
            ->assertOk()
            ->assertJsonPath('data.status', HireInvoice::STATUS_PAID)
            ->assertJsonPath('data.commission_status', HireInvoice::COMMISSION_COLLECTED)
            ->assertJsonPath('meta.request.status', HireServiceRequest::STATUS_COMPLETED)
            ->assertJsonPath('meta.request.rating_due', true);

        $this->assertSame(4500, (int) Wallet::query()->where('user_id', $teacher->id)->value('balance'));
        $this->assertSame(HireJobSession::STATUS_SETTLED, $session->refresh()->status);

        // A retried confirmation thanks the client without double-paying.
        $this->postJson('/api/v1/hire/invoices/'.$invoice->id.'/confirm')
            ->assertOk()
            ->assertJsonPath('data.status', HireInvoice::STATUS_PAID);

        $this->assertSame(4500, (int) Wallet::query()->where('user_id', $teacher->id)->value('balance'));
    }

    public function test_external_cash_settlement_debits_commission_from_the_professional(): void
    {
        $teacher = $this->createProfessional();
        $customer = User::factory()->create();

        $serviceRequest = $this->createPostpaidRequest($customer);
        $this->apply($teacher, $serviceRequest);
        $offer = $this->createOffer($customer, $serviceRequest, $teacher, ['price' => 5000]);
        $serviceRequest = $this->acceptOffer($teacher, $offer);

        $session = $serviceRequest->sessions()->firstOrFail();
        $this->startAndCompleteSession($teacher, $session);
        $invoice = $this->invoiceForSession($session);

        $this->assertNotNull($invoice);

        Sanctum::actingAs($customer);
        $this->postJson('/api/v1/hire/invoices/'.$invoice->id.'/pay', ['channel' => 'cash'])
            ->assertOk()
            ->assertJsonPath('data.status', HireInvoice::STATUS_PAYMENT_SENT);

        Sanctum::actingAs($teacher);
        $this->postJson('/api/v1/hire/invoices/'.$invoice->id.'/confirm')
            ->assertOk()
            ->assertJsonPath('data.status', HireInvoice::STATUS_PAID)
            ->assertJsonPath('meta.settlement.mode', 'external')
            ->assertJsonPath('meta.settlement.commission', 500)
            ->assertJsonPath('meta.settlement.wallet_debit', 500);

        $this->assertSame(-500, (int) Wallet::query()->where('user_id', $teacher->id)->value('balance'));
        $this->assertSame(1, WalletTransaction::query()
            ->where('user_id', $teacher->id)
            ->where('reason', WalletTransaction::REASON_HIRE_COMMISSION)
            ->where('type', WalletTransaction::TYPE_DEBIT)
            ->count());
    }

    public function test_milestone_recurring_offers_bill_only_when_the_group_is_complete(): void
    {
        $teacher = $this->createProfessional();
        $customer = User::factory()->create();
        $this->fundWallet($customer, 50000);

        $serviceRequest = $this->createPostpaidRequest($customer, [
            'job_type' => HireServiceRequest::JOB_TYPE_RECURRING,
        ]);
        $this->apply($teacher, $serviceRequest);

        $first = now()->addMinutes(45)->toIso8601String();
        $second = now()->addMinutes(50)->toIso8601String();

        $offer = $this->createOffer($customer, $serviceRequest, $teacher, [
            'job_type' => HireServiceRequest::JOB_TYPE_RECURRING,
            'price' => 1000,
            'sessions_count' => 2,
            'settlement_plan' => HireOffer::SETTLEMENT_MILESTONE,
            'milestone_size' => 2,
            'scheduled_start_at' => $first,
            'recurrence' => ['sessions' => [$first, $second]],
        ]);

        $serviceRequest = $this->acceptOffer($teacher, $offer);
        $sessions = $serviceRequest->sessions()->orderBy('sequence')->get();

        $this->assertCount(2, $sessions);

        $this->startAndCompleteSession($teacher, $sessions[0]);
        $this->assertNull($this->invoiceForSession($sessions[0]));
        $this->assertSame(0, HireInvoice::query()->count());
        $this->assertSame(HireServiceRequest::STATUS_WORK_COMPLETED, $serviceRequest->refresh()->status);

        $this->startAndCompleteSession($teacher, $sessions[1]);
        $invoice = $this->invoiceForSession($sessions[1]);

        $this->assertNotNull($invoice);
        $this->assertSame(2000, (int) $invoice->total);
        $this->assertSame(200, (int) $invoice->platform_fee);
        $this->assertSame(2, $invoice->sessions()->count());

        Sanctum::actingAs($customer);
        $this->postJson('/api/v1/hire/invoices/'.$invoice->id.'/pay', ['channel' => 'wallet'])
            ->assertOk();

        Sanctum::actingAs($teacher);
        $this->postJson('/api/v1/hire/invoices/'.$invoice->id.'/confirm')
            ->assertOk()
            ->assertJsonPath('data.status', HireInvoice::STATUS_PAID);

        $this->assertSame(
            [HireJobSession::STATUS_SETTLED, HireJobSession::STATUS_SETTLED],
            $serviceRequest->sessions()->orderBy('sequence')->pluck('status')->all(),
        );
    }

    public function test_hourly_sessions_require_hours_and_bill_by_time_worked(): void
    {
        $teacher = $this->createProfessional();
        $customer = User::factory()->create();
        $this->fundWallet($customer, 50000);

        $serviceRequest = $this->createPostpaidRequest($customer, [
            'job_type' => HireServiceRequest::JOB_TYPE_HOURLY,
        ]);
        $this->apply($teacher, $serviceRequest);

        $offer = $this->createOffer($customer, $serviceRequest, $teacher, [
            'job_type' => HireServiceRequest::JOB_TYPE_HOURLY,
            'price' => 1000,
            'estimated_hours' => 2,
            'max_hours' => 3,
            'scheduled_start_at' => now()->addMinutes(45)->toIso8601String(),
        ]);

        $serviceRequest = $this->acceptOffer($teacher, $offer);
        $session = $serviceRequest->sessions()->firstOrFail();

        Sanctum::actingAs($teacher);
        $this->postJson('/api/v1/hire/sessions/'.$session->id.'/start')->assertOk();

        $this->postJson('/api/v1/hire/sessions/'.$session->id.'/complete')
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'validation_error')
            ->assertJsonStructure(['error' => ['details' => ['hours_worked']]]);

        $this->postJson('/api/v1/hire/sessions/'.$session->id.'/complete', ['hours_worked' => 1.5])
            ->assertOk()
            ->assertJsonPath('data.session.amount', 1500);

        $invoice = $this->invoiceForSession($session->refresh());

        $this->assertNotNull($invoice);
        $this->assertSame(1500, (int) $invoice->total);
        $this->assertSame(150, (int) $invoice->platform_fee);
        $this->assertSame(1350, (int) $invoice->professional_payout);
    }

    public function test_paid_invoice_is_reviewed_once_and_updates_the_professional_rating(): void
    {
        $teacher = $this->createProfessional();
        $customer = User::factory()->create();
        $this->fundWallet($customer, 50000);

        $serviceRequest = $this->createPostpaidRequest($customer);
        $this->apply($teacher, $serviceRequest);
        $offer = $this->createOffer($customer, $serviceRequest, $teacher, ['price' => 5000]);
        $serviceRequest = $this->acceptOffer($teacher, $offer);

        $session = $serviceRequest->sessions()->firstOrFail();
        $this->startAndCompleteSession($teacher, $session);
        $invoice = $this->invoiceForSession($session);
        $this->assertNotNull($invoice);

        Sanctum::actingAs($customer);
        $this->postJson('/api/v1/hire/invoices/'.$invoice->id.'/pay', ['channel' => 'wallet'])->assertOk();

        Sanctum::actingAs($teacher);
        $this->postJson('/api/v1/hire/invoices/'.$invoice->id.'/confirm')->assertOk();

        Sanctum::actingAs($customer);
        $this->postJson('/api/v1/hire/invoices/'.$invoice->id.'/reviews', [
            'rating' => 5,
            'comment' => 'Excellent, punctual and clear.',
            'tags' => ['punctual', 'expert'],
            'dimensions' => ['quality' => 5, 'communication' => 5, 'value' => 4],
        ])
            ->assertCreated()
            ->assertJsonPath('data.review.rating', 5)
            ->assertJsonPath('data.professional.rating_avg', 5)
            ->assertJsonPath('data.professional.ratings_count', 1);

        $profile = HireProfile::query()->where('user_id', $teacher->id)->firstOrFail();
        $this->assertSame(5.0, (float) $profile->rating_avg);
        $this->assertSame(1, (int) $profile->ratings_count);
        $this->assertFalse((bool) $serviceRequest->refresh()->rating_due);

        $this->postJson('/api/v1/hire/invoices/'.$invoice->id.'/reviews', [
            'rating' => 4,
        ])
            ->assertStatus(422)
            ->assertJsonStructure(['error' => ['details' => ['invoice_id']]]);

        Sanctum::actingAs($teacher);
        $this->postJson('/api/v1/hire/reviews/'.$invoice->refresh()->review->id.'/reply', [
            'comment' => 'Thank you!',
        ])
            ->assertOk()
            ->assertJsonPath('data.professional_reply', 'Thank you!');
    }

    public function test_customer_must_rate_a_paid_invoice_before_starting_new_work(): void
    {
        $teacher = $this->createProfessional();
        $otherTeacher = $this->createProfessional();
        $customer = User::factory()->create();
        $this->fundWallet($customer, 50000);

        // The second request is created while the customer has no debt.
        $first = $this->createPostpaidRequest($customer);
        $second = $this->createPostpaidRequest($customer, ['title' => 'Second job for later']);

        $this->apply($otherTeacher, $second);
        $secondOffer = $this->createProfessionalOffer($otherTeacher, $second);
        $secondBid = HireBid::query()
            ->where('service_request_id', $second->id)
            ->where('professional_id', $otherTeacher->id)
            ->firstOrFail();

        $this->apply($teacher, $first);
        $offer = $this->createOffer($customer, $first, $teacher, ['price' => 5000]);
        $first = $this->acceptOffer($teacher, $offer);

        $session = $first->sessions()->firstOrFail();
        $this->startAndCompleteSession($teacher, $session);
        $invoice = $this->invoiceForSession($session);
        $this->assertNotNull($invoice);

        Sanctum::actingAs($customer);
        $this->postJson('/api/v1/hire/invoices/'.$invoice->id.'/pay', ['channel' => 'wallet'])->assertOk();

        Sanctum::actingAs($teacher);
        $this->postJson('/api/v1/hire/invoices/'.$invoice->id.'/confirm')
            ->assertOk()
            ->assertJsonPath('meta.request.rating_due', true);

        Sanctum::actingAs($customer);
        $this->getJson('/api/v1/hire/reviews/pending')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $invoice->id)
            ->assertJsonPath('meta.count', 1);

        $this->postJson('/api/v1/hire/requests', $this->requestPayload([
            'job_type' => HireServiceRequest::JOB_TYPE_ONE_OFF,
        ]))
            ->assertStatus(422)
            ->assertJsonStructure(['error' => ['details' => ['rating']]]);

        $this->postJson('/api/v1/hire/offers/'.$secondOffer->id.'/accept')
            ->assertStatus(422)
            ->assertJsonStructure(['error' => ['details' => ['rating']]]);

        $this->postJson('/api/v1/hire/bids/'.$secondBid->id.'/accept')
            ->assertStatus(422)
            ->assertJsonStructure(['error' => ['details' => ['rating']]]);

        // The professional is not the debtor.
        Sanctum::actingAs($otherTeacher);
        $this->getJson('/api/v1/hire/reviews/pending')
            ->assertOk()
            ->assertJsonPath('meta.count', 0);

        Sanctum::actingAs($customer);
        $this->postJson('/api/v1/hire/invoices/'.$invoice->id.'/reviews', ['rating' => 4])
            ->assertCreated();

        $this->getJson('/api/v1/hire/reviews/pending')
            ->assertOk()
            ->assertJsonPath('meta.count', 0);

        $this->postJson('/api/v1/hire/requests', $this->requestPayload([
            'job_type' => HireServiceRequest::JOB_TYPE_ONE_OFF,
            'title' => 'A new job after rating',
        ]))->assertCreated();

        $this->postJson('/api/v1/hire/offers/'.$secondOffer->id.'/accept')
            ->assertOk()
            ->assertJsonPath('data.offer.status', HireOffer::STATUS_ACCEPTED);
    }

    public function test_expired_review_windows_do_not_block_new_work(): void
    {
        $teacher = $this->createProfessional();
        $customer = User::factory()->create();
        $this->fundWallet($customer, 50000);

        $serviceRequest = $this->createPostpaidRequest($customer);
        $this->apply($teacher, $serviceRequest);
        $offer = $this->createOffer($customer, $serviceRequest, $teacher);
        $serviceRequest = $this->acceptOffer($teacher, $offer);

        $session = $serviceRequest->sessions()->firstOrFail();
        $this->startAndCompleteSession($teacher, $session);
        $invoice = $this->invoiceForSession($session);
        $this->assertNotNull($invoice);

        Sanctum::actingAs($customer);
        $this->postJson('/api/v1/hire/invoices/'.$invoice->id.'/pay', ['channel' => 'wallet'])->assertOk();

        Sanctum::actingAs($teacher);
        $this->postJson('/api/v1/hire/invoices/'.$invoice->id.'/confirm')->assertOk();

        HireInvoice::query()->whereKey($invoice->id)->update([
            'paid_at' => now()->subDays(31),
            'professional_received_at' => now()->subDays(31),
        ]);

        Sanctum::actingAs($customer);
        $this->getJson('/api/v1/hire/reviews/pending')
            ->assertOk()
            ->assertJsonPath('meta.count', 0);

        $this->postJson('/api/v1/hire/requests', $this->requestPayload([
            'job_type' => HireServiceRequest::JOB_TYPE_ONE_OFF,
            'title' => 'Post after the review window lapsed',
        ]))->assertCreated();
    }

    public function test_confirm_receipt_completes_every_layer_of_the_job(): void
    {
        $teacher = $this->createProfessional();
        $customer = User::factory()->create();
        $this->fundWallet($customer, 50000);

        $serviceRequest = $this->createPostpaidRequest($customer);
        $this->apply($teacher, $serviceRequest);
        $offer = $this->createOffer($customer, $serviceRequest, $teacher, ['price' => 5000]);
        $serviceRequest = $this->acceptOffer($teacher, $offer);

        $session = $serviceRequest->sessions()->firstOrFail();
        $this->startAndCompleteSession($teacher, $session);
        $invoice = $this->invoiceForSession($session);
        $this->assertNotNull($invoice);

        Sanctum::actingAs($customer);
        $this->postJson('/api/v1/hire/invoices/'.$invoice->id.'/pay', ['channel' => 'wallet'])
            ->assertOk()
            ->assertJsonPath('data.can_confirm', false);

        // The professional's "Confirm receipt" settles the whole chain in one call.
        Sanctum::actingAs($teacher);
        $this->postJson('/api/v1/hire/invoices/'.$invoice->id.'/confirm')
            ->assertOk()
            ->assertJsonPath('data.status', HireInvoice::STATUS_PAID)
            ->assertJsonPath('meta.request.status', HireServiceRequest::STATUS_COMPLETED)
            ->assertJsonPath('meta.request.payment_status', HireServiceRequest::PAYMENT_PAID)
            ->assertJsonPath('meta.request.rating_due', true);

        $invoice->refresh();
        $session->refresh();
        $serviceRequest->refresh();

        $this->assertSame(HireInvoice::STATUS_PAID, $invoice->status);
        $this->assertSame(HireJobSession::STATUS_SETTLED, $session->status);
        $this->assertSame(HireServiceRequest::STATUS_COMPLETED, $serviceRequest->status);
        $this->assertSame(HireServiceRequest::PAYMENT_PAID, $serviceRequest->payment_status);
        $this->assertSame(1, (int) $serviceRequest->sessions_settled);
        $this->assertTrue((bool) $serviceRequest->rating_due);
        $this->assertNotNull($serviceRequest->completed_at);

        // The customer is notified and the paid invoice waits in the rating queue.
        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $customer->id,
            'type' => 'hire.payment_received',
        ]);

        Sanctum::actingAs($customer);
        $this->getJson('/api/v1/hire/reviews/pending')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $invoice->id);

        $this->getJson('/api/v1/hire/requests/'.$serviceRequest->id)
            ->assertOk()
            ->assertJsonPath('data.status', HireServiceRequest::STATUS_COMPLETED)
            ->assertJsonPath('data.payment_status', HireServiceRequest::PAYMENT_PAID)
            ->assertJsonPath('data.rating_due', true)
            ->assertJsonPath('data.next_action.actor', 'customer')
            ->assertJsonPath('data.next_action.action', 'review')
            ->assertJsonPath('data.next_action.invoice_id', $invoice->id);

        // The professional has nothing left to confirm.
        Sanctum::actingAs($teacher);
        $this->getJson('/api/v1/hire/requests/'.$serviceRequest->id)
            ->assertOk()
            ->assertJsonPath('data.next_action', null);
    }

    public function test_postpaid_requests_reject_the_legacy_status_and_review_flow(): void
    {
        $customer = User::factory()->create();
        $serviceRequest = $this->createPostpaidRequest($customer);

        Sanctum::actingAs($customer);
        $this->postJson('/api/v1/hire/requests/'.$serviceRequest->id.'/status', [
            'status' => HireServiceRequest::STATUS_IN_PROGRESS,
        ])
            ->assertStatus(409)
            ->assertJsonPath('error.message', 'use_offer_flow');

        $this->postJson('/api/v1/hire/requests/'.$serviceRequest->id.'/review', [
            'rating' => 5,
        ])
            ->assertStatus(409)
            ->assertJsonPath('error.message', 'use_invoice_review');
    }
}
