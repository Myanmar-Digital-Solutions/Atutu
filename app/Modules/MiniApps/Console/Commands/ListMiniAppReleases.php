<?php

namespace App\Modules\MiniApps\Console\Commands;

use App\Modules\MiniApps\Models\MiniAppInstall;
use App\Modules\MiniApps\Models\MiniAppRelease;
use App\Modules\MiniApps\Support\Bundle\BundleValidator;
use App\Modules\MiniApps\Support\Bundle\ReleasePublisher;
use Illuminate\Console\Command;

/**
 * Reads and moves the release shelf.
 *
 * A rollout that cannot be pulled is a rollout that cannot be tried, so the same command
 * that shows what is live is the one that retires it. `--audit` exists because a release row
 * and the bytes it points at can drift apart on their own — a restored disk, a truncated
 * upload, a key rotation nobody recorded — and the failure only surfaces on a member's phone.
 */
class ListMiniAppReleases extends Command
{
    protected $signature = 'mini-app:releases
        {slug? : Limit the report to one mini app}
        {version? : Which release to change}
        {--channel=stable : Channel the version belongs to}
        {--publish : Offer this release to members}
        {--retire : Stop offering this release}
        {--rollout= : Percentage of members to offer it to}
        {--audit : Re-check the stored bytes and the signature of every release}
        {--stats : Show install reports per release}
        {--json : Machine-readable output}';

    protected $description = 'List mini app releases and change which ones members are offered';

    public function handle(ReleasePublisher $publisher): int
    {
        // `version` is an argument, not an option: read through option() it never looks
        // absent, so every plain report call fell into the transition branch instead.
        if ((string) $this->argument('version') !== '') {
            return $this->transition($publisher);
        }

        return $this->report($publisher);
    }

    private function transition(ReleasePublisher $publisher): int
    {
        $release = MiniAppRelease::query()
            ->where('slug', (string) $this->argument('slug'))
            ->where('version', (string) $this->argument('version'))
            ->where('channel', (string) $this->option('channel'))
            ->first();

        if ($release === null) {
            $this->error('No such release. Run `php artisan mini-app:releases '.(string) $this->argument('slug').'` to see what exists.');

            return self::FAILURE;
        }

        $changes = [];

        if ($this->option('rollout') !== null) {
            $percent = max(0, min(100, (int) $this->option('rollout')));
            $release->rollout_percent = $percent;
            $changes[] = "rollout {$percent}%";
        }

        if ($this->option('publish')) {
            $release->status = MiniAppRelease::STATUS_PUBLISHED;
            $release->published_at ??= now();
            $changes[] = 'published';
        }

        if ($this->option('retire')) {
            $release->status = MiniAppRelease::STATUS_RETIRED;
            $changes[] = 'retired';
        }

        if ($changes === []) {
            $this->error('Nothing to change: pass --publish, --retire or --rollout.');

            return self::FAILURE;
        }

        $release->save();

        $this->info("Release {$release->slug} {$release->version} ({$release->channel}) is now {$release->status}: ".implode(', ', $changes).'.');

        return self::SUCCESS;
    }

    private function report(ReleasePublisher $publisher): int
    {
        $query = MiniAppRelease::query()
            ->when($this->argument('slug'), fn ($q) => $q->where('slug', (string) $this->argument('slug')))
            ->orderBy('slug')
            ->orderByDesc('id')
            ->get();

        if ($query->isEmpty()) {
            $this->warn('No mini app bundles have been published yet.');

            return self::SUCCESS;
        }

        $audits = $this->option('audit') ? $this->audits($publisher, $query) : [];
        $stats = $this->option('stats') ? $this->installs() : [];

        if ($this->option('json')) {
            $this->line((string) json_encode([
                'releases' => $query->map(fn (MiniAppRelease $release): array => $release->toClientArray() + [
                    'status' => $release->status,
                    'signed' => $release->signature !== null,
                    'notes' => $release->notes,
                    'audit' => $audits["{$release->slug}:{$release->version}:{$release->channel}"] ?? null,
                ])->all(),
                'stats' => $stats,
            ]));

            return self::SUCCESS;
        }

        $this->table(
            ['Slug', 'Version', 'Tier', 'Channel', 'Status', 'Size', 'Rollout', 'Signed', 'Audit'],
            $query->map(fn (MiniAppRelease $release): array => [
                $release->slug,
                $release->version,
                $release->tier,
                $release->channel,
                $release->status,
                BundleValidator::human((int) $release->artifact_bytes),
                $release->rollout_percent.'%',
                $release->signature === null ? 'no' : $release->signing_key_id,
                $audits["{$release->slug}:{$release->version}:{$release->channel}"] ?? '-',
            ])->all(),
        );

        if ($stats !== []) {
            $this->newLine();
            $this->table(['Slug', 'Version', 'OK', 'Failed', 'Removed'], $stats);
        }

        foreach ($audits as $key => $result) {
            if ($result === 'ok') {
                continue;
            }

            $this->error("{$key}: {$result}");
        }

        return collect($audits)->every(fn (string $value): bool => $value === 'ok') ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @param  list<MiniAppRelease>  $releases
     * @return array<string, string>
     */
    private function audits(ReleasePublisher $publisher, iterable $releases): array
    {
        $results = [];

        foreach ($releases as $release) {
            $audit = $publisher->audit($release);
            $results["{$release->slug}:{$release->version}:{$release->channel}"] = $audit['ok']
                ? 'ok'
                : implode(' ', $audit['problems']);
        }

        return $results;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function installs(): array
    {
        return MiniAppInstall::query()
            ->selectRaw('slug')
            ->selectRaw('version')
            ->selectRaw('sum(case when status in (?, ?) then 1 else 0 end) as healthy', [
                MiniAppInstall::STATUS_INSTALLED,
                MiniAppInstall::STATUS_UPDATED,
            ])
            ->selectRaw('sum(case when status = ? then 1 else 0 end) as failed', [MiniAppInstall::STATUS_FAILED])
            ->selectRaw('sum(case when status = ? then 1 else 0 end) as removed', [MiniAppInstall::STATUS_REMOVED])
            ->groupBy('slug', 'version')
            ->orderBy('slug')
            ->get()
            ->map(fn (MiniAppInstall $row): array => [
                $row->slug,
                (string) $row->version,
                (int) $row->healthy,
                (int) $row->failed,
                (int) $row->removed,
            ])
            ->all();
    }
}
