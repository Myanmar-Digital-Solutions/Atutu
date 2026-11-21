<?php

namespace App\Modules\Wallet\Console\Commands;

use App\Modules\Wallet\Models\LedgerReconciliation;
use App\Modules\Wallet\Services\ReconciliationService;
use App\Modules\Wallet\Support\Money;
use Illuminate\Console\Command;

/**
 * Snapshots provider-reported top-up settlements against the wallet ledger and
 * surfaces any variance. Fails (non-zero exit) when a provider does not match,
 * so it can gate a deploy or a scheduled finance check.
 */
class ReconcileLedger extends Command
{
    protected $signature = 'ledger:reconcile
        {--provider= : Reconcile only this payment gateway}
        {--json : Print the result as JSON}';

    protected $description = 'Reconcile provider settlements against the wallet ledger';

    public function handle(ReconciliationService $reconciliation): int
    {
        $rows = $reconciliation->reconcile($this->option('provider'));

        $ok = $rows->every(fn (LedgerReconciliation $row) => $row->isMatched());

        if ($this->option('json')) {
            $this->line((string) json_encode([
                'ok' => $ok,
                'providers' => $rows->map(fn (LedgerReconciliation $row) => [
                    'provider' => $row->provider,
                    'currency' => $row->currency,
                    'provider_amount' => $row->provider_amount,
                    'ledger_amount' => $row->ledger_amount,
                    'variance' => $row->variance,
                    'status' => $row->status,
                    'payment_count' => $row->payment_count,
                ])->all(),
            ], JSON_PRETTY_PRINT));

            return $ok ? self::SUCCESS : self::FAILURE;
        }

        if ($rows->isEmpty()) {
            $this->info('No payments to reconcile.');

            return self::SUCCESS;
        }

        $this->table(
            ['Provider', 'Reported', 'Ledger', 'Variance', 'Payments', 'Status'],
            $rows->map(fn (LedgerReconciliation $row) => [
                $row->provider,
                Money::format($row->provider_amount, $row->currency),
                Money::format($row->ledger_amount, $row->currency),
                number_format($row->variance),
                number_format($row->payment_count),
                $row->status,
            ])->all(),
        );

        if ($ok) {
            $this->info('All providers reconcile to the ledger.');
        } else {
            $this->error('Reconciliation variance detected. Inspect ledger_reconciliations.');
        }

        return $ok ? self::SUCCESS : self::FAILURE;
    }
}
