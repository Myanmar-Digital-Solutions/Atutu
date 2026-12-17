<?php

namespace App\Modules\MiniApps\Support\Manifest;

use App\Modules\MiniApps\Contracts\MiniAppModule;
use App\Modules\MiniApps\Models\MiniApp;
use App\Modules\MiniApps\Models\MiniAppConnection;

/**
 * Projects the manifests into the database the launcher and the admin read.
 *
 * Code stays the authority: a manifest decides identity and wiring, while the
 * operator's switches (tile visibility, paused connections) survive a re-sync
 * because those columns are only written on insert.
 */
class ManifestSyncer
{
    /**
     * The consumer slug that stands for "every mini app".
     */
    public const GLOBAL_CONSUMER = '*';

    public function __construct(private readonly ManifestRegistry $manifests) {}

    /**
     * @return array{created: int, updated: int, connections: int, missing: list<string>}
     */
    public function sync(bool $deactivateMissing = false): array
    {
        $created = 0;
        $updated = 0;

        $slugs = $this->manifests->tileSlugs();

        foreach ($this->manifests->tiles() as $manifest) {
            $existing = MiniApp::query()->where('slug', $manifest->slug())->first();
            $attributes = $this->attributes($manifest);

            if ($existing === null) {
                MiniApp::query()->create($attributes + ['is_active' => true]);
                $created++;
                continue;
            }

            $existing->fill($attributes);

            if ($deactivateMissing && ! (bool) $existing->is_active) {
                $existing->is_active = true;
            }

            $existing->save();
            $updated++;
        }

        $missing = MiniApp::query()->whereNotIn('slug', $slugs)->orderBy('slug')->pluck('slug')->all();

        if ($deactivateMissing && $missing !== []) {
            MiniApp::query()->whereIn('slug', $missing)->update(['is_active' => false]);
        }

        return [
            'created' => $created,
            'updated' => $updated,
            'connections' => $this->syncConnections(),
            'missing' => $missing,
        ];
    }

    /**
     * Declare a row for every capability edge so an operator can pause one pair.
     */
    private function syncConnections(): int
    {
        $count = 0;

        foreach ($this->manifests->connections() as $capability => $declared) {
            $consumers = $declared['consumers'] === [] ? [self::GLOBAL_CONSUMER] : $declared['consumers'];

            foreach ($consumers as $consumer) {
                $edge = MiniAppConnection::query()->firstOrNew([
                    'capability' => $capability,
                    'consumer_slug' => $consumer,
                ]);

                // The provider follows the code, but the switch does not: `status` is
                // written only when the edge is new, so an operator's pause outlives
                // every re-sync until they lift it themselves.
                $edge->provider_slug = $declared['provider'];

                if (! $edge->exists) {
                    $edge->status = MiniAppConnection::STATUS_ACTIVE;
                }

                $edge->save();

                $count++;
            }
        }

        return $count;
    }

    /**
     * @return array<string, mixed>
     */
    private function attributes(MiniAppModule $manifest): array
    {
        return [
            'slug' => $manifest->slug(),
            'name' => $manifest->name(),
            'description' => $manifest->description(),
            'icon' => $manifest->icon(),
            'color' => $manifest->color(),
            'position' => $manifest->position(),
            'module' => $manifest->module(),
            'version' => $manifest->version(),
            'delivery' => $manifest->delivery(),
            'downloadable' => $manifest->isDownloadable(),
            'min_host_version' => $manifest->minHostVersion(),
            'capabilities' => [
                'provides' => $manifest->provides(),
                'consumes' => $manifest->consumes(),
            ],
            'links' => array_map(
                static fn (MiniAppLink $link): array => $link->toArray(),
                array_values($manifest->links()),
            ),
            'entities' => $manifest->entities(),
            'related_apps' => $manifest->relatedApps(),
            'status_provider' => $manifest->statusClass(),
            'financial' => $manifest->isFinancial(),
            'synced_at' => now(),
        ];
    }
}
