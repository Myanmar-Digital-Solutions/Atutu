<?php

namespace App\Modules\MiniApps\Console\Commands;

use App\Modules\MiniApps\Models\MiniAppRelease;
use App\Modules\MiniApps\Support\Bundle\BundleValidator;
use App\Modules\MiniApps\Support\Bundle\ReleasePublisher;
use Illuminate\Console\Command;

/**
 * Publishes a mini app bundle from a folder of files.
 *
 * This is the only door a downloadable screen comes through, and it is deliberately a
 * developer command rather than an admin form: a bundle is code, and code that reaches a
 * phone without being validated, hashed and signed in the same step is code nobody can
 * later account for.
 */
class BuildMiniAppRelease extends Command
{
    protected $signature = 'mini-app:release
        {slug : The mini app this bundle belongs to, as its manifest declares it}
        {bundle : Folder holding atutu.json and the bundle files}
        {--channel=stable : stable, beta or internal}
        {--rollout=100 : Percentage of members offered this release}
        {--notes= : What changed, shown to whoever is debugging an install}
        {--publish : Offer it to members as soon as it is packed}
        {--dry-run : Validate and report the size without storing anything}
        {--allow-unsigned : Skip signing, for a local build with no key configured}';

    protected $description = 'Validate, pack and sign a mini app bundle into a release';

    public function handle(ReleasePublisher $publisher): int
    {
        $slug = (string) $this->argument('slug');
        $bundle = (string) $this->argument('bundle');

        $result = $publisher->fromDirectory($slug, $bundle, [
            'channel' => (string) $this->option('channel'),
            'rollout' => (int) $this->option('rollout'),
            'notes' => $this->option('notes') ?: null,
            'status' => $this->option('publish') ? MiniAppRelease::STATUS_PUBLISHED : MiniAppRelease::STATUS_DRAFT,
            'allow_unsigned' => (bool) $this->option('allow-unsigned'),
            'dry_run' => (bool) $this->option('dry-run'),
        ]);

        foreach ($result['warnings'] as $warning) {
            $this->warn($warning);
        }

        if ($result['problems'] !== []) {
            foreach ($result['problems'] as $problem) {
                $this->error($problem);
            }

            $this->line('The bundle was not published.');

            return self::FAILURE;
        }

        if ($this->option('dry-run')) {
            $this->info(sprintf(
                '%s %s (%s) is valid: %d files, %s unpacked.',
                $slug,
                $result['manifest']->version,
                $result['tier'],
                count($result['files']),
                BundleValidator::human($result['bytes']),
            ));

            return self::SUCCESS;
        }

        /** @var MiniAppRelease $release */
        $release = $result['release'];

        $this->info(sprintf(
            'Stored %s %s on the %s channel: %d files, %s packed, sha256 %s.',
            $slug,
            $release->version,
            $release->channel,
            $result['files'],
            BundleValidator::human($result['bytes']),
            (string) $release->sha256,
        ));

        $this->line($release->signature === null
            ? '<fg=yellow>Unsigned.</> Members on a verifying build will refuse it.'
            : "Signed with key {$release->signing_key_id}.");

        $this->line(match ($release->status) {
            MiniAppRelease::STATUS_PUBLISHED => "Published to {$release->rollout_percent}% of members.",
            default => 'Held as a draft. Run `php artisan mini-app:releases '.$slug.' '.$release->version.' --publish` to ship it.',
        });

        return self::SUCCESS;
    }
}
