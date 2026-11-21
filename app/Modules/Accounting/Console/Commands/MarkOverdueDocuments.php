<?php

namespace App\Modules\Accounting\Console\Commands;

use App\Modules\Accounting\Services\DocumentService;
use App\Modules\Suite\Models\SuiteWorkspace;
use Illuminate\Console\Command;

class MarkOverdueDocuments extends Command
{
    protected $signature = 'books:mark-overdue {--workspace= : Only this workspace}';

    protected $description = 'Relabel the invoices and bills in Books whose due date has passed';

    public function handle(DocumentService $documents): int
    {
        $only = $this->option('workspace');

        $workspaces = SuiteWorkspace::query()
            ->active()
            ->when($only, fn ($query) => $query->whereKey((int) $only))
            ->orderBy('id')
            ->get();

        $marked = 0;

        foreach ($workspaces as $workspace) {
            $marked += $documents->markOverdue($workspace);
        }

        $this->info($marked.' documents marked overdue.');

        return self::SUCCESS;
    }
}
