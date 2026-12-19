<?php

namespace Tests\Feature;

use App\Modules\Suite\Support\SuiteApps;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SuiteAppsCatalogTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_cannot_read_the_suite_apps_catalogue(): void
    {
        $this->getJson('/api/v1/suite/apps')->assertUnauthorized();
    }

    public function test_the_catalogue_lists_every_shelf_and_app_without_a_workspace(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $response = $this->getJson('/api/v1/suite/apps')->assertOk();

        $categories = collect($response->json('data.categories'));
        $catalog = collect($response->json('data.catalog'));

        $this->assertSame(array_keys(SuiteApps::CATEGORIES), $categories->pluck('key')->all());
        $this->assertCount(count(SuiteApps::CATALOG), $catalog);
        $this->assertSame(count(SuiteApps::APPS), $catalog->where('built', true)->count());
        $this->assertSame(count(SuiteApps::APPS), $categories->sum('open'));
        $this->assertSame(count(SuiteApps::CATALOG), $categories->sum('total'));

        foreach (SuiteApps::slugs() as $slug) {
            $app = $catalog->firstWhere('key', $slug);

            $this->assertNotNull($app, "Built app [{$slug}] is missing from the catalogue.");
            $this->assertTrue($app['built']);
            $this->assertSame(SuiteApps::name($slug), $app['name']);
        }

        $shelfKeys = $categories->pluck('key')->all();
        $categoryTotals = $categories->pluck('total', 'key')->all();

        foreach ($catalog as $row) {
            foreach (['key', 'name', 'category', 'icon', 'blurb', 'color', 'built'] as $field) {
                $this->assertArrayHasKey($field, $row);
            }

            $this->assertContains($row['category'], $shelfKeys);
        }

        foreach ($categories as $category) {
            $this->assertSame(
                $category['total'],
                $catalog->where('category', $category['key'])->count(),
                "Shelf [{$category['key']}] disagrees with its tiles.",
            );
        }

        $this->assertSame(count(SuiteApps::CATALOG), array_sum($categoryTotals));
    }

    public function test_the_standalone_catalogue_matches_the_one_on_the_suite_home(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $apps = $this->getJson('/api/v1/suite/apps')->assertOk();
        $home = $this->getJson('/api/v1/suite')->assertOk();

        $this->assertSame(
            collect($apps->json('data.catalog'))->pluck('key')->all(),
            collect($home->json('data.catalog'))->pluck('key')->all(),
        );
        $this->assertSame(
            collect($apps->json('data.categories'))->pluck('key')->all(),
            collect($home->json('data.categories'))->pluck('key')->all(),
        );
    }
}
