<?php

namespace Tests\Feature;

use App\Modules\Delivery\Models\CourierPartner;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CourierPartnerTest extends TestCase
{
    use RefreshDatabase;

    private function vendorFor(User $user, string $status = Vendor::STATUS_ACTIVE): Vendor
    {
        return Vendor::query()->create([
            'user_id' => $user->id,
            'name' => 'Business '.$user->id,
            'slug' => 'business-'.$user->id.'-'.uniqid(),
            'status' => $status,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Swift Parcels',
            'tagline' => 'Fast city delivery',
            'phone' => '+959100000009',
            'color' => '#0f766e',
            'base_fee' => 3000,
            'per_kg' => 500,
            'per_km' => 200,
        ], $overrides);
    }

    private function partnerFor(User $user, Vendor $vendor, string $status = CourierPartner::STATUS_PENDING): CourierPartner
    {
        return CourierPartner::query()->create([
            'user_id' => $user->id,
            'vendor_id' => $vendor->id,
            'name' => 'Live Parcels',
            'phone' => '+959100000009',
            'status' => $status,
        ]);
    }

    public function test_a_business_profile_is_required_to_apply(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/delivery/courier-partner')
            ->assertOk()
            ->assertJsonPath('data.eligible', false)
            ->assertJsonPath('data.reason', 'business_profile_required')
            ->assertJsonPath('data.partner', null);

        $this->postJson('/api/delivery/courier-partner', $this->payload())->assertForbidden();
    }

    public function test_an_inactive_business_profile_cannot_apply(): void
    {
        $user = User::factory()->create();
        $this->vendorFor($user, Vendor::STATUS_PENDING);
        Sanctum::actingAs($user);

        $this->getJson('/api/delivery/courier-partner')
            ->assertOk()
            ->assertJsonPath('data.eligible', false)
            ->assertJsonPath('data.reason', 'business_profile_inactive');

        $this->postJson('/api/delivery/courier-partner', $this->payload())->assertForbidden();
    }

    public function test_an_active_business_profile_can_apply_and_edit_the_profile(): void
    {
        $user = User::factory()->create();
        $this->vendorFor($user);
        Sanctum::actingAs($user);

        $created = $this->postJson('/api/delivery/courier-partner', $this->payload())
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.name', 'Swift Parcels');

        $this->assertSame($user->id, $created->json('data.user_id'));

        $this->patchJson('/api/delivery/courier-partner', ['name' => 'Swift Parcels Co'])
            ->assertOk()
            ->assertJsonPath('data.name', 'Swift Parcels Co')
            ->assertJsonPath('data.status', 'pending');

        $this->getJson('/api/delivery/courier-partner')
            ->assertOk()
            ->assertJsonPath('data.eligible', true)
            ->assertJsonPath('data.partner.status', 'pending');
    }

    public function test_pending_partners_are_not_bookable_until_approved(): void
    {
        $user = User::factory()->create();
        $vendor = $this->vendorFor($user);
        $partner = $this->partnerFor($user, $vendor);
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/delivery/meta')->assertOk()->assertJsonCount(0, 'couriers');
        $this->getJson("/api/delivery/quote?courier_partner_id={$partner->id}&service=standard&size=small&weight_kg=2")
            ->assertStatus(422);
    }

    public function test_active_and_suspended_partners_cannot_reapply(): void
    {
        $user = User::factory()->create();
        $vendor = $this->vendorFor($user);
        $partner = $this->partnerFor($user, $vendor, CourierPartner::STATUS_ACTIVE);
        Sanctum::actingAs($user);

        $this->postJson('/api/delivery/courier-partner', $this->payload())->assertStatus(409);

        $partner->forceFill(['status' => CourierPartner::STATUS_SUSPENDED])->save();

        $this->postJson('/api/delivery/courier-partner', $this->payload())->assertStatus(409);
        $this->patchJson('/api/delivery/courier-partner', ['name' => 'Nope'])->assertStatus(422);
    }

    public function test_a_rejected_partner_can_resubmit_with_default_rates(): void
    {
        $user = User::factory()->create();
        $vendor = $this->vendorFor($user);
        $partner = $this->partnerFor($user, $vendor, CourierPartner::STATUS_REJECTED);
        $partner->forceFill(['review_note' => 'Add a business phone number.'])->save();
        Sanctum::actingAs($user);

        $this->postJson('/api/delivery/courier-partner', ['name' => 'Live Parcels', 'phone' => '+959100000010'])
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.review_note', null)
            ->assertJsonPath('data.base_fee', (int) config('delivery.courier_defaults.base_fee'))
            ->assertJsonPath('data.per_kg', (int) config('delivery.courier_defaults.per_kg'));
    }

    public function test_an_admin_can_approve_suspend_reject_and_reactivate_a_partner(): void
    {
        $owner = User::factory()->create();
        $vendor = $this->vendorFor($owner);
        $partner = $this->partnerFor($owner, $vendor);
        $admin = User::factory()->admin()->create();
        Sanctum::actingAs($admin);

        $this->postJson("/api/admin/delivery/couriers/{$partner->id}/review", ['action' => 'approve'])
            ->assertOk()
            ->assertJsonPath('data.status', 'active');

        Sanctum::actingAs(User::factory()->create());
        $this->getJson('/api/delivery/meta')->assertOk()->assertJsonPath('couriers.0.id', $partner->id);

        Sanctum::actingAs($admin);
        $this->postJson("/api/admin/delivery/couriers/{$partner->id}/review", ['action' => 'suspend'])
            ->assertOk()
            ->assertJsonPath('data.status', 'suspended');

        $this->postJson("/api/admin/delivery/couriers/{$partner->id}/review", ['action' => 'reject'])
            ->assertStatus(422);

        $this->postJson("/api/admin/delivery/couriers/{$partner->id}/review", [
            'action' => 'reject',
            'note' => 'Update the insurance details.',
        ])
            ->assertOk()
            ->assertJsonPath('data.status', 'rejected')
            ->assertJsonPath('data.review_note', 'Update the insurance details.');

        $this->postJson("/api/admin/delivery/couriers/{$partner->id}/review", ['action' => 'reactivate'])
            ->assertOk()
            ->assertJsonPath('data.status', 'active');
    }

    public function test_approving_requires_an_active_business_profile(): void
    {
        $owner = User::factory()->create();
        $vendor = $this->vendorFor($owner, Vendor::STATUS_SUSPENDED);
        $partner = $this->partnerFor($owner, $vendor);
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->postJson("/api/admin/delivery/couriers/{$partner->id}/review", ['action' => 'approve'])
            ->assertStatus(422);
    }

    public function test_only_admins_can_list_review_and_export_partners(): void
    {
        $owner = User::factory()->create();
        $partner = $this->partnerFor($owner, $this->vendorFor($owner));
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/admin/delivery/couriers')->assertForbidden();
        $this->get('/api/admin/delivery/couriers/export')->assertForbidden();
        $this->postJson("/api/admin/delivery/couriers/{$partner->id}/review", ['action' => 'approve'])->assertForbidden();
    }

    public function test_an_admin_can_list_and_export_partners(): void
    {
        $owner = User::factory()->create();
        $vendor = $this->vendorFor($owner);
        $partner = $this->partnerFor($owner, $vendor);
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->getJson('/api/admin/delivery/couriers')
            ->assertOk()
            ->assertJsonPath('data.0.id', $partner->id)
            ->assertJsonPath('stats.total', 1)
            ->assertJsonPath('stats.pending', 1)
            ->assertJsonPath('meta.total', 1);

        $this->getJson('/api/admin/delivery/couriers?status=active')->assertOk()->assertJsonCount(0, 'data');

        $export = $this->get('/api/admin/delivery/couriers/export');

        $export->assertOk();
        $this->assertStringContainsString('text/csv', (string) $export->headers->get('content-type'));
    }
}
