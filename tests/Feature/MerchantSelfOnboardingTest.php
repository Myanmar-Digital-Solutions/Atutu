<?php

namespace Tests\Feature;

use App\Modules\Mingalarpar\Models\MarketMerchant;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * A member can walk into the Mingalarpar merchant programme themselves: apply,
 * watch the status, and let the existing admin merchant desk approve or reject
 * the same pending row.
 */
class MerchantSelfOnboardingTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_member_who_has_not_applied_gets_an_empty_status(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/mingalarpar/market/merchant/status')
            ->assertOk()
            ->assertJsonPath('data.applied', false)
            ->assertJsonPath('data.status', null)
            ->assertJsonPath('data.approved', false)
            ->assertJsonPath('data.can_apply', true)
            ->assertJsonPath('data.merchant', null);
    }

    public function test_guests_cannot_apply_or_read_application_status(): void
    {
        $this->getJson('/api/v1/mingalarpar/market/merchant/status')->assertUnauthorized();
        $this->postJson('/api/v1/mingalarpar/market/merchant/apply', ['name' => 'Guest Cafe'])->assertUnauthorized();
    }

    public function test_applying_creates_a_pending_merchant_that_admin_approves(): void
    {
        $applicant = User::factory()->create();
        Sanctum::actingAs($applicant);

        $response = $this->postJson('/api/v1/mingalarpar/market/merchant/apply', [
            'name' => 'Shwe Palaung Tea House',
            'phone' => '09770000001',
            'email' => 'hello@shwepalaung.example',
            'description' => 'Tea and snacks in Pansodan.',
        ])->assertCreated()
            ->assertJsonPath('data.name', 'Shwe Palaung Tea House')
            ->assertJsonPath('data.status', MarketMerchant::STATUS_PENDING)
            ->assertJsonPath('data.verification_status', MarketMerchant::VERIFICATION_UNVERIFIED)
            ->assertJsonPath('data.approved', false);

        $merchant = MarketMerchant::query()->where('owner_user_id', $applicant->id)->firstOrFail();

        $this->assertSame('shwe-palaung-tea-house', $merchant->slug);
        $this->assertSame($merchant->id, $response->json('data.id'));
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'mingalarpar.merchant_applied',
            'subject_id' => $merchant->id,
        ]);

        $this->getJson('/api/v1/mingalarpar/market/merchant/status')
            ->assertOk()
            ->assertJsonPath('data.applied', true)
            ->assertJsonPath('data.status', MarketMerchant::STATUS_PENDING)
            ->assertJsonPath('data.approved', false)
            ->assertJsonPath('data.can_apply', false)
            ->assertJsonPath('data.merchant.id', $merchant->id);

        // The pending applicant already manages the profile while waiting for review.
        $this->getJson('/api/v1/mingalarpar/market/merchant/profile')
            ->assertOk()
            ->assertJsonPath('data.name', 'Shwe Palaung Tea House');

        Sanctum::actingAs(User::factory()->create(['is_admin' => true]));

        $this->postJson("/api/v1/mingalarpar/admin/market/merchants/{$merchant->id}/approve")
            ->assertOk()
            ->assertJsonPath('data.status', MarketMerchant::STATUS_APPROVED);

        Sanctum::actingAs($applicant);

        $this->getJson('/api/v1/mingalarpar/market/merchant/status')
            ->assertOk()
            ->assertJsonPath('data.status', MarketMerchant::STATUS_APPROVED)
            ->assertJsonPath('data.approved', true)
            ->assertJsonPath('data.can_apply', false);
    }

    public function test_a_rejected_applicant_resubmits_the_same_merchant_row(): void
    {
        $applicant = User::factory()->create();
        Sanctum::actingAs($applicant);

        $merchantId = (int) $this->postJson('/api/v1/mingalarpar/market/merchant/apply', [
            'name' => 'Mandalay Bakery',
        ])->assertCreated()->json('data.id');

        Sanctum::actingAs(User::factory()->create(['is_admin' => true]));

        $this->postJson("/api/v1/mingalarpar/admin/market/merchants/{$merchantId}/reject", [
            'note' => 'Please add a shop address.',
        ])->assertOk()
            ->assertJsonPath('data.status', MarketMerchant::STATUS_REJECTED)
            ->assertJsonPath('data.review_note', 'Please add a shop address.');

        Sanctum::actingAs($applicant);

        $this->getJson('/api/v1/mingalarpar/market/merchant/status')
            ->assertOk()
            ->assertJsonPath('data.status', MarketMerchant::STATUS_REJECTED)
            ->assertJsonPath('data.can_apply', true)
            ->assertJsonPath('data.review_note', 'Please add a shop address.');

        $this->postJson('/api/v1/mingalarpar/market/merchant/apply', [
            'name' => 'Mandalay Bakery',
            'description' => 'Second floor, 28th Street.',
            'phone' => '09770000002',
        ])->assertOk()
            ->assertJsonPath('data.id', $merchantId)
            ->assertJsonPath('data.status', MarketMerchant::STATUS_PENDING)
            ->assertJsonPath('data.review_note', null)
            ->assertJsonPath('data.description', 'Second floor, 28th Street.');

        $this->assertSame(1, MarketMerchant::query()->where('owner_user_id', $applicant->id)->count());
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'mingalarpar.merchant_applied',
            'subject_id' => $merchantId,
        ]);
    }

    public function test_a_pending_or_approved_member_cannot_apply_a_second_time(): void
    {
        $applicant = User::factory()->create();
        Sanctum::actingAs($applicant);

        $this->postJson('/api/v1/mingalarpar/market/merchant/apply', [
            'name' => 'Golden Spoon',
        ])->assertCreated();

        $duplicate = $this->postJson('/api/v1/mingalarpar/market/merchant/apply', [
            'name' => 'Golden Spoon Two',
        ])->assertStatus(422);

        $this->assertNotEmpty($duplicate->json('error.details.merchant'));
        $this->assertSame(1, MarketMerchant::query()->where('owner_user_id', $applicant->id)->count());

        $merchant = MarketMerchant::query()->where('owner_user_id', $applicant->id)->firstOrFail();
        $merchant->forceFill([
            'status' => MarketMerchant::STATUS_APPROVED,
            'verification_status' => MarketMerchant::VERIFICATION_VERIFIED,
            'approved_at' => now(),
        ])->save();

        $this->postJson('/api/v1/mingalarpar/market/merchant/apply', [
            'name' => 'Golden Spoon Three',
        ])->assertStatus(422);
    }

    public function test_the_application_requires_a_name(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $response = $this->postJson('/api/v1/mingalarpar/market/merchant/apply', [])->assertStatus(422);

        $this->assertNotEmpty($response->json('error.details.name'));
    }
}
