<?php

namespace Tests\Feature;

use App\Modules\HireMe\Models\HireInvoice;
use App\Modules\HireMe\Models\HireJobSession;
use App\Modules\HireMe\Models\HireProfile;
use App\Modules\HireMe\Models\HireServiceRequest;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class HireMeScheduledJobsTest extends TestCase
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

    private function acceptOffer(User $customer, User $professional, array $offerAttributes = []): HireServiceRequest
    {
        $serviceRequest = $this->createRequest($customer);

        Sanctum::actingAs($professional);
        $this->postJson('/api/v1/hire/requests/'.$serviceRequest->id.'/apply', [
            'amount' => 5000,
            'message' => 'I can help tonight.',
        ])->assertCreated();

        Sanctum::actingAs($customer);
        $offerId = (int) $this->postJson('/api/v1/hire/requests/'.$serviceRequest->id.'/offers', array_merge([
            'professional_id' => $professional->id,
            'price' => 5000,
            'scheduled_start_at' => now()->addHours(2)->toIso8601String(),
            'session_duration_minutes' => 90,
        ], $offerAttributes))
            ->assertCreated()
            ->json('data.offer.id');

        Sanctum::actingAs($professional);
        $id = (int) $this->postJson('/api/v1/hire/offers/'.$offerId.'/accept')
            ->assertOk()
            ->json('data.request.id');

        return HireServiceRequest::query()->findOrFail($id);
    }

    private function completedJob(User $customer, User $professional): HireServiceRequest
    {
        $serviceRequest = $this->acceptOffer($customer, $professional);
        $session = $serviceRequest->sessions()->firstOrFail();

        Sanctum::actingAs($professional);
        $this->postJson('/api/v1/hire/sessions/'.$session->id.'/start')->assertOk();
        $this->postJson('/api/v1/hire/sessions/'.$session->id.'/complete', ['notes' => 'Done.'])->assertOk();

        return $serviceRequest->refresh();
    }

    private function issuedInvoice(User $customer, User $professional): HireInvoice
    {
        $serviceRequest = $this->completedJob($customer, $professional);

        return HireInvoice::query()
            ->where('service_request_id', $serviceRequest->id)
            ->latest('id')
            ->firstOrFail();
    }

    private function legacyCompletedSession(User $customer, User $professional): HireServiceRequest
    {
        $serviceRequest = $this->acceptOffer($customer, $professional);
        $session = $serviceRequest->sessions()->firstOrFail();

        $session->forceFill([
            'status' => HireJobSession::STATUS_WORK_COMPLETED,
            'work_completed_at' => now(),
        ])->save();

        $serviceRequest->forceFill(['status' => HireServiceRequest::STATUS_WORK_COMPLETED])->save();

        return $serviceRequest->refresh();
    }

    private function settledInvoice(User $customer, User $professional): HireInvoice
    {
        $invoice = $this->issuedInvoice($customer, $professional);

        Sanctum::actingAs($customer);
        $this->postJson('/api/v1/hire/invoices/'.$invoice->id.'/pay', ['channel' => 'cash'])->assertOk();

        Sanctum::actingAs($professional);
        $this->postJson('/api/v1/hire/invoices/'.$invoice->id.'/confirm')->assertOk();

        return $invoice->refresh();
    }

    private function notificationCount(string $type, int $userId): int
    {
        return DB::table('user_notifications')
            ->where('type', $type)
            ->where('user_id', $userId)
            ->count();
    }

    public function test_auto_approve_command_respects_the_window(): void
    {
        config(['atutu.hire_me.auto_approve_hours' => 24]);

        $teacher = $this->createProfessional();
        $customer = User::factory()->create();
        $serviceRequest = $this->legacyCompletedSession($customer, $teacher);
        $session = $serviceRequest->sessions()->firstOrFail();

        $this->artisan('hire:auto-approve')->assertExitCode(0);

        $this->assertSame(HireJobSession::STATUS_WORK_COMPLETED, $session->refresh()->status);
        $this->assertSame(0, HireInvoice::query()->count());

        $session->forceFill(['work_completed_at' => now()->subHours(25)])->save();

        $this->artisan('hire:auto-approve')->assertExitCode(0);

        $this->assertSame(HireJobSession::STATUS_PAYMENT_PENDING, $session->refresh()->status);
        $this->assertSame(HireServiceRequest::STATUS_AWAITING_PAYMENT, $serviceRequest->refresh()->status);

        $invoice = HireInvoice::query()->firstOrFail();
        $this->assertSame(HireInvoice::STATUS_ISSUED, $invoice->status);
        $this->assertSame(5000, (int) $invoice->total);
    }

    public function test_auto_approve_is_skipped_when_disabled(): void
    {
        $teacher = $this->createProfessional();
        $customer = User::factory()->create();
        $serviceRequest = $this->legacyCompletedSession($customer, $teacher);
        $session = $serviceRequest->sessions()->firstOrFail();

        $session->forceFill(['work_completed_at' => now()->subDays(3)])->save();

        $this->artisan('hire:auto-approve')->assertExitCode(0);

        $this->assertSame(HireJobSession::STATUS_WORK_COMPLETED, $session->refresh()->status);
        $this->assertSame(0, HireInvoice::query()->count());
    }

    public function test_session_reminders_are_sent_once_per_window(): void
    {
        $teacher = $this->createProfessional();
        $customer = User::factory()->create();

        $serviceRequest = $this->acceptOffer($customer, $teacher);
        $session = $serviceRequest->sessions()->firstOrFail();

        $this->artisan('hire:session-reminders')->assertExitCode(0);

        $this->assertSame(1, $this->notificationCount('hire.session_reminder', $customer->id));
        $this->assertSame(1, $this->notificationCount('hire.session_reminder', $teacher->id));
        $this->assertNotEmpty($session->refresh()->metadata['reminder_24h_at']);

        $this->artisan('hire:session-reminders')->assertExitCode(0);

        $this->assertSame(1, $this->notificationCount('hire.session_reminder', $customer->id));
        $this->assertSame(1, $this->notificationCount('hire.session_reminder', $teacher->id));

        $session->forceFill(['scheduled_start_at' => now()->addMinutes(30)])->save();

        $this->artisan('hire:session-reminders')->assertExitCode(0);

        $this->assertSame(2, $this->notificationCount('hire.session_reminder', $customer->id));
        $this->assertSame(2, $this->notificationCount('hire.session_reminder', $teacher->id));
        $this->assertNotEmpty($session->refresh()->metadata['reminder_1h_at']);
    }

    public function test_payment_reminders_are_sent_once(): void
    {
        $teacher = $this->createProfessional();
        $customer = User::factory()->create();
        $invoice = $this->issuedInvoice($customer, $teacher);

        Sanctum::actingAs($customer);
        $this->postJson('/api/v1/hire/invoices/'.$invoice->id.'/pay', ['channel' => 'cash'])->assertOk();

        $invoice->refresh()->forceFill(['customer_sent_at' => now()->subHours(49)])->save();

        $this->artisan('hire:payment-reminders')->assertExitCode(0);

        $this->assertSame(1, $this->notificationCount('hire.payment_reminder', $teacher->id));
        $this->assertNotEmpty($invoice->refresh()->metadata['reminder_professional_at']);

        $this->artisan('hire:payment-reminders')->assertExitCode(0);

        $this->assertSame(1, $this->notificationCount('hire.payment_reminder', $teacher->id));

        $stale = $this->issuedInvoice($customer, $teacher);
        $stale->forceFill([
            'issued_at' => now()->subHours(73),
            'due_at' => now()->subDay(),
        ])->save();

        $this->artisan('hire:payment-reminders')->assertExitCode(0);

        $this->assertSame(1, $this->notificationCount('hire.payment_reminder', $customer->id));
        $this->assertSame(HireInvoice::STATUS_OVERDUE, $stale->refresh()->status);
    }

    public function test_rating_reconcile_repairs_drifted_aggregates(): void
    {
        $teacher = $this->createProfessional();
        $customer = User::factory()->create();
        $invoice = $this->settledInvoice($customer, $teacher);

        Sanctum::actingAs($customer);
        $this->postJson('/api/v1/hire/reviews', [
            'invoice_id' => $invoice->id,
            'rating' => 4,
        ])->assertCreated();

        $profile = HireProfile::query()->where('user_id', $teacher->id)->firstOrFail();
        $profile->forceFill(['rating_avg' => 1.0, 'ratings_count' => 9])->save();

        $this->artisan('hire:reconcile-ratings')->assertExitCode(0);

        $profile->refresh();

        $this->assertSame(4.0, (float) $profile->rating_avg);
        $this->assertSame(1, (int) $profile->ratings_count);
    }

    public function test_commission_reconcile_repairs_and_alerts(): void
    {
        $admin = User::factory()->admin()->create();
        $teacher = $this->createProfessional();
        $customer = User::factory()->create();
        $invoice = $this->settledInvoice($customer, $teacher);

        $invoice->forceFill(['commission_status' => HireInvoice::COMMISSION_PENDING])->save();

        $this->artisan('hire:reconcile-commissions')->assertExitCode(0);

        $invoice->refresh();

        $this->assertSame(HireInvoice::COMMISSION_COLLECTED, $invoice->commission_status);
        $this->assertNotNull($invoice->commission_collected_at);

        $invoice->forceFill([
            'commission_status' => HireInvoice::COMMISSION_PENDING,
            'commission_collected_at' => null,
            'metadata' => ['service_request_code' => data_get($invoice->metadata, 'service_request_code')],
        ])->save();

        $this->artisan('hire:reconcile-commissions')->assertExitCode(0);

        $this->assertSame(1, $this->notificationCount('hire.commission_reconcile', $admin->id));
        $this->assertNotEmpty($invoice->refresh()->metadata['commission_alert_at']);
    }

    public function test_rating_required_blocks_new_requests_until_reviewed(): void
    {
        $teacher = $this->createProfessional();
        $customer = User::factory()->create();

        $this->settledInvoice($customer, $teacher);

        $serviceRequest = HireServiceRequest::query()->where('customer_id', $customer->id)->firstOrFail();
        $this->assertTrue((bool) $serviceRequest->rating_due);

        Sanctum::actingAs($customer);
        $this->getJson('/api/v1/hire/meta')
            ->assertOk()
            ->assertJsonPath('data.rating_required', true);

        $this->postJson('/api/v1/hire/requests', [
            'profession' => HireProfile::PROFESSION_TEACHER,
            'title' => 'Another lesson',
            'description' => 'More trigonometry practice.',
            'budget_type' => HireServiceRequest::BUDGET_FIXED,
            'budget_min' => 1000,
            'budget_max' => 20000,
            'address' => 'Bahan Township, Yangon',
            'latitude' => 16.8060,
            'longitude' => 96.1560,
            'job_type' => HireServiceRequest::JOB_TYPE_ONE_OFF,
        ])
            ->assertStatus(422)
            ->assertJsonStructure(['error' => ['details' => ['rating']]]);

        config(['atutu.hire_me.rating_required' => false]);

        $this->postJson('/api/v1/hire/requests', [
            'profession' => HireProfile::PROFESSION_TEACHER,
            'title' => 'Another lesson',
            'description' => 'More trigonometry practice.',
            'budget_type' => HireServiceRequest::BUDGET_FIXED,
            'budget_min' => 1000,
            'budget_max' => 20000,
            'address' => 'Bahan Township, Yangon',
            'latitude' => 16.8060,
            'longitude' => 96.1560,
            'job_type' => HireServiceRequest::JOB_TYPE_ONE_OFF,
        ])->assertCreated();
    }
}
