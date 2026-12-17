<?php

declare(strict_types=1);

namespace App\Modules\Harvest\Console\Commands;

use App\Modules\Harvest\Models\HarvestSource;
use App\Modules\Harvest\Services\HarvestRunner;
use App\Modules\Harvest\Support\HarvestRun;
use App\Modules\Harvest\Support\HarvestTargets;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

/*
 * The scheduler's entry point, and the operator's.
 *
 * `harvest:run --due` is what the cron calls; `harvest:run ybs-routes` is what a
 * person calls when they have just edited a source and want to see whether it
 * works. `--dry-run` answers the second question without spending the first
 * answer: it fetches and normalizes and reports, but queues nothing, so a feed
 * being tried out does not fill the review queue with proposals nobody asked for.
 */
class RunHarvest extends Command
{
    protected $signature = 'harvest:run
        {source? : The source slug to read; omit with --due to run every source that is time to.}
        {--due : Run every enabled source whose schedule is up.}
        {--dry-run : Fetch and report, but queue nothing.}
        {--target= : Only run sources for this target (businesses, bus_routes, events, dictionary, market_prices, live, shorts).}
        {--max= : Rows to read per source, overriding the source setting.}';

    protected $description = 'Read the configured internet sources into the content approval queue';

    public function handle(HarvestRunner $runner): int
    {
        if (! (bool) config('harvest.harvesting_enabled', true)) {
            $this->components->warn('Harvesting is switched off (ATUTU_HARVEST_RUN).');

            return self::SUCCESS;
        }

        $target = $this->option('target');
        $slug = $this->argument('source');

        if ($target !== null && ! HarvestTargets::isEnabled((string) $target)) {
            $this->components->error('The target ['.$target.'] is unknown or switched off.');

            return self::FAILURE;
        }

        $sources = $this->sources($slug === null ? null : (string) $slug, (string) ($target ?? ''));

        if ($sources->isEmpty()) {
            $this->components->info($this->option('due') ? 'Nothing is due yet.' : 'No sources matched.');

            return self::SUCCESS;
        }

        $max = $this->option('max');

        $this->components->info('Reading '.$sources->count().' source'.($sources->count() === 1 ? '' : 's')
            .($this->option('dry-run') ? ' (dry run)' : '').'.');

        $failures = 0;

        foreach ($sources as $source) {
            if (is_numeric($max)) {
                $source->max_items = max(1, (int) $max);
            }

            $run = $runner->run($source, (bool) $this->option('dry-run'));

            $this->line($this->render($run));

            if (! $run->succeeded()) {
                $failures++;
            }
        }

        return $failures === 0 ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @return Collection<int, HarvestSource>
     */
    private function sources(?string $slug, string $target): Collection
    {
        $query = HarvestSource::query()
            ->when($slug !== null, fn ($query) => $query->where('slug', $slug))
            ->when($target !== '', fn ($query) => $query->where('target', $target))
            ->orderBy('target')
            ->orderBy('name');

        if ($slug !== null) {
            return $query->get();
        }

        // Without --due this is the manual "run it now" path, so every enabled
        // source runs; the schedule only decides what the cron gets.
        if (! $this->option('due')) {
            return $query->enabled()->get();
        }

        return $query->enabled()->get()
            ->filter(static fn (HarvestSource $source): bool => $source->isDue())
            ->values();
    }

    private function render(HarvestRun $run): string
    {
        $tone = match ($run->status) {
            HarvestSource::RUN_OK => 'info',
            HarvestSource::RUN_PARTIAL => 'warn',
            default => 'error',
        };

        return '<'.$tone.'>'.$run->describe().'</'.$tone.'>';
    }
}
