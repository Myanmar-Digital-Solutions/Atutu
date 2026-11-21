<?php

namespace Database\Seeders;

use App\Modules\Applications\Models\ApplicationCategory;
use App\Modules\Applications\Models\ApplicationModule;
use App\Modules\Applications\Models\OrganizationApplication;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\SuiteApps;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class ApplicationRegistrySeeder extends Seeder
{
    public function run(): void
    {
        // The registry in code owns the shelves; the table is a projection of it, so
        // the two cannot disagree and the launcher never has a second list to keep up.
        foreach (SuiteApps::CATEGORIES as $slug => $category) {
            ApplicationCategory::query()->updateOrCreate(
                ['slug' => $slug],
                [
                    'name' => $category['name'],
                    'description' => null,
                    'icon' => $category['icon'],
                    'color' => $category['color'],
                    'position' => $category['position'],
                    'is_active' => true,
                ],
            );
        }

        // A shelf the registry no longer names is retired, not deleted: rows other
        // work may already point at stay where they are, they simply stop sorting.
        ApplicationCategory::query()
            ->whereNotIn('slug', array_keys(SuiteApps::CATEGORIES))
            ->where('is_active', true)
            ->update(['is_active' => false]);

        $categoryBySlug = [];

        foreach (ApplicationCategory::query()->get() as $category) {
            if (! $category->is_active) {
                continue;
            }

            $categoryBySlug[$category->slug] = $category->id;
        }

        // Only a built app has a launcher tile that can be drawn, so only one can
        // be filed onto a shelf in `mini_apps`.
        $appCategory = [];

        foreach (SuiteApps::catalog() as $app => $row) {
            if ($row['built']) {
                $appCategory[$app] = $row['category'];
            }
        }

        $miniAppsTable = 'mini_apps';

        if (DB::getSchemaBuilder()->hasTable($miniAppsTable)) {
            foreach ($appCategory as $app => $categorySlug) {
                if (! isset($categoryBySlug[$categorySlug])) {
                    continue;
                }

                DB::table($miniAppsTable)
                    ->where('slug', $app)
                    ->update(['application_category_id' => $categoryBySlug[$categorySlug]]);
            }
        }

        foreach (SuiteApps::ORDER as $app) {
            ApplicationModule::query()->firstOrCreate(
                ['app' => $app, 'key' => 'core'],
                [
                    'name' => SuiteApps::name($app).' core',
                    'description' => 'The main feature set of '.SuiteApps::name($app).'.',
                    'is_core' => true,
                    'position' => 0,
                    'is_active' => true,
                ],
            );
        }

        // Every existing workspace opened the suite apps before licensing existed,
        // so the backfill marks them enabled — the launcher keeps its behaviour.
        SuiteWorkspace::query()->chunkById(200, function ($workspaces): void {
            $now = now();

            foreach ($workspaces as $workspace) {
                foreach (SuiteApps::ORDER as $app) {
                    OrganizationApplication::query()->firstOrCreate(
                        ['workspace_id' => $workspace->id, 'app' => $app],
                        [
                            'status' => OrganizationApplication::STATUS_ENABLED,
                            'enabled_at' => $now,
                        ],
                    );
                }
            }
        });
    }
}
