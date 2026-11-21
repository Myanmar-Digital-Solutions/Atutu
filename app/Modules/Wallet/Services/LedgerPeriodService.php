<?php

namespace App\Modules\Wallet\Services;

use App\Modules\Wallet\Models\LedgerPeriod;
use App\Modules\Wallet\Models\WalletTransaction;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Period close and trial balance for the wallet ledger. Because every entry
 * group posts equal credits and debits, a healthy period nets to zero; a
 * non-zero trial balance means a leg is missing or duplicated and the period
 * must not be closed. Closing only snapshots totals — it never rewrites money.
 */
class LedgerPeriodService
{
    /**
     * @return array{total_credits: int, total_debits: int, trial_balance: int, entry_count: int, wallet_count: int}
     */
    public function trialBalance(CarbonInterface $from, CarbonInterface $to): array
    {
        $base = fn () => WalletTransaction::query()->whereBetween('created_at', [$from, $to]);

        $credits = (int) $base()->where('type', WalletTransaction::TYPE_CREDIT)->sum('amount');
        $debits = (int) $base()->where('type', WalletTransaction::TYPE_DEBIT)->sum('amount');

        return [
            'total_credits' => $credits,
            'total_debits' => $debits,
            'trial_balance' => $credits - $debits,
            'entry_count' => (int) $base()->count(),
            'wallet_count' => (int) $base()->distinct()->count('wallet_id'),
        ];
    }

    public function close(
        CarbonInterface $from,
        CarbonInterface $to,
        string $label,
        ?int $closedBy = null,
    ): LedgerPeriod {
        if ($from->greaterThanOrEqualTo($to)) {
            throw new InvalidArgumentException('The period start must be before its end.');
        }

        $existing = LedgerPeriod::query()
            ->where('starts_at', $from)
            ->where('ends_at', $to)
            ->first();

        if ($existing !== null && $existing->isClosed()) {
            throw new InvalidArgumentException('This period is already closed.');
        }

        $balance = $this->trialBalance($from, $to);
        $closed = $balance['trial_balance'] === 0;

        $attributes = [
            'label' => $label,
            'starts_at' => $from,
            'ends_at' => $to,
            'status' => $closed ? LedgerPeriod::STATUS_CLOSED : LedgerPeriod::STATUS_VARIANCE,
            'total_credits' => $balance['total_credits'],
            'total_debits' => $balance['total_debits'],
            'trial_balance' => $balance['trial_balance'],
            'entry_count' => $balance['entry_count'],
            'wallet_count' => $balance['wallet_count'],
            'closed_at' => $closed ? now() : null,
            'closed_by' => $closed ? $closedBy : null,
        ];

        if ($existing !== null) {
            $existing->forceFill($attributes)->save();

            return $existing->refresh();
        }

        return DB::transaction(fn () => LedgerPeriod::query()->create($attributes));
    }
}
