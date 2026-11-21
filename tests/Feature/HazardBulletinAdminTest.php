<?php

namespace Tests\Feature;

use App\Modules\Security\Models\AuditLog;
use App\Modules\Users\Models\User;
use App\Modules\Weather\Models\HazardBulletin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The operator side of the hazard bulletins — the panel that writes what the
 * disaster report serves for the hazards with no machine feed.
 */
class HazardBulletinAdminTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Http::fake(['*' => Http::response(['error' => true], 500)]);
    }

    public function test_the_bulletin_panel_lists_and_filters_by_hazard(): void
    {
        $this->admin();

        $this->bulletin(['hazard' => 'volcano', 'title' => 'Mount Popa unrest — exclusion zone']);
        $this->bulletin(['hazard' => 'flood', 'title' => 'Chindwin cresting at Monywa']);

        $this->get(route('admin.weather.bulletins'))
            ->assertOk()
            ->assertSee('Mount Popa unrest — exclusion zone')
            ->assertSee('Chindwin cresting at Monywa')
            ->assertSee('Hazard bulletins');

        $this->get(route('admin.weather.bulletins', ['hazard' => 'volcano']))
            ->assertOk()
            ->assertSee('Mount Popa unrest')
            ->assertDontSee('Chindwin cresting');

        $this->get(route('admin.weather.bulletins', ['q' => 'Monywa']))
            ->assertOk()
            ->assertSee('Chindwin cresting')
            ->assertDontSee('Mount Popa unrest');
    }

    public function test_an_admin_can_publish_a_bulletin_from_the_panel(): void
    {
        $admin = $this->admin();

        $this->post(route('admin.weather.bulletins.store'), $this->payload([
            'hazard' => 'volcano',
            'title_myanmar' => 'ပုပ္ပါးတောင် လှုပ်ရှားမှု',
            'advice' => "Do not climb the eastern flank.\nSeal water tanks before ash falls.",
            'place' => 'Bago Region',
        ]))->assertRedirect(route('admin.weather.bulletins'));

        $bulletin = HazardBulletin::query()->sole();

        $this->assertSame('danger', $bulletin->severity);
        $this->assertSame($admin->id, $bulletin->created_by);
        $this->assertTrue($bulletin->is_active);
        $this->assertSame([
            'Do not climb the eastern flank.',
            'Seal water tanks before ash falls.',
        ], $bulletin->advice);
        $this->assertNull($bulletin->lat);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'admin.hazard_bulletin_created',
            'actor_id' => $admin->id,
        ]);

        $alert = collect($this->getJson('/api/weather?city=yangon')->assertOk()->json('alerts'))
            ->firstWhere('key', 'bulletin:'.$bulletin->id);

        $this->assertNotNull($alert, 'a bulletin published in the panel must reach the disaster report');
        $this->assertSame('ပုပ္ပါးတောင် လှုပ်ရှားမှု', $alert['title_myanmar']);
    }

    public function test_a_location_needs_both_its_coordinate_and_its_radius(): void
    {
        $this->admin();

        $this->post(route('admin.weather.bulletins.store'), $this->payload(['lat' => '21.9588']))
            ->assertSessionHasErrors(['lng', 'radius_km']);

        $this->assertSame(0, HazardBulletin::query()->count());
    }

    public function test_hazards_and_severities_outside_the_catalog_are_rejected(): void
    {
        $this->admin();

        $this->post(route('admin.weather.bulletins.store'), $this->payload([
            'hazard' => 'weather',
            'severity' => 'info',
        ]))->assertSessionHasErrors(['hazard', 'severity']);

        $this->assertSame(0, HazardBulletin::query()->count());
    }

    public function test_a_bulletin_cannot_expire_before_it_is_published(): void
    {
        $this->admin();

        $this->post(route('admin.weather.bulletins.store'), $this->payload([
            'published_at' => '2026-11-17T09:00',
            'expires_at' => '2026-11-16T09:00',
        ]))->assertSessionHasErrors('expires_at');

        $this->assertSame(0, HazardBulletin::query()->count());
    }

    public function test_an_admin_can_edit_an_existing_bulletin(): void
    {
        $this->admin();

        $bulletin = $this->bulletin(['severity' => 'watch', 'title' => 'Ash fall possible downwind']);

        $this->patch(route('admin.weather.bulletins.update', $bulletin), $this->payload([
            'severity' => 'danger',
            'title' => 'Ash fall reported downwind',
            'radius_km' => '60',
            'lat' => '21.9588',
            'lng' => '96.0891',
        ]))->assertRedirect(route('admin.weather.bulletins'));

        $bulletin->refresh();

        $this->assertSame('Ash fall reported downwind', $bulletin->title);
        $this->assertSame('danger', $bulletin->severity);
        $this->assertSame(60, $bulletin->radius_km);
        $this->assertSame(21.9588, $bulletin->lat);
        $this->assertSame(1, AuditLog::query()->where('action', 'admin.hazard_bulletin_updated')->count());
    }

    public function test_hiding_a_bulletin_withdraws_it_from_the_disaster_report(): void
    {
        $this->admin();

        $bulletin = $this->bulletin(['title' => 'Dam release below Thaungyin']);
        $key = 'bulletin:'.$bulletin->id;

        $this->assertNotNull(collect($this->getJson('/api/weather?city=yangon')->assertOk()->json('alerts'))
            ->firstWhere('key', $key));

        $this->post(route('admin.weather.bulletins.toggle', $bulletin))
            ->assertRedirect()
            ->assertSessionHas('status', 'Bulletin hidden.');

        $this->assertFalse($bulletin->refresh()->is_active);

        $this->assertNull(collect($this->getJson('/api/weather?city=yangon')->assertOk()->json('alerts'))
            ->firstWhere('key', $key));
    }

    public function test_publishing_a_hidden_bulletin_puts_it_back_in_the_report(): void
    {
        $this->admin();

        $bulletin = $this->bulletin(['title' => 'Refresher advisory for the coast', 'is_active' => false]);
        $key = 'bulletin:'.$bulletin->id;

        $this->assertNull(collect($this->getJson('/api/weather?city=yangon')->assertOk()->json('alerts'))
            ->firstWhere('key', $key));

        $this->followingRedirects()
            ->from(route('admin.weather.bulletins'))
            ->post(route('admin.weather.bulletins.toggle', $bulletin))
            ->assertOk()
            ->assertSee('Bulletin visible.');

        $this->assertTrue($bulletin->refresh()->is_active);

        $this->assertNotNull(collect($this->getJson('/api/weather?city=yangon')->assertOk()->json('alerts'))
            ->firstWhere('key', $key));
    }

    public function test_deleting_a_bulletin_keeps_its_title_in_the_audit_trail(): void
    {
        $admin = $this->admin();

        $bulletin = $this->bulletin(['title' => 'Temporary coastal closure']);

        $this->delete(route('admin.weather.bulletins.destroy', $bulletin))->assertRedirect();

        $this->assertSame(0, HazardBulletin::query()->count());
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'admin.hazard_bulletin_deleted',
            'actor_id' => $admin->id,
        ]);
    }

    public function test_the_bulletin_panel_is_closed_to_members(): void
    {
        $member = User::factory()->create();
        $this->actingAs($member);

        $this->get(route('admin.weather.bulletins'))->assertForbidden();

        $this->post(route('admin.weather.bulletins.store'), $this->payload())->assertForbidden();

        $this->assertSame(0, HazardBulletin::query()->count());
    }

    public function test_the_bulletin_panel_redirects_guests_to_admin_login(): void
    {
        $this->get(route('admin.weather.bulletins'))->assertRedirect(route('admin.login'));
        $this->post(route('admin.weather.bulletins.store'), $this->payload())->assertRedirect(route('admin.login'));

        $this->assertSame(0, HazardBulletin::query()->count());
    }

    public function test_the_overview_shows_what_the_disaster_report_can_see(): void
    {
        $this->admin();

        $this->get(route('admin.weather.index'))
            ->assertOk()
            ->assertSee('Hazard coverage')
            ->assertSee('မြေပြစ်ကျဆင်းမှု')
            ->assertSee('USGS earthquake catalogue')
            ->assertSee('Cold snap (°C)')
            ->assertSee('Live');

        config(['weather.hazards.landslide.enabled' => false]);

        $this->get(route('admin.weather.index'))
            ->assertOk()
            ->assertSee('Terrain relief + forecast rain');
    }

    private function admin(): User
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        return $admin;
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'hazard' => 'volcano',
            'severity' => 'danger',
            'title' => 'Mount Popa seismic unrest',
            'title_myanmar' => '',
            'body' => 'Tremor counts are rising on the eastern flank.',
            'body_myanmar' => '',
            'advice' => '',
            'place' => '',
            'source_name' => 'Department of Meteorology and Hydrology',
            'source_url' => '',
            'published_at' => now()->subHours(2)->format('Y-m-d\TH:i'),
            'expires_at' => '',
            'is_active' => '1',
        ], $overrides);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function bulletin(array $overrides = []): HazardBulletin
    {
        return HazardBulletin::query()->create(array_merge([
            'hazard' => 'volcano',
            'severity' => 'warning',
            'title' => 'Bulletin',
            'body' => 'Bulletin body.',
            'advice' => [],
            'place' => 'Mandalay Region',
            'source_name' => 'Department of Meteorology and Hydrology',
            'published_at' => now()->subHour(),
            'is_active' => true,
        ], $overrides));
    }
}
