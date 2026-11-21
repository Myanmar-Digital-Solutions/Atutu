<?php

namespace Database\Seeders;

use App\Modules\MiniApps\Support\Manifest\ManifestSyncer;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;

class MiniAppsSeeder extends Seeder
{
    public function run(): void
    {
        $this->seedRegistry();

        if (app()->environment('local')) {
            $this->seedOsmPlaces();
        }
    }

    private function seedRegistry(): void
    {
        // The manifests are the authority for the launcher; this only projects them.
        app(ManifestSyncer::class)->sync();
    }

    /**
     * The guide tiles show places that really exist, so the demo content lives
     * in the OpenStreetMap snapshot rather than in hand-written rows here.
     */
    private function seedOsmPlaces(): void
    {
        $snapshot = database_path('data/yangon-osm/places.json');

        if (! File::isFile($snapshot)) {
            $this->command?->warn('Myanmar places snapshot missing — run: php database/data/yangon-osm/refresh.php');

            return;
        }

        Artisan::call('places:import-yangon');
        $this->command?->line(Artisan::output());
    }
}
