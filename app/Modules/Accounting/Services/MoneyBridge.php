<?php

namespace App\Modules\Accounting\Services;

use App\Modules\Accounting\Models\BankAccount;
use App\Modules\Accounting\Models\BankTransaction;
use App\Modules\Accounting\Models\Journal;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Wallet\Models\WalletTransaction;

/**
 * The bridge from the Atutu wallet into Books.
 *
 * Wallet stays the authority on whether money moved (ADR-005); Books only mirrors
 * movements that already happened, keyed by wallet transaction id so a replayed
 * sync cannot count a day of sales twice. A reason the books have no account for —
 * a red packet, an escrow hold — lands in suspense rather than being guessed at,
 * which is exactly where reconciliation looks.
 */
class MoneyBridge
{
    /**
     * What each wallet reason is worth in the ledger, as [debited, credited].
     *
     * The pair is written for the reason's natural direction: a sale debits the
     * wallet and credits revenue. A movement in the opposite direction — a fee
     * given back, a refund cancelled — flips the pair.
     *
     * @var array<string, array{0: string, 1: string}>
     */
    private const ROUTES = [
        // Money the business earned.
        'vendor_sale' => [ChartOfAccounts::WALLET, ChartOfAccounts::REVENUE],
        'reseller_earning' => [ChartOfAccounts::WALLET, ChartOfAccounts::REVENUE],
        'royalty_earning' => [ChartOfAccounts::WALLET, ChartOfAccounts::REVENUE],
        'ebook_rental_earning' => [ChartOfAccounts::WALLET, ChartOfAccounts::REVENUE],
        'course_earning' => [ChartOfAccounts::WALLET, ChartOfAccounts::REVENUE],
        'taxi_earning' => [ChartOfAccounts::WALLET, ChartOfAccounts::REVENUE],
        'hire_earning' => [ChartOfAccounts::WALLET, ChartOfAccounts::REVENUE],
        'team_earning' => [ChartOfAccounts::WALLET, ChartOfAccounts::REVENUE],
        'stay_earning' => [ChartOfAccounts::WALLET, ChartOfAccounts::REVENUE],
        'ticket_earning' => [ChartOfAccounts::WALLET, ChartOfAccounts::REVENUE],
        'dining_earning' => [ChartOfAccounts::WALLET, ChartOfAccounts::REVENUE],
        'cinema_earning' => [ChartOfAccounts::WALLET, ChartOfAccounts::REVENUE],
        'tour_earning' => [ChartOfAccounts::WALLET, ChartOfAccounts::REVENUE],
        'wellness_earning' => [ChartOfAccounts::WALLET, ChartOfAccounts::REVENUE],
        'award_earning' => [ChartOfAccounts::WALLET, ChartOfAccounts::REVENUE],
        'pointbid_sale' => [ChartOfAccounts::WALLET, ChartOfAccounts::REVENUE],
        'found_lost_reward_paid' => [ChartOfAccounts::WALLET, ChartOfAccounts::REVENUE],
        'legal_fee_paid' => [ChartOfAccounts::WALLET, ChartOfAccounts::REVENUE],
        // Money handed back to a customer.
        'vendor_reversal' => [ChartOfAccounts::RETURNS, ChartOfAccounts::WALLET],
        'reseller_reversal' => [ChartOfAccounts::RETURNS, ChartOfAccounts::WALLET],
        'royalty_reversal' => [ChartOfAccounts::RETURNS, ChartOfAccounts::WALLET],
        'ebook_rental_reversal' => [ChartOfAccounts::RETURNS, ChartOfAccounts::WALLET],
        'team_earning_reversal' => [ChartOfAccounts::RETURNS, ChartOfAccounts::WALLET],
        'pointbid_sale_reversal' => [ChartOfAccounts::RETURNS, ChartOfAccounts::WALLET],
        'taxi_refund' => [ChartOfAccounts::RETURNS, ChartOfAccounts::WALLET],
        'hire_refund' => [ChartOfAccounts::RETURNS, ChartOfAccounts::WALLET],
        'stay_refund' => [ChartOfAccounts::RETURNS, ChartOfAccounts::WALLET],
        'ticket_refund' => [ChartOfAccounts::RETURNS, ChartOfAccounts::WALLET],
        'dining_refund' => [ChartOfAccounts::RETURNS, ChartOfAccounts::WALLET],
        'cinema_refund' => [ChartOfAccounts::RETURNS, ChartOfAccounts::WALLET],
        'tour_refund' => [ChartOfAccounts::RETURNS, ChartOfAccounts::WALLET],
        'wellness_refund' => [ChartOfAccounts::RETURNS, ChartOfAccounts::WALLET],
        'pointbid_refund' => [ChartOfAccounts::RETURNS, ChartOfAccounts::WALLET],
        'cloud_storage_refund' => [ChartOfAccounts::RETURNS, ChartOfAccounts::WALLET],
        // What the platform charged for the above.
        'platform_fee' => [ChartOfAccounts::PLATFORM_FEES, ChartOfAccounts::WALLET],
        'taxi_commission' => [ChartOfAccounts::PLATFORM_FEES, ChartOfAccounts::WALLET],
        'taxi_fee' => [ChartOfAccounts::PLATFORM_FEES, ChartOfAccounts::WALLET],
        'hire_commission' => [ChartOfAccounts::PLATFORM_FEES, ChartOfAccounts::WALLET],
        'hire_posting' => [ChartOfAccounts::PLATFORM_FEES, ChartOfAccounts::WALLET],
        'course_fee' => [ChartOfAccounts::PLATFORM_FEES, ChartOfAccounts::WALLET],
        'stay_fee' => [ChartOfAccounts::PLATFORM_FEES, ChartOfAccounts::WALLET],
        'ticket_fee' => [ChartOfAccounts::PLATFORM_FEES, ChartOfAccounts::WALLET],
        'dining_fee' => [ChartOfAccounts::PLATFORM_FEES, ChartOfAccounts::WALLET],
        'cinema_fee' => [ChartOfAccounts::PLATFORM_FEES, ChartOfAccounts::WALLET],
        'tour_fee' => [ChartOfAccounts::PLATFORM_FEES, ChartOfAccounts::WALLET],
        'wellness_fee' => [ChartOfAccounts::PLATFORM_FEES, ChartOfAccounts::WALLET],
        'award_fee' => [ChartOfAccounts::PLATFORM_FEES, ChartOfAccounts::WALLET],
        'pointbid_commission' => [ChartOfAccounts::PLATFORM_FEES, ChartOfAccounts::WALLET],
        'pointbid_listing' => [ChartOfAccounts::PLATFORM_FEES, ChartOfAccounts::WALLET],
        'trade_commission' => [ChartOfAccounts::PLATFORM_FEES, ChartOfAccounts::WALLET],
        'music_royalty' => [ChartOfAccounts::PLATFORM_FEES, ChartOfAccounts::WALLET],
        // Running the shop: advertising, memberships, listings.
        'ad_purchase' => [ChartOfAccounts::ADVERTISING, ChartOfAccounts::WALLET],
        'job_posting' => [ChartOfAccounts::OTHER_EXPENSE, ChartOfAccounts::WALLET],
        'job_renewal' => [ChartOfAccounts::OTHER_EXPENSE, ChartOfAccounts::WALLET],
        'job_feature' => [ChartOfAccounts::ADVERTISING, ChartOfAccounts::WALLET],
        'award_vote' => [ChartOfAccounts::ADVERTISING, ChartOfAccounts::WALLET],
        'membership' => [ChartOfAccounts::OTHER_EXPENSE, ChartOfAccounts::WALLET],
        'membership_proration' => [ChartOfAccounts::OTHER_EXPENSE, ChartOfAccounts::WALLET],
        'business_account' => [ChartOfAccounts::OTHER_EXPENSE, ChartOfAccounts::WALLET],
        'business_addon' => [ChartOfAccounts::OTHER_EXPENSE, ChartOfAccounts::WALLET],
        'business_proration' => [ChartOfAccounts::OTHER_EXPENSE, ChartOfAccounts::WALLET],
        'suite_plan' => [ChartOfAccounts::OTHER_EXPENSE, ChartOfAccounts::WALLET],
        'cloud_storage' => [ChartOfAccounts::OTHER_EXPENSE, ChartOfAccounts::WALLET],
        'cloud_storage_renewal' => [ChartOfAccounts::OTHER_EXPENSE, ChartOfAccounts::WALLET],
        'seller_registration' => [ChartOfAccounts::OTHER_EXPENSE, ChartOfAccounts::WALLET],
        'donation' => [ChartOfAccounts::OTHER_EXPENSE, ChartOfAccounts::WALLET],
        // The same money changing pockets, which never touches profit.
        'topup' => [ChartOfAccounts::WALLET, ChartOfAccounts::BANK],
        'transfer_in' => [ChartOfAccounts::WALLET, ChartOfAccounts::BANK],
        'payout_refund' => [ChartOfAccounts::WALLET, ChartOfAccounts::BANK],
        'transfer_refund' => [ChartOfAccounts::WALLET, ChartOfAccounts::BANK],
        'savings_withdrawal' => [ChartOfAccounts::WALLET, ChartOfAccounts::BANK],
        'gateway_capture' => [ChartOfAccounts::WALLET, ChartOfAccounts::BANK],
        'payout' => [ChartOfAccounts::BANK, ChartOfAccounts::WALLET],
        'transfer_out' => [ChartOfAccounts::BANK, ChartOfAccounts::WALLET],
        'savings_deposit' => [ChartOfAccounts::BANK, ChartOfAccounts::WALLET],
        // Windfalls that are not trading income.
        'savings_interest' => [ChartOfAccounts::WALLET, ChartOfAccounts::OTHER_INCOME],
        'taxi_tip' => [ChartOfAccounts::WALLET, ChartOfAccounts::OTHER_INCOME],
        'hire_fare' => [ChartOfAccounts::WALLET, ChartOfAccounts::OTHER_INCOME],
    ];

    public function __construct(
        private readonly JournalService $journals,
        private readonly ChartOfAccounts $chart,
    ) {}

    /**
     * The Atutu accounts whose wallet movements belong in this workspace's books.
     *
     * @return list<int>
     */
    public function walletUserIds(SuiteWorkspace $workspace): array
    {
        $ids = $workspace->owner_id === null ? [] : [(int) $workspace->owner_id];

        foreach ($workspace->vendors as $vendor) {
            if ($vendor->user_id !== null) {
                $ids[] = (int) $vendor->user_id;
            }
        }

        $linked = BankAccount::query()
            ->where('workspace_id', $workspace->id)
            ->where('kind', BankAccount::KIND_WALLET)
            ->whereNotNull('wallet_user_id')
            ->pluck('wallet_user_id');

        foreach ($linked as $userId) {
            $ids[] = (int) $userId;
        }

        return array_values(array_unique($ids));
    }

    /**
     * Mirror wallet movements into the ledger, oldest first and only forward.
     *
     * @return array{posted: int, skipped: int, through: int, users: list<int>}
     */
    public function sync(SuiteWorkspace $workspace, int $limit = 500): array
    {
        $users = $this->walletUserIds($workspace);

        if ($users === []) {
            return ['posted' => 0, 'skipped' => 0, 'through' => 0, 'users' => []];
        }

        // The wallet id every journal so far was stamped with: syncing never rewinds.
        // Journals are written in wallet order, so the newest one carries the highest
        // id; max() on the string column would compare '9' above '10' and stall.
        $through = (int) Journal::query()
            ->where('workspace_id', $workspace->id)
            ->where('source', Journal::SOURCE_WALLET)
            ->orderByDesc('id')
            ->value('source_key');

        $chart = $this->chart->ensure($workspace);
        $feed = BankAccount::query()
            ->where('workspace_id', $workspace->id)
            ->where('kind', BankAccount::KIND_WALLET)
            ->first();

        $rows = WalletTransaction::query()
            ->whereIn('user_id', $users)
            ->where('id', '>', $through)
            ->orderBy('id')
            ->limit(max(1, min($limit, 2000)))
            ->get();

        $posted = 0;
        $skipped = 0;

        foreach ($rows as $row) {
            $lines = $this->lines((string) $row->reason, (string) $row->type, (int) $row->amount, $chart);

            if ($lines === null) {
                $skipped++;

                continue;
            }

            $this->journals->idempotent(
                $workspace,
                Journal::SOURCE_WALLET,
                (string) $row->id,
                [
                    'posted_on' => $row->created_at,
                    'reference' => 'W'.$row->id,
                    'memo' => $row->description ?: 'Wallet '.$row->reason,
                    'source_key' => (string) $row->id,
                ],
                $lines,
            );

            if ($feed !== null) {
                $this->feedRow($workspace, $feed, $row);
            }

            $posted++;
        }

        return compact('posted', 'skipped', 'through', 'users');
    }

    /**
     * @param  array<string, int>  $chart
     * @return list<array<string, mixed>>|null
     */
    private function lines(string $reason, string $type, int $amount, array $chart): ?array
    {
        if ($amount <= 0) {
            return null;
        }

        $debit = null;
        $credit = null;

        if ($reason === WalletTransaction::REASON_ADJUSTMENT) {
            return null;
        }

        $route = self::ROUTES[$reason] ?? null;

        if ($route === null) {
            [$debit, $credit] = $type === WalletTransaction::TYPE_CREDIT
                ? [ChartOfAccounts::WALLET, ChartOfAccounts::SUSPENSE]
                : [ChartOfAccounts::SUSPENSE, ChartOfAccounts::WALLET];
        } else {
            // The route is written for the wallet moving one way; the opposite
            // direction is that movement being undone.
            $natural = $route[0] === ChartOfAccounts::WALLET
                ? WalletTransaction::TYPE_CREDIT
                : WalletTransaction::TYPE_DEBIT;

            [$debit, $credit] = $type === $natural ? $route : [$route[1], $route[0]];
        }

        return [
            ['account' => $chart[$debit], 'debit' => $amount, 'memo' => 'Wallet · '.$reason],
            ['account' => $chart[$credit], 'credit' => $amount, 'memo' => 'Wallet · '.$reason],
        ];
    }

    private function feedRow(SuiteWorkspace $workspace, BankAccount $feed, WalletTransaction $row): void
    {
        $external = 'wallet-'.$row->id;

        if (BankTransaction::query()->where('bank_account_id', $feed->id)->where('external_id', $external)->exists()) {
            return;
        }

        BankTransaction::query()->create([
            'workspace_id' => $workspace->id,
            'bank_account_id' => $feed->id,
            'occurred_on' => $row->created_at,
            'description' => $row->description ?: 'Wallet '.$row->reason,
            'reference' => (string) $row->reason,
            'amount' => $row->type === WalletTransaction::TYPE_CREDIT ? (int) $row->amount : -(int) $row->amount,
            'source' => BankTransaction::SOURCE_WALLET,
            'external_id' => $external,
            'status' => BankTransaction::STATUS_UNCLEARED,
        ]);
    }
}
