<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\InteractsWithAdminPanel;
use App\Modules\MiniApps\Contracts\MiniAppModule;
use App\Modules\MiniApps\Models\MiniAppInstall;
use App\Modules\MiniApps\Models\MiniAppRelease;
use App\Modules\MiniApps\Support\Bundle\BundleSigner;
use App\Modules\MiniApps\Support\Bundle\BundleStore;
use App\Modules\MiniApps\Support\Bundle\BundleTier;
use App\Modules\MiniApps\Support\Bundle\ReleaseCatalog;
use App\Modules\MiniApps\Support\Bundle\ReleasePublisher;
use App\Modules\MiniApps\Support\Manifest\ManifestRegistry;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * The release desk: the shelf a phone actually reaches.
 *
 * Shipping a bundle is the one mini-app action whose failure is invisible from this side.
 * The row looks correct while every device that downloads it refuses the bytes, because
 * the Flutter kernel checks the signature against a key compiled into the binary and will
 * not say why out loud. So the desk reports the fields the kernel reads — sha256,
 * signature, key id, entry, capabilities — plus the four gates a release has to clear to
 * be offered at all: a manifest still registered, a tier that carries an artifact, bytes
 * that still match their hash, and a signing key the app trusts.
 *
 * The levers are the ones `php artisan mini-app:release` already sets: status, rollout
 * percentage, channel. Nothing here edits a bundle, and that is deliberate — the
 * signature covers the bytes, so a fix is always a new release rather than a save.
 */
class AdminMiniAppReleaseController extends Controller
{
    use InteractsWithAdminPanel;

    /**
     * What the app reports as its build when no telemetry exists yet, matching
     * `AppConfig.hostVersion` in the Flutter client.
     */
    private const FALLBACK_HOST_VERSION = '1.0.0';

    public function releases(Request $request, ManifestRegistry $manifests, BundleStore $store, BundleSigner $signer, ReleaseCatalog $catalog): View
    {
        $this->authorizeAdmin($request);

        $search = trim((string) $request->query('q'));
        $slug = trim((string) $request->query('slug'));
        $state = (string) $request->query('state', 'all');
        $channel = $this->audience($request->query('channel'));
        $host = $this->hostVersion($request, $channel);

        $releases = MiniAppRelease::query()
            ->when($slug !== '', fn (Builder $query) => $query->where('slug', $slug))
            ->when(in_array($state, ['draft', 'published', 'retired'], true), fn (Builder $query) => $query->where('status', $state))
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $query) use ($search): void {
                    $query->where('slug', 'like', "%{$search}%")
                        ->orWhere('version', 'like', "%{$search}%")
                        ->orWhere('notes', 'like', "%{$search}%");
                });
            })
            ->orderBy('slug')
            ->orderByDesc('id')
            ->limit(400)
            ->get();

        // One pass for the whole desk: the counts are telemetry, and a table that
        // queried per row would be slower than the release it describes.
        $installs = MiniAppInstall::query()
            ->selectRaw('slug, version, count(*) as members')
            ->selectRaw(sprintf(
                "sum(case when status = '%s' then 1 else 0 end) as failures",
                MiniAppInstall::STATUS_FAILED,
            ))
            ->groupBy('slug', 'version')
            ->get()
            ->keyBy(fn (MiniAppInstall $row): string => $row->slug.'|'.$row->version);

        $trusted = $signer->trustedKeyIds();

        // Which release this operator's own app would be offered, per slug. Staff sit
        // inside every rollout, so the answer is the live gate rather than a guess.
        $offered = [];
        $viewer = $request->user();

        if ($viewer !== null) {
            foreach ($releases->pluck('slug')->unique() as $candidate) {
                $offered[$candidate] = $catalog->latest($viewer, (string) $candidate, $host, $channel)?->id;
            }
        }

        $rows = $releases->map(function (MiniAppRelease $release) use ($store, $manifests, $installs, $trusted, $offered): array {
            $counts = $installs[$release->slug.'|'.$release->version] ?? null;
            $remote = BundleTier::isRemote($release->tier);

            return [
                'release' => $release,
                'remote' => $remote,
                'artifact' => $remote && $release->artifact_path !== null && $store->exists((string) $release->artifact_path),
                'pinned' => $release->signing_key_id !== null && in_array($release->signing_key_id, $trusted, true),
                'registered' => $manifests->has((string) $release->slug),
                'offered' => ($offered[$release->slug] ?? null) === $release->id,
                'members' => (int) ($counts->members ?? 0),
                'failures' => (int) ($counts->failures ?? 0),
                'entry' => $release->manifest['entry'] ?? null,
                'links' => count((array) ($release->manifest['links'] ?? [])),
            ];
        });

        $shipped = MiniAppRelease::query()->pluck('slug')->unique();

        // The slug filter offers every app that ever shipped rather than the ones that
        // survived the other filters, or a narrow result would strand the operator there.
        $slugs = MiniAppRelease::query()->distinct()->orderBy('slug')->pluck('slug');

        $awaiting = collect($manifests->all())
            ->filter(fn (MiniAppModule $manifest): bool => $manifest->isDownloadable() && ! $shipped->contains($manifest->slug()))
            ->map(fn (MiniAppModule $manifest): array => [
                'slug' => $manifest->slug(),
                'name' => $manifest->name(),
                'tier' => $manifest->delivery(),
            ])
            ->values();

        $stats = [
            'releases' => MiniAppRelease::query()->count(),
            'published' => MiniAppRelease::query()->published()->count(),
            'drafts' => MiniAppRelease::query()->where('status', MiniAppRelease::STATUS_DRAFT)->count(),
            'slugs' => MiniAppRelease::query()->distinct()->count('slug'),
            'members' => MiniAppInstall::query()->count(),
            'failures' => MiniAppInstall::query()->where('status', MiniAppInstall::STATUS_FAILED)->count(),
        ];

        return view('admin.miniapps.releases', compact(
            'rows',
            'stats',
            'awaiting',
            'slugs',
            'search',
            'slug',
            'state',
            'channel',
            'host',
            'trusted',
            'signer',
        ));
    }

    /**
     * Start shipping this version.
     *
     * Gated on the artifact audit rather than on a checkbox, because the only releases
     * worth offering are the ones a phone can verify: `audit()` re-reads the bytes,
     * re-hashes them and opens the signature with the trusted keys.
     */
    public function publish(Request $request, MiniAppRelease $release, ReleasePublisher $publisher, AuditLogger $audit): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $checked = $publisher->audit($release);

        if (! $checked['ok']) {
            return back()->withErrors(['release' => 'Refusing to ship '.$release->slug.' '.$release->version.': '.implode(' ', $checked['problems'])]);
        }

        $release->forceFill([
            'status' => MiniAppRelease::STATUS_PUBLISHED,
            'published_at' => $release->published_at ?? now(),
            'published_by' => $request->user()?->id,
        ])->save();

        $audit->log('admin.mini_app_release_published', $request->user(), $release, [
            'slug' => $release->slug,
            'version' => $release->version,
            'channel' => $release->channel,
            'rollout' => $release->rollout_percent,
        ]);

        return redirect()
            ->route('admin.miniapps.releases', ['slug' => $release->slug])
            ->with('status', $release->slug.' '.$release->version.' is live on '.$release->channel.' at '.$release->rollout_percent.'%.');
    }

    /**
     * Stop offering a version without stranding anyone.
     *
     * A phone that already installed the bundle keeps it and simply stops being offered
     * the file, so pulling a rollout is safe in a way that deleting an artifact is not.
     */
    public function retire(Request $request, MiniAppRelease $release, AuditLogger $audit): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $release->forceFill(['status' => MiniAppRelease::STATUS_RETIRED])->save();

        $audit->log('admin.mini_app_release_retired', $request->user(), $release, [
            'slug' => $release->slug,
            'version' => $release->version,
            'channel' => $release->channel,
        ]);

        return redirect()
            ->route('admin.miniapps.releases', ['slug' => $release->slug])
            ->with('status', $release->slug.' '.$release->version.' is no longer offered. Installed phones keep it.');
    }

    public function rollout(Request $request, MiniAppRelease $release, AuditLogger $audit): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'percent' => ['required', 'integer', 'between:0,100'],
        ]);

        $percent = (int) $validated['percent'];

        $release->forceFill(['rollout_percent' => $percent])->save();

        $audit->log('admin.mini_app_release_rollout', $request->user(), $release, [
            'slug' => $release->slug,
            'version' => $release->version,
            'percent' => $percent,
        ]);

        return back()->with('status', $release->slug.' '.$release->version.' now staged to '.$percent.'% of members.');
    }

    /**
     * Move a release between audiences.
     *
     * The artifact keeps the folder it was packed into and the download link is signed
     * from the stored path, so a release that changes channel stays reachable — only who
     * is offered it moves.
     */
    public function channel(Request $request, MiniAppRelease $release, AuditLogger $audit): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'channel' => ['required', Rule::in(MiniAppRelease::CHANNELS)],
        ]);

        $channel = $this->audience($validated['channel']);
        $previous = $release->channel;

        $release->forceFill(['channel' => $channel])->save();

        $audit->log('admin.mini_app_release_channel', $request->user(), $release, [
            'slug' => $release->slug,
            'version' => $release->version,
            'from' => $previous,
            'to' => $channel,
        ]);

        return back()->with('status', $release->slug.' '.$release->version.' moved from '.$previous.' to '.$channel.'.');
    }

    /**
     * Re-read the bytes from disk and report what a phone would find.
     */
    public function verify(Request $request, MiniAppRelease $release, ReleasePublisher $publisher, AuditLogger $audit): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $checked = $publisher->audit($release);

        $audit->log('admin.mini_app_release_audited', $request->user(), $release, [
            'slug' => $release->slug,
            'version' => $release->version,
            'ok' => $checked['ok'],
        ]);

        if (! $checked['ok']) {
            return back()->withErrors(['release' => $release->slug.' '.$release->version.': '.implode(' ', $checked['problems'])]);
        }

        return back()->with('status', $release->slug.' '.$release->version.' verified: the bytes, the hash and the signature all still match.');
    }

    /**
     * The channel the desk previews against. A member sees only `stable`, so defaulting
     * anywhere else would show an operator a shelf their members are not on.
     */
    private function audience(mixed $channel): string
    {
        $value = strtolower(trim((string) $channel));

        return in_array($value, MiniAppRelease::CHANNELS, true) ? $value : MiniAppRelease::CHANNEL_STABLE;
    }

    /**
     * The host build assumed for the "currently offered" column.
     *
     * A release with a host floor is withheld from an older app, so answering that gate
     * needs the version the phones actually report. The newest install row is the
     * closest thing to that which exists server-side; `?host=` overrides it.
     */
    private function hostVersion(Request $request, string $channel): string
    {
        $explicit = trim((string) $request->query('host'));

        if ($explicit !== '') {
            return $explicit;
        }

        $reported = MiniAppInstall::query()
            ->where('channel', $channel)
            ->whereNotNull('host_version')
            ->where('host_version', '!=', '')
            ->latest('id')
            ->value('host_version');

        return $reported === null ? self::FALLBACK_HOST_VERSION : (string) $reported;
    }
}
