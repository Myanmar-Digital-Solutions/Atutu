<?php

namespace Tests\Feature;

use App\Modules\Applications\Models\ApplicationCategory;
use App\Modules\Suite\Support\SuiteApps;
use App\Modules\Users\Models\User;
use Database\Seeders\ApplicationRegistrySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The launcher shows the whole business, not only the parts built so far, so the
 * catalogue has to stay honest on its own: a promised tile must never look like a
 * tool, and a tool must never be missing from the shelf it belongs to.
 */
class SuiteCatalogTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_app_that_opens_is_catalogued_and_every_shelf_is_used(): void
    {
        $catalog = SuiteApps::catalog();

        foreach (SuiteApps::ORDER as $app) {
            $this->assertArrayHasKey($app, $catalog, "The built app [{$app}] has no launcher tile.");
            $this->assertTrue($catalog[$app]['built']);
            // A built app reads its name from APPS, so the two lists cannot drift.
            $this->assertSame(SuiteApps::name($app), $catalog[$app]['name']);
            $this->assertArrayNotHasKey('name', SuiteApps::CATALOG[$app]);
        }

        $used = array_values(array_unique(array_column($catalog, 'category')));

        $this->assertSame(array_keys(SuiteApps::CATEGORIES), $used);

        foreach ($catalog as $app => $row) {
            $this->assertSame(SuiteApps::categoryOf($app), $row['category']);

            if (! $row['built']) {
                $this->assertNotSame('', $row['name'], "The planned app [{$app}] has no name.");
                $this->assertNotSame('', $row['blurb'], "The planned app [{$app}] says nothing about itself.");
            }
        }
    }

    public function test_the_shelves_count_the_tiles_that_sit_on_them(): void
    {
        $groups = SuiteApps::grouped();

        $this->assertSame(array_keys(SuiteApps::CATEGORIES), array_column($groups, 'key'));

        $this->assertSame(count(SuiteApps::CATALOG), array_sum(array_column($groups, 'total')));
        $this->assertSame(count(SuiteApps::APPS), array_sum(array_column($groups, 'open')));

        foreach ($groups as $group) {
            $this->assertCount($group['total'], $group['apps']);
            $this->assertSame($group['open'], count(array_filter($group['apps'], fn (array $app): bool => $app['built'])));

            foreach ($group['apps'] as $app) {
                $this->assertSame($group['color'], $app['color'], "{$app['key']} is tinted with another shelf's colour.");
            }
        }
    }

    public function test_the_launcher_hands_the_client_the_seven_shelves_already_sorted(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/v1/suite/workspaces', ['name' => 'Golden Valley Trading'])->assertCreated();

        $home = $this->getJson('/api/v1/suite')->assertOk();

        $categories = collect($home->json('data.categories'));
        $catalog = collect($home->json('data.catalog'));

        $this->assertSame(array_keys(SuiteApps::CATEGORIES), $categories->pluck('key')->all());
        $this->assertCount(count(SuiteApps::CATALOG), $catalog);

        // The client must be able to draw a shelf without grouping anything itself.
        $categories->each(function (array $category) use ($catalog): void {
            $this->assertSame($category['total'], $catalog->where('category', $category['key'])->count());
            $this->assertSame($category['open'], $catalog->where('category', $category['key'])->where('built', true)->count());
            $this->assertNotEmpty($category['color']);
        });

        $this->assertSame(SuiteApps::slugs(), collect($home->json('data.apps'))->pluck('key')->all());
    }

    public function test_a_promised_tile_never_claims_an_api_or_a_role(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/v1/suite/workspaces', ['name' => 'Valley Tools'])->assertCreated();

        $home = $this->getJson('/api/v1/suite')->assertOk();
        $apps = collect($home->json('data.apps'));
        $catalog = collect($home->json('data.catalog'));

        $planned = $catalog->reject(fn (array $app): bool => $app['built']);

        $this->assertNotEmpty($planned);

        $planned->each(function (array $app) use ($apps): void {
            $this->assertNull($apps->firstWhere('key', $app['key']), "{$app['key']} is promised but the platform already lets it open.");
        });

        // Only a built app is ever offered to the API: a planned slug is refused
        // rather than resolving to an empty screen that half-counts something.
        $refused = $this->getJson('/api/v1/suite/tags?app=expense')->assertStatus(422);

        $this->assertNotEmpty($refused->json('error.details.app'));
    }

    public function test_the_whole_suite_is_visible_before_any_workspace_exists(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $home = $this->getJson('/api/v1/suite')->assertOk();

        $this->assertNull($home->json('data.workspace'));
        $this->assertSame([], $home->json('data.apps'));
        $this->assertCount(7, $home->json('data.categories'));
        $this->assertCount(count(SuiteApps::CATALOG), $home->json('data.catalog'));
    }

    /**
     * `application_categories` is a projection of the registry, not a second list
     * somebody has to remember to edit. A shelf the registry drops is retired
     * rather than deleted, because other work may already point at its row.
     */
    public function test_the_registry_projection_retires_a_shelf_it_no_longer_names(): void
    {
        ApplicationCategory::query()->create([
            'slug' => 'serve',
            'name' => 'Customer Service',
            'is_active' => true,
        ]);

        (new ApplicationRegistrySeeder)->run();

        $rows = ApplicationCategory::query()->orderBy('position')->get();

        $this->assertSame(array_keys(SuiteApps::CATEGORIES), $rows->whereIn('slug', array_keys(SuiteApps::CATEGORIES))->pluck('slug')->all());
        $this->assertFalse($rows->firstWhere('slug', 'serve')->is_active);
        $this->assertTrue($rows->firstWhere('slug', 'it-helpdesk')->is_active);

        foreach (SuiteApps::CATEGORIES as $slug => $category) {
            $row = $rows->firstWhere('slug', $slug);

            $this->assertSame($category['name'], $row->name);
            $this->assertSame($category['color'], $row->color);
            $this->assertSame($category['position'], (int) $row->position);
        }
    }
}
