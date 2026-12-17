<?php

namespace App\Modules\Accounting\Services;

use App\Modules\Accounting\Models\Journal;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Wallet\Models\WalletTransaction;
use Illuminate\Support\Carbon;

/**
 * Whether the wallet and the books are telling the same story.
 *
 * The two are kept apart on purpose: a wallet movement is a fact about a
 * balance, and a journal is a fact about a book. Reconciling them is a report
 * that says which movements have been booked and which have not — never a table
 * that merges the two, because a merged table cannot say where a disagreement
 * came from.
 *
 * A wallet movement that has not been posted yet is not an error: the sync that
 * mirrors wallets into the ledger runs on its own rhythm. What this report is
 * for is the movement that has not been mirrored yet, so a merchant can see the
 * difference before the books are read.
 */
class WalletReconciliationService
{
    public function __construct(private readonly MoneyBridge $bridge) {}

    /**
     * @return array<string, mixed>
     */
    public function reconcile(SuiteWorkspace $workspace, Carbon $from, Carbon $to): array
    {
        $users = $this->bridge->walletUserIds($workspace);

        if ($users === []) {
            return [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'linked' => false,
                'rows' => [],
                'wallet_in' => 0,
                'wallet_out' => 0,
                'booked_in' => 0,
                'booked_out' => 0,
                'unbooked' => 0,
                'unbooked_count' => 0,
            ];
        }

        $movements = WalletTransaction::query()
            ->whereIn('user_id', $users)
            ->whereBetween('created_at', [$from->copy()->startOfDay(), $to->copy()->endOfDay()])
            ->orderBy('id')
            ->get();

        // The ledger is asked which of those movements it already knows about.
        $posted = Journal::query()
            ->where('workspace_id', $workspace->id)
            ->where('source', Journal::SOURCE_WALLET)
            ->whereIn('source_key', $movements->map(static fn (WalletTransaction $row): string => (string) $row->id)->all())
            ->pluck('source_key')
            ->map(static fn (string $key): string => trim($key))
            ->flip();

        $rows = [];
        $in = 0;
        $out = 0;
        $bookedIn = 0;
        $bookedOut = 0;
        $unbooked = 0;

        foreach ($movements as $movement) {
            $booked = $posted->has((string) $movement->id);
            $amount = (int) $movement->amount;
            $credit = $movement->type === WalletTransaction::TYPE_CREDIT;

            if ($credit) {
                $in += $amount;
                $bookedIn += $booked ? $amount : 0;
            } else {
                $out += $amount;
                $bookedOut += $booked ? $amount : 0;
            }

            if (! $booked) {
                $unbooked += $credit ? $amount : -$amount;
            }

            $rows[] = [
                'transaction_id' => (int) $movement->id,
                'reason' => $movement->reason,
                'description' => $movement->description,
                'type' => $movement->type,
                'amount' => $amount,
                'moved_on' => $movement->created_at?->toDateString(),
                'is_booked' => $booked,
            ];
        }

        return [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'linked' => true,
            'users' => $users,
            'rows' => $rows,
            'wallet_in' => $in,
            'wallet_out' => $out,
            'booked_in' => $bookedIn,
            'booked_out' => $bookedOut,
            'unbooked' => $unbooked,
            'unbooked_count' => $rows === [] ? 0 : count(array_filter($rows, static fn (array $row): bool => ! $row['is_booked'])),
        ];
    }
}
