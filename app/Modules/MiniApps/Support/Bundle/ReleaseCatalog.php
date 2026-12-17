<?php

namespace App\Modules\MiniApps\Support\Bundle;

use App\Modules\MiniApps\Contracts\MiniAppModule;
use App\Modules\MiniApps\Models\MiniAppRelease;
use App\Modules\MiniApps\Platform\EntitlementService;
use App\Modules\MiniApps\Support\Manifest\ManifestRegistry;
use App\Modules\Users\Models\User;

/**
 * Decides which bundle each member's phone should hold.
 *
 * One member is not another's rollout: a release is only offered when the app's manifest
 * still exists, the host build is new enough to run it, the entitlement floor is met, and
 * the member's bucket falls inside the percentage being shipped. The bucket comes from the
 * id rather than a draw, so the same member is offered the same thing on every launch.
 */
final class ReleaseCatalog
{
    public function __construct(
        private readonly ManifestRegistry $manifests,
        private readonly EntitlementService $entitlements,
    ) {}

    /**
     * @param  array<string, string>  $installed  slug => version already on the phone
     * @return list<array<string, mixed>>
     */
    public function for(
        User $user,
        ?string $hostVersion = null,
        array $installed = [],
        string $channel = MiniAppRelease::CHANNEL_STABLE,
    ): array {
        $rows = [];

        foreach ($this->resolve($user, $hostVersion, $channel) as $slug => $release) {
            $manifest = $this->manifests->find($slug);

            if ($manifest === null) {
                continue;
            }

            $have = trim((string) ($installed[$slug] ?? ''));

            $rows[] = $release->toClientArray() + [
                'name' => $manifest->name(),
                'description' => $manifest->description(),
                'icon' => $manifest->icon(),
                'color' => $manifest->color(),
                'position' => $manifest->position(),
                'state' => $this->state($have, $release),
                'installed_version' => $have !== '' ? $have : null,
            ];
        }

        return $rows;
    }

    /**
     * The one release this member should be offered for a single mini app.
     */
    public function latest(
        User $user,
        string $slug,
        ?string $hostVersion = null,
        string $channel = MiniAppRelease::CHANNEL_STABLE,
    ): ?MiniAppRelease {
        return $this->resolve($user, $hostVersion, $channel, $slug)[$slug] ?? null;
    }

    /**
     * Newest release per slug that this member may actually have.
     *
     * Scanning newest-first and skipping rather than stopping is deliberate: a member
     * outside a 10% rollout still needs the full release underneath it, not nothing.
     *
     * @return array<string, MiniAppRelease>
     */
    public function resolve(
        User $user,
        ?string $hostVersion = null,
        string $channel = MiniAppRelease::CHANNEL_STABLE,
        ?string $only = null,
    ): array {
        $query = MiniAppRelease::query()
            ->downloadable()
            ->where('channel', $channel)
            ->orderBy('slug')
            ->orderByDesc('id');

        if ($only !== null) {
            $query->where('slug', $only);
        }

        $resolved = [];

        foreach ($query->get() as $release) {
            if (isset($resolved[$release->slug])) {
                continue;
            }

            $manifest = $this->manifests->find((string) $release->slug);

            if ($manifest !== null && $this->offered($user, $release, $manifest, $hostVersion)) {
                $resolved[$release->slug] = $release;
            }
        }

        return $resolved;
    }

    /**
     * Whether this release may be put in front of this member right now.
     */
    private function offered(User $user, MiniAppRelease $release, MiniAppModule $manifest, ?string $hostVersion): bool
    {
        if (! $this->visible($manifest)) {
            return false;
        }

        if (! BundleVersion::atLeast($hostVersion, $release->min_host_version)) {
            return false;
        }

        if (! $this->insideRollout($user, $release)) {
            return false;
        }

        $rank = (int) (is_array($release->constraints) ? ($release->constraints['entitlement_rank'] ?? 0) : 0);

        return $rank <= 0 || $this->entitlements->reaches($user, $rank);
    }

    /**
     * Apps that are not launcher tiles (the inbox, the chat other apps hand notes to)
     * still ship bundles when a member is meant to receive them, which is what the flag
     * is for: leaving it off means a hidden app can never be published to by accident.
     */
    private function visible(MiniAppModule $manifest): bool
    {
        return $manifest->isLauncherTile() || (bool) config('atutu.platform.release_hidden_apps', false);
    }

    private function insideRollout(User $user, MiniAppRelease $release): bool
    {
        $percent = (int) $release->rollout_percent;

        if ($percent >= 100) {
            return true;
        }

        // An operator who staged a partial rollout still needs to open it themselves,
        // otherwise the only way to test it is to ship it to everybody.
        if (ReleasePublisher::isStaff($user)) {
            return true;
        }

        return $percent > 0 && (crc32($release->slug.'|'.$user->id.'|'.$release->id) % 100) < $percent;
    }

    /**
     * @return string one of installed, update, missing
     */
    private function state(string $installed, MiniAppRelease $release): string
    {
        if ($installed === '') {
            return 'missing';
        }

        return BundleVersion::differs($installed, $release->version) ? 'update' : 'installed';
    }
}
