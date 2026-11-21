<?php

namespace App\Modules\MiniApps\Console\Commands;

use App\Modules\MiniApps\Models\BusRoute;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

class ImportBusStopDetails extends Command
{
    protected $signature = 'ybs:import-stops
        {--path= : Snapshot JSON path (defaults to database/data/ybs/route-stops.json)}
        {--force : Overwrite routes that already have stop details}
        {--dry-run : Report matches without writing}';

    protected $description = 'Fill bus route stops and stop details from the YBS snapshot';

    public function handle(): int
    {
        $path = $this->option('path') ?: database_path('data/ybs/route-stops.json');

        if (! File::isFile($path)) {
            $this->error("Snapshot not found at {$path}.");

            return self::FAILURE;
        }

        $snapshot = json_decode((string) File::get($path), true);

        if (! is_array($snapshot) || ! isset($snapshot['stops'], $snapshot['routes'])
            || ! is_array($snapshot['stops']) || ! is_array($snapshot['routes'])) {
            $this->error('Snapshot must contain "stops" and "routes" arrays.');

            return self::FAILURE;
        }

        $stops = $snapshot['stops'];
        $routes = $snapshot['routes'];
        $force = (bool) $this->option('force');
        $dryRun = (bool) $this->option('dry-run');

        $updated = 0;
        $skipped = 0;
        $missing = 0;
        $invalid = 0;

        $apply = function () use ($routes, $stops, $force, &$updated, &$skipped, &$missing, &$invalid): void {
            foreach ($routes as $entry) {
                if (! is_array($entry)) {
                    $invalid++;

                    continue;
                }

                $line = trim((string) ($entry['line_number'] ?? ''));
                $origin = trim((string) ($entry['origin'] ?? ''));
                $destination = trim((string) ($entry['destination'] ?? ''));
                $refs = $entry['stops'] ?? null;

                if ($line === '' || $origin === '' || $destination === '' || ! is_array($refs)) {
                    $invalid++;

                    continue;
                }

                $details = [];
                $names = [];

                foreach ($refs as $ref) {
                    if (! is_int($ref) || ! isset($stops[$ref]) || ! is_array($stops[$ref])) {
                        continue;
                    }

                    $detail = $this->detailFromSnapshot($stops[$ref]);

                    if ($detail === null) {
                        continue;
                    }

                    $details[] = $detail;
                    $names[] = $detail['name'];
                }

                if ($details === []) {
                    $invalid++;

                    continue;
                }

                $route = BusRoute::query()
                    ->where('line_number', $line)
                    ->where('origin', $origin)
                    ->where('destination', $destination)
                    ->first();

                if ($route === null) {
                    $missing++;

                    continue;
                }

                if (! $force && $route->stopDetails() !== []) {
                    $skipped++;

                    continue;
                }

                $route->forceFill([
                    'stops' => $names,
                    'stop_details' => $details,
                ])->save();

                $updated++;
            }
        };

        if ($dryRun) {
            DB::beginTransaction();
            $apply();
            DB::rollBack();
        } else {
            DB::transaction($apply);
        }

        $this->info(sprintf(
            '%s %d %s, skipped %d with existing details, %d not in the catalogue, %d invalid.',
            $dryRun ? 'Would update' : 'Updated',
            $updated,
            $updated === 1 ? 'route' : 'routes',
            $skipped,
            $missing,
            $invalid,
        ));
        $this->line('Source: '.($snapshot['meta']['source'] ?? 'yangonbusroute.com'));

        return self::SUCCESS;
    }

    /**
     * @param  array<string, mixed>  $stop
     * @return array<string, string|float>|null
     */
    private function detailFromSnapshot(array $stop): ?array
    {
        $name = trim((string) ($stop['name'] ?? ''));

        if ($name === '') {
            return null;
        }

        $detail = ['name' => $name];

        foreach (['road', 'township', 'name_en', 'road_en', 'township_en'] as $field) {
            $value = trim((string) ($stop[$field] ?? ''));

            if ($value !== '') {
                $detail[$field] = $value;
            }
        }

        foreach (['lat', 'lng'] as $field) {
            if (isset($stop[$field]) && is_numeric($stop[$field])) {
                $detail[$field] = (float) $stop[$field];
            }
        }

        return $detail;
    }
}
