<?php

namespace Tests\Feature;

use App\Modules\HireMe\Models\HireInvoice;
use App\Modules\HireMe\Models\HireProfile;
use App\Modules\HireMe\Models\HireRequestEvent;
use App\Modules\HireMe\Models\HireServiceRequest;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminHireMeTest extends TestCase
{
    use RefreshDatabase;

    private function profile(User $user, array $attributes = []): HireProfile
    {
        return HireProfile::query()->create(array_merge([
            'user_id' => $user->id,
            'provider_type' => HireProfile::PROVIDER_INDIVIDUAL,
            'profession' => HireProfile::PROFESSION_ENGINEER,
            'headline' => 'Structural engineer for residential builds',
            'license_number' => 'EC-99120',
            'hourly_rate' => 15000,
            'experience_years' => 8,
            'service_radius_km' => 25,
            'base_address' => 'Mandalay',
            'latitude' => 21.9588,
            'longitude' => 96.0891,
            'status' => HireProfile::STATUS_PENDING,
        ], $attributes));
    }

    private function serviceRequest(User $customer, array $attributes = []): HireServiceRequest
    {
        return HireServiceRequest::query()->create(array_merge([
            'code' => 'HIR-'.uniqid(),
            'customer_id' => $customer->id,
            'profession' => HireProfile::PROFESSION_ENGINEER,
            'title' => 'Inspect a two-storey house',
            'description' => 'Check foundation cracks before renovation.',
            'budget_type' => HireServiceRequest::BUDGET_FIXED,
            'budget_min' => 20000,
            'budget_max' => 40000,
            'urgency' => HireServiceRequest::URGENCY_TODAY,
            'address' => 'Chanayethazan, Mandalay',
            'latitude' => 21.9711,
            'longitude' => 96.0835,
            'status' => HireServiceRequest::STATUS_OPEN,
            'payment_status' => HireServiceRequest::PAYMENT_UNPAID,
        ], $attributes));
    }

    public function test_admin_can_review_requests_and_decide_on_professional_profiles(): void
    {
        $admin = User::factory()->admin()->create();
        $engineer = User::factory()->create(['name' => 'Engineer Aung']);
        $profile = $this->profile($engineer, ['is_online' => true]);
        $customer = User::factory()->create();
        $serviceRequest = $this->serviceRequest($customer);

        HireRequestEvent::query()->create([
            'service_request_id' => $serviceRequest->id,
            'actor_id' => $customer->id,
            'type' => HireRequestEvent::TYPE_REQUEST_CREATED,
            'message' => 'Customer posted the request.',
        ]);

        $this->actingAs($admin);

        $this->get(route('admin.hireme.index'))
            ->assertOk()
            ->assertSee('Engineer Aung')
            ->assertSee('Structural engineer for residential builds');

        $this->get(route('admin.hireme.index', ['status' => 'pending', 'q' => 'Engineer']))
            ->assertOk()
            ->assertSee('Engineer Aung');

        $this->get(route('admin.hireme.requests.index'))
            ->assertOk()
            ->assertSee($serviceRequest->code);

        $this->get(route('admin.hireme.requests.index', [
            'status' => 'open',
            'payment' => 'unpaid',
            'q' => $serviceRequest->code,
        ]))->assertOk();

        $this->get(route('admin.hireme.requests.show', $serviceRequest))
            ->assertOk()
            ->assertSee('Customer posted the request.')
            ->assertSee('Inspect a two-storey house');

        $this->post(route('admin.hireme.profiles.approve', $profile))
            ->assertRedirect();

        $profile->refresh();
        $this->assertSame(HireProfile::STATUS_APPROVED, $profile->status);
        $this->assertNotNull($profile->approved_at);

        $this->post(route('admin.hireme.profiles.reject', $profile), [
            'reason' => 'Licence could not be verified.',
        ])->assertRedirect();

        $profile->refresh();
        $this->assertSame(HireProfile::STATUS_REJECTED, $profile->status);
        $this->assertSame('Licence could not be verified.', $profile->rejection_reason);
        $this->assertFalse($profile->is_online);

        $this->post(route('admin.hireme.profiles.suspend', $profile))->assertRedirect();

        $profile->refresh();
        $this->assertSame(HireProfile::STATUS_SUSPENDED, $profile->status);
        $this->assertFalse($profile->is_online);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'admin.hire_profile_rejected',
            'subject_id' => $profile->id,
        ]);

        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $engineer->id,
            'type' => 'hire.profile_approved',
        ]);
        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $engineer->id,
            'type' => 'hire.profile_rejected',
            'body' => 'Licence could not be verified.',
        ]);
        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $engineer->id,
            'type' => 'hire.profile_suspended',
        ]);
    }

    public function test_admin_can_manage_every_field_on_a_professional_profile(): void
    {
        $admin = User::factory()->admin()->create();
        $engineer = User::factory()->create(['name' => 'Engineer Aung']);
        $profile = $this->profile($engineer);

        $this->actingAs($admin);

        $this->get(route('admin.hireme.profiles.show', $profile))
            ->assertOk()
            ->assertSee('Identity &amp; credentials', false)
            ->assertSee('Structural engineer for residential builds')
            ->assertSee('EC-99120');

        $this->put(route('admin.hireme.profiles.update', $profile), [
            'provider_type' => HireProfile::PROVIDER_BUSINESS,
            'profession' => HireProfile::PROFESSION_DEVELOPER,
            'headline' => 'Full-stack team for hire',
            'bio' => 'We build Laravel and Flutter products.',
            'business_name' => 'Aung Digital Studio',
            'license_number' => 'REG-4471',
            'credentials' => 'Registered company · 3 senior engineers',
            'hourly_rate' => 32000,
            'currency' => 'usd',
            'experience_years' => 12,
            'service_radius_km' => 60,
            'base_address' => 'Yangon',
            'latitude' => '16.8409',
            'longitude' => '96.1735',
            'is_online' => '1',
            'available_now' => '1',
            'status' => HireProfile::STATUS_APPROVED,
            'commission_bps' => 900,
            'jobs_blocked_at' => '2026-11-05 10:00:00',
            'jobs_blocked_reason' => 'Outstanding commission debt',
            'rating_avg' => 4.75,
            'ratings_count' => 12,
            'jobs_completed' => 9,
            'cancelled_jobs' => 2,
            'total_earnings' => 123000,
            'metadata' => '{"tier":"gold","verified_docs":true}',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $profile->refresh();

        $this->assertSame(HireProfile::PROVIDER_BUSINESS, $profile->provider_type);
        $this->assertSame(HireProfile::PROFESSION_DEVELOPER, $profile->profession);
        $this->assertSame('Full-stack team for hire', $profile->headline);
        $this->assertSame('We build Laravel and Flutter products.', $profile->bio);
        $this->assertSame('Aung Digital Studio', $profile->business_name);
        $this->assertSame('REG-4471', $profile->license_number);
        $this->assertSame(32000, $profile->hourly_rate);
        $this->assertSame('USD', $profile->currency);
        $this->assertSame(12, $profile->experience_years);
        $this->assertSame(60, $profile->service_radius_km);
        $this->assertSame('Yangon', $profile->base_address);
        $this->assertEqualsWithDelta(16.8409, $profile->latitude, 0.0000001);
        $this->assertEqualsWithDelta(96.1735, $profile->longitude, 0.0000001);
        $this->assertSame(HireProfile::STATUS_APPROVED, $profile->status);
        $this->assertTrue($profile->is_online);
        $this->assertTrue($profile->available_now);
        $this->assertNotNull($profile->approved_at);
        $this->assertNotNull($profile->last_online_at);
        $this->assertNotNull($profile->location_updated_at);
        $this->assertSame(900, $profile->commission_bps);
        $this->assertNotNull($profile->jobs_blocked_at);
        $this->assertSame('Outstanding commission debt', $profile->jobs_blocked_reason);
        $this->assertEqualsWithDelta(4.75, $profile->rating_avg, 0.001);
        $this->assertSame(12, $profile->ratings_count);
        $this->assertSame(9, $profile->jobs_completed);
        $this->assertSame(2, $profile->cancelled_jobs);
        $this->assertSame(123000, $profile->total_earnings);
        $this->assertSame(['tier' => 'gold', 'verified_docs' => true], $profile->metadata);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'admin.hire_profile_updated',
            'subject_id' => $profile->id,
        ]);
        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $engineer->id,
            'type' => 'hire.profile_approved',
        ]);

        $this->get(route('admin.hireme.profiles.show', $profile))
            ->assertOk()
            ->assertSee('Full-stack team for hire')
            ->assertSee('Aung Digital Studio');
    }

    public function test_updating_a_profile_to_rejected_requires_a_reason_and_takes_it_offline(): void
    {
        $admin = User::factory()->admin()->create();
        $profile = $this->profile(User::factory()->create(), [
            'status' => HireProfile::STATUS_APPROVED,
            'is_online' => true,
            'available_now' => true,
        ]);

        $this->actingAs($admin);

        $this->put(route('admin.hireme.profiles.update', $profile), $this->profilePayload([
            'status' => HireProfile::STATUS_REJECTED,
            'rejection_reason' => '',
            'is_online' => '1',
            'available_now' => '1',
        ]))->assertSessionHasErrors('rejection_reason');

        $this->assertSame(HireProfile::STATUS_APPROVED, $profile->refresh()->status);

        $this->put(route('admin.hireme.profiles.update', $profile), $this->profilePayload([
            'status' => HireProfile::STATUS_REJECTED,
            'rejection_reason' => 'Licence could not be verified.',
            'is_online' => '1',
            'available_now' => '1',
        ]))->assertRedirect()->assertSessionHasNoErrors();

        $profile->refresh();

        $this->assertSame(HireProfile::STATUS_REJECTED, $profile->status);
        $this->assertSame('Licence could not be verified.', $profile->rejection_reason);
        $this->assertNotNull($profile->rejected_at);
        $this->assertFalse($profile->is_online);
        $this->assertFalse($profile->available_now);
        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $profile->user_id,
            'type' => 'hire.profile_rejected',
            'body' => 'Licence could not be verified.',
        ]);
    }

    public function test_non_admins_cannot_manage_a_professional_profile(): void
    {
        $profile = $this->profile(User::factory()->create());

        $this->actingAs(User::factory()->create())
            ->get(route('admin.hireme.profiles.show', $profile))
            ->assertForbidden();

        $this->put(route('admin.hireme.profiles.update', $profile), $this->profilePayload())
            ->assertForbidden();
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function profilePayload(array $overrides = []): array
    {
        return array_merge([
            'provider_type' => HireProfile::PROVIDER_INDIVIDUAL,
            'profession' => HireProfile::PROFESSION_ENGINEER,
            'headline' => 'Structural engineer for residential builds',
            'bio' => null,
            'business_name' => null,
            'license_number' => 'EC-99120',
            'credentials' => null,
            'hourly_rate' => 15000,
            'currency' => 'ATT',
            'experience_years' => 8,
            'service_radius_km' => 25,
            'base_address' => 'Mandalay',
            'latitude' => null,
            'longitude' => null,
            'is_online' => '0',
            'available_now' => '0',
            'status' => HireProfile::STATUS_PENDING,
            'rejection_reason' => null,
            'commission_bps' => null,
            'jobs_blocked_at' => null,
            'jobs_blocked_reason' => null,
            'rating_avg' => 5,
            'ratings_count' => 0,
            'jobs_completed' => 0,
            'cancelled_jobs' => 0,
            'total_earnings' => 0,
            'metadata' => null,
        ], $overrides);
    }

    public function test_rejecting_a_profile_requires_a_reason(): void
    {
        $admin = User::factory()->admin()->create();
        $profile = $this->profile(User::factory()->create());

        $this->actingAs($admin)
            ->post(route('admin.hireme.profiles.reject', $profile), ['reason' => ''])
            ->assertSessionHasErrors('reason');

        $this->assertSame(HireProfile::STATUS_PENDING, $profile->refresh()->status);
    }

    public function test_non_admins_cannot_open_hireme_administration(): void
    {
        $this->actingAs(User::factory()->create())
            ->get(route('admin.hireme.index'))
            ->assertForbidden();
    }

    public function test_revenue_stats_only_count_paid_invoices(): void
    {
        $admin = User::factory()->admin()->create();
        $professional = User::factory()->create();
        $customer = User::factory()->create();
        $serviceRequest = $this->serviceRequest($customer, [
            'professional_id' => $professional->id,
            'status' => HireServiceRequest::STATUS_COMPLETED,
        ]);

        HireInvoice::query()->create([
            'number' => 'INV-PAID-1',
            'service_request_id' => $serviceRequest->id,
            'sequence' => 1,
            'customer_id' => $customer->id,
            'professional_id' => $professional->id,
            'items' => [['label' => 'Completed session', 'amount' => 5000]],
            'subtotal' => 5000,
            'platform_fee' => 500,
            'total' => 5000,
            'professional_payout' => 4500,
            'status' => HireInvoice::STATUS_PAID,
            'commission_status' => HireInvoice::COMMISSION_COLLECTED,
            'issued_at' => now()->subDay(),
            'paid_at' => now(),
        ]);

        HireInvoice::query()->create([
            'number' => 'INV-ISSUED-2',
            'service_request_id' => $serviceRequest->id,
            'sequence' => 2,
            'customer_id' => $customer->id,
            'professional_id' => $professional->id,
            'items' => [['label' => 'Pending session', 'amount' => 3000]],
            'subtotal' => 3000,
            'platform_fee' => 300,
            'total' => 3000,
            'professional_payout' => 2700,
            'status' => HireInvoice::STATUS_ISSUED,
            'commission_status' => HireInvoice::COMMISSION_PENDING,
            'issued_at' => now(),
        ]);

        $this->actingAs($admin);

        $overview = $this->get(route('admin.hireme.index'))->assertOk()->viewData('stats');
        $this->assertSame(5000, $overview['gross_collected']);
        $this->assertSame(500, $overview['commission_earned']);

        $requests = $this->get(route('admin.hireme.requests.index'))->assertOk()->viewData('stats');
        $this->assertSame(5000, $requests['gross_collected']);
        $this->assertSame(500, $requests['commission_earned']);
        $this->assertSame(4500, $requests['payouts']);
        $this->assertSame(3000, $requests['outstanding']);

        $this->get(route('admin.hireme.requests.show', $serviceRequest))
            ->assertOk()
            ->assertSee('INV-PAID-1')
            ->assertSee('INV-ISSUED-2');
    }
}
