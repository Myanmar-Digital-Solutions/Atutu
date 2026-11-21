<?php

namespace Tests\Feature;

use App\Modules\Trade\Models\TradeOrganization;
use App\Modules\Trade\Models\TradeOrganizationMember;
use App\Modules\Trade\Models\TradeProduct;
use App\Modules\Trade\Models\TradeSupplierProfile;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TradeSupplierDirectoryTest extends TestCase
{
    use RefreshDatabase;

    private function organization(User $owner, array $attributes = []): TradeOrganization
    {
        $organization = TradeOrganization::query()->create(array_merge([
            'kind' => TradeOrganization::KIND_COMPANY,
            'name' => 'Org '.uniqid(),
            'slug' => 'org-'.uniqid(),
            'country_code' => 'MM',
            'city' => 'Yangon',
            'verification_status' => TradeOrganization::VERIFICATION_VERIFIED,
            'verified_at' => now(),
            'verification_expires_at' => now()->addYear(),
            'tier' => TradeOrganization::TIER_VERIFIED,
            'status' => TradeOrganization::STATUS_ACTIVE,
            'created_by' => $owner->id,
        ], $attributes));

        $organization->members()->create([
            'user_id' => $owner->id,
            'role' => TradeOrganizationMember::ROLE_OWNER,
            'status' => TradeOrganizationMember::STATUS_ACTIVE,
            'joined_at' => now(),
        ]);

        return $organization;
    }

    private function profile(TradeOrganization $organization, array $attributes = []): TradeSupplierProfile
    {
        return TradeSupplierProfile::query()->create(array_merge([
            'organization_id' => $organization->id,
            'business_type' => TradeSupplierProfile::TYPE_MANUFACTURER,
            'main_markets' => ['TH', 'SG'],
            'certifications' => ['ISO 9001'],
            'incoterms' => ['FOB'],
            'payment_terms' => ['LC at sight'],
            'lead_time_days' => 21,
            'port_of_loading' => 'Yangon',
            'capabilities' => 'Rice milling and export packing.',
        ], $attributes));
    }

    private function product(TradeOrganization $organization, User $creator): TradeProduct
    {
        return TradeProduct::query()->create([
            'organization_id' => $organization->id,
            'title' => 'Rice lot',
            'slug' => 'rice-'.uniqid(),
            'category' => 'agriculture',
            'currency' => 'ATT',
            'currency_exponent' => 0,
            'channel' => TradeProduct::CHANNEL_BOTH,
            'status' => TradeProduct::STATUS_ACTIVE,
            'created_by' => $creator->id,
        ]);
    }

    public function test_directory_filters_by_certification_incoterm_rating_and_products(): void
    {
        $viewer = User::factory()->create();
        $supplierA = User::factory()->create();
        $supplierB = User::factory()->create();

        $certified = $this->organization($supplierA, ['name' => 'Certified Mills', 'rating_avg' => 4.8]);
        $this->profile($certified);
        $this->product($certified, $supplierA);

        $other = $this->organization($supplierB, ['name' => 'Other Wholesale', 'rating_avg' => 3.2]);
        $this->profile($other, [
            'business_type' => TradeSupplierProfile::TYPE_WHOLESALER,
            'certifications' => ['HACCP'],
            'incoterms' => ['CIF'],
        ]);

        Sanctum::actingAs($viewer);

        $this->getJson('/api/v1/trade/suppliers?certification=ISO')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $certified->id);

        $this->getJson('/api/v1/trade/suppliers?incoterm=FOB')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $certified->id);

        $this->getJson('/api/v1/trade/suppliers?min_rating=4')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $certified->id);

        $this->getJson('/api/v1/trade/suppliers?business_type=wholesaler')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $other->id);

        $this->getJson('/api/v1/trade/suppliers?has_products=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $certified->id);

        $this->getJson('/api/v1/trade/suppliers?sort=rating')
            ->assertOk()
            ->assertJsonPath('data.0.id', $certified->id);

        $this->getJson('/api/v1/trade/suppliers?sort=products')
            ->assertOk()
            ->assertJsonPath('data.0.id', $certified->id);

        $this->getJson('/api/v1/trade/suppliers?sort=newest')
            ->assertOk()
            ->assertJsonPath('data.0.id', $other->id);

        $this->getJson('/api/v1/trade/suppliers?incoterm=XYZ')
            ->assertUnprocessable();
    }

    public function test_directory_hides_expired_verifications_unless_unverified_requested(): void
    {
        $viewer = User::factory()->create();
        $owner = User::factory()->create();

        $active = $this->organization($owner, ['name' => 'Active Supplier']);
        $this->profile($active);

        $lapsed = $this->organization($owner, [
            'name' => 'Lapsed Supplier',
            'verification_status' => TradeOrganization::VERIFICATION_VERIFIED,
            'verification_expires_at' => now()->subDay(),
        ]);
        $this->profile($lapsed);

        $unverified = $this->organization($owner, [
            'name' => 'New Supplier',
            'verification_status' => TradeOrganization::VERIFICATION_UNVERIFIED,
            'verified_at' => null,
            'verification_expires_at' => null,
            'tier' => TradeOrganization::TIER_STANDARD,
        ]);
        $this->profile($unverified);

        Sanctum::actingAs($viewer);

        $this->getJson('/api/v1/trade/suppliers')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $active->id);

        $ids = collect($this->getJson('/api/v1/trade/suppliers?verified=0')->assertOk()->json('data'))
            ->pluck('id');

        $this->assertTrue($ids->contains($active->id));
        $this->assertTrue($ids->contains($unverified->id));
    }

    public function test_supplier_profile_exposes_completeness_renewal_and_certifications(): void
    {
        $viewer = User::factory()->create();
        $owner = User::factory()->create();

        $organization = $this->organization($owner, [
            'name' => 'Complete Supplier',
            'description' => 'Export-grade rice and pulses.',
            'logo_url' => 'https://cdn.example.com/logo.png',
            'website' => 'https://supplier.example.com',
            'established_year' => 2004,
            'employee_count_band' => '51-200',
            'verification_expires_at' => now()->addDays(10),
        ]);
        $this->profile($organization);

        Sanctum::actingAs($viewer);

        $response = $this->getJson("/api/v1/trade/suppliers/{$organization->id}")
            ->assertOk()
            ->assertJsonPath('data.supplier.profile_completeness', 100)
            ->assertJsonPath('data.supplier.renewal_due', true)
            ->assertJsonPath('data.supplier.certifications', ['ISO 9001'])
            ->assertJsonPath('data.supplier.incoterms', ['FOB']);

        $this->assertNotNull($response->json('data.supplier.verification_expires_at'));

        $suspended = $this->organization($owner, ['status' => TradeOrganization::STATUS_SUSPENDED]);
        $this->getJson("/api/v1/trade/suppliers/{$suspended->id}")->assertNotFound();
    }
}
