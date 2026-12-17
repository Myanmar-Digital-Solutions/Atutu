<?php

namespace App\Modules\MiniApps\Http\Controllers;

use App\Modules\MiniApps\Models\MiniAppInstall;
use App\Modules\MiniApps\Models\MiniAppRelease;
use App\Modules\MiniApps\Support\Bundle\BundleManifest;
use App\Modules\MiniApps\Support\Bundle\BundleStore;
use App\Modules\MiniApps\Support\Bundle\BundleTier;
use App\Modules\MiniApps\Support\Bundle\ReleaseCatalog;
use App\Modules\MiniApps\Support\Bundle\ReleasePublisher;
use App\Modules\MiniApps\Support\Manifest\ManifestRegistry;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Users\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * What a phone fetches before it can show a mini app that was not compiled in.
 *
 * The endpoints split along a security line rather than a convenience one. The catalog is
 * cacheable and may be served by a mirror, the artifact link is short-lived and signed, and
 * the verifying key appears in none of them: a phone that learned its trust anchor from the
 * same API it downloads code from could be redirected by whoever answers that API, so the key
 * ships inside the app.
 */
class MiniAppReleaseController extends Controller
{
    public function __construct(
        private readonly ReleaseCatalog $catalog,
        private readonly ManifestRegistry $manifests,
        private readonly BundleStore $bundles,
    ) {}

    /**
     * GET /api/v1/mini-apps/releases
     *
     * The whole downloadable shelf in one response, so a launch costs a request instead of
     * one per tile. The phone says what it already holds and gets `state` back, which is what
     * turns "check for updates" into a single round trip.
     */
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'channel' => ['nullable', 'string', Rule::in(MiniAppRelease::CHANNELS)],
            'host' => ['nullable', 'string', 'max:20'],
            'installed' => ['nullable', 'string', 'max:4000'],
        ]);

        $user = $request->user();
        $channel = $this->channel($request, $user, $validated['channel'] ?? null);
        $host = $this->hostVersion($request, $validated['host'] ?? null);
        $rows = $this->catalog->for($user, $host, $this->installed($validated['installed'] ?? ''), $channel);

        return response()->json([
            'data' => $rows,
            'meta' => [
                'channel' => $channel,
                'host' => $host,
                'count' => count($rows),
                'download_bytes' => array_sum(array_column($rows, 'bytes')),
                'link_ttl' => (int) config('atutu.platform.bundle_url_ttl', 600),
            ],
        ]);
    }

    /**
     * GET /api/v1/mini-apps/{app}/release
     */
    public function show(Request $request): JsonResponse
    {
        $app = $this->slug($request);
        $release = $this->releaseFor($request, $app);

        if ($release === null) {
            return response()->json([
                'message' => "No bundle is published for mini app [{$app}] for this member.",
            ], 404);
        }

        return response()->json([
            'data' => $release->toClientArray() + [
                'manifest' => $release->manifest,
                'notes' => $release->notes,
            ],
        ]);
    }

    /**
     * POST /api/v1/mini-apps/{app}/release/download
     *
     * Bytes are never served from a stable path. A phone asks for one link when it means to
     * install, which is also the only moment an entitlement floor is worth re-reading instead
     * of trusting a catalog answer cached minutes ago.
     */
    public function download(Request $request): JsonResponse
    {
        $app = $this->slug($request);
        $release = $this->releaseFor($request, $app);

        if ($release === null || $release->artifact_path === null) {
            return response()->json([
                'message' => "Mini app [{$app}] has no bundle this member may download.",
            ], 404);
        }

        $url = $this->bundles->temporaryUrl((string) $release->artifact_path);

        if ($url === null) {
            return response()->json([
                'message' => 'The bundle could not be signed for download. Check the miniapps disk and its URL signing.',
            ], 503);
        }

        return response()->json([
            'data' => $release->toClientArray() + [
                'download_url' => $url,
                'expires_at' => now()->addSeconds((int) config('atutu.platform.bundle_url_ttl', 600))->toIso8601String(),
            ],
        ]);
    }

    /**
     * GET /api/v1/mini-apps/{app}/ui
     *
     * A server-driven page spec is small enough to serve inline, and a phone should not have
     * to unpack an archive to draw one screen it may leave a second later. Web bundles do not
     * qualify: their files reference each other and must arrive whole.
     */
    public function spec(Request $request): JsonResponse
    {
        $app = $this->slug($request);
        $release = $this->releaseFor($request, $app);

        if ($release === null) {
            return response()->json(['message' => "No spec is published for [{$app}]."], 404);
        }

        if ($release->tier !== BundleTier::SDUI) {
            return response()->json([
                'message' => "[{$app}] is a {$release->tier} bundle and must be downloaded whole.",
            ], 409);
        }

        $entry = $this->specFile($request, $release);

        if ($entry === null) {
            return response()->json(['message' => 'That screen is not part of this mini app.'], 404);
        }

        $spec = $this->bundles->entryJson((string) $release->artifact_path, $entry);

        if ($spec === null) {
            return response()->json([
                'message' => "The spec entry [{$entry}] is missing from the published bundle.",
            ], 500);
        }

        return response()->json([
            'data' => [
                'slug' => $app,
                'version' => $release->version,
                'entry' => $entry,
                'spec' => $spec,
            ],
            'meta' => ['sha256' => $release->sha256],
        ]);
    }

    /**
     * Which page file a spec request may read, or null when the answer must be a 404.
     *
     * A bundle holds one JSON per screen, and a phone asks by link key. The manifest is the
     * only thing consulted: a caller-supplied path would turn this endpoint into a way to read
     * any member of the archive, including ones the publisher stopped offering.
     */
    private function specFile(Request $request, MiniAppRelease $release): ?string
    {
        $entry = (string) ($release->manifest['entry'] ?? '');
        $link = (string) $request->query('link', '');

        if ($link === '') {
            return $entry;
        }

        foreach ((array) ($release->manifest['links'] ?? []) as $candidate) {
            if (! is_array($candidate) || ($candidate['key'] ?? null) !== $link) {
                continue;
            }

            $spec = (string) ($candidate['spec'] ?? '');

            return $spec !== '' && BundleManifest::isRelativePath($spec) ? $spec : $entry;
        }

        return null;
    }

    /**
     * POST /api/v1/mini-apps/{app}/installs
     *
     * Reporting is what makes a rollout observable: without it a partial release looks the
     * same as a failed one, and the only way to tell them apart is a member's complaint.
     */
    public function report(Request $request): JsonResponse
    {
        $app = $this->slug($request);

        if ($this->manifests->find($app) === null) {
            return response()->json(['message' => "Mini app [{$app}] is not registered."], 404);
        }

        $validated = $request->validate([
            'version' => ['required', 'string', 'max:32'],
            'status' => ['required', 'string', Rule::in([
                MiniAppInstall::STATUS_INSTALLED,
                MiniAppInstall::STATUS_UPDATED,
                MiniAppInstall::STATUS_FAILED,
                MiniAppInstall::STATUS_REMOVED,
            ])],
            'platform' => ['nullable', 'string', 'max:20'],
            'host' => ['nullable', 'string', 'max:20'],
            'device' => ['nullable', 'string', 'max:120'],
            'bytes' => ['nullable', 'integer', 'min:0'],
            'duration_ms' => ['nullable', 'integer', 'min:0', 'max:3600000'],
            'error' => ['nullable', 'string', 'max:500'],
        ]);

        $install = MiniAppInstall::query()->updateOrCreate(
            ['user_id' => $request->user()->id, 'slug' => $app],
            [
                'version' => $validated['version'],
                'channel' => $this->channel($request, $request->user(), null),
                'tier' => (string) $this->manifests->find($app)?->delivery(),
                'platform' => $validated['platform'] ?? null,
                'host_version' => $validated['host'] ?? null,
                'device' => $validated['device'] ?? null,
                'status' => $validated['status'],
                'artifact_bytes' => $validated['bytes'] ?? 0,
                'duration_ms' => $validated['duration_ms'] ?? 0,
                'error' => $validated['error'] ?? null,
                'last_seen_at' => now(),
            ],
        );

        return response()->json([
            'data' => ['slug' => $app, 'version' => $install->version, 'status' => $install->status],
            'message' => 'Install reported.',
        ], 201);
    }

    /**
     * The release this member is being offered, re-decided rather than trusted from a catalog
     * answer they may have been holding since the rollout was pulled.
     */
    private function releaseFor(Request $request, string $app): ?MiniAppRelease
    {
        if ($this->manifests->find($app) === null) {
            return null;
        }

        return $this->catalog->latest(
            $request->user(),
            $app,
            $this->hostVersion($request, $request->query('host')),
            $this->channel($request, $request->user(), $request->query('channel')),
        );
    }

    /**
     * A beta or internal shelf is never reachable by guessing a query parameter: only an
     * account the platform already trusts may ask for it.
     */
    private function channel(Request $request, ?User $user, ?string $requested): string
    {
        $value = strtolower(trim((string) $requested));

        if (! in_array($value, MiniAppRelease::CHANNELS, true)) {
            $value = MiniAppRelease::CHANNEL_STABLE;
        }

        if ($value !== MiniAppRelease::CHANNEL_STABLE && ! ReleasePublisher::isStaff($user)) {
            return MiniAppRelease::CHANNEL_STABLE;
        }

        return $value;
    }

    /**
     * Where the host build number comes from. The header is what the app sends; the query
     * parameter exists so a person can answer the same question from a browser.
     */
    private function hostVersion(Request $request, ?string $explicit): ?string
    {
        $value = trim((string) $explicit)
            ?: trim((string) $request->header('X-Host-Version'))
            ?: trim((string) $request->header('X-App-Version'));

        return $value === '' ? null : substr($value, 0, 20);
    }

    private function slug(Request $request): string
    {
        return (string) $request->route('app');
    }

    /**
     * @return array<string, string>
     */
    private function installed(string $raw): array
    {
        $map = [];

        foreach (array_filter(explode(',', $raw)) as $pair) {
            [$slug, $version] = array_pad(explode(':', $pair, 2), 2, '');
            $slug = trim($slug);

            if ($slug !== '') {
                $map[$slug] = trim($version);
            }
        }

        return $map;
    }
}
