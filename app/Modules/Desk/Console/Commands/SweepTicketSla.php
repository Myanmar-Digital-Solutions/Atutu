<?php

namespace App\Modules\Desk\Console\Commands;

use App\Modules\Desk\Services\SlaService;
use App\Modules\Suite\Models\SuiteWorkspace;
use Illuminate\Console\Command;

/**
 * A deadline nobody measures is a decoration. This pass walks the live tickets of
 * every workspace, settles the promises whose hour has gone, and hands the broken
 * ones to whoever the policy named — so the dashboard reports what is true rather
 * than what was true when somebody last opened the ticket.
 */
class SweepTicketSla extends Command
{
    protected $signature = 'desk:sla-sweep {--workspace= : Only this workspace}';

    protected $description = 'Measure the desk against the service-level promises it wrote';

    public function handle(SlaService $sla): int
    {
        $only = $this->option('workspace');

        $checked = 0;
        $breached = 0;

        SuiteWorkspace::query()
            ->active()
            ->when($only, fn ($query) => $query->whereKey((int) $only))
            ->orderBy('id')
            ->each(function (SuiteWorkspace $workspace) use ($sla, &$checked, &$breached): void {
                $result = $sla->sweep($workspace);
                $checked += $result['checked'];
                $breached += $result['breached'];
            });

        $this->info($checked.' tickets measured, '.$breached.' promises found broken.');

        return self::SUCCESS;
    }
}
