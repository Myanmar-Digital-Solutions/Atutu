<?php

namespace App\Modules\Shorts\Services;

use App\Modules\Shorts\Models\Short;
use App\Modules\Shorts\Models\ShortPlayBonus;
use App\Modules\Shorts\Models\ShortViewEvent;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;

/**
 * The play bonus: the platform pays a creator for attention their clip held.
 *
 * Two rules keep this from being a money printer. First, every entry settles out of
 * the platform revenue account — the wallet that advertising, boosts and fees fill —
 * and stays `pending` when that account cannot cover it, so the ceiling on creator
 * payouts is real income rather than a number typed into config. Second, a bonus needs
 * a named viewer who finished the clip, once per viewer per clip per day, which is the
 * same shape as the view ledger's own dedupe and is what stops a loop paying out.
 */
final class ShortBonuses
{
    public function __construct(private readonly WalletService $wallets) {}

    public static function enabled(): bool
    {
        return (bool) config('atutu.shorts.play_bonus_enabled', true)
            && (int) config('atutu.shorts.play_bonus_per_view', 0) > 0;
    }

    /**
     * Turn one completed, attributed play into a paid (or queued) bonus.
     */
    public function accrue(Short $short, ShortViewEvent $event, ?User $viewer): ?ShortPlayBonus
    {
        if (! self::enabled() || $viewer === null || ! $event->completed) {
            return null;
        }

        if ((int) $short->user_id === (int) $viewer->id) {
            return null;
        }

        $rate = (int) config('atutu.shorts.play_bonus_per_view', 0);
        $cap = (int) config('atutu.shorts.play_bonus_daily_cap', 0);
        $day = now()->toDateString();

        if ($rate <= 0) {
            return null;
        }

        $alreadyPaid = ShortPlayBonus::query()
            ->where('short_id', $short->id)
            ->where('viewer_id', $viewer->id)
            ->whereDate('bonus_day', $day)
            ->exists();

        if ($alreadyPaid) {
            return null;
        }

        if ($cap > 0) {
            $earnedToday = (int) ShortPlayBonus::query()
                ->where('user_id', $short->user_id)
                ->where('created_at', '>=', now()->startOfDay())
                ->sum('amount');

            if ($earnedToday + $rate > $cap) {
                return null;
            }
        }

        try {
            $entry = ShortPlayBonus::query()->create([
                'user_id' => $short->user_id,
                'short_id' => $short->id,
                'view_event_id' => $event->id,
                'viewer_id' => $viewer->id,
                'bonus_day' => $day,
                'amount' => $rate,
                'currency' => (string) config('atutu.wallet.currency', 'ATT'),
                'status' => ShortPlayBonus::STATUS_PENDING,
            ]);
        } catch (QueryException $exception) {
            // Two pings from the same viewer in the same second: the unique dedupe
            // index decides, and the loser has nothing to accrue.
            if (! $this->isDuplicateKey($exception)) {
                throw $exception;
            }

            return null;
        }

        $this->payout($entry);

        return $entry->fresh();
    }

    /**
     * Pay one entry from platform revenue. Returns false — leaving the row pending —
     * when there is nothing to pay it from.
     */
    public function payout(ShortPlayBonus $entry): bool
    {
        if ($entry->status === ShortPlayBonus::STATUS_PAID) {
            return true;
        }

        $entry->loadMissing('creator');
        $creator = $entry->creator;

        if ($creator === null) {
            return false;
        }

        $platform = $this->wallets->system(WalletService::ACCOUNT_PLATFORM_REVENUE);

        if ((int) $platform->balance < (int) $entry->amount) {
            return false;
        }

        try {
            $transaction = $this->wallets->credit(
                $creator,
                (int) $entry->amount,
                WalletTransaction::REASON_SHORT_PLAY_BONUS,
                $entry,
                'Short play bonus',
                [
                    'short_id' => $entry->short_id,
                    'viewer_id' => $entry->viewer_id,
                    'bonus_day' => (string) $entry->bonus_day?->toDateString(),
                ],
            );

            $entry->forceFill([
                'status' => ShortPlayBonus::STATUS_PAID,
                'paid_at' => now(),
                'wallet_transaction_id' => $transaction->id,
            ])->save();

            return true;
        } catch (\Throwable $exception) {
            Log::warning('Short play bonus payout failed.', [
                'entry_id' => $entry->id,
                'error' => $exception->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Clear the backlog once platform revenue exists again.
     */
    public function payoutPending(int $limit = 200): int
    {
        $paid = 0;

        ShortPlayBonus::query()
            ->with('creator')
            ->where('status', ShortPlayBonus::STATUS_PENDING)
            ->orderBy('id')
            ->limit(max(1, $limit))
            ->get()
            ->each(function (ShortPlayBonus $entry) use (&$paid): void {
                if ($this->payout($entry)) {
                    $paid++;
                }
            });

        return $paid;
    }

    /**
     * @return array{paid: int, pending: int, rate: int, daily_cap: int, currency: string}
     */
    public function summary(User $creator): array
    {
        return [
            'paid' => ShortPlayBonus::paidFor($creator),
            'pending' => ShortPlayBonus::owedFor($creator),
            'rate' => (int) config('atutu.shorts.play_bonus_per_view', 0),
            'daily_cap' => (int) config('atutu.shorts.play_bonus_daily_cap', 0),
            'currency' => (string) config('atutu.wallet.currency', 'ATT'),
        ];
    }

    private function isDuplicateKey(QueryException $exception): bool
    {
        $message = $exception->getMessage();

        return str_contains($message, 'UNIQUE constraint failed')
            || str_contains($message, 'Duplicate entry')
            || str_contains($message, 'SQLSTATE[23000]');
    }
}
