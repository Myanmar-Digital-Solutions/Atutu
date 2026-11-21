<?php

namespace App\Modules\Wallet\Console\Commands;

use App\Modules\Wallet\Services\LedgerPeriodService;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * Closes a ledger period by snapshotting its trial balance. Defaults to the
 * previous calendar month. Fails (non-zero exit) when credits and debits do not
 * net to zero, so an unbalanced period can never be marked closed.
 */
class CloseLedgerPeriod extends Command
{
    protected $signature = 'ledger:close
        {--from= : Period start (Y-m-d), inclusive}
        {--to= : Period end (Y-m-d), inclusive}
        {--label= : Human label for the period}
        {--json : Print the result as JSON}';

    protected $description = 'Close a ledger period and assert its trial balance nets to zero';

    public function handle(LedgerPeriodService $periods): int
    {
        $from = $this->option('from')
            ? now()->parse((string) $this->option('from'))->startOfDay()
            : now()->subMonthNoOverflow()->startOfMonth();

        $to = $this->option('to')
            ? now()->parse((string) $this->option('to'))->endOfDay()
            : now()->subMonthNoOverflow()->endOfMonth();

        $label = (string) ($this->option('label') ?: $from->format('Y-m').' close');

        try {
            $period = $periods->close($from, $to, $label);
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        if ($this->option('json')) {
            $this->line((string) json_encode([
                'ok' => $period->isClosed(),
                'label' => $period->label,
                'starts_at' => $period->starts_at->toIso8601String(),
                'ends_at' => $period->ends_at->toIso8601String(),
                'status' => $period->status,
                'total_credits' => $period->total_credits,
                'total_debits' => $period->total_debits,
                'trial_balance' => $period->trial_balance,
                'entry_count' => $period->entry_count,
                'wallet_count' => $period->wallet_count,
            ], JSON_PRETTY_PRINT));

            return $period->isClosed() ? self::SUCCESS : self::FAILURE;
        }

        $this->table(['Metric', 'Value'], [
            ['Period', $period->label],
            ['Range', $period->starts_at->format('Y-m-d').' → '.$period->ends_at->format('Y-m-d')],
            ['Credits', number_format($period->total_credits)],
            ['Debits', number_format($period->total_debits)],
            ['Trial balance', number_format($period->trial_balance)],
            ['Entries', number_format($period->entry_count)],
            ['Wallets', number_format($period->wallet_count)],
            ['Status', $period->status],
        ]);

        if ($period->isClosed()) {
            $this->info('Period closed: trial balance nets to zero.');

            return self::SUCCESS;
        }

        $this->error('Period not closed: trial balance is '.number_format($period->trial_balance).'.');

        return self::FAILURE;
    }
}
