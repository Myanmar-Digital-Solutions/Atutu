<?php

namespace Tests\Feature;

use App\Modules\HireMe\Models\HireInvoice;
use App\Modules\HireMe\Models\HireJobSession;
use App\Modules\HireMe\Models\HireOffer;
use App\Modules\HireMe\Models\HireProfile;
use App\Modules\HireMe\Models\HireRequestEvent;
use App\Modules\HireMe\Models\HireReview;
use App\Modules\HireMe\Models\HireServiceRequest;
use App\Modules\HireMe\Services\HireConversationService;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminHireMeConsoleTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $customer;

    private User $professional;

    private HireProfile $profile;

    private HireServiceRequest $serviceRequest;

    private HireOffer $offer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->admin()->create();
        $this->customer = User::factory()->create(['name' => 'Console Customer']);
        $this->professional = User::factory()->create(['name' => 'Console Professional']);

        $this->profile = HireProfile::query()->create([
            'user_id' => $this->professional->id,
            'provider_type' => HireProfile::PROVIDER_INDIVIDUAL,
            'profession' => HireProfile::PROFESSION_ENGINEER,
            'headline' => 'Console test engineer',
            'hourly_rate' => 15000,
            'experience_years' => 5,
            'service_radius_km' => 20,
            'status' => HireProfile::STATUS_APPROVED,
            'approved_at' => now(),
        ]);

        $this->serviceRequest = HireServiceRequest::query()->create([
            'code' => 'HIR-CONSOLE-1',
            'customer_id' => $this->customer->id,
            'professional_id' => $this->professional->id,
            'hire_profile_id' => $this->profile->id,
            'profession' => HireProfile::PROFESSION_ENGINEER,
            'title' => 'Console console inspection',
            'description' => 'Inspect the building.',
            'budget_type' => HireServiceRequest::BUDGET_FIXED,
            'budget_min' => 10000,
            'budget_max' => 20000,
            'urgency' => HireServiceRequest::URGENCY_TODAY,
            'address' => 'Mandalay',
            'latitude' => 21.9588,
            'longitude' => 96.0891,
            'status' => HireServiceRequest::STATUS_IN_PROGRESS,
            'payment_status' => HireServiceRequest::PAYMENT_UNPAID,
            'job_type' => HireServiceRequest::JOB_TYPE_ONE_OFF,
            'agreed_amount' => 20000,
            'sessions_total' => 4,
        ]);

        $this->offer = HireOffer::query()->create([
            'request_id' => $this->serviceRequest->id,
            'conversation_id' => app(HireConversationService::class)->between($this->customer, $this->professional)->id,
            'created_by' => $this->customer->id,
            'offered_by' => HireOffer::OFFERED_BY_CUSTOMER,
            'professional_id' => $this->professional->id,
            'hire_profile_id' => $this->profile->id,
            'job_type' => HireServiceRequest::JOB_TYPE_ONE_OFF,
            'currency' => 'ATT',
            'price' => 20000,
            'total_amount' => 20000,
            'sessions_count' => 4,
            'settlement_plan' => HireOffer::SETTLEMENT_PER_SESSION,
            'status' => HireOffer::STATUS_PENDING,
            'expires_at' => now()->addHour(),
        ]);
    }

    private function jobSession(int $sequence, string $status = HireJobSession::STATUS_APPROVED): HireJobSession
    {
        return HireJobSession::query()->create([
            'request_id' => $this->serviceRequest->id,
            'offer_id' => $this->offer->id,
            'professional_id' => $this->professional->id,
            'sequence' => $sequence,
            'status' => $status,
            'scheduled_start_at' => now()->subHour(),
            'duration_minutes' => 60,
            'hours_worked' => 1,
            'amount' => 5000,
            'currency' => 'ATT',
            'approved_at' => now(),
        ]);
    }

    private function invoice(int $sequence, string $status = HireInvoice::STATUS_ISSUED, ?HireJobSession $session = null): HireInvoice
    {
        $invoice = HireInvoice::query()->create([
            'number' => 'INV-CONSOLE-'.$sequence,
            'service_request_id' => $this->serviceRequest->id,
            'sequence' => $sequence,
            'customer_id' => $this->customer->id,
            'professional_id' => $this->professional->id,
            'currency' => 'ATT',
            'items' => [['label' => 'Session '.$sequence, 'amount' => 5000]],
            'subtotal' => 5000,
            'platform_fee' => 500,
            'total' => 5000,
            'professional_payout' => 4500,
            'commission_bps' => 1000,
            'commission_status' => HireInvoice::COMMISSION_PENDING,
            'status' => $status,
            'issued_at' => now(),
            'due_at' => now()->addWeek(),
        ]);

        if ($session !== null) {
            $invoice->sessions()->attach($session->id, ['amount' => 5000]);
        }

        return $invoice;
    }

    public function test_admin_can_browse_every_console_page_and_export(): void
    {
        $session = $this->jobSession(1);
        $invoice = $this->invoice(1, HireInvoice::STATUS_ISSUED, $session);

        $review = HireReview::query()->create([
            'service_request_id' => $this->serviceRequest->id,
            'invoice_id' => $invoice->id,
            'session_id' => $session->id,
            'customer_id' => $this->customer->id,
            'professional_id' => $this->professional->id,
            'rating' => 5,
            'comment' => 'Console review comment.',
            'is_public' => true,
        ]);

        $this->actingAs($this->admin);

        $this->get(route('admin.hireme.offers.index'))->assertOk()->assertSee('Offer history')->assertSee('#'.$this->offer->id);
        $this->get(route('admin.hireme.offers.index', ['status' => 'pending', 'q' => 'HIR-CONSOLE-1']))->assertOk();
        $this->get(route('admin.hireme.offers.show', $this->offer))->assertOk()->assertSee('Offer summary');

        $this->get(route('admin.hireme.sessions.index'))->assertOk()->assertSee('Session history');
        $this->get(route('admin.hireme.sessions.index', ['status' => 'approved', 'q' => 'HIR-CONSOLE-1']))->assertOk();
        $this->get(route('admin.hireme.sessions.show', $session))->assertOk()->assertSee('Session summary');

        $this->get(route('admin.hireme.invoices.index'))->assertOk()->assertSee('Invoice history')->assertSee('INV-CONSOLE-1');
        $this->get(route('admin.hireme.invoices.index', ['status' => 'issued', 'coverage' => 'open']))->assertOk();
        $this->get(route('admin.hireme.invoices.show', $invoice))->assertOk()->assertSee('Admin actions');

        $this->get(route('admin.hireme.disputes.index'))->assertOk()->assertSee('Dispute queue');

        $this->get(route('admin.hireme.reviews.index'))->assertOk()->assertSee('Review history')->assertSee('Console review comment.');
        $this->get(route('admin.hireme.reviews.index', ['visibility' => 'visible', 'rating' => '5']))->assertOk();
        $this->get(route('admin.hireme.reviews.show', $review))->assertOk()->assertSee('Moderation');

        $this->get(route('admin.hireme.requests.show', $this->serviceRequest))->assertOk()->assertSee('Offers');
        $this->get(route('admin.hireme.profiles.show', $this->profile))->assertOk()->assertSee('Recent sessions');

        $this->get(route('admin.hireme.offers.export'))->assertOk();
        $this->get(route('admin.hireme.sessions.export'))->assertOk();
        $this->get(route('admin.hireme.invoices.export'))->assertOk();
        $this->get(route('admin.hireme.reviews.export'))->assertOk();
        $this->get(route('admin.hireme.requests.export'))->assertOk();
    }

    public function test_dispute_queue_offers_inline_resolution_actions(): void
    {
        $invoice = $this->invoice(9, HireInvoice::STATUS_DISPUTED);
        $invoice->forceFill(['disputed_at' => now()])->save();

        $this->actingAs($this->admin)
            ->get(route('admin.hireme.disputes.index'))
            ->assertOk()
            ->assertSee('INV-CONSOLE-9')
            ->assertSee('Release')
            ->assertSee('Refund')
            ->assertSee('Rework')
            ->assertSee('Open invoice');
    }

    public function test_admin_can_settle_refund_rework_and_void_invoices(): void
    {
        $settledSession = $this->jobSession(1);
        $refundedSession = $this->jobSession(2);
        $reworkSession = $this->jobSession(3);
        $voidSession = $this->jobSession(4);

        $settleInvoice = $this->invoice(1, HireInvoice::STATUS_ISSUED, $settledSession);
        $refundInvoice = $this->invoice(2, HireInvoice::STATUS_ISSUED, $refundedSession);
        $reworkInvoice = $this->invoice(3, HireInvoice::STATUS_ISSUED, $reworkSession);
        $voidInvoice = $this->invoice(4, HireInvoice::STATUS_ISSUED, $voidSession);

        $this->actingAs($this->admin);

        $this->post(route('admin.hireme.invoices.settle', $settleInvoice))->assertRedirect()->assertSessionHasNoErrors();

        $settleInvoice->refresh();
        $this->assertSame(HireInvoice::STATUS_PAID, $settleInvoice->status);
        $this->assertSame(HireInvoice::COMMISSION_COLLECTED, $settleInvoice->commission_status);
        $this->assertSame(HireJobSession::STATUS_SETTLED, $settledSession->refresh()->status);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'admin.hire_invoice_settled',
            'subject_id' => $settleInvoice->id,
        ]);

        $this->post(route('admin.hireme.invoices.refund', $refundInvoice), ['reason' => 'Customer cancelled.'])
            ->assertRedirect()->assertSessionHasNoErrors();

        $refundInvoice->refresh();
        $this->assertSame(HireInvoice::STATUS_VOID, $refundInvoice->status);
        $this->assertSame(HireJobSession::STATUS_CANCELLED, $refundedSession->refresh()->status);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'admin.hire_invoice_refunded',
            'subject_id' => $refundInvoice->id,
        ]);
        $this->assertDatabaseHas('hire_request_events', [
            'service_request_id' => $this->serviceRequest->id,
            'type' => HireRequestEvent::TYPE_INVOICE_REFUNDED,
        ]);

        $this->post(route('admin.hireme.invoices.rework', $reworkInvoice), ['reason' => 'Patch the ceiling again.'])
            ->assertRedirect()->assertSessionHasNoErrors();

        $reworkInvoice->refresh();
        $this->assertSame(HireInvoice::STATUS_VOID, $reworkInvoice->status);
        $reworkSession->refresh();
        $this->assertSame(HireJobSession::STATUS_REWORK_REQUESTED, $reworkSession->status);
        $this->assertSame(1, $reworkSession->rework_count);
        $this->assertSame('Patch the ceiling again.', $reworkSession->rework_reason);

        $this->post(route('admin.hireme.invoices.void', $voidInvoice), ['reason' => 'Issued in error.'])
            ->assertRedirect()->assertSessionHasNoErrors();

        $voidInvoice->refresh();
        $this->assertSame(HireInvoice::STATUS_VOID, $voidInvoice->status);
        $this->assertSame(HireJobSession::STATUS_CANCELLED, $voidSession->refresh()->status);
    }

    public function test_invoice_actions_require_a_reason_and_reject_void_invoices(): void
    {
        $session = $this->jobSession(1);
        $invoice = $this->invoice(1, HireInvoice::STATUS_ISSUED, $session);

        $this->actingAs($this->admin);

        $this->post(route('admin.hireme.invoices.refund', $invoice), ['reason' => ''])
            ->assertSessionHasErrors('reason');
        $this->post(route('admin.hireme.invoices.rework', $invoice), ['reason' => ''])
            ->assertSessionHasErrors('reason');
        $this->post(route('admin.hireme.invoices.void', $invoice), ['reason' => ''])
            ->assertSessionHasErrors('reason');

        $this->assertSame(HireInvoice::STATUS_ISSUED, $invoice->refresh()->status);

        $invoice->forceFill(['status' => HireInvoice::STATUS_VOID, 'voided_at' => now()])->save();

        $this->post(route('admin.hireme.invoices.refund', $invoice), ['reason' => 'Again'])
            ->assertSessionHasErrors('invoice');
        $this->post(route('admin.hireme.invoices.rework', $invoice), ['reason' => 'Again'])
            ->assertSessionHasErrors('invoice');
        $this->post(route('admin.hireme.invoices.void', $invoice), ['reason' => 'Again'])
            ->assertSessionHasErrors('invoice');
    }

    public function test_admin_can_hide_and_restore_a_review(): void
    {
        $review = HireReview::query()->create([
            'service_request_id' => $this->serviceRequest->id,
            'customer_id' => $this->customer->id,
            'professional_id' => $this->professional->id,
            'rating' => 2,
            'comment' => 'Review to hide.',
            'is_public' => true,
        ]);

        $this->actingAs($this->admin);

        $this->post(route('admin.hireme.reviews.hide', $review), ['reason' => 'Abusive language.'])
            ->assertRedirect()->assertSessionHasNoErrors();

        $review->refresh();
        $this->assertNotNull($review->hidden_at);
        $this->assertSame($this->admin->id, $review->hidden_by);
        $this->assertFalse($review->is_public);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'admin.hire_review_hidden',
            'subject_id' => $review->id,
        ]);
        $this->assertDatabaseHas('hire_request_events', [
            'service_request_id' => $this->serviceRequest->id,
            'type' => HireRequestEvent::TYPE_REVIEW_HIDDEN,
        ]);
        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $this->professional->id,
            'type' => 'hire.review_hidden',
        ]);

        $this->post(route('admin.hireme.reviews.unhide', $review))
            ->assertRedirect()->assertSessionHasNoErrors();

        $review->refresh();
        $this->assertNull($review->hidden_at);
        $this->assertNull($review->hidden_by);
        $this->assertTrue($review->is_public);
        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $this->professional->id,
            'type' => 'hire.review_unhidden',
        ]);
    }

    public function test_hiding_a_review_requires_a_reason(): void
    {
        $review = HireReview::query()->create([
            'service_request_id' => $this->serviceRequest->id,
            'customer_id' => $this->customer->id,
            'professional_id' => $this->professional->id,
            'rating' => 3,
            'is_public' => true,
        ]);

        $this->actingAs($this->admin)
            ->post(route('admin.hireme.reviews.hide', $review), ['reason' => ''])
            ->assertSessionHasErrors('reason');

        $this->assertNull($review->refresh()->hidden_at);
    }

    public function test_admin_can_unblock_a_professional(): void
    {
        $this->profile->forceFill([
            'jobs_blocked_at' => now(),
            'jobs_blocked_reason' => 'Commission debt exceeded the credit limit.',
        ])->save();

        $this->actingAs($this->admin)
            ->post(route('admin.hireme.profiles.unblock', $this->profile))
            ->assertRedirect();

        $this->profile->refresh();
        $this->assertNull($this->profile->jobs_blocked_at);
        $this->assertNull($this->profile->jobs_blocked_reason);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'admin.hire_profile_unblocked',
            'subject_id' => $this->profile->id,
        ]);
        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $this->professional->id,
            'type' => 'hire.profile_unblocked',
        ]);
    }

    public function test_admin_can_adjust_a_professional_wallet_from_the_console(): void
    {
        $this->actingAs($this->admin)
            ->post(route('admin.hireme.profiles.adjust', $this->profile), [
                'type' => 'credit',
                'amount' => 4000,
                'description' => 'Console goodwill credit.',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'admin.hire_profile_wallet_adjusted',
            'subject_id' => $this->profile->id,
        ]);
        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $this->professional->id,
            'type' => 'wallet.adjusted',
        ]);
        $this->assertSame(
            4000,
            app(WalletService::class)->summary($this->professional->refresh())['balance'],
        );

        $this->get(route('admin.hireme.profiles.show', $this->profile))
            ->assertOk()
            ->assertSee('Wallet &amp; commission', false)
            ->assertSee('Console goodwill credit.');

        $this->post(route('admin.hireme.profiles.adjust', $this->profile), [
            'type' => 'debit',
            'amount' => 500000,
            'description' => 'More than the balance.',
        ])->assertSessionHasErrors('wallet');
    }

    public function test_non_admins_cannot_reach_the_console_or_moderate(): void
    {
        $session = $this->jobSession(1);
        $invoice = $this->invoice(1, HireInvoice::STATUS_ISSUED, $session);
        $review = HireReview::query()->create([
            'service_request_id' => $this->serviceRequest->id,
            'customer_id' => $this->customer->id,
            'professional_id' => $this->professional->id,
            'rating' => 4,
            'is_public' => true,
        ]);

        $this->actingAs(User::factory()->create());

        $this->get(route('admin.hireme.offers.index'))->assertForbidden();
        $this->get(route('admin.hireme.sessions.index'))->assertForbidden();
        $this->get(route('admin.hireme.invoices.index'))->assertForbidden();
        $this->get(route('admin.hireme.disputes.index'))->assertForbidden();
        $this->get(route('admin.hireme.reviews.index'))->assertForbidden();
        $this->post(route('admin.hireme.invoices.settle', $invoice))->assertForbidden();
        $this->post(route('admin.hireme.reviews.hide', $review), ['reason' => 'Nope'])->assertForbidden();
        $this->post(route('admin.hireme.profiles.unblock', $this->profile))->assertForbidden();
        $this->post(route('admin.hireme.profiles.adjust', $this->profile), [
            'type' => 'credit',
            'amount' => 100,
            'description' => 'Nope.',
        ])->assertForbidden();

        $this->assertSame(HireInvoice::STATUS_ISSUED, $invoice->refresh()->status);
        $this->assertNull($review->refresh()->hidden_at);
    }
}
