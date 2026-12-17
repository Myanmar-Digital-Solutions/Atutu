<?php

namespace App\Modules\MiniApps\Console\Commands;

use App\Modules\MiniApps\Models\MiniApp;
use App\Modules\MiniApps\Support\Manifest\ManifestRegistry;
use App\Modules\MiniApps\Support\Manifest\ManifestSyncer;
use App\Modules\MiniApps\Support\Manifest\MiniAppLink;
use Illuminate\Console\Command;

/**
 * Reports what the platform discovered and, with --sync, writes it to the database.
 *
 * Manifests are the authority and the `mini_apps` rows are their projection, so this
 * is the command that answers "why does the launcher show something different from
 * the code" without reading both by hand.
 */
class DiscoverMiniApps extends Command
{
    protected $signature = 'mini-apps:discover
        {--sync : Project the manifests into the launcher registry and interop graph}
        {--deactivate : Retire launcher tiles whose manifest was deleted}
        {--json : Output the report as JSON}';

    protected $description = 'List the discovered mini apps, the wiring problems between them and any drift from the database';

    public function handle(ManifestRegistry $registry, ManifestSyncer $syncer): int
    {
        $problems = $registry->problems();
        $duplicates = array_keys($registry->duplicates());
        $drift = $this->drift($registry);

        $result = $this->option('sync') ? $syncer->sync((bool) $this->option('deactivate')) : null;

        if ($this->option('json')) {
            $this->line((string) json_encode([
                'ok' => $problems === [] && $duplicates === [] && $drift === [],
                'manifests' => count($registry->all()),
                'tiles' => count($registry->tiles()),
                'capabilities' => count($registry->connections()),
                'problems' => $problems,
                'duplicates' => $duplicates,
                'drift' => $drift,
                'sync' => $result,
            ]));
        } else {
            $this->info(sprintf(
                'Discovered %d mini apps (%d launcher tiles) offering %d capabilities.',
                count($registry->all()),
                count($registry->tiles()),
                count($registry->connections()),
            ));

            foreach ($problems as $problem) {
                $this->error($problem);
            }

            foreach ($duplicates as $slug) {
                $this->error("Mini app [{$slug}] is claimed by more than one manifest.");
            }

            foreach ($drift as $line) {
                $this->warn($line);
            }

            if ($result !== null) {
                $this->info(sprintf(
                    'Synced the registry: %d created, %d updated, %d connections.',
                    $result['created'],
                    $result['updated'],
                    $result['connections'],
                ));

                foreach ($result['missing'] as $slug) {
                    $this->warn("[{$slug}] exists in the database but no manifest claims it.");
                }
            } elseif ($drift !== []) {
                $this->comment('Run `php artisan mini-apps:discover --sync` to apply these changes.');
            }

            if ($problems === [] && $duplicates === [] && $drift === []) {
                $this->info('The launcher registry matches the manifests.');
            }
        }

        return $problems === [] && $duplicates === [] ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Tiles whose stored row no longer matches what its manifest declares.
     *
     * @return list<string>
     */
    private function drift(ManifestRegistry $registry): array
    {
        $rows = MiniApp::query()->get()->keyBy('slug');
        $lines = [];

        foreach ($registry->tiles() as $slug => $manifest) {
            $row = $rows->get($slug);

            if ($row === null) {
                $lines[] = "[{$slug}] has a manifest but no launcher row.";

                continue;
            }

            foreach ($this->differences($manifest, $row) as $field) {
                $lines[] = "[{$slug}] {$field} differs from the manifest.";
            }
        }

        foreach ($rows as $slug => $row) {
            if (! $registry->has((string) $slug) && (bool) $row->is_active) {
                $lines[] = "[{$slug}] is an active launcher row with no manifest.";
            }
        }

        return $lines;
    }

    /**
     * @return list<string>
     */
    private function differences(object $manifest, MiniApp $row): array
    {
        $expected = [
            'name' => $manifest->name(),
            'description' => $manifest->description(),
            'icon' => $manifest->icon(),
            'color' => $manifest->color(),
            'position' => (string) $manifest->position(),
            'module' => $manifest->module(),
            'version' => $manifest->version(),
            'delivery' => $manifest->delivery(),
            'downloadable' => $manifest->isDownloadable() ? '1' : '0',
            'min_host_version' => (string) $manifest->minHostVersion(),
            'capabilities' => (string) json_encode([
                'provides' => $manifest->provides(),
                'consumes' => $manifest->consumes(),
            ]),
            'links' => (string) json_encode(array_map(
                static fn (MiniAppLink $link): array => $link->toArray(),
                array_values($manifest->links()),
            )),
            'entities' => (string) json_encode($manifest->entities()),
            'related_apps' => (string) json_encode($manifest->relatedApps()),
            'status_provider' => (string) $manifest->statusClass(),
            'financial' => $manifest->isFinancial() ? '1' : '0',
        ];

        $differences = [];

        foreach ($expected as $field => $value) {
            if (strcasecmp($this->normalized($row->getAttribute($field)), $value) !== 0) {
                $differences[] = $field;
            }
        }

        return $differences;
    }

    private function normalized(mixed $value): string
    {
        if (is_array($value)) {
            return (string) json_encode($value);
        }

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        return (string) ($value ?? '');
    }
}
