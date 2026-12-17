<?php

namespace App\Modules\MiniApps\Support\Bundle;

use App\Modules\MiniApps\Models\MiniAppRelease;
use App\Modules\MiniApps\Support\Manifest\ManifestRegistry;
use App\Modules\Users\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Turns a folder of bundle files into a release row.
 *
 * Publishing is where the two authorities meet: the manifest registry says what a mini
 * app is and which capabilities it may hold, the bundle says what the phone will
 * actually run. Anything they disagree about is refused here, because a bundle that
 * ships past a disagreement is enforced nowhere else.
 */
final class ReleasePublisher
{
    public function __construct(
        private readonly BundleStore $store,
        private readonly BundleSigner $signer,
        private readonly ManifestRegistry $manifests,
    ) {}

    /**
     * @param  array{version?: string, tier?: string, channel?: string, notes?: string,
     *             rollout?: int, min_host?: string, status?: string, actor?: int|null,
     *             allow_unsigned?: bool, dry_run?: bool}  $options
     * @return array{release: MiniAppRelease, problems: list<string>, warnings: list<string>, bytes: int, files: int, sha256: string}
     */
    public function fromDirectory(string $slug, string $directory, array $options = []): array
    {
        $checked = $this->check($slug, $directory, $options);

        if ($checked['problems'] !== []) {
            return $checked;
        }

        /** @var BundleManifest $manifest */
        $manifest = $checked['manifest'];

        if (! empty($options['dry_run'])) {
            return $checked;
        }

        $channel = $checked['channel'];
        $relative = $this->store->pathFor($slug, $manifest->version, $channel);

        $packed = $this->store->pack(
            $directory,
            array_column($checked['files'], 'path'),
            $relative,
        );

        $signature = $this->sign($packed['path'], $options);

        $release = MiniAppRelease::query()->updateOrCreate(
            ['slug' => $slug, 'version' => $manifest->version, 'channel' => $channel],
            [
                'tier' => $manifest->tier,
                'artifact_path' => $packed['path'],
                'artifact_bytes' => $packed['bytes'],
                'sha256' => $packed['sha256'],
                'signature' => $signature['signature'] ?? null,
                'signing_key_id' => $signature['key_id'] ?? null,
                'manifest' => $manifest->toArray(),
                'capabilities' => $manifest->capabilities,
                'min_host_version' => $checked['min_host_version'],
                'rollout_percent' => $checked['rollout'],
                'status' => $checked['status'],
                'notes' => $options['notes'] ?? null,
                'published_at' => $checked['status'] === MiniAppRelease::STATUS_PUBLISHED ? now() : null,
                'published_by' => $options['actor'] ?? null,
            ],
        );

        // array_merge, not `+`: check() already carries `release`, `files` and `bytes`,
        // and the union operator would keep those pre-write placeholders.
        return array_merge($checked, [
            'release' => $release,
            'bytes' => $packed['bytes'],
            'files' => count($checked['files']),
            'sha256' => $packed['sha256'],
        ]);
    }

    /**
     * Everything that would be rejected, without writing a release or a file.
     *
     * @param  array<string, mixed>  $options
     * @return array{problems: list<string>, warnings: list<string>, files: list<array{path: string, bytes: int}>,
     *               manifest: ?BundleManifest, bytes: int, tier: string, channel: string,
     *               rollout: int, status: string, min_host_version: ?string, release: ?MiniAppRelease}
     */
    public function check(string $slug, string $directory, array $options = []): array
    {
        $result = (new BundleValidator)->validate($directory);
        $manifest = $result['manifest'];
        $problems = $result['problems'];

        $declared = $this->manifests->find($slug);

        if ($declared === null) {
            $problems[] = "Mini app [{$slug}] has no manifest, so nothing can vouch for its bundle.";
        }

        if ($manifest !== null && $manifest->slug !== $slug) {
            $problems[] = "Bundle declares slug [{$manifest->slug}] but is being published as [{$slug}].";
        }

        if ($manifest !== null && $declared !== null) {
            $problems = array_merge(
                $problems,
                BundleValidator::capabilityProblems($manifest, $declared->consumes()),
            );

            $declaredTier = BundleTier::normalize($declared->delivery());
            $override = $options['tier'] ?? null;

            if ($override !== null && BundleTier::normalize($override) !== $manifest->tier) {
                $problems[] = 'The --tier given ('.$override.') disagrees with the bundle ('.$manifest->tier.').';
            } elseif ($declaredTier !== BundleTier::NATIVE && $declaredTier !== $manifest->tier) {
                $problems[] = "Mini app [{$slug}] declares delivery [{$declaredTier}] but the bundle is [{$manifest->tier}].";
            }
        }

        $version = $this->version((string) ($options['version'] ?? ($manifest?->version ?? '')));

        if ($version !== null && $manifest !== null && $version !== $manifest->version) {
            $problems[] = "Bundle is version {$manifest->version}; --version cannot rename it to {$version}.";
        }

        $channel = $this->channel($options['channel'] ?? null);
        $rollout = max(0, min(100, (int) ($options['rollout'] ?? 100)));
        $status = ($options['status'] ?? MiniAppRelease::STATUS_DRAFT) === MiniAppRelease::STATUS_PUBLISHED
            ? MiniAppRelease::STATUS_PUBLISHED
            : MiniAppRelease::STATUS_DRAFT;

        if ($status === MiniAppRelease::STATUS_PUBLISHED && $manifest !== null) {
            $existing = MiniAppRelease::query()
                ->where('slug', $slug)
                ->where('channel', $channel)
                ->where('id', '!=', $this->existingId($slug, $version, $channel))
                ->published()
                ->get();

            foreach ($existing as $older) {
                if (BundleVersion::atLeast($manifest->version, (string) $older->version)) {
                    continue;
                }

                $problems[] = "Release {$older->version} is newer than {$manifest->version}; publishing this would roll members backwards.";
            }
        }

        return [
            'problems' => array_values(array_unique($problems)),
            'warnings' => $result['warnings'],
            'files' => $result['files'],
            'manifest' => $manifest,
            'bytes' => $result['bytes'],
            'tier' => $manifest?->tier ?? BundleTier::WEB,
            'channel' => $channel,
            'rollout' => $rollout,
            'status' => $status,
            'min_host_version' => $manifest?->minHostVersion,
            'release' => null,
        ];
    }

    /**
     * Prove the stored bytes still match the row: a CDN that silently truncated an
     * upload, or a disk that lost a file, is otherwise only found by a member whose
     * phone refuses to install.
     *
     * @return array{ok: bool, problems: list<string>}
     */
    public function audit(MiniAppRelease $release): array
    {
        $problems = [];

        if ($release->artifact_path === null || ! $this->store->exists($release->artifact_path)) {
            return ['ok' => false, 'problems' => ['The artifact is missing from storage.']];
        }

        $bytes = $this->store->read($release->artifact_path);

        if (hash('sha256', $bytes) !== $release->sha256) {
            $problems[] = 'The stored bytes no longer match the recorded sha256.';
        }

        if (strlen($bytes) !== (int) $release->artifact_bytes) {
            $problems[] = sprintf('Stored %d bytes but the release records %d.', strlen($bytes), (int) $release->artifact_bytes);
        }

        if (! $this->signer->verify($bytes, $release->signature, $release->signing_key_id)) {
            $problems[] = 'The signature no longer opens with a trusted key.';
        }

        return ['ok' => $problems === [], 'problems' => $problems];
    }

    /**
     * @return array{signature: string|null, key_id: string|null}
     */
    private function sign(string $relative, array $options): array
    {
        if ($this->signer->canSign()) {
            return $this->signer->sign($this->store->read($relative));
        }

        if (empty($options['allow_unsigned']) && ! (bool) config('atutu.platform.allow_unsigned_bundles', false)) {
            throw new \RuntimeException('Refusing to publish an unsigned bundle. Pass --allow-signed only in development.');
        }

        return ['signature' => null, 'key_id' => null];
    }

    private function version(string $version): ?string
    {
        $value = trim($version);

        return $value === '' ? null : $value;
    }

    private function channel(mixed $channel): string
    {
        $value = strtolower(trim((string) $channel));

        return in_array($value, MiniAppRelease::CHANNELS, true) ? $value : MiniAppRelease::CHANNEL_STABLE;
    }

    private function existingId(string $slug, ?string $version, string $channel): ?int
    {
        if ($version === null) {
            return null;
        }

        $id = DB::table('mini_app_releases')
            ->where(['slug' => $slug, 'version' => $version, 'channel' => $channel])
            ->value('id');

        return $id === null ? null : (int) $id;
    }

    /**
     * The member whose device is being served, used only to keep an admin inside a
     * partial rollout so they can always see what they are about to ship.
     */
    public static function isStaff(?User $user): bool
    {
        return $user !== null && method_exists($user, 'isAdmin') && (bool) $user->isAdmin();
    }
}
