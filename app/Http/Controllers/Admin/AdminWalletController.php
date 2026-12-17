<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\InteractsWithAdminPanel;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Payments\Models\Payment;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\LedgerPeriod;
use App\Modules\Wallet\Models\LedgerReconciliation;
use App\Modules\Wallet\Models\RedPacket;
use App\Modules\Wallet\Models\Wallet;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Models\WalletTransfer;
use App\Modules\Wallet\Models\WalletWithdrawal;
use App\Modules\Wallet\Services\LedgerPeriodService;
use App\Modules\Wallet\Services\ReconciliationService;
use App\Modules\Wallet\Services\WalletService;
use App\Modules\Wallet\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminWalletController extends Controller
{
    use InteractsWithAdminPanel;

    public function index(Request $request): View
    {
        $stats = [
            'balance' => (int) Wallet::query()->where('type', Wallet::TYPE_USER)->sum('balance'),
            'credited' => (int) WalletTransaction::query()
                ->onUserWallets()
                ->where('type', WalletTransaction::TYPE_CREDIT)
                ->sum('amount'),
            'debited' => (int) WalletTransaction::query()
                ->onUserWallets()
                ->where('type', WalletTransaction::TYPE_DEBIT)
                ->sum('amount'),
            'wallets' => Wallet::query()->where('type', Wallet::TYPE_USER)->count(),
            'funded' => Wallet::query()->where('type', Wallet::TYPE_USER)->where('balance', '>', 0)->count(),
            'avg' => (int) round((float) Wallet::query()->where('type', Wallet::TYPE_USER)->avg('balance')),
            'entries' => WalletTransaction::query()->onUserWallets()->count(),
            'frozen' => Wallet::query()
                ->where('type', Wallet::TYPE_USER)
                ->where('status', Wallet::STATUS_FROZEN)
                ->count(),
        ];

        $systemAccounts = Wallet::query()
            ->where('type', Wallet::TYPE_SYSTEM)
            ->withCount('transactions')
            ->orderBy('id')
            ->get();

        $topBalances = Wallet::query()
            ->where('type', Wallet::TYPE_USER)
            ->with('user')
            ->where('balance', '>', 0)
            ->orderByDesc('balance')
            ->take(8)
            ->get()
            ->map(fn (Wallet $wallet) => [
                'label' => $wallet->user?->displayName() ?? 'Wallet #'.$wallet->id,
                'value' => (int) $wallet->balance,
            ]);

        $userWallets = fn (): Builder => Wallet::query()->where('type', Wallet::TYPE_USER)->select('id');

        $series = $this->dailySeries(
            $request,
            'wallet_transactions',
            'created_at',
            'COUNT(*)',
            14,
            fn ($query) => $query->whereIn('wallet_id', $userWallets()),
        );
        $volumeSeries = $this->dailySeries(
            $request,
            'wallet_transactions',
            'created_at',
            'COALESCE(SUM(amount),0)',
            14,
            fn ($query) => $query->whereIn('wallet_id', $userWallets()),
        );

        $pendingWithdrawals = WalletWithdrawal::query()
            ->with('user')
            ->where('status', WalletWithdrawal::STATUS_PENDING)
            ->oldest('id')
            ->limit(5)
            ->get();

        $pendingTopUps = Payment::query()
            ->where('gateway', 'manual')
            ->where('status', Payment::STATUS_PENDING)
            ->with(['user', 'paymentMethod'])
            ->oldest('id')
            ->limit(5)
            ->get();

        $recentTransactions = WalletTransaction::query()
            ->onUserWallets()
            ->with(['user', 'wallet', 'counterpartyWallet.user'])
            ->latest('id')
            ->limit(8)
            ->get();

        $queues = [
            'withdrawals' => WalletWithdrawal::query()->where('status', WalletWithdrawal::STATUS_PENDING)->count(),
            'withdrawal_amount' => (int) WalletWithdrawal::query()->where('status', WalletWithdrawal::STATUS_PENDING)->sum('amount'),
            'topups' => Payment::query()->where('gateway', 'manual')->where('status', Payment::STATUS_PENDING)->count(),
            'topup_amount' => (int) Payment::query()->where('gateway', 'manual')->where('status', Payment::STATUS_PENDING)->sum('amount'),
            'transfers' => WalletTransfer::query()->where('status', WalletTransfer::STATUS_PENDING)->count(),
            'red_packets' => RedPacket::query()->where('status', RedPacket::STATUS_ACTIVE)->count(),
        ];

        return view('admin.wallets.index', compact(
            'stats',
            'systemAccounts',
            'topBalances',
            'series',
            'volumeSeries',
            'pendingWithdrawals',
            'pendingTopUps',
            'recentTransactions',
            'queues',
        ));
    }

    public function accounts(Request $request): View
    {
        $search = trim((string) $request->query('q'));
        $minBalance = (int) $request->query('min_balance', 0);
        $status = (string) $request->query('status', '');

        [$sort] = $this->resolveSort($request, [
            'balance' => 'balance',
            'newest' => 'id',
            'oldest' => 'id',
            'transactions' => 'id',
        ], 'balance');

        $wallets = Wallet::query()
            ->where('type', Wallet::TYPE_USER)
            ->with('user')
            ->withCount('transactions')
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->whereHas('user', function (Builder $query) use ($search): void {
                    $query->matchingSearch($search);
                });
            })
            ->when(in_array($status, [Wallet::STATUS_ACTIVE, Wallet::STATUS_FROZEN], true), fn (Builder $query) => $query->where('status', $status))
            ->when($minBalance > 0, fn (Builder $query) => $query->where('balance', '>=', $minBalance))
            ->when($request->query('from') || $request->query('to'), fn (Builder $q) => $this->applyDateRange($q, $request))
            ->when($sort === 'newest', fn (Builder $q) => $q->orderByDesc('id'))
            ->when($sort === 'oldest', fn (Builder $q) => $q->orderBy('id'))
            ->when($sort === 'transactions', fn (Builder $q) => $q->orderByDesc('transactions_count'))
            ->when($sort === 'balance', fn (Builder $q) => $q->orderByDesc('balance')->orderByDesc('id'))
            ->paginate(100)
            ->withQueryString();

        $stats = [
            'wallets' => Wallet::query()->where('type', Wallet::TYPE_USER)->count(),
            'funded' => Wallet::query()->where('type', Wallet::TYPE_USER)->where('balance', '>', 0)->count(),
            'balance' => (int) Wallet::query()->where('type', Wallet::TYPE_USER)->sum('balance'),
            'avg' => (int) round((float) Wallet::query()->where('type', Wallet::TYPE_USER)->avg('balance')),
            'new_this_month' => Wallet::query()
                ->where('type', Wallet::TYPE_USER)
                ->where('created_at', '>=', now()->startOfMonth())
                ->count(),
            'frozen' => Wallet::query()
                ->where('type', Wallet::TYPE_USER)
                ->where('status', Wallet::STATUS_FROZEN)
                ->count(),
        ];

        return view('admin.wallets.accounts', compact('wallets', 'stats', 'search', 'minBalance', 'sort', 'status'));
    }

    public function transactions(Request $request): View
    {
        $type = (string) $request->query('type', '');
        $reason = (string) $request->query('reason', '');
        $search = trim((string) $request->query('q'));

        $base = WalletTransaction::query()
            ->onUserWallets()
            ->when(in_array($type, [WalletTransaction::TYPE_CREDIT, WalletTransaction::TYPE_DEBIT], true), fn (Builder $q) => $q->where('type', $type))
            ->when($reason !== '' && $reason !== 'all', fn (Builder $q) => $q->where('reason', $reason))
            ->when($search !== '', function (Builder $q) use ($search): void {
                $q->where(function (Builder $q) use ($search): void {
                    $q->where('description', 'like', '%'.$search.'%')
                        ->orWhereHas('user', fn (Builder $user) => $user->matchingSearch($search));
                });
            })
            ->when($request->query('from') || $request->query('to'), fn (Builder $q) => $this->applyDateRange($q, $request));

        $stats = [
            'entries' => (clone $base)->count(),
            'credits' => (int) (clone $base)->where('type', WalletTransaction::TYPE_CREDIT)->sum('amount'),
            'debits' => (int) (clone $base)->where('type', WalletTransaction::TYPE_DEBIT)->sum('amount'),
            'wallets' => (clone $base)->distinct()->count('wallet_id'),
        ];
        $stats['net'] = $stats['credits'] - $stats['debits'];

        $transactions = (clone $base)
            ->with(['user', 'wallet', 'reference', 'counterpartyWallet.user'])
            ->latest('id')
            ->paginate(100)
            ->withQueryString();

        $reasons = WalletTransaction::query()
            ->onUserWallets()
            ->select('reason')
            ->distinct()
            ->orderBy('reason')
            ->pluck('reason');

        return view('admin.wallets.transactions', compact('transactions', 'stats', 'reasons', 'type', 'reason', 'search'));
    }

    public function transfers(Request $request): View
    {
        $kind = (string) $request->query('kind', '');
        $status = (string) $request->query('status', '');
        $search = trim((string) $request->query('q'));

        $transfers = WalletTransfer::query()
            ->with(['sender', 'recipient'])
            ->when(in_array($kind, [WalletTransfer::KIND_TRANSFER, WalletTransfer::KIND_QR, WalletTransfer::KIND_INSTANT], true), fn (Builder $q) => $q->where('kind', $kind))
            ->when(in_array($status, [
                WalletTransfer::STATUS_PENDING,
                WalletTransfer::STATUS_ACCEPTED,
                WalletTransfer::STATUS_RETURNED,
                WalletTransfer::STATUS_EXPIRED,
            ], true), fn (Builder $q) => $q->where('status', $status))
            ->when($search !== '', function (Builder $q) use ($search): void {
                $q->where(function (Builder $q) use ($search): void {
                    $q->where('number', 'like', '%'.$search.'%')
                        ->orWhere('note', 'like', '%'.$search.'%')
                        ->orWhereHas('sender', fn (Builder $user) => $user->matchingSearch($search))
                        ->orWhereHas('recipient', fn (Builder $user) => $user->matchingSearch($search));
                });
            })
            ->when($request->query('from') || $request->query('to'), fn (Builder $q) => $this->applyDateRange($q, $request))
            ->latest('id')
            ->paginate(100)
            ->withQueryString();

        $stats = [
            'total' => WalletTransfer::query()->count(),
            'pending' => WalletTransfer::query()->where('status', WalletTransfer::STATUS_PENDING)->count(),
            'accepted' => WalletTransfer::query()->where('status', WalletTransfer::STATUS_ACCEPTED)->count(),
            'expired' => WalletTransfer::query()->whereIn('status', [
                WalletTransfer::STATUS_RETURNED,
                WalletTransfer::STATUS_EXPIRED,
            ])->count(),
            'volume' => (int) WalletTransfer::query()->where('status', WalletTransfer::STATUS_ACCEPTED)->sum('amount'),
            'open_amount' => (int) WalletTransfer::query()->where('status', WalletTransfer::STATUS_PENDING)->sum('amount'),
        ];

        return view('admin.wallets.transfers', compact('transfers', 'stats', 'kind', 'status', 'search'));
    }

    public function withdrawals(Request $request): View
    {
        $status = (string) $request->query('status', '');
        $search = trim((string) $request->query('q'));
        $statuses = [
            WalletWithdrawal::STATUS_PENDING,
            WalletWithdrawal::STATUS_SUCCEEDED,
            WalletWithdrawal::STATUS_FAILED,
            WalletWithdrawal::STATUS_CANCELLED,
        ];

        $withdrawals = WalletWithdrawal::query()
            ->with(['user', 'paymentMethod', 'reviewer'])
            ->when(in_array($status, $statuses, true), fn (Builder $q) => $q->where('status', $status))
            ->when($search !== '', function (Builder $q) use ($search): void {
                $q->where(function (Builder $q) use ($search): void {
                    $q->where('number', 'like', '%'.$search.'%')
                        ->orWhereHas('user', fn (Builder $user) => $user->matchingSearch($search));
                });
            })
            ->when($request->query('from') || $request->query('to'), fn (Builder $q) => $this->applyDateRange($q, $request))
            ->orderByRaw("case when status = 'pending' then 0 else 1 end")
            ->latest('id')
            ->paginate(100)
            ->withQueryString();

        $stats = [
            'pending' => WalletWithdrawal::query()->where('status', WalletWithdrawal::STATUS_PENDING)->count(),
            'pending_amount' => (int) WalletWithdrawal::query()->where('status', WalletWithdrawal::STATUS_PENDING)->sum('amount'),
            'succeeded' => WalletWithdrawal::query()->where('status', WalletWithdrawal::STATUS_SUCCEEDED)->count(),
            'paid_out' => (int) WalletWithdrawal::query()->where('status', WalletWithdrawal::STATUS_SUCCEEDED)->sum('amount'),
            'failed' => WalletWithdrawal::query()->where('status', WalletWithdrawal::STATUS_FAILED)->count(),
            'cancelled' => WalletWithdrawal::query()->where('status', WalletWithdrawal::STATUS_CANCELLED)->count(),
            'total' => WalletWithdrawal::query()->count(),
        ];

        return view('admin.wallets.withdrawals', compact('withdrawals', 'stats', 'status', 'search', 'statuses'));
    }

    public function redPackets(Request $request): View
    {
        $kind = (string) $request->query('kind', '');
        $status = (string) $request->query('status', '');
        $search = trim((string) $request->query('q'));

        $packets = RedPacket::query()
            ->with('sender')
            ->withCount('claims')
            ->when(in_array($kind, [RedPacket::TYPE_LUCKY, RedPacket::TYPE_EQUAL], true), fn (Builder $q) => $q->where('type', $kind))
            ->when(in_array($status, [RedPacket::STATUS_ACTIVE, RedPacket::STATUS_FINISHED, RedPacket::STATUS_EXPIRED], true), fn (Builder $q) => $q->where('status', $status))
            ->when($search !== '', function (Builder $q) use ($search): void {
                $q->where(function (Builder $q) use ($search): void {
                    $q->where('number', 'like', '%'.$search.'%')
                        ->orWhere('greeting', 'like', '%'.$search.'%')
                        ->orWhereHas('sender', fn (Builder $user) => $user->matchingSearch($search));
                });
            })
            ->when($request->query('from') || $request->query('to'), fn (Builder $q) => $this->applyDateRange($q, $request))
            ->latest('id')
            ->paginate(100)
            ->withQueryString();

        $stats = [
            'total' => RedPacket::query()->count(),
            'active' => RedPacket::query()->where('status', RedPacket::STATUS_ACTIVE)->count(),
            'sent' => (int) RedPacket::query()->sum('total_amount'),
            'claimed' => (int) RedPacket::query()->sum('total_amount') - (int) RedPacket::query()->sum('remaining_amount'),
        ];

        return view('admin.wallets.red-packets', compact('packets', 'stats', 'kind', 'status', 'search'));
    }

    public function systemAccounts(Request $request): View
    {
        $search = trim((string) $request->query('q'));

        $systemAccounts = Wallet::query()
            ->where('type', Wallet::TYPE_SYSTEM)
            ->withCount('transactions')
            ->when($search !== '', fn (Builder $q) => $q->where(function (Builder $q) use ($search): void {
                $q->where('code', 'like', '%'.$search.'%')
                    ->orWhere('name', 'like', '%'.$search.'%');
            }))
            ->orderBy('id')
            ->get();

        $stats = [
            'accounts' => $systemAccounts->count(),
            'balance' => (int) $systemAccounts->sum('balance'),
            'entries' => (int) $systemAccounts->sum('transactions_count'),
            'lowest' => (int) ($systemAccounts->min('balance') ?? 0),
        ];

        return view('admin.wallets.system', compact('systemAccounts', 'stats', 'search'));
    }

    public function reconciliations(Request $request, ReconciliationService $reconciliation): View
    {
        $provider = trim((string) $request->query('provider'));

        $rows = LedgerReconciliation::query()
            ->when($provider !== '', fn (Builder $q) => $q->where('provider', $provider))
            ->latest('id')
            ->limit(200)
            ->get();

        $latest = LedgerReconciliation::query()
            ->selectRaw('provider, MAX(id) as id')
            ->groupBy('provider')
            ->pluck('id');

        $current = LedgerReconciliation::query()
            ->whereIn('id', $latest)
            ->orderBy('provider')
            ->get();

        $stats = [
            'providers' => $current->count(),
            'matched' => $current->where('status', LedgerReconciliation::STATUS_MATCHED)->count(),
            'variance' => $current->where('status', LedgerReconciliation::STATUS_VARIANCE)->count(),
            'net_variance' => (int) $current->sum('variance'),
        ];

        return view('admin.wallets.reconciliations', [
            'rows' => $rows,
            'current' => $current,
            'stats' => $stats,
            'providers' => $reconciliation->providers(),
            'provider' => $provider,
        ]);
    }

    public function runReconciliation(
        Request $request,
        ReconciliationService $reconciliation,
        AuditLogger $audit,
    ): RedirectResponse {
        $provider = trim((string) $request->input('provider'));

        $rows = $reconciliation->reconcile($provider !== '' ? $provider : null);

        $variance = $rows->where('status', LedgerReconciliation::STATUS_VARIANCE);

        $audit->log('admin.ledger_reconciled', $request->user(), null, [
            'provider' => $provider !== '' ? $provider : 'all',
            'providers_checked' => $rows->count(),
            'variances' => $variance->count(),
        ]);

        if ($variance->isNotEmpty()) {
            return back()->with('error', 'Reconciliation found variance for: '.$variance->pluck('provider')->implode(', ').'.');
        }

        return back()->with('status', 'Reconciled '.$rows->count().' provider(s); all match the ledger.');
    }

    public function periods(Request $request, LedgerPeriodService $periods): View
    {
        $rows = LedgerPeriod::query()->latest('id')->limit(100)->get();

        $from = $request->query('from')
            ? now()->parse((string) $request->query('from'))->startOfDay()
            : now()->startOfMonth();
        $to = $request->query('to')
            ? now()->parse((string) $request->query('to'))->endOfDay()
            : now()->endOfDay();

        $trial = $periods->trialBalance($from, $to);

        $stats = [
            'closed' => LedgerPeriod::query()->where('status', LedgerPeriod::STATUS_CLOSED)->count(),
            'variance' => LedgerPeriod::query()->where('status', LedgerPeriod::STATUS_VARIANCE)->count(),
            'trial_balance' => $trial['trial_balance'],
            'entries' => $trial['entry_count'],
        ];

        return view('admin.wallets.periods', [
            'rows' => $rows,
            'stats' => $stats,
            'trial' => $trial,
            'from' => $from,
            'to' => $to,
        ]);
    }

    public function closePeriod(
        Request $request,
        LedgerPeriodService $periods,
        AuditLogger $audit,
    ): RedirectResponse {
        $validated = $request->validate([
            'from' => ['required', 'date'],
            'to' => ['required', 'date', 'after_or_equal:from'],
            'label' => ['nullable', 'string', 'max:120'],
        ]);

        $from = now()->parse($validated['from'])->startOfDay();
        $to = now()->parse($validated['to'])->endOfDay();
        $label = $validated['label'] ?: $from->format('Y-m-d').' → '.$to->format('Y-m-d');

        try {
            $period = $periods->close($from, $to, $label, $request->user()->id);
        } catch (InvalidArgumentException $exception) {
            return back()->withErrors(['period' => $exception->getMessage()])->withInput();
        }

        $audit->log('admin.ledger_period_closed', $request->user(), $period, [
            'label' => $period->label,
            'status' => $period->status,
            'trial_balance' => $period->trial_balance,
        ]);

        if (! $period->isClosed()) {
            return back()->with('error', 'Period not closed: trial balance is '.number_format($period->trial_balance).'.');
        }

        return back()->with('status', 'Period "'.$period->label.'" closed; trial balance nets to zero.');
    }

    public function reports(Request $request): View
    {
        [$from, $to] = $this->dateRange($request);
        $from = $from ?? now()->subDays(29)->startOfDay();
        $to = $to ?? now()->endOfDay();

        $base = fn (): Builder => WalletTransaction::query()
            ->onUserWallets()
            ->whereBetween('created_at', [$from, $to]);

        $stats = [
            'entries' => (int) $base()->count(),
            'credits' => (int) $base()->where('type', WalletTransaction::TYPE_CREDIT)->sum('amount'),
            'debits' => (int) $base()->where('type', WalletTransaction::TYPE_DEBIT)->sum('amount'),
            'wallets' => (int) $base()->distinct()->count('wallet_id'),
        ];
        $stats['net'] = $stats['credits'] - $stats['debits'];
        $stats['average'] = $stats['entries'] > 0 ? (int) round(($stats['credits'] + $stats['debits']) / $stats['entries']) : 0;

        $series = $this->dailySeries(
            $request,
            'wallet_transactions',
            'created_at',
            'COUNT(*)',
            30,
            fn ($query) => $query->whereIn(
                'wallet_id',
                Wallet::query()->where('type', Wallet::TYPE_USER)->select('id'),
            ),
        );
        $volumeSeries = $this->dailySeries(
            $request,
            'wallet_transactions',
            'created_at',
            'COALESCE(SUM(amount),0)',
            30,
            fn ($query) => $query->whereIn(
                'wallet_id',
                Wallet::query()->where('type', Wallet::TYPE_USER)->select('id'),
            ),
        );

        $reasons = WalletTransaction::query()
            ->onUserWallets()
            ->whereBetween('created_at', [$from, $to])
            ->selectRaw('reason, COUNT(*) as entries')
            ->selectRaw("COALESCE(SUM(case when type = 'credit' then amount else 0 end),0) as credited")
            ->selectRaw("COALESCE(SUM(case when type = 'debit' then amount else 0 end),0) as debited")
            ->groupBy('reason')
            ->orderByDesc('entries')
            ->limit(10)
            ->get();

        $topBalances = Wallet::query()
            ->where('type', Wallet::TYPE_USER)
            ->with('user')
            ->where('balance', '>', 0)
            ->orderByDesc('balance')
            ->take(8)
            ->get()
            ->map(fn (Wallet $wallet) => [
                'label' => $wallet->user?->displayName() ?? 'Wallet #'.$wallet->id,
                'value' => (int) $wallet->balance,
            ]);

        $systemAccounts = Wallet::query()
            ->where('type', Wallet::TYPE_SYSTEM)
            ->withCount('transactions')
            ->orderBy('id')
            ->get();

        return view('admin.wallets.reports', compact(
            'stats',
            'series',
            'volumeSeries',
            'reasons',
            'topBalances',
            'systemAccounts',
            'from',
            'to',
        ));
    }

    public function exportList(Request $request, AuditLogger $audit): StreamedResponse
    {
        $search = trim((string) $request->query('q'));
        $minBalance = (int) $request->query('min_balance', 0);

        $rows = Wallet::query()
            ->where('type', Wallet::TYPE_USER)
            ->with('user')
            ->withCount('transactions')
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->whereHas('user', function (Builder $query) use ($search): void {
                    $query->matchingSearch($search);
                });
            })
            ->when($minBalance > 0, fn (Builder $query) => $query->where('balance', '>=', $minBalance))
            ->when($request->query('from') || $request->query('to'), fn (Builder $q) => $this->applyDateRange($q, $request))
            ->orderByDesc('balance')
            ->cursor()
            ->map(fn (Wallet $wallet) => [
                $wallet->id,
                $wallet->user_id,
                $wallet->user?->displayName(),
                $wallet->user?->phone,
                $wallet->balance,
                $wallet->currency,
                $wallet->transactions_count,
                optional($wallet->created_at)->toDateTimeString(),
            ]);

        $audit->log('admin.wallets_exported', $request->user(), null, ['search' => $search]);

        return $this->csvDownload(
            'atutu-wallets-'.now()->format('Ymd-His').'.csv',
            ['Wallet ID', 'Member ID', 'Customer', 'Phone', 'Balance', 'Currency', 'Transactions', 'Opened'],
            $rows,
        );
    }

    public function show(Request $request, Wallet $wallet, WalletService $wallets): View
    {
        $wallet->load('user');

        $account = $wallet->isSystem() || $wallet->user === null ? null : $wallets->account($wallet->user);
        $pinSet = $wallet->user?->hasWalletPin() ?? false;

        $type = (string) $request->query('type', 'all');
        $reason = (string) $request->query('reason', 'all');
        $search = trim((string) $request->query('q'));

        $transactions = $wallet->transactions()
            ->with(['reference', 'counterpartyWallet.user'])
            ->when(in_array($type, [WalletTransaction::TYPE_CREDIT, WalletTransaction::TYPE_DEBIT], true), fn (Builder $q) => $q->where('type', $type))
            ->when($reason !== 'all' && $reason !== '', fn (Builder $q) => $q->where('reason', $reason))
            ->when($search !== '', fn (Builder $q) => $q->where('description', 'like', '%'.$search.'%'))
            ->when($request->query('from') || $request->query('to'), fn (Builder $q) => $this->applyDateRange($q, $request))
            ->latest('id')
            ->paginate(100)
            ->withQueryString();

        $stats = [
            'credits' => (int) $wallet->transactions()->where('type', WalletTransaction::TYPE_CREDIT)->sum('amount'),
            'debits' => (int) $wallet->transactions()->where('type', WalletTransaction::TYPE_DEBIT)->sum('amount'),
            'entries' => $wallet->transactions()->count(),
            'last_activity' => $wallet->transactions()->latest('id')->value('created_at'),
        ];

        $reasons = $wallet->transactions()
            ->select('reason')
            ->whereNotNull('reason')
            ->distinct()
            ->orderBy('reason')
            ->pluck('reason');

        return view('admin.wallets.show', compact('wallet', 'transactions', 'stats', 'reasons', 'type', 'reason', 'search', 'account', 'pinSet'));
    }

    public function adjust(
        Request $request,
        Wallet $wallet,
        WalletService $wallets,
        AuditLogger $audit,
        NotificationService $notifications,
    ): RedirectResponse {
        if ($wallet->isSystem()) {
            abort(404);
        }

        $customer = $wallet->user;

        if ($customer === null) {
            throw ValidationException::withMessages([
                'wallet' => ['This wallet belongs to a deleted customer and cannot be adjusted.'],
            ]);
        }

        $validated = $request->validate([
            'type' => ['required', Rule::in([WalletTransaction::TYPE_CREDIT, WalletTransaction::TYPE_DEBIT])],
            'amount' => ['required', 'integer', 'min:1', 'max:100000000'],
            'description' => ['required', 'string', 'max:255'],
        ]);

        $metadata = [
            'admin_id' => $request->user()->id,
            'admin_email' => $request->user()->email,
        ];

        try {
            $transaction = $validated['type'] === WalletTransaction::TYPE_CREDIT
                ? $wallets->credit(
                    $customer,
                    (int) $validated['amount'],
                    WalletTransaction::REASON_ADJUSTMENT,
                    null,
                    $validated['description'],
                    $metadata,
                )
                : $wallets->debit(
                    $customer,
                    (int) $validated['amount'],
                    WalletTransaction::REASON_ADJUSTMENT,
                    null,
                    $validated['description'],
                    $metadata,
                );
        } catch (ValidationException $exception) {
            return back()->withErrors($exception->errors())->withInput();
        }

        $audit->log('admin.wallet_adjusted', $request->user(), $wallet, [
            'type' => $validated['type'],
            'amount' => $validated['amount'],
            'description' => $validated['description'],
            'customer_id' => $customer->id,
            'balance_before' => $validated['type'] === WalletTransaction::TYPE_CREDIT
                ? $transaction->balance_after - (int) $validated['amount']
                : $transaction->balance_after + (int) $validated['amount'],
            'balance_after' => $transaction->balance_after,
        ]);

        $notifications->notify(
            $wallet->user_id,
            'wallet.adjusted',
            'Wallet updated',
            ucfirst($validated['type']).' of '.Money::format($validated['amount'], $wallet->currency).': '.$validated['description'],
            ['wallet_transaction_id' => $transaction->id],
        );

        return back()->with('status', 'Wallet balance adjusted to '.Money::format($transaction->balance_after, $wallet->currency).'.');
    }

    public function freeze(
        Request $request,
        Wallet $wallet,
        WalletService $wallets,
        AuditLogger $audit,
        NotificationService $notifications,
    ): RedirectResponse {
        $customer = $this->adjustableCustomer($wallet);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:255'],
        ]);

        $wallet = $wallets->freeze($customer, $validated['reason']);

        $audit->log('admin.wallet_frozen', $request->user(), $wallet, [
            'reason' => $validated['reason'],
            'customer_id' => $customer->id,
            'balance' => (int) $wallet->balance,
        ]);

        $notifications->notify(
            $customer->id,
            'wallet.restricted',
            'Wallet restricted',
            'Your wallet has been restricted: '.$validated['reason'].' Contact support if you need help.',
            ['wallet_id' => $wallet->id],
        );

        return back()->with('status', 'Wallet frozen. Debits, transfers and withdrawals are blocked.');
    }

    public function unfreeze(
        Request $request,
        Wallet $wallet,
        WalletService $wallets,
        AuditLogger $audit,
        NotificationService $notifications,
    ): RedirectResponse {
        $customer = $this->adjustableCustomer($wallet);

        $wallet = $wallets->unfreeze($customer);

        $audit->log('admin.wallet_unfrozen', $request->user(), $wallet, [
            'customer_id' => $customer->id,
            'balance' => (int) $wallet->balance,
        ]);

        $notifications->notify(
            $customer->id,
            'wallet.unrestricted',
            'Wallet restored',
            'Your wallet restriction has been lifted. You can send and withdraw funds again.',
            ['wallet_id' => $wallet->id],
        );

        return back()->with('status', 'Wallet restriction lifted.');
    }

    private function adjustableCustomer(Wallet $wallet): User
    {
        if ($wallet->isSystem()) {
            abort(404);
        }

        $customer = $wallet->user;

        if ($customer === null) {
            throw ValidationException::withMessages([
                'wallet' => ['This wallet belongs to a deleted customer.'],
            ]);
        }

        return $customer;
    }
}
