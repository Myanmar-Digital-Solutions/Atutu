<?php

namespace App\Modules\Simulation\Support;

use App\Modules\Simulation\Models\SimCitizen;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use Illuminate\Support\Carbon;

/**
 * The only way an activity is allowed to reason about money.
 *
 * Three ceilings apply at once and the tightest wins: the locked platform reserve
 * (which the ledger itself refuses to let anyone spend), the citizen's own cushion
 * for next month's rent, and the per-tick / per-day caps that keep one runaway
 * decision from emptying a wallet. Activities ask before spending and commit after
 * the module call succeeds, so a declined charge never burns budget.
 */
final class MoneyGuard
{
    /**
     * Spend already committed inside the current tick bucket, keyed per citizen.
     *
     * @var array<string, int>
     */
    private array $spentThisTick = [];

    public function __construct(private readonly WalletService $wallets) {}

    public function reserve(): int
    {
        return max(0, (int) config('atutu.wallet.min_balance', 0));
    }

    /**
     * A whole day replayed by `sim:day` still has to respect the per-tick ceiling,
     * so the bucket is a clock window rather than "this run" — otherwise a 288-tick
     * day would stop spending after the first tick.
     */
    private function bucket(SimCitizen $citizen, Carbon $clock): string
    {
        $minutes = max(1, (int) config('atutu.simulation.tick.minutes', 5));

        return $citizen->id.'@'.intdiv($clock->getTimestamp(), $minutes * 60);
    }

    public function balance(SimCitizen $citizen): int
    {
        return (int) $this->wallets->wallet($citizen->user)->balance;
    }

    /**
     * What the ledger would actually let this citizen pay out right now.
     */
    public function spendable(SimCitizen $citizen): int
    {
        $cushion = max(0, (int) config('atutu.simulation.money.personal_cushion', 0));

        return max(0, $this->balance($citizen) - $this->reserve() - $cushion);
    }

    public function spentToday(SimCitizen $citizen, Carbon $clock): int
    {
        $date = $clock->toDateString();

        return ((string) ($citizen->stats['spend_date'] ?? '') === $date)
            ? (int) ($citizen->stats['spend_today'] ?? 0)
            : 0;
    }

    /**
     * The ceiling for one purchase at this instant.
     */
    public function remaining(SimCitizen $citizen, Carbon $clock): int
    {
        $perTick = max(0, (int) config('atutu.simulation.money.max_spend_per_tick', 0));
        $perDay = max(0, (int) config('atutu.simulation.money.max_spend_per_day', 0));
        $already = $this->spentThisTick[$this->bucket($citizen, $clock)] ?? 0;

        return max(0, min(
            $this->spendable($citizen),
            $perTick - $already,
            $perDay - $this->spentToday($citizen, $clock),
        ));
    }

    public function canAfford(SimCitizen $citizen, Carbon $clock, int $amount): bool
    {
        return $amount <= 0 || $amount <= $this->remaining($citizen, $clock);
    }

    /**
     * Why a purchase is impossible, phrased for the journal rather than a log file.
     */
    public function denial(SimCitizen $citizen, Carbon $clock, int $amount): ?string
    {
        if ($this->spendable($citizen) < $amount) {
            return 'Not enough free balance after the reserve.';
        }

        $perTick = max(0, (int) config('atutu.simulation.money.max_spend_per_tick', 0));

        if (($this->spentThisTick[$this->bucket($citizen, $clock)] ?? 0) + $amount > $perTick) {
            return 'Per-tick spending cap reached.';
        }

        $perDay = max(0, (int) config('atutu.simulation.money.max_spend_per_day', 0));

        if ($this->spentToday($citizen, $clock) + $amount > $perDay) {
            return 'Daily spending cap reached.';
        }

        return null;
    }

    public function commit(SimCitizen $citizen, Carbon $clock, int $amount): void
    {
        if ($amount <= 0) {
            return;
        }

        $date = $clock->toDateString();
        $stats = (array) ($citizen->stats ?? []);
        $isSameDay = ((string) ($stats['spend_date'] ?? '')) === $date;

        $stats['spend_date'] = $date;
        $stats['spend_today'] = ($isSameDay ? (int) ($stats['spend_today'] ?? 0) : 0) + $amount;
        $stats['spent_total'] = (int) ($stats['spent_total'] ?? 0) + $amount;
        $citizen->stats = $stats;

        $this->spentThisTick[$this->bucket($citizen, $clock)] = ($this->spentThisTick[$this->bucket($citizen, $clock)] ?? 0) + $amount;
    }

    public function credit(SimCitizen $citizen, int $amount): void
    {
        $stats = (array) ($citizen->stats ?? []);
        $stats['earned_total'] = (int) ($stats['earned_total'] ?? 0) + max(0, $amount);
        $citizen->stats = $stats;
    }

    /**
     * Funds a brand new citizen. Money enters through the ordinary top-up reason,
     * so the contra leg lands on the gateway account and `ledger:verify` stays flat.
     */
    public function fund(SimCitizen $citizen, int $amount, string $note): void
    {
        $this->wallets->credit(
            $citizen->user,
            $amount,
            WalletTransaction::REASON_TOPUP,
            null,
            $note,
            ['source' => 'simulation'],
        );

        $this->credit($citizen, $amount);
    }
}
