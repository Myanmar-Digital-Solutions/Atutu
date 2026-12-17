<?php

declare(strict_types=1);

namespace App\Modules\Territory\Console\Commands;

use App\Modules\Territory\Models\GeoDivision;
use App\Modules\Territory\Models\TerritoryBoundary;
use App\Modules\Territory\Services\TerritoryBoundaryService;
use App\Modules\Territory\Support\GeoRing;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Loads the township outlines that `fetch-boundaries.php` pulled from OpenStreetMap.
 *
 * The ladder tells you what a place is called; the outline tells you where it ends,
 * and until this command has run a fence question can only be answered by a centroid,
 * which is a guess dressed up as a fact.
 *
 * Two things are deliberately protected from a re-import. A ring an operator drew is
 * a correction of the map, so the importer leaves it alone unless `--overdraw` is
 * given; and a ring whose geometry already matches byte-for-byte is not written again,
 * which keeps a repeated run from churning `updated_at` on three hundred rows.
 *
 * A township outline detached into pieces arrives as its main body only, so those
 * townships are counted and listed: the fence they describe is narrower than the
 * territory, and somebody should know before merchants start being refused as
 * outside it.
 */
class ImportBoundaries extends Command
{
    protected $signature = 'territory:import-boundaries
                            {--file= : A boundaries.json other than the one in database/data/yangon-osm.}
                            {--region= : Only the townships of one region, by slug or English name.}
                            {--limit= : Stop after this many outlines.}
                            {--overdraw : Replace rings an operator drew with the OpenStreetMap outline.}
                            {--dry-run : Report what would be written without touching the database.}';

    protected $description = 'Store the OpenStreetMap outlines as the geofences the territory ladder enforces';

    public function handle(): int
    {
        $path = $this->option('file') ?: database_path('data/yangon-osm/boundaries.json');

        if (! File::isFile($path)) {
            $this->error("No outlines at {$path}. Run: php database/data/yangon-osm/fetch-boundaries.php");

            return self::FAILURE;
        }

        $snapshot = json_decode((string) File::get($path), true);

        if (! is_array($snapshot) || ! isset($snapshot['boundaries']) || ! is_array($snapshot['boundaries'])) {
            $this->error('boundaries.json is malformed; regenerate it with fetch-boundaries.php.');

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');
        $limit = max(0, (int) $this->option('limit'));
        $service = app(TerritoryBoundaryService::class);

        if (! $dryRun) {
            GeoDivision::forgetSubtreeCache();
        }

        $written = 0;
        $unchanged = 0;
        $keptDrawn = 0;
        $rejected = 0;
        $unknown = [];
        $islands = [];
        $seen = 0;

        foreach ($snapshot['boundaries'] as $slug => $entry) {
            $division = GeoDivision::query()->where('slug', $slug)->first();

            if ($division === null) {
                $unknown[] = (string) $slug;

                continue;
            }

            if (! $this->inRegion($division)) {
                continue;
            }

            if ($limit > 0 && $seen >= $limit) {
                break;
            }

            ++$seen;

            try {
                $ring = GeoRing::normalise((array) ($entry['ring'] ?? []));
            } catch (ValidationException $exception) {
                ++$rejected;
                $this->line('  '.$slug.': '.implode(' ', $exception->errors()));

                continue;
            }

            $existing = TerritoryBoundary::query()->where('territory_id', $division->id)->first();

            if ($existing !== null && $existing->isDrawn() && ! $this->option('overdraw')) {
                ++$keptDrawn;

                continue;
            }

            if ($existing !== null && $existing->ring_hash === GeoRing::hash($ring)) {
                ++$unchanged;

                continue;
            }

            if (! $dryRun) {
                $service->put($division, $ring, TerritoryBoundary::SOURCE_OSM, $this->relation($entry));
            }

            ++$written;

            if ((int) ($entry['islands'] ?? 1) > 1) {
                $islands[] = $slug.' ('.$entry['islands'].' pieces)';
            }
        }

        $this->components->info(sprintf(
            '%s %d outlines; %d already exact, %d operator-drawn kept, %d rejected, %d townships not in the ladder.',
            $dryRun ? 'Would write' : 'Wrote',
            $written,
            $unchanged,
            $keptDrawn,
            $rejected,
            count($unknown),
        ));

        if ($unknown !== []) {
            $this->warn('unknown slugs: '.implode(', ', array_slice($unknown, 0, 8)).(count($unknown) > 8 ? ' …' : ''));
            $this->line('  These are in boundaries.json but not in `geo_divisions` — run territory:import-geography first.');
        }

        if ($islands !== []) {
            $this->warn(sprintf(
                '%d townships have detached pieces; their fence is only the main body. Check on the map: %s',
                count($islands),
                implode(', ', array_slice($islands, 0, 6)).(count($islands) > 6 ? ' …' : ''),
            ));
        }

        return self::SUCCESS;
    }

    /**
     * `--region` filters on the top rung, because boundaries.json knows a township by
     * its slug and nothing about which state it belongs to — the ladder does.
     */
    private function inRegion(GeoDivision $division): bool
    {
        $wanted = trim((string) $this->option('region'));

        if ($wanted === '') {
            return true;
        }

        $needle = Str::lower($wanted);
        $root = $division->path()[0] ?? $division;

        return Str::lower((string) $root->slug) === $needle || Str::lower($root->name) === $needle;
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    private function relation(array $entry): ?int
    {
        $relation = $entry['osm_relation_id'] ?? null;

        return $relation === null ? null : (int) $relation;
    }
}
