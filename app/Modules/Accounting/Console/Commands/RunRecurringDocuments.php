<?php

namespace App\Modules\Accounting\Console\Commands;

use App\Modules\Accounting\Services\RecurringService;
use Illuminate\Console\Command;

class RunRecurringDocuments extends Command
{
    protected $signature = 'books:run-recurring
        {--workspace= : Only this workspace}
        {--on= : Bill as at this date instead of today}
        {--limit=200 : Most rules to run in one pass}
        {--dry-run : Report what is due without writing anything}';

    protected $description = 'Copy every due recurring invoice or bill into a new document';

    public function handle(RecurringService $recurring): int
    {
        $asAt = $this->option('on') ? now()->parse((string) $this->option('on')) : now();

        if ($this->option('dry-run')) {
            $due = $recurring->scheduleDue($asAt, $this->option('workspace') ? (int) $this->option('workspace') : null);

            foreach ($due as $row) {
                $this->line($row['workspace'].' · '.$row['rule'].' · was due '.$row['next_run_on'].' · '.$row['template']);
            }

            $this->info(count($due).' recurring rules are due.');

            return self::SUCCESS;
        }

        $result = $recurring->runDue(
            $asAt,
            $this->option('workspace') ? (int) $this->option('workspace') : null,
            (int) $this->option('limit'),
        );

        $this->info(sprintf(
            'Checked %d rules: %d issued, %d drafted, %d failed.',
            $result['scanned'],
            $result['billed'],
            $result['drafts'],
            count($result['failed']),
        ));

        foreach ($result['failed'] as $failure) {
            $this->warn('rule '.$failure['rule'].': '.$failure['reason']);
        }

        return $result['failed'] === [] ? self::SUCCESS : self::FAILURE;
    }
}
