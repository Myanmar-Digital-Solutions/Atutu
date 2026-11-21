<?php

namespace App\Modules\Trade\Console\Commands;

use App\Modules\Trade\Models\TradeEscrowEntry;
use App\Modules\Trade\Models\TradeEscrowHold;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use Illuminate\Console\Command;

/**
 * Read-only integrity check for trade escrow: hold totals vs. ledger entries,
 * and the clearing system wallet balance vs. funds still held on open orders.
 */
class ReconcileTradeLedger extends Command
{
    protected $signature = 'trade:reconcile {--json : Output findings as JSON}';

    protected $description = 'Verify trade escrow holds, ledger entries and the trade clearing balance agree.';

    public function handle(WalletService $wallets): int
    {
        $findings = [];

        TradeEscrowHold::query()
            ->with('order:id,number,status')
            ->orderBy('id')
            ->chunkById(200, function ($holds) use (&$findings): void {
                foreach ($holds as $hold) {
                    $settled = (int) $hold->released_amount + (int) $hold->refunded_amount;

                    if ($settled > (int) $hold->amount) {
                        $findings[] = $this->finding($hold, 'settled_exceeds_hold', [
                            'amount' => (int) $hold->amount,
                            'settled' => $settled,
                        ]);
                    }

                    if (in_array($hold->status, [TradeEscrowHold::STATUS_RELEASED, TradeEscrowHold::STATUS_REFUNDED], true)
                        && $settled !== (int) $hold->amount) {
                        $findings[] = $this->finding($hold, 'closed_hold_not_settled', [
                            'amount' => (int) $hold->amount,
                            'settled' => $settled,
                        ]);
                    }

                    $entries = TradeEscrowEntry::query()
                        ->where('hold_id', $hold->id)
                        ->selectRaw('type, SUM(amount) as total')
                        ->groupBy('type')
                        ->pluck('total', 'type');

                    $funded = (int) ($entries[TradeEscrowEntry::TYPE_FUND] ?? 0);
                    $released = (int) ($entries[TradeEscrowEntry::TYPE_RELEASE] ?? 0);
                    $refunded = (int) ($entries[TradeEscrowEntry::TYPE_REFUND] ?? 0);

                    if ($funded !== (int) $hold->amount) {
                        $findings[] = $this->finding($hold, 'fund_entries_mismatch', [
                            'amount' => (int) $hold->amount,
                            'ledger_funded' => $funded,
                        ]);
                    }

                    if ($released !== (int) $hold->released_amount) {
                        $findings[] = $this->finding($hold, 'release_entries_mismatch', [
                            'released_amount' => (int) $hold->released_amount,
                            'ledger_released' => $released,
                        ]);
                    }

                    if ($refunded !== (int) $hold->refunded_amount) {
                        $findings[] = $this->finding($hold, 'refund_entries_mismatch', [
                            'refunded_amount' => (int) $hold->refunded_amount,
                            'ledger_refunded' => $refunded,
                        ]);
                    }
                }
            });

        $clearing = $wallets->system(WalletService::ACCOUNT_TRADE_CLEARING);

        $credits = (int) WalletTransaction::query()
            ->where('wallet_id', $clearing->id)
            ->where('type', WalletTransaction::TYPE_CREDIT)
            ->sum('amount');
        $debits = (int) WalletTransaction::query()
            ->where('wallet_id', $clearing->id)
            ->where('type', WalletTransaction::TYPE_DEBIT)
            ->sum('amount');

        if ($credits - $debits !== (int) $clearing->balance) {
            $findings[] = [
                'check' => 'clearing_ledger_balance',
                'wallet_id' => (int) $clearing->id,
                'expected' => $credits - $debits,
                'actual' => (int) $clearing->balance,
            ];
        }

        $held = (int) TradeEscrowHold::query()
            ->whereIn('status', [
                TradeEscrowHold::STATUS_FUNDED,
                TradeEscrowHold::STATUS_PARTIALLY_RELEASED,
                TradeEscrowHold::STATUS_FROZEN,
            ])
            ->selectRaw('COALESCE(SUM(amount - released_amount - refunded_amount), 0) as held')
            ->value('held');

        if ($held !== (int) $clearing->balance) {
            $findings[] = [
                'check' => 'clearing_balance_vs_open_holds',
                'expected' => $held,
                'actual' => (int) $clearing->balance,
            ];
        }

        if ($this->option('json')) {
            $this->line((string) json_encode([
                'ok' => $findings === [],
                'findings' => $findings,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } elseif ($findings === []) {
            $this->info('Trade ledger is consistent.');
        } else {
            foreach ($findings as $finding) {
                $this->error(json_encode($finding, JSON_UNESCAPED_SLASHES));
            }
        }

        return $findings === [] ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @param  array<string, mixed>  $details
     * @return array<string, mixed>
     */
    private function finding(TradeEscrowHold $hold, string $check, array $details): array
    {
        return [
            'check' => $check,
            'hold_id' => (int) $hold->id,
            'order_id' => (int) $hold->order_id,
            'order_number' => $hold->order?->number,
            'order_status' => $hold->order?->status,
            'hold_status' => $hold->status,
        ] + $details;
    }
}
