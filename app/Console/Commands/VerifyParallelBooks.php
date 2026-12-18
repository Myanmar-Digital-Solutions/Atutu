<?php

namespace App\Console\Commands;

use App\Modules\Accounting\Models\JournalLine;
use App\Modules\Delivery\Models\Delivery;
use App\Modules\Games\Models\GameScore;
use App\Modules\GoldPos\Models\Pawn;
use App\Modules\GoldPos\Models\PawnPayment;
use App\Modules\Memberships\Models\LoyaltyAccount;
use App\Modules\Memberships\Models\LoyaltyTransaction;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * The platform keeps four value books beside the wallet money ledger on purpose,
 * and this command is the standing declaration that they stay there:
 *
 * - loyalty points are a reward currency, not money, so their ledger must net to
 *   the points accounts without ever touching `ledger:verify`;
 * - a game score records its reward before that reward becomes points, and the
 *   copy must never disagree with the points row it created;
 * - a pawn is a counter loan booked on the business schema, and the repaid
 *   columns are only a cache of its payment history;
 * - COD is cash in a courier's hand — outside every digital ledger by nature,
 *   so all it owes is one consistent record of who collected what.
 *
 * Accounting needs no check here: its books derive their balances from journal
 * lines and mirror the wallet through `books:sync` by design. What each book may
 * not do is drift from its own history, which is what this asserts at runtime.
 */
class VerifyParallelBooks extends Command
{
    protected $signature = 'books:verify {--json : Print the result as JSON}';

    protected $description = 'Verify the value books that sit beside the wallet ledger';

    public function handle(): int
    {
        $checks = [
            'loyalty_balances' => $this->loyaltyBalances(),
            'game_reward_bridge' => $this->gameRewardBridge(),
            'pawn_repayments' => $this->pawnRepayments(),
            'delivery_cod' => $this->deliveryCod(),
            'journal_balance' => $this->journalBalance(),
        ];

        $ok = array_sum($checks) === 0;

        if ($this->option('json')) {
            $this->line((string) json_encode(['ok' => $ok] + $checks, JSON_PRETTY_PRINT));
        } elseif ($ok) {
            $this->info('Parallel books agree with their histories.');
        } else {
            $this->error('Parallel book drift: '.json_encode($checks));
        }

        return $ok ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Every points account must equal the net of its transaction history, and
     * lifetime earnings must equal the sum of the earned rows.
     */
    private function loyaltyBalances(): int
    {
        $history = DB::table('loyalty_transactions')
            ->selectRaw('user_id, SUM(points) AS net, SUM(CASE WHEN reason = ? THEN points ELSE 0 END) AS earned', [LoyaltyTransaction::REASON_EARNED])
            ->groupBy('user_id')
            ->get()
            ->keyBy('user_id');

        $failures = 0;

        LoyaltyAccount::query()
            ->select(['user_id', 'points_balance', 'lifetime_points'])
            ->each(function (LoyaltyAccount $account) use ($history, &$failures): void {
                $sum = $history->get($account->user_id);

                if ((int) $account->points_balance !== (int) ($sum->net ?? 0)
                    || (int) $account->lifetime_points !== (int) ($sum->earned ?? 0)) {
                    $failures++;
                }
            });

        foreach ($history as $userId => $sum) {
            if (! LoyaltyAccount::query()->where('user_id', $userId)->exists() && (int) $sum->net !== 0) {
                $failures++;
            }
        }

        return $failures;
    }

    /**
     * A points row from the games door must point at a verified score and pay
     * exactly the reward that score recorded — and no other score may have one.
     */
    private function gameRewardBridge(): int
    {
        return DB::table('loyalty_transactions')
            ->leftJoin('game_scores', 'game_scores.id', '=', 'loyalty_transactions.source_id')
            ->where('loyalty_transactions.source', LoyaltyTransaction::SOURCE_GAMES_SCORE)
            ->where(function ($query): void {
                $query->whereNull('game_scores.id')
                    ->orWhere('game_scores.status', '!=', GameScore::STATUS_VERIFIED)
                    ->orWhereColumn('loyalty_transactions.points', '!=', 'game_scores.reward_points');
            })
            ->count();
    }

    /**
     * The repaid columns on a pawn are a cache of its payment rows; a pawn book
     * read twice must say the same thing twice.
     */
    private function pawnRepayments(): int
    {
        $payments = PawnPayment::query()
            ->selectRaw('pawn_id, SUM(CASE WHEN kind = ? THEN amount ELSE 0 END) AS principal, SUM(CASE WHEN kind = ? THEN amount ELSE 0 END) AS interest', [PawnPayment::KIND_PRINCIPAL, PawnPayment::KIND_INTEREST])
            ->groupBy('pawn_id')
            ->get()
            ->keyBy('pawn_id');

        $failures = 0;

        Pawn::query()
            ->select(['id', 'principal_repaid', 'interest_repaid'])
            ->each(function (Pawn $pawn) use ($payments, &$failures): void {
                $sum = $payments->get($pawn->id);

                if ((int) $pawn->principal_repaid !== (int) ($sum->principal ?? 0)
                    || (int) $pawn->interest_repaid !== (int) ($sum->interest ?? 0)) {
                    $failures++;
                }
            });

        return $failures;
    }

    /**
     * Cash collected at a door must be recorded the moment it is delivered:
     * non-COD parcels carry no COD fields, collected COD equals the fee, and a
     * delivered COD parcel is never left uncollected.
     */
    private function deliveryCod(): int
    {
        $failures = 0;

        Delivery::query()
            ->select(['id', 'status', 'fee', 'payment_method', 'cod_amount', 'cod_collected_at'])
            ->each(function (Delivery $delivery) use (&$failures): void {
                $cod = (string) $delivery->payment_method === 'cod';
                $collected = $delivery->cod_collected_at !== null;

                if (! $cod && ($collected || $delivery->cod_amount !== null)) {
                    $failures++;

                    return;
                }

                if ($collected && (int) $delivery->cod_amount !== (int) $delivery->fee) {
                    $failures++;

                    return;
                }

                if ($cod && $delivery->status === Delivery::STATUS_DELIVERED && ! $collected) {
                    $failures++;
                }
            });

        return $failures;
    }

    /**
     * Books stay double-entry: every journal entry posts the same total on both
     * sides.
     */
    private function journalBalance(): int
    {
        return JournalLine::query()
            ->selectRaw('journal_id')
            ->selectRaw('SUM(debit) AS debits, SUM(credit) AS credits')
            ->groupBy('journal_id')
            ->havingRaw('SUM(debit) <> SUM(credit)')
            ->count();
    }
}
