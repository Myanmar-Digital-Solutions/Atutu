<?php

namespace App\Modules\GoldPos\Support;

use App\Modules\Accounting\Models\Journal;
use App\Modules\Accounting\Services\ChartOfAccounts;
use App\Modules\Accounting\Services\JournalService;
use App\Modules\GoldPos\Models\GoldTicket;
use App\Modules\GoldPos\Models\Pawn;
use App\Modules\GoldPos\Models\PawnPayment;
use App\Modules\Suite\Models\SuiteWorkspace;

/**
 * The one place Gold POS touches the Books ledger.
 *
 * A counter ticket is the shop's own document; the journal is the same event seen
 * as double entries. Gold POS therefore posts journals and never a Books document:
 * the other way round counts the same kyat twice, and the reports would disagree
 * with the drawer.
 *
 * Every figure posted is one the merchant confirmed at the counter and is stored
 * on the ticket, so restating a rate card tomorrow does not rewrite yesterday's
 * takings. What a kind of ticket means in the ledger:
 *
 *  buy      metal in is stock at what the shop paid; money leaves the drawer
 *  sell     money arrives; the metal leaves stock at what the shop paid for it,
 *           and that same figure becomes the cost of the sale
 *  exchange both at once, the drawer settling whatever the two sides differ by
 *  melt     the metal is still the shop's — only the weight it lost is an expense
 *  transfer nothing at all: the shop did not sell gold to itself
 *  adjust   the shelf and the book disagreed, and the difference is a cost or a
 *           gain, never a silent change to a stock figure
 */
class GoldLedger
{
    public function __construct(
        private readonly GoldAccounts $accounts,
        private readonly JournalService $journals,
    ) {}

    /**
     * Post a ticket, or hand back null when there is nothing to post.
     */
    public function postTicket(SuiteWorkspace $workspace, GoldTicket $ticket): ?Journal
    {
        $lines = $this->ticketLines($ticket);

        if ($lines === []) {
            return null;
        }

        $this->accounts->ensure($workspace);

        return $this->journals->idempotent(
            $workspace,
            Journal::SOURCE_GOLD,
            'ticket:'.$ticket->id,
            [
                'posted_on' => ($ticket->occurred_on ?? now())->toDateString(),
                'reference' => $ticket->number,
                'memo' => $this->ticketMemo($ticket),
                'created_by' => $ticket->created_by,
            ],
            $lines,
        );
    }

    /**
     * Money out of the drawer against gold the shop holds but does not own.
     */
    public function postPawnIssue(SuiteWorkspace $workspace, Pawn $pawn): Journal
    {
        $principal = (int) $pawn->principal;
        $lines = [
            ['account' => GoldAccounts::PAWN, 'debit' => $principal, 'memo' => 'Advanced against '.$pawn->number],
            $this->money($pawn->payment_method, $principal, false, 'Lent on pawn '.$pawn->number, $pawn->party),
        ];

        $this->accounts->ensure($workspace);

        return $this->journals->idempotent(
            $workspace,
            Journal::SOURCE_GOLD,
            'pawn:'.$pawn->id,
            [
                'posted_on' => ($pawn->start_on ?? now())->toDateString(),
                'reference' => $pawn->number,
                'memo' => 'Lent against '.$pawn->description.' ('.($pawn->party?->name ?? 'the borrower').')',
                'created_by' => $pawn->created_by,
            ],
            $lines,
        );
    }

    /**
     * A repayment, the interest on it, or the fee for another month.
     *
     * Only the loan itself is a receivable. Interest and fees are earned when the
     * money lands, which is why nothing here anticipates what a borrower who
     * never returns will not pay.
     */
    public function postPawnPayment(SuiteWorkspace $workspace, PawnPayment $payment): Journal
    {
        $pawn = $payment->pawn;
        $amount = (int) $payment->amount;

        $this->accounts->ensure($workspace);

        return $this->journals->idempotent(
            $workspace,
            Journal::SOURCE_GOLD,
            'pawn_payment:'.$payment->id,
            [
                'posted_on' => ($payment->occurred_on ?? now())->toDateString(),
                'reference' => $pawn->number.'/'.$payment->kind,
                'memo' => $payment->note ?: $this->paymentMemo($payment),
                'created_by' => $payment->actor_member_id,
            ],
            [
                $this->money($payment->payment_method, $amount, true, $this->paymentMemo($payment), $pawn->party),
                ['account' => $this->creditAccount($payment), 'credit' => $amount, 'memo' => $this->paymentMemo($payment)],
            ],
        );
    }

    /**
     * The borrower did not come back: the metal becomes the shop's, the loan stops
     * being owed, and the gap between the two is a fact the profit and loss has to
     * carry rather than a figure a report quietly absorbs.
     */
    public function postForfeit(SuiteWorkspace $workspace, Pawn $pawn, int $stockValue): Journal
    {
        $owed = $pawn->principalOutstanding();
        $stocked = max(0, $stockValue);

        $this->accounts->ensure($workspace);

        return $this->journals->idempotent(
            $workspace,
            Journal::SOURCE_GOLD,
            'pawn_forfeit:'.$pawn->id,
            [
                'posted_on' => ($pawn->closed_at ?? now())->toDateString(),
                'reference' => $pawn->number.'-F',
                'memo' => 'Forfeited: '.($pawn->party?->name ?? 'the borrower').' did not redeem '.$pawn->description,
                'created_by' => $pawn->created_by,
            ],
            [
                ['account' => GoldAccounts::STOCK, 'debit' => $stocked, 'memo' => 'Pawned gold taken into stock on '.$pawn->number],
                ['account' => GoldAccounts::PAWN, 'credit' => $owed, 'memo' => 'Loan closed on forfeiture of '.$pawn->number],
                $stocked >= $owed
                    ? ['account' => ChartOfAccounts::OTHER_INCOME, 'credit' => $stocked - $owed, 'memo' => 'Gain on gold forfeited under '.$pawn->number]
                    : ['account' => ChartOfAccounts::OTHER_EXPENSE, 'debit' => $owed - $stocked, 'memo' => 'Shortfall on gold forfeited under '.$pawn->number],
            ],
        );
    }

    /**
     * The ticket was wrong. The ledger says so with an opposite posting; nothing
     * is ever deleted, because a counter's mistake is still a day's record.
     */
    public function reverseTicket(SuiteWorkspace $workspace, GoldTicket $ticket, ?int $memberId): ?Journal
    {
        $journal = $ticket->journal;

        if ($journal === null || $journal->status === Journal::STATUS_VOID || $journal->reversals()->exists()) {
            return null;
        }

        return $this->journals->void(
            $workspace,
            $journal,
            $memberId,
            'Reversal of '.$ticket->number.' ('.$ticket->kind.')',
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function ticketLines(GoldTicket $ticket): array
    {
        $stockIn = max(0, (int) $ticket->stock_in_value);
        $stockOut = max(0, (int) $ticket->stock_out_cost);
        $moneyIn = max(0, (int) $ticket->money_in);
        $moneyOut = max(0, (int) $ticket->money_out);
        $revenue = max(0, (int) $ticket->sell_value + (int) $ticket->making_charge - (int) $ticket->discount);

        if ($ticket->kind === GoldTicket::KIND_TRANSFER || ($stockIn + $stockOut + $moneyIn + $moneyOut + $revenue === 0)) {
            return [];
        }

        $lines = match ($ticket->kind) {
            GoldTicket::KIND_BUY => [
                ['account' => GoldAccounts::STOCK, 'debit' => $stockIn, 'memo' => 'Gold bought in on '.$ticket->number],
                ['account' => GoldAccounts::STOCK, 'credit' => $stockOut, 'memo' => 'Gold left the shelf on '.$ticket->number],
            ],
            GoldTicket::KIND_SELL, GoldTicket::KIND_EXCHANGE => [
                ['account' => GoldAccounts::STOCK, 'debit' => $stockIn, 'memo' => 'Gold taken in on '.$ticket->number],
                ['account' => GoldAccounts::STOCK, 'credit' => $stockOut, 'memo' => 'Gold sold out of '.$ticket->number],
                ['account' => ChartOfAccounts::COGS, 'debit' => $stockOut, 'memo' => 'Cost of the gold sold on '.$ticket->number],
                ['account' => ChartOfAccounts::REVENUE, 'credit' => $revenue, 'memo' => 'Gold sold on '.$ticket->number],
            ],
            GoldTicket::KIND_MELT => [
                ['account' => GoldAccounts::STOCK, 'debit' => $stockIn, 'memo' => 'Refined gold from '.$ticket->number],
                ['account' => GoldAccounts::STOCK, 'credit' => $stockOut, 'memo' => 'Gold melted down on '.$ticket->number],
                ['account' => GoldAccounts::WASTAGE, 'debit' => max(0, $stockOut - $stockIn), 'memo' => 'Metal the crucible took on '.$ticket->number],
            ],
            default => [
                ['account' => GoldAccounts::STOCK, 'debit' => $stockIn, 'memo' => 'Stock found on '.$ticket->number],
                ['account' => GoldAccounts::STOCK, 'credit' => $stockOut, 'memo' => 'Stock short on '.$ticket->number],
                ['account' => GoldAccounts::WASTAGE, 'debit' => max(0, $stockOut - $stockIn), 'memo' => 'Gold the shelf could not account for ('.$ticket->number.')'],
                ['account' => ChartOfAccounts::OTHER_INCOME, 'credit' => max(0, $stockIn - $stockOut), 'memo' => 'Gold the shelf found ('.$ticket->number.')'],
            ],
        };

        if ($moneyIn > 0) {
            $lines[] = $this->money($ticket->payment_method, $moneyIn, true, 'Received at the counter', $ticket->party);
        }

        if ($moneyOut > 0) {
            $lines[] = $this->money($ticket->payment_method, $moneyOut, false, 'Paid at the counter', $ticket->party);
        }

        return array_values(array_filter(
            $lines,
            static fn (array $line): bool => (int) ($line['debit'] ?? 0) > 0 || (int) ($line['credit'] ?? 0) > 0,
        ));
    }

    /**
     * One line of the drawer: what the counter took in or gave out, in the account
     * the merchant's own money lives in.
     *
     * @return array<string, mixed>
     */
    private function money(string $method, int $amount, bool $incoming, ?string $memo, mixed $party): array
    {
        $account = match ($method) {
            'bank', 'card' => ChartOfAccounts::BANK,
            'wallet' => ChartOfAccounts::WALLET,
            'credit' => $incoming ? ChartOfAccounts::RECEIVABLE : ChartOfAccounts::PAYABLE,
            default => ChartOfAccounts::CASH,
        };

        $line = [
            'account' => $account,
            'debit' => $incoming ? $amount : 0,
            'credit' => $incoming ? 0 : $amount,
            'memo' => $memo,
        ];

        // On a credit sale the ledger has to say who owes it, not merely that
        // somebody does: the party rides on the line, not on the journal.
        if ($account === ChartOfAccounts::RECEIVABLE || $account === ChartOfAccounts::PAYABLE) {
            $line['party'] = $party;
        }

        return $line;
    }

    private function creditAccount(PawnPayment $payment): string
    {
        return match ($payment->kind) {
            PawnPayment::KIND_PRINCIPAL => GoldAccounts::PAWN,
            PawnPayment::KIND_RENEWAL_FEE => ChartOfAccounts::OTHER_INCOME,
            default => GoldAccounts::PAWN_INTEREST,
        };
    }

    private function paymentMemo(PawnPayment $payment): string
    {
        $number = $payment->pawn?->number ?? 'a pawn';

        if ($payment->kind === PawnPayment::KIND_INTEREST) {
            $left = (int) $payment->interest_outstanding - (int) $payment->amount;

            return $left > 0
                ? 'Interest paid on '.$number.', '.$left.' still owing'
                : 'Interest cleared on '.$number;
        }

        return $payment->kind === PawnPayment::KIND_PRINCIPAL
            ? 'Principal repaid on '.$number
            : 'Renewal fee on '.$number;
    }

    private function ticketMemo(GoldTicket $ticket): string
    {
        $who = $ticket->party?->name;
        $jeweler = $ticket->jeweler ? ' by '.$ticket->jeweler : '';

        return trim(ucfirst($ticket->kind).' at the counter'.$jeweler
            .($who ? ' with '.$who : '')
            .($ticket->note ? ' — '.$ticket->note : ''));
    }
}
