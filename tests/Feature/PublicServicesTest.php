<?php

namespace Tests\Feature;

use App\Modules\PublicServices\Models\PublicService;
use App\Modules\PublicServices\Models\PublicServiceOffice;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PublicServicesTest extends TestCase
{
    use RefreshDatabase;

    private PublicServiceOffice $office;

    protected function setUp(): void
    {
        parent::setUp();

        $this->office = PublicServiceOffice::query()->create([
            'slug' => 'passport-office-yangon',
            'name' => 'Passport Office',
            'name_myanmar' => 'နိုင်ငံကူးလက်မှတ်ရုံး',
            'address' => 'Kyauktada Township',
            'township' => 'Kyauktada',
            'city' => 'Yangon',
            'phone' => '01-123456',
            'opening_hours' => 'Mon–Fri, 9:00–16:30',
            'latitude' => 16.7741,
            'longitude' => 96.1585,
        ]);
    }

    private function service(array $overrides = []): PublicService
    {
        return PublicService::query()->create(array_merge([
            'slug' => 'passport-application',
            'name' => 'Passport application',
            'name_myanmar' => 'နိုင်ငံကူးလက်မှတ် လျှောက်ထားခြင်း',
            'category' => 'identity',
            'summary' => 'Apply for a new Myanmar passport.',
            'description' => 'Bring the originals and photocopies.',
            'fee' => 0,
            'fee_note' => 'Free',
            'processing_time' => '10 working days',
            'required_documents' => ['National ID card', 'Household registration'],
            'steps' => [['title' => 'Book a slot', 'detail' => 'Use the online queue.']],
            'office_id' => $this->office->id,
            'phone' => '01-123456',
            'website' => 'https://example.com',
            'is_featured' => true,
            'is_active' => true,
        ], $overrides));
    }

    public function test_meta_returns_categories_featured_services_and_cities(): void
    {
        $this->service();
        $this->service(['slug' => 'nrc-new-card', 'name' => 'NRC new card', 'is_featured' => false]);

        $this->getJson('/api/public-services/meta')
            ->assertOk()
            ->assertJsonPath('stats.services', 2)
            ->assertJsonPath('stats.offices', 1)
            ->assertJsonPath('categories.0.key', 'identity')
            ->assertJsonPath('categories.0.count', 2)
            ->assertJsonCount(1, 'cities')
            ->assertJsonCount(1, 'featured')
            ->assertJsonPath('featured.0.slug', 'passport-application');
    }

    public function test_index_filters_by_search_category_city_and_featured(): void
    {
        $this->service();
        $this->service([
            'slug' => 'tin-registration',
            'name' => 'TIN registration',
            'category' => 'tax',
            'summary' => 'Register a taxpayer number.',
            'is_featured' => false,
            'office_id' => null,
        ]);

        $this->getJson('/api/public-services?q=passport')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.slug', 'passport-application');

        $this->getJson('/api/public-services?category=tax')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.slug', 'tin-registration')
            ->assertJsonPath('data.0.office', null);

        $this->getJson('/api/public-services?city=Yangon')
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $this->getJson('/api/public-services?featured=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.slug', 'passport-application');

        $this->getJson('/api/public-services?q=passport&limit=1&page=2')
            ->assertOk()
            ->assertJsonCount(0, 'data')
            ->assertJsonPath('meta.has_more', false);

        $this->getJson('/api/public-services?category=nope')->assertStatus(422);
    }

    public function test_index_hides_inactive_services(): void
    {
        $this->service(['is_active' => false]);

        $this->getJson('/api/public-services')
            ->assertOk()
            ->assertJsonCount(0, 'data')
            ->assertJsonPath('meta.total', 0);
    }

    public function test_offices_list_counts_active_services_and_cities(): void
    {
        $this->service();
        $this->service(['slug' => 'hidden-service', 'name' => 'Hidden', 'is_active' => false]);

        $this->getJson('/api/public-services/offices')
            ->assertOk()
            ->assertJsonPath('data.0.slug', 'passport-office-yangon')
            ->assertJsonPath('data.0.services_count', 1)
            ->assertJsonCount(1, 'cities');

        $this->getJson('/api/public-services/offices?city=Mandalay')
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_show_returns_documents_steps_office_and_related_services(): void
    {
        $this->service();
        $this->service(['slug' => 'birth-certificate', 'name' => 'Birth certificate', 'is_featured' => false]);

        $this->getJson('/api/public-services/passport-application')
            ->assertOk()
            ->assertJsonPath('data.slug', 'passport-application')
            ->assertJsonPath('data.required_documents.0', 'National ID card')
            ->assertJsonPath('data.steps.0.title', 'Book a slot')
            ->assertJsonPath('data.office.city', 'Yangon')
            ->assertJsonCount(1, 'related')
            ->assertJsonPath('related.0.slug', 'birth-certificate');
    }

    public function test_show_returns_404_for_unknown_or_inactive_services(): void
    {
        $this->service(['is_active' => false]);

        $this->getJson('/api/public-services/passport-application')->assertNotFound();
        $this->getJson('/api/public-services/missing-service')->assertNotFound();
    }

    public function test_api_prefix_is_also_served_under_v1(): void
    {
        $this->service();

        $this->getJson('/api/v1/public-services')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.0.slug', 'passport-application');
    }

    public function test_admin_can_manage_services_and_offices(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->get(route('admin.public-services.index'))
            ->assertOk()
            ->assertSee('Public services');

        $this->actingAs($admin)
            ->post(route('admin.public-services.services.store'), [
                'name' => 'Driving licence renewal',
                'name_myanmar' => '',
                'category' => 'transport',
                'summary' => 'Renew an expired driving licence.',
                'required_documents' => "Licence\nMedical certificate\n\n",
                'steps' => "Collect form | At the counter\nSubmit documents",
                'office_id' => $this->office->id,
                'fee' => 6000,
                'is_active' => '1',
                'is_featured' => '1',
            ])
            ->assertRedirect(route('admin.public-services.index'));

        $service = PublicService::query()->where('slug', 'driving-licence-renewal')->firstOrFail();

        $this->assertSame(['Licence', 'Medical certificate'], $service->required_documents);
        $this->assertSame([
            ['title' => 'Collect form', 'detail' => 'At the counter'],
            ['title' => 'Submit documents', 'detail' => ''],
        ], $service->steps);
        $this->assertTrue($service->is_featured);

        $this->actingAs($admin)
            ->post(route('admin.public-services.services.toggle', $service))
            ->assertRedirect();

        $this->assertFalse($service->refresh()->is_active);

        $this->actingAs($admin)
            ->post(route('admin.public-services.offices.store'), [
                'name' => 'Mandalay Passport Office',
                'city' => 'Mandalay',
                'address' => '26th Street',
                'township' => 'Chanayethazan',
            ])
            ->assertRedirect(route('admin.public-services.index'));

        $office = PublicServiceOffice::query()->where('slug', 'mandalay-passport-office')->firstOrFail();
        $this->assertSame('Mandalay', $office->city);

        $this->actingAs($admin)
            ->delete(route('admin.public-services.services.destroy', $service))
            ->assertRedirect();

        $this->assertNull($service->fresh());
    }

    public function test_guests_and_non_admins_cannot_manage_public_services(): void
    {
        $this->get(route('admin.public-services.index'))->assertRedirect(route('admin.login'));

        $member = User::factory()->create();

        $this->actingAs($member)->get(route('admin.public-services.index'))->assertForbidden();
        $this->actingAs($member)
            ->post(route('admin.public-services.services.store'), [])
            ->assertForbidden();
    }

    public function test_admin_can_export_services_as_csv(): void
    {
        $admin = User::factory()->admin()->create();
        $this->service();

        $response = $this->actingAs($admin)->get(route('admin.public-services.export'));

        $response->assertOk();
        $this->assertStringContainsString('text/csv', (string) $response->headers->get('content-type'));

        $csv = $response->streamedContent();

        $this->assertStringContainsString('Passport application', $csv);
        $this->assertStringContainsString('Identity & travel', $csv);
    }
}
