<?php

namespace App\Modules\Live\Console\Commands;

use App\Modules\Live\Services\FixtureImporter;
use Illuminate\Console\Command;

/**
 * Pull the fixture list in.
 *
 * Run by hand when a partner sends a new card, and by the scheduler so a night is on
 * the hub before anybody remembers to ask. `--dry-run` exists because the honest first
 * question about an unfamiliar feed is what it would do, not what it did.
 */
class ImportLiveFixtures extends Command
{
    protected $signature = 'live:import-fixtures
        {--source= : file or url, overriding atutu.live_hub.import.source}
        {--path= : Fixture file, relative to the app root, when the source is file}
        {--url= : Feed address, which must be https and on an allowed host, when the source is url}
        {--limit=0 : Rows to read from the top of the feed}
        {--dry-run : Report what would change and write nothing}';

    protected $description = 'Import live sports fixtures from the configured feed into the hub';

    public function handle(FixtureImporter $importer): int
    {
        try {
            $report = $importer->import(
                (bool) $this->option('dry-run'),
                (int) $this->option('limit'),
                $this->option('source') ?: null,
                $this->option('path') ?: $this->option('url') ?: null,
            );
        } catch (\Throwable $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        }

        $verb = $this->option('dry-run') ? 'would have' : 'imported';

        $this->info("Read {$report['read']} fixture(s) from {$report['source']}.");
        $this->line(sprintf(
            '%s %d new, %d changed, %d left alone.',
            $verb,
            $report['created'],
            $report['updated'],
            $report['skipped'],
        ));

        foreach ($report['notes'] as $note) {
            $this->line('  <fg=yellow>·</> '.$note);
        }

        return self::SUCCESS;
    }
}
