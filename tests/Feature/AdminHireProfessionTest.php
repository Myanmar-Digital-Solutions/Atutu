<?php

namespace Tests\Feature;

use App\Modules\HireMe\Models\HireProfession;
use App\Modules\HireMe\Models\HireProfile;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminHireProfessionTest extends TestCase
{
    use RefreshDatabase;

    private function createAdmin(): User
    {
        return User::factory()->admin()->create();
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function professionPayload(array $overrides = []): array
    {
        return array_merge([
            'name_en' => 'Dog trainer',
            'name_mm' => 'ခွေးလေ့ကျင့်သူ',
            'code' => 'dog_trainer',
            'icon' => 'handyman',
            'group' => 'home_services',
            'description' => 'Obedience training at home.',
            'sort_order' => 120,
            'is_active' => '1',
        ], $overrides);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function profilePayload(array $overrides = []): array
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
        ], $overrides);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function requestPayload(array $overrides = []): array
    {
        return array_merge([
            'profession' => HireProfile::PROFESSION_TEACHER,
            'title' => 'Maths tutor needed this evening',
            'description' => 'Grade 10 trigonometry for 90 minutes at home.',
            'budget_type' => 'fixed',
            'budget_min' => 8000,
            'budget_max' => 12000,
            'urgency' => 'today',
            'address' => 'Bahan Township, Yangon',
            'latitude' => 16.8060,
            'longitude' => 96.1560,
        ], $overrides);
    }

    private function createProfile(User $user, string $profession = HireProfile::PROFESSION_TEACHER): HireProfile
    {
        return HireProfile::query()->create([
            'user_id' => $user->id,
            'provider_type' => HireProfile::PROVIDER_FREELANCE,
            'profession' => $profession,
            'headline' => 'Available for hire',
            'hourly_rate' => 8000,
            'experience_years' => 5,
            'service_radius_km' => 20,
            'base_address' => 'Yangon',
            'latitude' => 16.8409,
            'longitude' => 96.1735,
            'status' => HireProfile::STATUS_APPROVED,
            'approved_at' => now(),
        ]);
    }

    public function test_admin_can_create_a_profession_and_it_reaches_the_mobile_meta(): void
    {
        $admin = $this->createAdmin();

        $this->actingAs($admin)
            ->post(route('admin.hireme.professions.store'), $this->professionPayload([
                'code' => 'Dog Trainer!',
                'requires_license' => '1',
                'commission_percent' => '8.5',
            ]))
            ->assertRedirect(route('admin.hireme.professions.index'))
            ->assertSessionHasNoErrors();

        $profession = HireProfession::query()->where('code', 'dog_trainer')->firstOrFail();

        $this->assertSame('Dog trainer', $profession->name_en);
        $this->assertSame('ခွေးလေ့ကျင့်သူ', $profession->name_mm);
        $this->assertSame('handyman', $profession->icon);
        $this->assertSame('home_services', $profession->group);
        $this->assertTrue($profession->requires_license);
        $this->assertSame(850, $profession->commission_bps);
        $this->assertTrue($profession->is_active);
        $this->assertSame(120, $profession->sort_order);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'admin.hire_profession_created',
            'subject_id' => $profession->id,
        ]);

        $this->get(route('admin.hireme.professions.index'))
            ->assertOk()
            ->assertSee('Dog trainer')
            ->assertSee('ခွေးလေ့ကျင့်သူ');

        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/hire/meta')
            ->assertOk()
            ->assertJsonPath('data.profession_groups.home_services', 'Home services')
            ->assertJsonFragment([
                'value' => 'dog_trainer',
                'label' => 'Dog trainer',
                'label_mm' => 'ခွေးလေ့ကျင့်သူ',
                'icon' => 'handyman',
                'group' => 'home_services',
                'requires_license' => true,
                'commission_bps' => 850,
                'commission_percent' => 8.5,
            ]);
    }

    public function test_admin_can_edit_a_profession_but_not_its_code(): void
    {
        $admin = $this->createAdmin();
        $profession = HireProfession::query()->where('code', 'driver')->firstOrFail();

        $this->actingAs($admin)
            ->put(route('admin.hireme.professions.update', $profession), $this->professionPayload([
                'code' => 'hijacked_code',
                'name_en' => 'Professional driver',
                'name_mm' => 'ပရော်ဖက်ရှင်နယ် ယာဉ်မောင်း',
                'icon' => 'directions_car',
                'group' => 'transport',
                'description' => 'Airport transfers and daily hires.',
                'requires_license' => '1',
                'commission_percent' => '10',
                'sort_order' => '55',
            ]))
            ->assertRedirect(route('admin.hireme.professions.index'))
            ->assertSessionHasNoErrors();

        $profession->refresh();

        $this->assertSame('driver', $profession->code);
        $this->assertSame('Professional driver', $profession->name_en);
        $this->assertSame('ပရော်ဖက်ရှင်နယ် ယာဉ်မောင်း', $profession->name_mm);
        $this->assertSame('directions_car', $profession->icon);
        $this->assertSame('transport', $profession->group);
        $this->assertTrue($profession->requires_license);
        $this->assertSame(1000, $profession->commission_bps);
        $this->assertSame(55, $profession->sort_order);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'admin.hire_profession_updated',
            'subject_id' => $profession->id,
        ]);

        $this->actingAs($admin)
            ->put(route('admin.hireme.professions.update', $profession), $this->professionPayload([
                'name_en' => 'Professional driver',
                'commission_percent' => '',
            ]))
            ->assertSessionHasNoErrors();

        $this->assertNull($profession->refresh()->commission_bps);
    }

    public function test_profession_validation_rejects_unknown_icons_groups_and_commission(): void
    {
        $admin = $this->createAdmin();

        $this->actingAs($admin)
            ->post(route('admin.hireme.professions.store'), $this->professionPayload([
                'icon' => 'rocket',
                'group' => 'space',
                'commission_percent' => '80',
            ]))
            ->assertSessionHasErrors(['icon', 'group', 'commission_percent']);
    }

    public function test_admin_can_hide_and_show_a_profession(): void
    {
        $admin = $this->createAdmin();
        $profession = HireProfession::query()->where('code', 'chef')->firstOrFail();
        $this->assertTrue($profession->is_active);

        $this->actingAs($admin)
            ->post(route('admin.hireme.professions.toggle', $profession))
            ->assertRedirect(route('admin.hireme.professions.index'))
            ->assertSessionHasNoErrors();

        $this->assertFalse($profession->refresh()->is_active);

        $this->actingAs($admin)
            ->get(route('admin.hireme.professions.index', ['status' => 'hidden']))
            ->assertOk()
            ->assertSee('Chef');

        $this->actingAs($admin)
            ->post(route('admin.hireme.professions.toggle', $profession))
            ->assertRedirect();

        $this->assertTrue($profession->refresh()->is_active);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'admin.hire_profession_toggled',
            'subject_id' => $profession->id,
        ]);
    }

    public function test_hidden_professions_are_rejected_for_new_profiles_and_requests_but_kept_by_existing_profiles(): void
    {
        $professional = User::factory()->create();
        Sanctum::actingAs($professional);

        $this->putJson('/api/v1/hire/profile', $this->profilePayload(['profession' => 'chef']))
            ->assertCreated();

        HireProfession::query()
            ->where('code', 'chef')
            ->update(['is_active' => false]);

        $this->putJson('/api/v1/hire/profile', $this->profilePayload([
            'profession' => 'chef',
            'headline' => 'Private chef for dinner parties',
        ]))
            ->assertOk()
            ->assertJsonPath('data.profession', 'chef')
            ->assertJsonPath('data.headline', 'Private chef for dinner parties');

        $newcomer = User::factory()->create();
        Sanctum::actingAs($newcomer);

        $this->putJson('/api/v1/hire/profile', $this->profilePayload(['profession' => 'chef']))
            ->assertUnprocessable()
            ->assertJsonPath('error.details.profession.0', 'Choose an available profession.');

        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/v1/hire/requests', $this->requestPayload(['profession' => 'chef']))
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'validation_error')
            ->assertJsonStructure(['error' => ['details' => ['profession']]]);
    }

    public function test_licensed_professions_require_a_licence_number_on_the_mobile_profile_form(): void
    {
        HireProfession::query()
            ->where('code', 'driver')
            ->update(['requires_license' => true]);

        $professional = User::factory()->create();
        Sanctum::actingAs($professional);

        $this->putJson('/api/v1/hire/profile', $this->profilePayload([
            'profession' => 'driver',
            'headline' => 'Private driver for daily commutes',
        ]))
            ->assertUnprocessable()
            ->assertJsonPath('error.details.license_number.0', 'A licence number is required for Driver.');

        $this->putJson('/api/v1/hire/profile', $this->profilePayload([
            'profession' => 'driver',
            'headline' => 'Private driver for daily commutes',
            'license_number' => 'DL-1001',
        ]))
            ->assertCreated()
            ->assertJsonPath('data.profession', 'driver')
            ->assertJsonPath('data.profession_requires_license', true);
    }

    public function test_a_profession_commission_applies_when_the_profile_has_no_override(): void
    {
        HireProfession::query()
            ->where('code', 'electrician')
            ->update(['commission_bps' => 750, 'requires_license' => false]);

        Sanctum::actingAs(User::factory()->create());

        $this->putJson('/api/v1/hire/profile', $this->profilePayload([
            'profession' => 'electrician',
            'headline' => 'Wiring and fuse box repairs',
        ]))
            ->assertCreated();

        $profile = HireProfile::query()->where('profession', 'electrician')->firstOrFail();

        $this->assertNull($profile->commission_bps);
        $this->assertSame(750, $profile->effectiveCommissionBps());
        $this->assertSame(7.5, HireProfession::query()->where('code', 'electrician')->firstOrFail()->commissionPercent());

        $profile->forceFill(['commission_bps' => 400])->save();

        $this->assertSame(400, $profile->refresh()->effectiveCommissionBps());
    }

    public function test_professions_in_use_are_hidden_instead_of_deleted(): void
    {
        $admin = $this->createAdmin();
        $teacher = HireProfession::query()->where('code', 'teacher')->firstOrFail();
        $this->createProfile(User::factory()->create());

        $this->actingAs($admin)
            ->delete(route('admin.hireme.professions.destroy', $teacher))
            ->assertRedirect(route('admin.hireme.professions.index'))
            ->assertSessionHasErrors('profession');

        $this->assertDatabaseHas('hire_professions', ['id' => $teacher->id]);

        $unused = HireProfession::query()->create([
            'code' => 'dog_trainer',
            'name_en' => 'Dog trainer',
            'is_active' => true,
        ]);

        $this->actingAs($admin)
            ->delete(route('admin.hireme.professions.destroy', $unused))
            ->assertRedirect(route('admin.hireme.professions.index'))
            ->assertSessionHasNoErrors();

        $this->assertDatabaseMissing('hire_professions', ['id' => $unused->id]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'admin.hire_profession_deleted',
            'subject_id' => $unused->id,
        ]);
    }

    public function test_admin_profession_pages_render(): void
    {
        $admin = $this->createAdmin();
        $profession = HireProfession::query()->where('code', 'teacher')->firstOrFail();

        $this->actingAs($admin)
            ->get(route('admin.hireme.professions.index'))
            ->assertOk()
            ->assertSee('Teacher');

        $this->actingAs($admin)
            ->get(route('admin.hireme.professions.create'))
            ->assertOk();

        $this->actingAs($admin)
            ->get(route('admin.hireme.professions.edit', $profession))
            ->assertOk()
            ->assertSee('Teacher');
    }

    public function test_non_admins_cannot_manage_professions(): void
    {
        $profession = HireProfession::query()->where('code', 'teacher')->firstOrFail();
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get(route('admin.hireme.professions.index'))
            ->assertForbidden();

        $this->actingAs($user)
            ->get(route('admin.hireme.professions.create'))
            ->assertForbidden();

        $this->actingAs($user)
            ->post(route('admin.hireme.professions.store'), $this->professionPayload())
            ->assertForbidden();

        $this->actingAs($user)
            ->put(route('admin.hireme.professions.update', $profession), $this->professionPayload())
            ->assertForbidden();

        $this->actingAs($user)
            ->delete(route('admin.hireme.professions.destroy', $profession))
            ->assertForbidden();

        $this->actingAs($user)
            ->post(route('admin.hireme.professions.toggle', $profession))
            ->assertForbidden();
    }
}
