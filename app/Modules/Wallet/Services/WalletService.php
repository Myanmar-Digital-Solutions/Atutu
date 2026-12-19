<?php

namespace App\Modules\Wallet\Services;

use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\Wallet;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Models\WalletTransfer;
use App\Modules\Wallet\Models\WalletWithdrawal;
use App\Modules\Wallet\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class WalletService
{
    public const ACCOUNT_GATEWAY = 'gateway';

    public const ACCOUNT_ESCROW = 'escrow';

    public const ACCOUNT_PLATFORM_REVENUE = 'platform_revenue';

    public const ACCOUNT_SHOP_CLEARING = 'shop_clearing';

    public const ACCOUNT_ADJUSTMENTS = 'adjustments';

    public const ACCOUNT_DONATIONS = 'donations';

    public const ACCOUNT_COURSE_CLEARING = 'course_clearing';

    public const ACCOUNT_SAVINGS_POOL = 'savings_pool';

    public const ACCOUNT_SAVINGS_INTEREST = 'savings_interest';

    public const ACCOUNT_TAXI_CLEARING = 'taxi_clearing';

    public const ACCOUNT_HIRE_CLEARING = 'hire_clearing';

    public const ACCOUNT_BILL_CLEARING = 'bill_clearing';

    public const ACCOUNT_TRADE_CLEARING = 'trade_clearing';

    public const ACCOUNT_POINTBID_CLEARING = 'pointbid_clearing';

    public const ACCOUNT_BOOKING_CLEARING = 'booking_clearing';

    public const ACCOUNT_TICKET_CLEARING = 'ticket_clearing';

    public const ACCOUNT_DINING_CLEARING = 'dining_clearing';

    public const ACCOUNT_CINEMA_CLEARING = 'cinema_clearing';

    public const ACCOUNT_TOUR_CLEARING = 'tour_clearing';

    public const ACCOUNT_WELLNESS_CLEARING = 'wellness_clearing';

    public const ACCOUNT_FOUND_LOST_CLEARING = 'found_lost_clearing';

    public const ACCOUNT_AWARD_CLEARING = 'award_clearing';

    public const ACCOUNT_GIG_CLEARING = 'gig_clearing';

    public const ACCOUNT_LEGAL_CLEARING = 'legal_clearing';

    /**
     * @var array<string, string>
     */
    private const SYSTEM_ACCOUNTS = [
        self::ACCOUNT_GATEWAY => 'Payment gateway clearing',
        self::ACCOUNT_ESCROW => 'Wallet escrow',
        self::ACCOUNT_PLATFORM_REVENUE => 'Platform revenue',
        self::ACCOUNT_SHOP_CLEARING => 'Shop clearing',
        self::ACCOUNT_ADJUSTMENTS => 'Manual adjustments',
        self::ACCOUNT_DONATIONS => 'Donation clearing',
        self::ACCOUNT_COURSE_CLEARING => 'Course clearing',
        self::ACCOUNT_SAVINGS_POOL => 'Savings deposits',
        self::ACCOUNT_SAVINGS_INTEREST => 'Savings interest expense',
        self::ACCOUNT_TAXI_CLEARING => 'Taxi fare clearing',
        self::ACCOUNT_HIRE_CLEARING => 'HireMe escrow clearing',
        self::ACCOUNT_BILL_CLEARING => 'Mobile and bill payment clearing',
        self::ACCOUNT_TRADE_CLEARING => 'Trade escrow clearing',
        self::ACCOUNT_POINTBID_CLEARING => 'PointBid private sale clearing',
        self::ACCOUNT_BOOKING_CLEARING => 'Stay booking clearing',
        self::ACCOUNT_TICKET_CLEARING => 'Event ticket clearing',
        self::ACCOUNT_DINING_CLEARING => 'Dining reservation clearing',
        self::ACCOUNT_CINEMA_CLEARING => 'Cinema ticketing clearing',
        self::ACCOUNT_TOUR_CLEARING => 'Tour booking clearing',
        self::ACCOUNT_WELLNESS_CLEARING => 'Wellness appointment clearing',
        self::ACCOUNT_FOUND_LOST_CLEARING => 'Lost and found reward clearing',
        self::ACCOUNT_AWARD_CLEARING => 'Award voting clearing',
        self::ACCOUNT_GIG_CLEARING => 'Micro-gig wage clearing',
        self::ACCOUNT_LEGAL_CLEARING => 'Legal fee clearing',
    ];

    /**
     * @var array<string, string>
     */
    private const REASON_ACCOUNTS = [
        WalletTransaction::REASON_TOPUP => self::ACCOUNT_GATEWAY,
        WalletTransaction::REASON_PAYOUT => self::ACCOUNT_GATEWAY,
        WalletTransaction::REASON_PAYOUT_REFUND => self::ACCOUNT_GATEWAY,
        WalletTransaction::REASON_PURCHASE => self::ACCOUNT_SHOP_CLEARING,
        WalletTransaction::REASON_REFUND => self::ACCOUNT_SHOP_CLEARING,
        WalletTransaction::REASON_VENDOR_SALE => self::ACCOUNT_SHOP_CLEARING,
        WalletTransaction::REASON_VENDOR_REVERSAL => self::ACCOUNT_SHOP_CLEARING,
        WalletTransaction::REASON_RESELLER_EARNING => self::ACCOUNT_SHOP_CLEARING,
        WalletTransaction::REASON_RESELLER_REVERSAL => self::ACCOUNT_SHOP_CLEARING,
        WalletTransaction::REASON_ROYALTY_EARNING => self::ACCOUNT_SHOP_CLEARING,
        WalletTransaction::REASON_ROYALTY_REVERSAL => self::ACCOUNT_SHOP_CLEARING,
        WalletTransaction::REASON_EBOOK_RENTAL_EARNING => self::ACCOUNT_SHOP_CLEARING,
        WalletTransaction::REASON_EBOOK_RENTAL_REVERSAL => self::ACCOUNT_SHOP_CLEARING,
        WalletTransaction::REASON_MEMBERSHIP => self::ACCOUNT_PLATFORM_REVENUE,
        WalletTransaction::REASON_MEMBERSHIP_PRORATION => self::ACCOUNT_PLATFORM_REVENUE,
        WalletTransaction::REASON_MEMBERSHIP_REFUND => self::ACCOUNT_PLATFORM_REVENUE,
        WalletTransaction::REASON_BUSINESS_ACCOUNT => self::ACCOUNT_PLATFORM_REVENUE,
        WalletTransaction::REASON_BUSINESS_ADDON => self::ACCOUNT_PLATFORM_REVENUE,
        WalletTransaction::REASON_BUSINESS_PRORATION => self::ACCOUNT_PLATFORM_REVENUE,
        WalletTransaction::REASON_SUITE_PLAN => self::ACCOUNT_PLATFORM_REVENUE,
        WalletTransaction::REASON_SELLER_REGISTRATION => self::ACCOUNT_PLATFORM_REVENUE,
        WalletTransaction::REASON_JOB_POSTING => self::ACCOUNT_PLATFORM_REVENUE,
        WalletTransaction::REASON_JOB_RENEWAL => self::ACCOUNT_PLATFORM_REVENUE,
        WalletTransaction::REASON_JOB_FEATURE => self::ACCOUNT_PLATFORM_REVENUE,
        WalletTransaction::REASON_JOB_REFERRAL_REWARD => self::ACCOUNT_PLATFORM_REVENUE,
        WalletTransaction::REASON_PLATFORM_FEE => self::ACCOUNT_PLATFORM_REVENUE,
        WalletTransaction::REASON_PLATFORM_FEE_REVERSAL => self::ACCOUNT_PLATFORM_REVENUE,
        WalletTransaction::REASON_ADJUSTMENT => self::ACCOUNT_ADJUSTMENTS,
        WalletTransaction::REASON_TRANSFER_OUT => self::ACCOUNT_ESCROW,
        WalletTransaction::REASON_TRANSFER_IN => self::ACCOUNT_ESCROW,
        WalletTransaction::REASON_TRANSFER_REFUND => self::ACCOUNT_ESCROW,
        WalletTransaction::REASON_QR_PAYMENT => self::ACCOUNT_ESCROW,
        WalletTransaction::REASON_QR_RECEIVE => self::ACCOUNT_ESCROW,
        WalletTransaction::REASON_RED_PACKET_OUT => self::ACCOUNT_ESCROW,
        WalletTransaction::REASON_RED_PACKET_IN => self::ACCOUNT_ESCROW,
        WalletTransaction::REASON_RED_PACKET_REFUND => self::ACCOUNT_ESCROW,
        WalletTransaction::REASON_DONATION => self::ACCOUNT_DONATIONS,
        WalletTransaction::REASON_DONATION_REFUND => self::ACCOUNT_DONATIONS,
        WalletTransaction::REASON_AD_PURCHASE => self::ACCOUNT_PLATFORM_REVENUE,
        WalletTransaction::REASON_AD_REFUND => self::ACCOUNT_PLATFORM_REVENUE,
        WalletTransaction::REASON_COURSE_PURCHASE => self::ACCOUNT_COURSE_CLEARING,
        WalletTransaction::REASON_COURSE_EARNING => self::ACCOUNT_COURSE_CLEARING,
        WalletTransaction::REASON_COURSE_FEE => self::ACCOUNT_PLATFORM_REVENUE,
        WalletTransaction::REASON_SAVINGS_DEPOSIT => self::ACCOUNT_SAVINGS_POOL,
        WalletTransaction::REASON_SAVINGS_WITHDRAWAL => self::ACCOUNT_SAVINGS_POOL,
        WalletTransaction::REASON_SAVINGS_INTEREST => self::ACCOUNT_SAVINGS_INTEREST,
        WalletTransaction::REASON_TAXI_FARE => self::ACCOUNT_TAXI_CLEARING,
        WalletTransaction::REASON_TAXI_EARNING => self::ACCOUNT_TAXI_CLEARING,
        WalletTransaction::REASON_TAXI_CANCELLATION => self::ACCOUNT_TAXI_CLEARING,
        WalletTransaction::REASON_TAXI_COMPENSATION => self::ACCOUNT_TAXI_CLEARING,
        WalletTransaction::REASON_TAXI_REFUND => self::ACCOUNT_TAXI_CLEARING,
        WalletTransaction::REASON_TAXI_TIP => self::ACCOUNT_TAXI_CLEARING,
        WalletTransaction::REASON_TAXI_COMMISSION => self::ACCOUNT_PLATFORM_REVENUE,
        WalletTransaction::REASON_TAXI_FEE => self::ACCOUNT_PLATFORM_REVENUE,
        WalletTransaction::REASON_HIRE_FARE => self::ACCOUNT_HIRE_CLEARING,
        WalletTransaction::REASON_HIRE_EARNING => self::ACCOUNT_HIRE_CLEARING,
        WalletTransaction::REASON_TEAM_EARNING => self::ACCOUNT_HIRE_CLEARING,
        WalletTransaction::REASON_TEAM_EARNING_REVERSAL => self::ACCOUNT_HIRE_CLEARING,
        WalletTransaction::REASON_HIRE_REFUND => self::ACCOUNT_HIRE_CLEARING,
        WalletTransaction::REASON_HIRE_COMMISSION => self::ACCOUNT_PLATFORM_REVENUE,
        WalletTransaction::REASON_HIRE_POSTING => self::ACCOUNT_PLATFORM_REVENUE,
        WalletTransaction::REASON_HIRE_POSTING_REFUND => self::ACCOUNT_PLATFORM_REVENUE,
        WalletTransaction::REASON_BILL_PAYMENT => self::ACCOUNT_BILL_CLEARING,
        WalletTransaction::REASON_TRADE_ESCROW_FUND => self::ACCOUNT_TRADE_CLEARING,
        WalletTransaction::REASON_TRADE_ESCROW_RELEASE => self::ACCOUNT_TRADE_CLEARING,
        WalletTransaction::REASON_TRADE_ESCROW_REFUND => self::ACCOUNT_TRADE_CLEARING,
        WalletTransaction::REASON_TRADE_COMMISSION => self::ACCOUNT_TRADE_CLEARING,
        WalletTransaction::REASON_POINTBID_LISTING => self::ACCOUNT_PLATFORM_REVENUE,
        WalletTransaction::REASON_POINTBID_PURCHASE => self::ACCOUNT_POINTBID_CLEARING,
        WalletTransaction::REASON_POINTBID_SALE => self::ACCOUNT_POINTBID_CLEARING,
        WalletTransaction::REASON_POINTBID_COMMISSION => self::ACCOUNT_POINTBID_CLEARING,
        WalletTransaction::REASON_POINTBID_REFUND => self::ACCOUNT_POINTBID_CLEARING,
        WalletTransaction::REASON_POINTBID_SALE_REVERSAL => self::ACCOUNT_POINTBID_CLEARING,
        WalletTransaction::REASON_GATEWAY_CAPTURE => self::ACCOUNT_GATEWAY,
        WalletTransaction::REASON_MUSIC_TIP_OUT => self::ACCOUNT_ESCROW,
        WalletTransaction::REASON_MUSIC_TIP_IN => self::ACCOUNT_ESCROW,
        WalletTransaction::REASON_MUSIC_ROYALTY => self::ACCOUNT_PLATFORM_REVENUE,
        WalletTransaction::REASON_STAY_PAYMENT => self::ACCOUNT_BOOKING_CLEARING,
        WalletTransaction::REASON_STAY_REFUND => self::ACCOUNT_BOOKING_CLEARING,
        WalletTransaction::REASON_STAY_EARNING => self::ACCOUNT_BOOKING_CLEARING,
        WalletTransaction::REASON_STAY_FEE => self::ACCOUNT_PLATFORM_REVENUE,
        WalletTransaction::REASON_TICKET_PAYMENT => self::ACCOUNT_TICKET_CLEARING,
        WalletTransaction::REASON_TICKET_REFUND => self::ACCOUNT_TICKET_CLEARING,
        WalletTransaction::REASON_TICKET_EARNING => self::ACCOUNT_TICKET_CLEARING,
        WalletTransaction::REASON_TICKET_FEE => self::ACCOUNT_PLATFORM_REVENUE,
        WalletTransaction::REASON_DINING_PAYMENT => self::ACCOUNT_DINING_CLEARING,
        WalletTransaction::REASON_DINING_REFUND => self::ACCOUNT_DINING_CLEARING,
        WalletTransaction::REASON_DINING_EARNING => self::ACCOUNT_DINING_CLEARING,
        WalletTransaction::REASON_DINING_FEE => self::ACCOUNT_PLATFORM_REVENUE,
        WalletTransaction::REASON_CINEMA_PAYMENT => self::ACCOUNT_CINEMA_CLEARING,
        WalletTransaction::REASON_CINEMA_REFUND => self::ACCOUNT_CINEMA_CLEARING,
        WalletTransaction::REASON_CINEMA_EARNING => self::ACCOUNT_CINEMA_CLEARING,
        WalletTransaction::REASON_CINEMA_FEE => self::ACCOUNT_PLATFORM_REVENUE,
        WalletTransaction::REASON_TOUR_PAYMENT => self::ACCOUNT_TOUR_CLEARING,
        WalletTransaction::REASON_TOUR_REFUND => self::ACCOUNT_TOUR_CLEARING,
        WalletTransaction::REASON_TOUR_EARNING => self::ACCOUNT_TOUR_CLEARING,
        WalletTransaction::REASON_TOUR_FEE => self::ACCOUNT_PLATFORM_REVENUE,
        WalletTransaction::REASON_WELLNESS_PAYMENT => self::ACCOUNT_WELLNESS_CLEARING,
        WalletTransaction::REASON_WELLNESS_REFUND => self::ACCOUNT_WELLNESS_CLEARING,
        WalletTransaction::REASON_WELLNESS_EARNING => self::ACCOUNT_WELLNESS_CLEARING,
        WalletTransaction::REASON_WELLNESS_FEE => self::ACCOUNT_PLATFORM_REVENUE,
        WalletTransaction::REASON_FOUND_LOST_REWARD_ESCROW => self::ACCOUNT_FOUND_LOST_CLEARING,
        WalletTransaction::REASON_FOUND_LOST_REWARD_PAID => self::ACCOUNT_FOUND_LOST_CLEARING,
        WalletTransaction::REASON_FOUND_LOST_REWARD_REFUND => self::ACCOUNT_FOUND_LOST_CLEARING,
        WalletTransaction::REASON_AWARD_VOTE => self::ACCOUNT_AWARD_CLEARING,
        WalletTransaction::REASON_AWARD_VOTE_REFUND => self::ACCOUNT_AWARD_CLEARING,
        WalletTransaction::REASON_AWARD_EARNING => self::ACCOUNT_AWARD_CLEARING,
        WalletTransaction::REASON_AWARD_FEE => self::ACCOUNT_PLATFORM_REVENUE,
        WalletTransaction::REASON_SHORT_TIP_OUT => self::ACCOUNT_ESCROW,
        WalletTransaction::REASON_SHORT_TIP_IN => self::ACCOUNT_ESCROW,
        WalletTransaction::REASON_SHORT_PLAY_BONUS => self::ACCOUNT_PLATFORM_REVENUE,
        WalletTransaction::REASON_GIG_ESCROW => self::ACCOUNT_GIG_CLEARING,
        WalletTransaction::REASON_GIG_EARNING => self::ACCOUNT_GIG_CLEARING,
        WalletTransaction::REASON_GIG_REFUND => self::ACCOUNT_GIG_CLEARING,
        WalletTransaction::REASON_LEGAL_FEE_ESCROW => self::ACCOUNT_LEGAL_CLEARING,
        WalletTransaction::REASON_LEGAL_FEE_PAID => self::ACCOUNT_LEGAL_CLEARING,
        WalletTransaction::REASON_LEGAL_FEE_REFUND => self::ACCOUNT_LEGAL_CLEARING,
        // Storage rent is platform revenue in the same shape as a membership: the
        // platform pays the disk, the member pays the platform, nobody else is owed a leg.
        WalletTransaction::REASON_CLOUD_STORAGE => self::ACCOUNT_PLATFORM_REVENUE,
        WalletTransaction::REASON_CLOUD_STORAGE_RENEWAL => self::ACCOUNT_PLATFORM_REVENUE,
        WalletTransaction::REASON_CLOUD_STORAGE_REFUND => self::ACCOUNT_PLATFORM_REVENUE,
        // Diamonds are bought and never sold back, so the ATT arrives as platform revenue in the
        // same shape as a membership: the member pays the platform and nobody else is owed a leg.
        WalletTransaction::REASON_MATE_DIAMONDS => self::ACCOUNT_PLATFORM_REVENUE,
    ];

    public function __construct(
        private readonly PaymentService $payments,
        private readonly NotificationService $notifications,
    ) {}

    /**
     * The reason codes the ledger knows how to settle, so callers can validate a
     * movement before asking for one.
     *
     * @return list<string>
     */
    public static function ledgerReasons(): array
    {
        return array_keys(self::REASON_ACCOUNTS);
    }

    public function wallet(User $user): Wallet
    {
        return $user->wallet()->firstOrCreate([], [
            'type' => Wallet::TYPE_USER,
            'balance' => 0,
            'currency' => (string) config('atutu.wallet.currency', 'ATT'),
        ]);
    }

    public function system(string $code, ?string $currency = null): Wallet
    {
        $currency = $this->normalizeCurrency($currency ?? (string) config('atutu.wallet.currency', 'ATT'));

        return Wallet::query()->firstOrCreate(
            ['code' => $this->systemAccountCode($code, $currency)],
            [
                'type' => Wallet::TYPE_SYSTEM,
                'name' => $this->systemAccountName($code),
                'balance' => 0,
                'currency' => $currency,
            ],
        );
    }

    /**
     * Per-provider gateway clearing account (e.g. gateway:wave). Additive: the
     * legacy "gateway" account stays for manual and mock settlements.
     */
    public function gatewayAccount(string $provider, ?string $currency = null): Wallet
    {
        $provider = strtolower(trim($provider));

        if (! preg_match('/^[a-z0-9_]+$/', $provider)) {
            throw new InvalidArgumentException("Invalid payment provider [{$provider}].");
        }

        return $this->system(self::ACCOUNT_GATEWAY.':'.$provider, $currency);
    }

    private function normalizeCurrency(string $currency): string
    {
        $currency = strtoupper(trim($currency));

        if (preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            throw new InvalidArgumentException("Invalid ledger currency [{$currency}].");
        }

        return $currency;
    }

    /**
     * The base currency keeps legacy account codes; other markets get their own
     * per-currency clearing accounts so balances never mix.
     */
    private function systemAccountCode(string $code, string $currency): string
    {
        $base = strtoupper((string) config('markets.base_currency', 'ATT'));

        return $currency === $base ? $code : $code.':'.$currency;
    }

    private function systemAccountName(string $code): string
    {
        if (isset(self::SYSTEM_ACCOUNTS[$code])) {
            return self::SYSTEM_ACCOUNTS[$code];
        }

        if (preg_match('/^'.self::ACCOUNT_GATEWAY.':([a-z0-9_]+)$/', $code, $matches)) {
            return self::SYSTEM_ACCOUNTS[self::ACCOUNT_GATEWAY].' ('.ucfirst($matches[1]).')';
        }

        throw new InvalidArgumentException("Unknown ledger account [{$code}].");
    }

    /**
     * @return array{balance: int, currency: string}
     */
    public function summary(User $user): array
    {
        $wallet = $this->wallet($user);

        return [
            'balance' => (int) $wallet->balance,
            'currency' => (string) $wallet->currency,
        ];
    }

    public function minimumBalance(): int
    {
        return max(0, (int) config('atutu.wallet.min_balance', 0));
    }

    public function accountNumber(User|Wallet $subject): string
    {
        $wallet = $subject instanceof User ? $this->wallet($subject) : $subject;

        return (string) $wallet->account_number;
    }

    public function userForAccountNumber(string $value): ?User
    {
        if (! Wallet::isAccountNumber($value)) {
            return null;
        }

        return Wallet::query()
            ->where('account_number', Wallet::normalizeAccountNumber($value))
            ->where('type', Wallet::TYPE_USER)
            ->first()
            ?->user;
    }

    /**
     * @return array<string, mixed>
     */
    public function account(User $user): array
    {
        $wallet = $this->wallet($user);

        return [
            'number' => $this->accountNumber($wallet),
            'currency' => (string) $wallet->currency,
            'status' => (string) ($wallet->status ?? Wallet::STATUS_ACTIVE),
            'restricted' => $wallet->isRestricted(),
            'restriction_reason' => $wallet->restriction_reason,
            'opened_at' => optional($wallet->created_at)->toIso8601String(),
        ];
    }

    /**
     * Dashboard aggregates for the wallet mini app.
     *
     * @return array<string, mixed>
     */
    public function overview(User $user): array
    {
        $wallet = $this->wallet($user);
        $balance = (int) $wallet->balance;
        $reserve = $this->minimumBalance();

        $pendingDeposits = (int) $user->payments()
            ->where('gateway', 'manual')
            ->where('status', Payment::STATUS_PENDING)
            ->sum('amount');

        $pendingWithdrawals = (int) WalletWithdrawal::query()
            ->where('user_id', $user->id)
            ->where('status', WalletWithdrawal::STATUS_PENDING)
            ->sum('amount');

        $pendingTransfers = (int) WalletTransfer::query()
            ->where('sender_id', $user->id)
            ->where('status', WalletTransfer::STATUS_PENDING)
            ->sum('amount');

        $totalDeposits = (int) WalletTransaction::query()
            ->where('wallet_id', $wallet->id)
            ->where('reason', WalletTransaction::REASON_TOPUP)
            ->where('type', WalletTransaction::TYPE_CREDIT)
            ->sum('amount');

        $totalWithdrawals = (int) WalletWithdrawal::query()
            ->where('user_id', $user->id)
            ->where('status', WalletWithdrawal::STATUS_SUCCEEDED)
            ->sum('amount');

        $activity = $this->monthlyActivity($wallet);

        return [
            'balance' => $balance,
            'available_balance' => max(0, $balance - $reserve),
            'withdrawable' => max(0, $balance - $reserve),
            'reserved_balance' => min($balance, $reserve),
            'currency' => (string) $wallet->currency,
            'min_balance' => $reserve,
            'status' => (string) ($wallet->status ?? Wallet::STATUS_ACTIVE),
            'restricted' => $wallet->isRestricted(),
            'restriction_reason' => $wallet->restriction_reason,
            'pending_deposits' => $pendingDeposits,
            'pending_withdrawals' => $pendingWithdrawals,
            'pending_transfers' => $pendingTransfers,
            'pending_total' => $pendingDeposits + $pendingWithdrawals + $pendingTransfers,
            'total_deposits' => $totalDeposits,
            'total_withdrawals' => $totalWithdrawals,
            'statistics' => $activity,
            'account' => $this->account($user),
            'pin_set' => $user->hasWalletPin(),
            'methods_count' => PaymentMethod::query()
                ->where('user_id', $user->id)
                ->where('status', PaymentMethod::STATUS_ACTIVE)
                ->count(),
            'recent' => WalletTransaction::query()
                ->with('reference')
                ->where('wallet_id', $wallet->id)
                ->latest('id')
                ->limit(5)
                ->get(),
        ];
    }

    /**
     * @return array{months: list<array{month: string, in: int, out: int}>, total_in: int, total_out: int}
     */
    private function monthlyActivity(Wallet $wallet): array
    {
        $start = now()->subMonths(5)->startOfMonth();

        $buckets = [];

        foreach (range(5, 0) as $offset) {
            $month = now()->subMonths($offset)->format('Y-m');
            $buckets[$month] = ['month' => $month, 'in' => 0, 'out' => 0];
        }

        WalletTransaction::query()
            ->where('wallet_id', $wallet->id)
            ->where('created_at', '>=', $start)
            ->get(['type', 'amount', 'created_at'])
            ->each(function (WalletTransaction $entry) use (&$buckets): void {
                $month = optional($entry->created_at)->format('Y-m');

                if ($month === null || ! isset($buckets[$month])) {
                    return;
                }

                $column = $entry->type === WalletTransaction::TYPE_CREDIT ? 'in' : 'out';
                $buckets[$month][$column] += (int) $entry->amount;
            });

        $months = array_values($buckets);

        return [
            'months' => $months,
            'total_in' => array_sum(array_column($months, 'in')),
            'total_out' => array_sum(array_column($months, 'out')),
        ];
    }

    public function withdrawalFee(int $amount): int
    {
        return $this->configuredFee('withdraw', $amount);
    }

    public function transferFee(int $amount): int
    {
        return $this->configuredFee('transfer', $amount);
    }

    private function configuredFee(string $kind, int $amount): int
    {
        $flat = max(0, (int) config("atutu.wallet.{$kind}_fee_flat", 0));
        $basisPoints = max(0, (int) config("atutu.wallet.{$kind}_fee_bps", 0));

        $fee = $flat + intdiv(max(0, $amount) * $basisPoints, 10000);

        return min($fee, max(0, $amount));
    }

    /**
     * @return array<string, mixed>
     */
    public function withdrawalQuote(User $user, PaymentMethod $method, int $amount): array
    {
        $wallet = $this->wallet($user);
        $reserve = $this->minimumBalance();
        $fee = $this->withdrawalFee($amount);

        return [
            'amount' => $amount,
            'fee' => $fee,
            'net_amount' => max(0, $amount - $fee),
            'currency' => (string) $wallet->currency,
            'balance' => (int) $wallet->balance,
            'reserved_balance' => $reserve,
            'available_balance' => max(0, (int) $wallet->balance - $reserve),
            'min_amount' => max(1, (int) config('atutu.wallet.withdraw_min', 1000)),
            'max_amount' => max(1, (int) config('atutu.wallet.withdraw_max', 5000000)),
            'payment_method' => [
                'id' => $method->id,
                'type' => $method->type,
                'label' => $method->label(),
            ],
        ];
    }

    public function freeze(User $user, ?string $reason = null): Wallet
    {
        $wallet = $this->wallet($user);

        $wallet->forceFill([
            'status' => Wallet::STATUS_FROZEN,
            'restricted_at' => now(),
            'restriction_reason' => $reason,
        ])->save();

        return $wallet;
    }

    public function unfreeze(User $user): Wallet
    {
        $wallet = $this->wallet($user);

        $wallet->forceFill([
            'status' => Wallet::STATUS_ACTIVE,
            'restricted_at' => null,
            'restriction_reason' => null,
        ])->save();

        return $wallet;
    }

    public function depositReference(): string
    {
        return 'DEP-'.now()->format('ymd').'-'.strtoupper(Str::random(6));
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    public function credit(
        User $user,
        int $amount,
        string $reason,
        ?Model $reference = null,
        ?string $description = null,
        array $metadata = [],
        ?Wallet $counterparty = null,
    ): WalletTransaction {
        return $this->apply(
            $user,
            WalletTransaction::TYPE_CREDIT,
            $amount,
            $reason,
            $reference,
            $description,
            $metadata,
            false,
            $counterparty,
        );
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    public function debit(
        User $user,
        int $amount,
        string $reason,
        ?Model $reference = null,
        ?string $description = null,
        array $metadata = [],
        bool $allowNegative = false,
        ?Wallet $counterparty = null,
    ): WalletTransaction {
        return $this->apply(
            $user,
            WalletTransaction::TYPE_DEBIT,
            $amount,
            $reason,
            $reference,
            $description,
            $metadata,
            $allowNegative,
            $counterparty,
        );
    }

    /**
     * Move money between two user wallets without a system account in between.
     *
     * @param  array<string, mixed>  $outMetadata
     * @param  array<string, mixed>  $inMetadata
     * @return array{0: WalletTransaction, 1: WalletTransaction}
     */
    public function transferBetween(
        User $from,
        User $to,
        int $amount,
        string $outReason,
        string $inReason,
        ?Model $reference = null,
        ?string $outDescription = null,
        ?string $inDescription = null,
        array $outMetadata = [],
        array $inMetadata = [],
        int $fee = 0,
    ): array {
        if ($amount <= 0) {
            throw ValidationException::withMessages([
                'amount' => ['The amount must be greater than zero.'],
            ]);
        }

        $fee = max(0, $fee);
        $fromWallet = $this->wallet($from);
        $toWallet = $this->wallet($to);

        if ($fromWallet->is($toWallet)) {
            throw new InvalidArgumentException('Cannot transfer to the same wallet.');
        }

        $this->assertSameCurrency($fromWallet, $toWallet);

        $platform = $fee > 0 ? $this->system(self::ACCOUNT_PLATFORM_REVENUE, (string) $fromWallet->currency) : null;

        return DB::transaction(function () use (
            $from,
            $to,
            $fromWallet,
            $toWallet,
            $amount,
            $fee,
            $platform,
            $outReason,
            $inReason,
            $reference,
            $outDescription,
            $inDescription,
            $outMetadata,
            $inMetadata,
        ): array {
            $ids = [$fromWallet->id, $toWallet->id];

            if ($platform !== null) {
                $ids[] = $platform->id;
            }

            $locked = $this->lockWallets($ids);
            $fromWallet = $locked[$fromWallet->id];
            $toWallet = $locked[$toWallet->id];
            $platform = $platform === null ? null : $locked[$platform->id];

            $this->assertWalletCanDebit($fromWallet);

            if ($fromWallet->type !== Wallet::TYPE_SYSTEM) {
                $reserve = $this->minimumBalance();
                $available = max(0, (int) $fromWallet->balance - $reserve);

                if ($amount + $fee > $available) {
                    throw $this->reserveViolation($available, $reserve);
                }
            }

            if ($fromWallet->balance < $amount + $fee) {
                throw ValidationException::withMessages([
                    'wallet' => ['Insufficient wallet balance.'],
                ]);
            }

            $fromWallet->balance -= $amount + $fee;
            $toWallet->balance += $amount;
            $fromWallet->save();
            $toWallet->save();

            $entryGroup = (string) Str::ulid();

            $out = $fromWallet->transactions()->create([
                'user_id' => $from->id,
                'currency' => $fromWallet->currency,
                'entry_group' => $entryGroup,
                'counterparty_wallet_id' => $toWallet->id,
                'type' => WalletTransaction::TYPE_DEBIT,
                'reason' => $outReason,
                'amount' => $amount,
                'balance_after' => $fromWallet->balance,
                'reference_type' => $reference?->getMorphClass(),
                'reference_id' => $reference?->getKey(),
                'description' => $outDescription,
                'metadata' => $outMetadata === [] ? null : $outMetadata,
            ]);

            $in = $toWallet->transactions()->create([
                'user_id' => $to->id,
                'currency' => $toWallet->currency,
                'entry_group' => $entryGroup,
                'counterparty_wallet_id' => $fromWallet->id,
                'type' => WalletTransaction::TYPE_CREDIT,
                'reason' => $inReason,
                'amount' => $amount,
                'balance_after' => $toWallet->balance,
                'reference_type' => $reference?->getMorphClass(),
                'reference_id' => $reference?->getKey(),
                'description' => $inDescription,
                'metadata' => $inMetadata === [] ? null : $inMetadata,
            ]);

            if ($fee > 0 && $platform !== null) {
                $platform->balance += $fee;
                $platform->save();

                $feeGroup = (string) Str::ulid();

                $fromWallet->transactions()->create([
                    'user_id' => $from->id,
                    'currency' => $fromWallet->currency,
                    'entry_group' => $feeGroup,
                    'counterparty_wallet_id' => $platform->id,
                    'type' => WalletTransaction::TYPE_DEBIT,
                    'reason' => WalletTransaction::REASON_PLATFORM_FEE,
                    'amount' => $fee,
                    'balance_after' => $fromWallet->balance,
                    'reference_type' => $reference?->getMorphClass(),
                    'reference_id' => $reference?->getKey(),
                    'description' => 'Transfer fee',
                    'metadata' => ['fee' => true],
                ]);

                $platform->transactions()->create([
                    'user_id' => null,
                    'currency' => $platform->currency,
                    'entry_group' => $feeGroup,
                    'counterparty_wallet_id' => $fromWallet->id,
                    'type' => WalletTransaction::TYPE_CREDIT,
                    'reason' => WalletTransaction::REASON_PLATFORM_FEE,
                    'amount' => $fee,
                    'balance_after' => $platform->balance,
                    'reference_type' => $reference?->getMorphClass(),
                    'reference_id' => $reference?->getKey(),
                    'description' => 'Transfer fee',
                    'metadata' => ['fee' => true],
                ]);
            }

            return [$out, $in];
        });
    }

    /**
     * Move the platform's commission from shop clearing into platform revenue.
     *
     * @param  array<string, mixed>  $metadata
     */
    public function recordPlatformFee(
        int $amount,
        ?Model $reference = null,
        ?string $description = null,
        array $metadata = [],
    ): void {
        if ($amount <= 0) {
            return;
        }

        $this->moveBetweenSystemAccounts(
            self::ACCOUNT_SHOP_CLEARING,
            self::ACCOUNT_PLATFORM_REVENUE,
            $amount,
            WalletTransaction::REASON_PLATFORM_FEE,
            $reference,
            $description,
            $metadata,
        );
    }

    /**
     * Move the platform's share of a course sale out of course clearing.
     *
     * @param  array<string, mixed>  $metadata
     */
    public function recordCourseFee(
        int $amount,
        ?Model $reference = null,
        ?string $description = null,
        array $metadata = [],
    ): void {
        if ($amount <= 0) {
            return;
        }

        $this->moveBetweenSystemAccounts(
            self::ACCOUNT_COURSE_CLEARING,
            self::ACCOUNT_PLATFORM_REVENUE,
            $amount,
            WalletTransaction::REASON_COURSE_FEE,
            $reference,
            $description,
            $metadata,
        );
    }

    /**
     * Move the platform's share of a taxi fare out of taxi clearing.
     *
     * @param  array<string, mixed>  $metadata
     */
    public function recordTaxiFee(
        int $amount,
        ?Model $reference = null,
        ?string $description = null,
        array $metadata = [],
    ): void {
        if ($amount <= 0) {
            return;
        }

        $this->moveBetweenSystemAccounts(
            self::ACCOUNT_TAXI_CLEARING,
            self::ACCOUNT_PLATFORM_REVENUE,
            $amount,
            WalletTransaction::REASON_TAXI_FEE,
            $reference,
            $description,
            $metadata,
        );
    }

    /**
     * Move the platform's share of a stay out of booking clearing.
     *
     * @param  array<string, mixed>  $metadata
     */
    public function recordStayFee(
        int $amount,
        ?Model $reference = null,
        ?string $description = null,
        array $metadata = [],
    ): void {
        if ($amount <= 0) {
            return;
        }

        $this->moveBetweenSystemAccounts(
            self::ACCOUNT_BOOKING_CLEARING,
            self::ACCOUNT_PLATFORM_REVENUE,
            $amount,
            WalletTransaction::REASON_STAY_FEE,
            $reference,
            $description,
            $metadata,
        );
    }

    /**
     * Recognise the whole stay value as platform revenue when the platform
     * itself operates the property (no provider account to pay out).
     *
     * @param  array<string, mixed>  $metadata
     */
    public function recordStayRevenue(
        int $amount,
        ?Model $reference = null,
        ?string $description = null,
        array $metadata = [],
    ): void {
        if ($amount <= 0) {
            return;
        }

        $this->moveBetweenSystemAccounts(
            self::ACCOUNT_BOOKING_CLEARING,
            self::ACCOUNT_PLATFORM_REVENUE,
            $amount,
            WalletTransaction::REASON_STAY_EARNING,
            $reference,
            $description,
            $metadata,
        );
    }

    /**
     * Move the platform's share of ticket sales out of ticket clearing.
     *
     * @param  array<string, mixed>  $metadata
     */
    public function recordTicketFee(
        int $amount,
        ?Model $reference = null,
        ?string $description = null,
        array $metadata = [],
    ): void {
        if ($amount <= 0) {
            return;
        }

        $this->moveBetweenSystemAccounts(
            self::ACCOUNT_TICKET_CLEARING,
            self::ACCOUNT_PLATFORM_REVENUE,
            $amount,
            WalletTransaction::REASON_TICKET_FEE,
            $reference,
            $description,
            $metadata,
        );
    }

    /**
     * Recognise the whole ticket value as platform revenue when the platform
     * runs the event (no organizer account to pay out).
     *
     * @param  array<string, mixed>  $metadata
     */
    public function recordTicketRevenue(
        int $amount,
        ?Model $reference = null,
        ?string $description = null,
        array $metadata = [],
    ): void {
        if ($amount <= 0) {
            return;
        }

        $this->moveBetweenSystemAccounts(
            self::ACCOUNT_TICKET_CLEARING,
            self::ACCOUNT_PLATFORM_REVENUE,
            $amount,
            WalletTransaction::REASON_TICKET_EARNING,
            $reference,
            $description,
            $metadata,
        );
    }

    /**
     * Take the platform's cut of boosted-vote revenue once a ceremony settles.
     *
     * @param  array<string, mixed>  $metadata
     */
    public function recordAwardFee(
        int $amount,
        ?Model $reference = null,
        ?string $description = null,
        array $metadata = [],
    ): void {
        $this->moveBetweenSystemAccounts(
            self::ACCOUNT_AWARD_CLEARING,
            self::ACCOUNT_PLATFORM_REVENUE,
            $amount,
            WalletTransaction::REASON_AWARD_FEE,
            $reference,
            $description,
            $metadata,
        );
    }

    /**
     * Recognise the whole boost take as platform revenue when no organizer account
     * exists to pay out.
     *
     * @param  array<string, mixed>  $metadata
     */
    public function recordAwardRevenue(
        int $amount,
        ?Model $reference = null,
        ?string $description = null,
        array $metadata = [],
    ): void {
        if ($amount <= 0) {
            return;
        }

        $this->moveBetweenSystemAccounts(
            self::ACCOUNT_AWARD_CLEARING,
            self::ACCOUNT_PLATFORM_REVENUE,
            $amount,
            WalletTransaction::REASON_AWARD_EARNING,
            $reference,
            $description,
            $metadata,
        );
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    public function recordDiningFee(int $amount, ?Model $reference = null, ?string $description = null, array $metadata = []): void
    {
        $this->recordClearingFee(self::ACCOUNT_DINING_CLEARING, WalletTransaction::REASON_DINING_FEE, $amount, $reference, $description, $metadata);
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    public function recordDiningRevenue(int $amount, ?Model $reference = null, ?string $description = null, array $metadata = []): void
    {
        $this->recordClearingRevenue(self::ACCOUNT_DINING_CLEARING, WalletTransaction::REASON_DINING_EARNING, $amount, $reference, $description, $metadata);
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    public function recordCinemaFee(int $amount, ?Model $reference = null, ?string $description = null, array $metadata = []): void
    {
        $this->recordClearingFee(self::ACCOUNT_CINEMA_CLEARING, WalletTransaction::REASON_CINEMA_FEE, $amount, $reference, $description, $metadata);
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    public function recordCinemaRevenue(int $amount, ?Model $reference = null, ?string $description = null, array $metadata = []): void
    {
        $this->recordClearingRevenue(self::ACCOUNT_CINEMA_CLEARING, WalletTransaction::REASON_CINEMA_EARNING, $amount, $reference, $description, $metadata);
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    public function recordTourFee(int $amount, ?Model $reference = null, ?string $description = null, array $metadata = []): void
    {
        $this->recordClearingFee(self::ACCOUNT_TOUR_CLEARING, WalletTransaction::REASON_TOUR_FEE, $amount, $reference, $description, $metadata);
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    public function recordTourRevenue(int $amount, ?Model $reference = null, ?string $description = null, array $metadata = []): void
    {
        $this->recordClearingRevenue(self::ACCOUNT_TOUR_CLEARING, WalletTransaction::REASON_TOUR_EARNING, $amount, $reference, $description, $metadata);
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    public function recordWellnessFee(int $amount, ?Model $reference = null, ?string $description = null, array $metadata = []): void
    {
        $this->recordClearingFee(self::ACCOUNT_WELLNESS_CLEARING, WalletTransaction::REASON_WELLNESS_FEE, $amount, $reference, $description, $metadata);
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    public function recordWellnessRevenue(int $amount, ?Model $reference = null, ?string $description = null, array $metadata = []): void
    {
        $this->recordClearingRevenue(self::ACCOUNT_WELLNESS_CLEARING, WalletTransaction::REASON_WELLNESS_EARNING, $amount, $reference, $description, $metadata);
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function recordClearingFee(string $account, string $reason, int $amount, ?Model $reference, ?string $description, array $metadata): void
    {
        if ($amount <= 0) {
            return;
        }

        $this->moveBetweenSystemAccounts(
            $account,
            self::ACCOUNT_PLATFORM_REVENUE,
            $amount,
            $reason,
            $reference,
            $description,
            $metadata,
        );
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function recordClearingRevenue(string $account, string $reason, int $amount, ?Model $reference, ?string $description, array $metadata): void
    {
        if ($amount <= 0) {
            return;
        }

        $this->moveBetweenSystemAccounts(
            $account,
            self::ACCOUNT_PLATFORM_REVENUE,
            $amount,
            $reason,
            $reference,
            $description,
            $metadata,
        );
    }

    /**
     * Move the platform's share of a HireMe job out of HireMe clearing.
     *
     * @param  array<string, mixed>  $metadata
     */
    public function recordHireFee(
        int $amount,
        ?Model $reference = null,
        ?string $description = null,
        array $metadata = [],
    ): void {
        if ($amount <= 0) {
            return;
        }

        $this->moveBetweenSystemAccounts(
            self::ACCOUNT_HIRE_CLEARING,
            self::ACCOUNT_PLATFORM_REVENUE,
            $amount,
            WalletTransaction::REASON_HIRE_COMMISSION,
            $reference,
            $description,
            $metadata,
        );
    }

    /**
     * Move the platform's commission out of trade clearing after a release.
     *
     * @param  array<string, mixed>  $metadata
     */
    public function recordTradeCommission(
        int $amount,
        ?Model $reference = null,
        ?string $description = null,
        array $metadata = [],
    ): void {
        if ($amount <= 0) {
            return;
        }

        $this->moveBetweenSystemAccounts(
            self::ACCOUNT_TRADE_CLEARING,
            self::ACCOUNT_PLATFORM_REVENUE,
            $amount,
            WalletTransaction::REASON_TRADE_COMMISSION,
            $reference,
            $description,
            $metadata,
        );
    }

    /**
     * Record a hosted provider capture into the module's clearing account, so
     * the subsequent seller payout and commission legs net that account to
     * zero and the provider clearing account carries the outflow.
     *
     * @param  array<string, mixed>  $metadata
     */
    public function recordGatewayCapture(
        string $provider,
        string $clearingAccount,
        int $amount,
        ?Model $reference = null,
        ?string $description = null,
        array $metadata = [],
    ): void {
        if ($amount <= 0) {
            return;
        }

        $this->moveBetweenSystemAccounts(
            self::ACCOUNT_GATEWAY.':'.strtolower(trim($provider)),
            $clearingAccount,
            $amount,
            WalletTransaction::REASON_GATEWAY_CAPTURE,
            $reference,
            $description,
            $metadata,
        );
    }

    /**
     * Move the platform's commission out of PointBid private-sale clearing.
     *
     * @param  array<string, mixed>  $metadata
     */
    public function recordPointBidCommission(
        int $amount,
        ?Model $reference = null,
        ?string $description = null,
        array $metadata = [],
    ): void {
        if ($amount <= 0) {
            return;
        }

        $this->moveBetweenSystemAccounts(
            self::ACCOUNT_POINTBID_CLEARING,
            self::ACCOUNT_PLATFORM_REVENUE,
            $amount,
            WalletTransaction::REASON_POINTBID_COMMISSION,
            $reference,
            $description,
            $metadata,
        );
    }

    /**
     * Hand a PointBid commission back to clearing so a refunded sale can make
     * the buyer whole.
     *
     * @param  array<string, mixed>  $metadata
     */
    public function reversePointBidCommission(
        int $amount,
        ?Model $reference = null,
        ?string $description = null,
        array $metadata = [],
    ): void {
        if ($amount <= 0) {
            return;
        }

        $this->moveBetweenSystemAccounts(
            self::ACCOUNT_PLATFORM_REVENUE,
            self::ACCOUNT_POINTBID_CLEARING,
            $amount,
            WalletTransaction::REASON_POINTBID_COMMISSION,
            $reference,
            $description,
            $metadata,
        );
    }

    /**
     * Put a previously recorded platform fee back into shop clearing.
     *
     * @param  array<string, mixed>  $metadata
     */
    public function reversePlatformFee(
        int $amount,
        ?Model $reference = null,
        ?string $description = null,
        array $metadata = [],
    ): void {
        if ($amount <= 0) {
            return;
        }

        $platform = $this->system(self::ACCOUNT_PLATFORM_REVENUE);

        $recorded = (int) WalletTransaction::query()
            ->where('wallet_id', $platform->id)
            ->where('reason', WalletTransaction::REASON_PLATFORM_FEE)
            ->where('reference_type', $reference?->getMorphClass())
            ->where('reference_id', $reference?->getKey())
            ->sum('amount');

        $reversed = (int) WalletTransaction::query()
            ->where('wallet_id', $platform->id)
            ->where('reason', WalletTransaction::REASON_PLATFORM_FEE_REVERSAL)
            ->where('reference_type', $reference?->getMorphClass())
            ->where('reference_id', $reference?->getKey())
            ->sum('amount');

        $available = $recorded - $reversed;

        if ($available <= 0) {
            return;
        }

        $this->moveBetweenSystemAccounts(
            self::ACCOUNT_PLATFORM_REVENUE,
            self::ACCOUNT_SHOP_CLEARING,
            min($amount, $available),
            WalletTransaction::REASON_PLATFORM_FEE_REVERSAL,
            $reference,
            $description,
            $metadata,
        );
    }

    /**
     * @return array{0: Payment, 1: WalletTransaction}
     */
    public function topUp(User $user, PaymentMethod $method, int $amount): array
    {
        $this->assertTopUpAmount($amount);

        if ($method->type !== PaymentMethod::TYPE_CARD) {
            throw ValidationException::withMessages([
                'payment_method_id' => ['Use the receipt flow for mobile wallet and bank top-ups.'],
            ]);
        }

        $payment = $this->payments->charge(
            $user,
            $method,
            $amount,
            'Wallet top-up',
            null,
            ['purpose' => 'wallet_topup'],
        );

        if (! $payment->isSucceeded()) {
            throw ValidationException::withMessages([
                'payment_method_id' => [
                    $payment->failure_reason ?? 'The top-up payment was declined.',
                ],
            ]);
        }

        $transaction = $this->credit(
            $user,
            $amount,
            WalletTransaction::REASON_TOPUP,
            $payment,
            'Wallet top-up',
        );

        $this->notifications->notify(
            $user,
            'wallet.topup',
            'Top-up successful',
            Money::format($amount, $payment->currency).' was added to your wallet.',
            [
                'payment_id' => $payment->id,
                'wallet_transaction_id' => $transaction->id,
                'amount' => $amount,
                'currency' => $payment->currency,
            ],
        );

        return [$payment, $transaction];
    }

    /**
     * Record a bank or mobile wallet top-up that an administrator must approve.
     */
    /**
     * @param  array<string, mixed>  $metadata
     */
    public function submitManualTopUp(
        User $user,
        ?PaymentMethod $method,
        int $amount,
        string $receiptPath,
        array $metadata = [],
    ): Payment {
        $this->assertTopUpAmount($amount);

        if ($method !== null) {
            if (! $method->isActive() || $method->user_id !== $user->id) {
                throw ValidationException::withMessages([
                    'payment_method_id' => ['Choose an approved payment method that belongs to you.'],
                ]);
            }

            if (! PaymentMethod::requiresReview($method->type)) {
                throw ValidationException::withMessages([
                    'payment_method_id' => ['Card top-ups settle instantly.'],
                ]);
            }
        }

        $payment = Payment::query()->create([
            'user_id' => $user->id,
            'payment_method_id' => $method?->id,
            'gateway' => 'manual',
            'reference' => $this->depositReference(),
            'receipt_path' => $receiptPath,
            'amount' => $amount,
            'currency' => (string) config('atutu.payments.currency', 'ATT'),
            'status' => Payment::STATUS_PENDING,
            'description' => 'Wallet top-up awaiting approval',
            'metadata' => array_merge(['purpose' => 'wallet_topup'], $metadata),
        ]);

        $this->notifications->notify(
            $user,
            'wallet.topup_pending',
            'Top-up submitted',
            'We received your receipt and will review the top-up shortly.',
            [
                'payment_id' => $payment->id,
                'amount' => $amount,
                'currency' => $payment->currency,
            ],
        );

        return $payment;
    }

    public function cancelTopUp(User $user, Payment $payment): Payment
    {
        if ($payment->user_id !== $user->id) {
            abort(403, 'This deposit belongs to someone else.');
        }

        $cancelled = DB::transaction(function () use ($payment): Payment {
            /** @var Payment $locked */
            $locked = Payment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();

            if (! $locked->isManual() || ! $locked->isPending()) {
                throw ValidationException::withMessages([
                    'deposit' => ['Only pending deposits can be cancelled.'],
                ]);
            }

            $locked->forceFill([
                'status' => Payment::STATUS_CANCELLED,
                'cancelled_at' => now(),
            ])->save();

            return $locked;
        });

        $this->notifications->notify(
            $user,
            'wallet.topup_cancelled',
            'Deposit cancelled',
            'Your deposit request '.$cancelled->reference.' was cancelled.',
            [
                'payment_id' => $cancelled->id,
                'reference' => $cancelled->reference,
                'amount' => (int) $cancelled->amount,
            ],
        );

        return $cancelled;
    }

    public function approveTopUp(Payment $payment, User $reviewer): WalletTransaction
    {
        if (! $payment->isManual() || ! $payment->isPending()) {
            throw ValidationException::withMessages([
                'payment' => ['Only pending manual top-ups can be approved.'],
            ]);
        }

        $transaction = DB::transaction(function () use ($payment, $reviewer): WalletTransaction {
            /** @var Payment $locked */
            $locked = Payment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();

            if (! $locked->isManual() || ! $locked->isPending()) {
                throw ValidationException::withMessages([
                    'payment' => ['This top-up has already been reviewed.'],
                ]);
            }

            $locked->forceFill([
                'status' => Payment::STATUS_SUCCEEDED,
                'reviewed_at' => now(),
                'reviewed_by' => $reviewer->id,
                'paid_at' => now(),
            ])->save();

            return $this->credit(
                $locked->user,
                (int) $locked->amount,
                WalletTransaction::REASON_TOPUP,
                $locked,
                'Wallet top-up',
                ['receipt_path' => $locked->receipt_path],
            );
        });

        $this->notifications->notify(
            $payment->user,
            'wallet.topup_approved',
            'Top-up approved',
            Money::format((int) $payment->amount, $payment->currency).' was added to your wallet.',
            [
                'payment_id' => $payment->id,
                'wallet_transaction_id' => $transaction->id,
                'amount' => (int) $payment->amount,
                'currency' => $payment->currency,
            ],
        );

        return $transaction;
    }

    public function rejectTopUp(Payment $payment, User $reviewer, string $reason): void
    {
        if (! $payment->isManual() || ! $payment->isPending()) {
            throw ValidationException::withMessages([
                'payment' => ['Only pending manual top-ups can be rejected.'],
            ]);
        }

        DB::transaction(function () use ($payment, $reviewer, $reason): void {
            /** @var Payment $locked */
            $locked = Payment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();

            if (! $locked->isManual() || ! $locked->isPending()) {
                throw ValidationException::withMessages([
                    'payment' => ['This top-up has already been reviewed.'],
                ]);
            }

            $locked->forceFill([
                'status' => Payment::STATUS_FAILED,
                'failure_reason' => $reason,
                'review_note' => $reason,
                'reviewed_at' => now(),
                'reviewed_by' => $reviewer->id,
            ])->save();
        });

        $this->notifications->notify(
            $payment->user,
            'wallet.topup_rejected',
            'Top-up rejected',
            $reason !== '' ? $reason : 'Your top-up receipt could not be approved.',
            [
                'payment_id' => $payment->id,
                'amount' => (int) $payment->amount,
                'currency' => $payment->currency,
            ],
        );
    }

    public function approveWithdrawal(WalletWithdrawal $withdrawal, User $reviewer): void
    {
        if (! $withdrawal->isPending()) {
            throw ValidationException::withMessages([
                'withdrawal' => ['Only pending withdrawals can be approved.'],
            ]);
        }

        $approved = DB::transaction(function () use ($withdrawal, $reviewer): WalletWithdrawal {
            /** @var WalletWithdrawal $locked */
            $locked = WalletWithdrawal::query()->whereKey($withdrawal->id)->lockForUpdate()->firstOrFail();

            if (! $locked->isPending()) {
                throw ValidationException::withMessages([
                    'withdrawal' => ['This withdrawal has already been reviewed.'],
                ]);
            }

            $locked->forceFill([
                'status' => WalletWithdrawal::STATUS_SUCCEEDED,
                'gateway_reference' => 'manualpayout_'.Str::random(24),
                'net_amount' => (int) $locked->amount - (int) $locked->fee,
                'processed_at' => now(),
                'reviewed_at' => now(),
                'reviewed_by' => $reviewer->id,
            ])->save();

            if ((int) $locked->fee > 0) {
                $this->moveBetweenSystemAccounts(
                    self::ACCOUNT_GATEWAY,
                    self::ACCOUNT_PLATFORM_REVENUE,
                    (int) $locked->fee,
                    WalletTransaction::REASON_PLATFORM_FEE,
                    $locked,
                    'Withdrawal fee',
                );
            }

            return $locked;
        });

        $this->notifications->notify(
            $approved->user,
            'wallet.withdrawal_completed',
            'Withdrawal completed',
            Money::format((int) $approved->net_amount, (string) config('atutu.wallet.currency', 'ATT')).' was sent to your payout account.',
            [
                'withdrawal_id' => $approved->id,
                'amount' => (int) $approved->amount,
                'fee' => (int) $approved->fee,
                'net_amount' => (int) $approved->net_amount,
            ],
        );
    }

    public function rejectWithdrawal(
        WalletWithdrawal $withdrawal,
        User $reviewer,
        string $reason,
    ): void {
        if (! $withdrawal->isPending()) {
            throw ValidationException::withMessages([
                'withdrawal' => ['Only pending withdrawals can be rejected.'],
            ]);
        }

        DB::transaction(function () use ($withdrawal, $reviewer, $reason): void {
            /** @var WalletWithdrawal $locked */
            $locked = WalletWithdrawal::query()->whereKey($withdrawal->id)->lockForUpdate()->firstOrFail();

            if (! $locked->isPending()) {
                throw ValidationException::withMessages([
                    'withdrawal' => ['This withdrawal has already been reviewed.'],
                ]);
            }

            $locked->forceFill([
                'status' => WalletWithdrawal::STATUS_FAILED,
                'failure_reason' => $reason,
                'review_note' => $reason,
                'reviewed_at' => now(),
                'reviewed_by' => $reviewer->id,
            ])->save();

            $this->credit(
                $locked->user,
                (int) $locked->amount,
                WalletTransaction::REASON_PAYOUT_REFUND,
                $locked,
                'Withdrawal returned: '.$reason,
            );
        });

        $this->notifications->notify(
            $withdrawal->user,
            'wallet.withdrawal_rejected',
            'Withdrawal rejected',
            $reason !== ''
                ? 'Your withdrawal was returned to your wallet: '.$reason
                : 'Your withdrawal was returned to your wallet.',
            [
                'withdrawal_id' => $withdrawal->id,
                'amount' => (int) $withdrawal->amount,
                'status' => WalletWithdrawal::STATUS_FAILED,
            ],
        );
    }

    /**
     * @return array{0: WalletWithdrawal, 1: WalletTransaction}
     */
    public function withdraw(User $user, PaymentMethod $method, int $amount): array
    {
        $minimum = max(1, (int) config('atutu.wallet.withdraw_min', 1000));
        $maximum = max($minimum, (int) config('atutu.wallet.withdraw_max', 5000000));

        if ($amount < $minimum || $amount > $maximum) {
            throw ValidationException::withMessages([
                'amount' => ["Withdrawal amount must be between {$minimum} and {$maximum}."],
            ]);
        }

        if (! $method->isActive() || $method->user_id !== $user->id) {
            throw ValidationException::withMessages([
                'payment_method_id' => ['Choose an active payment method that belongs to you.'],
            ]);
        }

        if ($method->isExpired()) {
            throw ValidationException::withMessages([
                'payment_method_id' => ['This payment method has expired.'],
            ]);
        }

        $reserve = $this->minimumBalance();
        $fee = $this->withdrawalFee($amount);
        $net = max(0, $amount - $fee);

        $result = DB::transaction(function () use ($user, $method, $amount, $fee, $net, $reserve): array {
            $wallet = Wallet::query()
                ->whereKey($this->wallet($user)->id)
                ->lockForUpdate()
                ->firstOrFail();

            $this->assertWalletCanDebit($wallet);

            $available = max(0, (int) $wallet->balance - $reserve);

            if ($amount > $available) {
                throw $this->reserveViolation($available, $reserve);
            }

            $withdrawal = WalletWithdrawal::query()->create([
                'number' => 'W'.now()->format('ymd').strtoupper(Str::random(10)),
                'user_id' => $user->id,
                'payment_method_id' => $method->id,
                'amount' => $amount,
                'fee' => $fee,
                'net_amount' => $net,
                'status' => WalletWithdrawal::STATUS_PENDING,
            ]);

            // Funds leave the wallet at request time so the balance cannot be
            // spent again while an administrator reviews the payout.
            $transaction = $this->debit(
                $user,
                $amount,
                WalletTransaction::REASON_PAYOUT,
                $withdrawal,
                'Withdrawal to '.$method->label(),
                ['status' => WalletWithdrawal::STATUS_PENDING],
            );

            return [$withdrawal, $transaction];
        });

        [$withdrawal] = $result;

        $this->notifications->notify(
            $user,
            'wallet.withdrawal_requested',
            'Withdrawal requested',
            Money::format($amount, (string) config('atutu.wallet.currency', 'ATT')).' is on its way to '.$method->label().'.',
            [
                'withdrawal_id' => $withdrawal->id,
                'payment_method_id' => $method->id,
                'amount' => $amount,
                'fee' => $fee,
                'net_amount' => $net,
                'status' => WalletWithdrawal::STATUS_PENDING,
            ],
        );

        return $result;
    }

    public function cancelWithdrawal(User $user, WalletWithdrawal $withdrawal): WalletWithdrawal
    {
        if ($withdrawal->user_id !== $user->id) {
            abort(403, 'This withdrawal belongs to someone else.');
        }

        $cancelled = DB::transaction(function () use ($withdrawal): WalletWithdrawal {
            /** @var WalletWithdrawal $locked */
            $locked = WalletWithdrawal::query()->whereKey($withdrawal->id)->lockForUpdate()->firstOrFail();

            if (! $locked->isPending()) {
                throw ValidationException::withMessages([
                    'withdrawal' => ['Only pending withdrawals can be cancelled.'],
                ]);
            }

            $this->credit(
                $locked->user,
                (int) $locked->amount,
                WalletTransaction::REASON_PAYOUT_REFUND,
                $locked,
                'Withdrawal cancelled',
            );

            $locked->forceFill([
                'status' => WalletWithdrawal::STATUS_CANCELLED,
                'cancelled_at' => now(),
            ])->save();

            return $locked;
        });

        $this->notifications->notify(
            $user,
            'wallet.withdrawal_cancelled',
            'Withdrawal cancelled',
            Money::format((int) $cancelled->amount, (string) config('atutu.wallet.currency', 'ATT')).' was returned to your wallet.',
            [
                'withdrawal_id' => $cancelled->id,
                'amount' => (int) $cancelled->amount,
                'status' => $cancelled->status,
            ],
        );

        return $cancelled;
    }

    private function reserveViolation(int $available, int $reserve): ValidationException
    {
        $currency = (string) config('atutu.wallet.currency', 'ATT');
        $reserveLabel = Money::format($reserve, $currency);

        $message = $available > 0
            ? "Your wallet must keep at least {$reserveLabel}. You can withdraw up to ".Money::format($available, $currency).'.'
            : "Your wallet must keep at least {$reserveLabel}, so nothing can be withdrawn right now.";

        return ValidationException::withMessages([
            'amount' => [$message],
        ]);
    }

    private function assertTopUpAmount(int $amount): void
    {
        $minimum = max(1, (int) config('atutu.payments.min_topup', 1000));
        $maximum = max($minimum, (int) config('atutu.payments.max_topup', 5000000));

        if ($amount < $minimum || $amount > $maximum) {
            throw ValidationException::withMessages([
                'amount' => ["Top-up amount must be between {$minimum} and {$maximum}."],
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function moveBetweenSystemAccounts(
        string $fromCode,
        string $toCode,
        int $amount,
        string $reason,
        ?Model $reference,
        ?string $description,
        array $metadata,
        ?string $currency = null,
    ): void {
        if ($amount <= 0 || $fromCode === $toCode) {
            return;
        }

        DB::transaction(function () use ($fromCode, $toCode, $amount, $reason, $reference, $description, $metadata, $currency): void {
            $from = $this->system($fromCode, $currency);
            $to = $this->system($toCode, $currency);

            $locked = $this->lockWallets([$from->id, $to->id]);
            $from = $locked[$from->id];
            $to = $locked[$to->id];

            $this->assertSameCurrency($from, $to);

            $from->balance -= $amount;
            $to->balance += $amount;
            $from->save();
            $to->save();

            $entryGroup = (string) Str::ulid();

            $from->transactions()->create([
                'user_id' => null,
                'currency' => $from->currency,
                'entry_group' => $entryGroup,
                'counterparty_wallet_id' => $to->id,
                'type' => WalletTransaction::TYPE_DEBIT,
                'reason' => $reason,
                'amount' => $amount,
                'balance_after' => $from->balance,
                'reference_type' => $reference?->getMorphClass(),
                'reference_id' => $reference?->getKey(),
                'description' => $description,
                'metadata' => $metadata === [] ? null : $metadata,
            ]);

            $to->transactions()->create([
                'user_id' => null,
                'currency' => $to->currency,
                'entry_group' => $entryGroup,
                'counterparty_wallet_id' => $from->id,
                'type' => WalletTransaction::TYPE_CREDIT,
                'reason' => $reason,
                'amount' => $amount,
                'balance_after' => $to->balance,
                'reference_type' => $reference?->getMorphClass(),
                'reference_id' => $reference?->getKey(),
                'description' => $description,
                'metadata' => $metadata === [] ? null : $metadata,
            ]);
        });
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function apply(
        User $user,
        string $type,
        int $amount,
        string $reason,
        ?Model $reference,
        ?string $description,
        array $metadata,
        bool $allowNegative = false,
        ?Wallet $counterparty = null,
    ): WalletTransaction {
        if ($amount <= 0) {
            throw ValidationException::withMessages([
                'amount' => ['The amount must be greater than zero.'],
            ]);
        }

        $wallet = $this->wallet($user);
        $counterparty ??= $this->systemForReason($reason, (string) $wallet->currency);

        if ($wallet->is($counterparty)) {
            throw new InvalidArgumentException('A ledger movement needs a different counterparty wallet.');
        }

        $this->assertSameCurrency($wallet, $counterparty);

        return DB::transaction(function () use (
            $user,
            $wallet,
            $counterparty,
            $type,
            $amount,
            $reason,
            $reference,
            $description,
            $metadata,
            $allowNegative,
        ): WalletTransaction {
            $locked = $this->lockWallets([$wallet->id, $counterparty->id]);
            $wallet = $locked[$wallet->id];
            $counterparty = $locked[$counterparty->id];

            if ($type === WalletTransaction::TYPE_DEBIT) {
                $this->assertWalletCanDebit($wallet);
            }

            if ($type === WalletTransaction::TYPE_DEBIT && ! $allowNegative && $wallet->balance < $amount) {
                throw ValidationException::withMessages([
                    'wallet' => ['Insufficient wallet balance.'],
                ]);
            }

            $delta = $type === WalletTransaction::TYPE_CREDIT ? $amount : -$amount;
            $wallet->balance += $delta;
            $counterparty->balance -= $delta;
            $wallet->save();
            $counterparty->save();

            $entryGroup = (string) Str::ulid();
            $counterpartyType = $type === WalletTransaction::TYPE_CREDIT
                ? WalletTransaction::TYPE_DEBIT
                : WalletTransaction::TYPE_CREDIT;

            $transaction = $wallet->transactions()->create([
                'user_id' => $user->id,
                'currency' => $wallet->currency,
                'entry_group' => $entryGroup,
                'counterparty_wallet_id' => $counterparty->id,
                'type' => $type,
                'reason' => $reason,
                'amount' => $amount,
                'balance_after' => $wallet->balance,
                'reference_type' => $reference?->getMorphClass(),
                'reference_id' => $reference?->getKey(),
                'description' => $description,
                'metadata' => $metadata === [] ? null : $metadata,
            ]);

            $counterparty->transactions()->create([
                'user_id' => $counterparty->user_id,
                'currency' => $counterparty->currency,
                'entry_group' => $entryGroup,
                'counterparty_wallet_id' => $wallet->id,
                'type' => $counterpartyType,
                'reason' => $reason,
                'amount' => $amount,
                'balance_after' => $counterparty->balance,
                'reference_type' => $reference?->getMorphClass(),
                'reference_id' => $reference?->getKey(),
                'description' => $description,
                'metadata' => $metadata === [] ? null : $metadata,
            ]);

            return $transaction;
        });
    }

    private function assertSameCurrency(Wallet $left, Wallet $right): void
    {
        if (strtoupper((string) $left->currency) !== strtoupper((string) $right->currency)) {
            throw ValidationException::withMessages([
                'wallet' => ["Wallet currencies do not match ({$left->currency} vs {$right->currency})."],
            ]);
        }
    }

    private function assertWalletCanDebit(Wallet $wallet): void
    {
        if ($wallet->isRestricted()) {
            throw ValidationException::withMessages([
                'wallet' => ['Your wallet is restricted. Contact support for help.'],
            ]);
        }
    }

    private function systemForReason(string $reason, ?string $currency = null): Wallet
    {
        $code = self::REASON_ACCOUNTS[$reason] ?? null;

        if ($code === null) {
            throw new InvalidArgumentException("No ledger counterparty is configured for reason [{$reason}].");
        }

        return $this->system($code, $currency);
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, Wallet>
     */
    private function lockWallets(array $ids): array
    {
        $ids = array_values(array_unique($ids));
        sort($ids);

        /** @var array<int, Wallet> $wallets */
        $wallets = Wallet::query()
            ->whereIn('id', $ids)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id')
            ->all();

        return $wallets;
    }
}
