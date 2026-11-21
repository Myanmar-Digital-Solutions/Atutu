<?php

namespace App\Modules\Accounting\Console\Commands;

use App\Modules\Accounting\Services\MoneyBridge;
use App\Modules\Suite\Models\SuiteWorkspace;
use Illuminate\Console\Command;

class SyncBooksWithWallet extends Command
{
    protected $signature = 'books:sync {--workspace= : Only this workspace} {--limit=500 : Wallet rows per workspace}';

    protected $description = 'Mirror Atutu wallet movements into every workspace that runs Books';

    public function handle(MoneyBridge $bridge): int
    {
        $only = $this->option('workspace');
        $limit = max(1, (int) $this->option('limit'));

        $workspaces = SuiteWorkspace::query()
            ->active()
            ->when($only, fn ($query) => $query->whereKey((int) $only))
            ->orderBy('id')
            ->get();

        if ($workspaces->isEmpty()) {
            $this->info('No active workspaces to sync.');

            return self::SUCCESS;
        }

        $posted = 0;

        foreach ($workspaces as $workspace) {
            $result = $bridge->sync($workspace, $limit);
            $posted += $result['posted'];

            $this->line(sprintf(
                '%s: %d booked, %d skipped, through wallet tx %d',
                $workspace->name,
                $result['posted'],
                $result['skipped'],
                $result['through'],
            ));
        }

        $this->info('Books caught up with the wallet: '.$posted.' postings.');

        return self::SUCCESS;
    }
}
