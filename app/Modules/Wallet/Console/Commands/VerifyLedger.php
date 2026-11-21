<?php

namespace App\Modules\Wallet\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Asserts the double-entry invariants that make the wallet ledger auditable:
 * wallets net to zero, no transaction sits outside an entry group, and every
 * entry group posts the same total on both sides.
 */
class VerifyLedger extends Command
{
    protected $signature = 'ledger:verify {--json : Print the result as JSON}';

    protected $description = 'Verify wallet ledger double-entry invariants';

    public function handle(): int
    {
        $walletSum = (int) DB::table('wallets')->sum('balance');
        $ungrouped = (int) DB::table('wallet_transactions')->whereNull('entry_group')->count();

        $imbalancedGroups = DB::table('wallet_transactions')
            ->selectRaw('entry_group')
            ->selectRaw("SUM(CASE WHEN type = 'credit' THEN amount ELSE 0 END) as credits")
            ->selectRaw("SUM(CASE WHEN type = 'debit' THEN amount ELSE 0 END) as debits")
            ->whereNotNull('entry_group')
            ->groupBy('entry_group')
            ->havingRaw('credits <> debits')
            ->count();

        $checks = [
            'wallet_balance_sum' => $walletSum,
            'ungrouped_transactions' => $ungrouped,
            'imbalanced_entry_groups' => $imbalancedGroups,
        ];

        $ok = $walletSum === 0 && $ungrouped === 0 && $imbalancedGroups === 0;

        if ($this->option('json')) {
            $this->line((string) json_encode(['ok' => $ok] + $checks, JSON_PRETTY_PRINT));
        } elseif ($ok) {
            $this->info('Ledger invariants hold: wallets net to zero, every leg is grouped and balanced.');
        } else {
            $this->error('Ledger invariant failure: '.json_encode($checks));
        }

        return $ok ? self::SUCCESS : self::FAILURE;
    }
}
