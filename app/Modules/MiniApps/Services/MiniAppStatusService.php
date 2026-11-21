<?php

namespace App\Modules\MiniApps\Services;

use App\Modules\MiniApps\Models\MiniApp;
use App\Modules\MiniApps\Support\Manifest\ManifestRegistry;
use App\Modules\Users\Models\User;
use Illuminate\Support\Collection;

/**
 * Per-member summaries shown under each Mini App tile.
 *
 * Every value comes from the mini app's own manifest, so the launcher asks for a
 * status instead of reaching into 25 modules to compute one. A null result means
 * the member has nothing to act on and the tile renders without a status line.
 */
class MiniAppStatusService
{
    public function __construct(private readonly ManifestRegistry $manifests) {}

    /**
     * @param  Collection<int, MiniApp>  $apps
     * @return array<string, array{label: string, tone: string, badge: int|null}>
     */
    public function forUser(User $user, Collection $apps): array
    {
        $statuses = [];

        foreach ($apps as $app) {
            $entry = $this->forSlug((string) $app->slug, $user);

            if ($entry !== null) {
                $statuses[$app->slug] = $entry;
            }
        }

        return $statuses;
    }

    /**
     * @return array{label: string, tone: string, badge: int|null}|null
     */
    public function forSlug(string $slug, User $user): ?array
    {
        $manifest = $this->manifests->find($slug);

        if ($manifest === null) {
            return null;
        }

        try {
            return $manifest->statusFor($user);
        } catch (\Throwable) {
            // A module whose tables are unavailable must not blank the launcher.
            return null;
        }
    }
}
