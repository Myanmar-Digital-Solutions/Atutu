<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\InteractsWithAdminPanel;
use App\Modules\Savings\Models\SavingsAccount;
use App\Modules\Savings\Models\SavingsPlan;
use App\Modules\Savings\Models\SavingsTransaction;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminSavingsController extends Controller
{
    use InteractsWithAdminPanel;

    public function index(): View
    {
        $stats = $this->overviewStats();

        $accounts = SavingsAccount::query()
            ->with(['user', 'plan'])
            ->latest('id')
            ->limit(8)
            ->get();

        $upcoming = SavingsAccount::query()
            ->with(['user', 'plan'])
            ->whereNotNull('maturity_at')
            ->whereIn('status', $this->openStatuses())
            ->orderBy('maturity_at')
            ->limit(6)
            ->get();

        return view('admin.savings.index', compact('stats', 'accounts', 'upcoming'));
    }

    public function plans(): View
    {
        $open = $this->openStatuses();

        $plans = SavingsPlan::query()
            ->withCount('accounts')
            ->withSum(
                ['accounts as principal_held' => fn ($query) => $query->whereIn('status', $open)],
                'principal',
            )
            ->withSum(
                ['accounts as interest_held' => fn ($query) => $query->whereIn('status', $open)],
                'interest_accrued',
            )
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $stats = [
            'plans' => $plans->count(),
            'active' => $plans->where('is_active', true)->count(),
            'accounts' => SavingsAccount::query()->count(),
            'principal' => (int) SavingsAccount::query()
                ->whereIn('status', $this->openStatuses())
                ->sum('principal'),
        ];

        return view('admin.savings.plans', compact('plans', 'stats'));
    }

    public function accounts(Request $request): View
    {
        $status = (string) $request->query('status', '');
        $planId = $request->query('plan');
        $search = trim((string) $request->query('q', ''));

        $accounts = $this->filteredAccounts($request)
            ->latest('id')
            ->paginate(100)
            ->withQueryString();

        $open = $this->openStatuses();

        $stats = [
            'total' => SavingsAccount::query()->count(),
            'active' => SavingsAccount::query()
                ->where('status', SavingsAccount::STATUS_ACTIVE)
                ->count(),
            'matured' => SavingsAccount::query()
                ->where('status', SavingsAccount::STATUS_MATURED)
                ->count(),
            'closed' => SavingsAccount::query()
                ->where('status', SavingsAccount::STATUS_CLOSED)
                ->count(),
            'balance' => (int) SavingsAccount::query()
                ->whereIn('status', $open)
                ->sum('principal')
                + (int) SavingsAccount::query()
                    ->whereIn('status', $open)
                    ->sum('interest_accrued'),
        ];

        $plans = SavingsPlan::query()
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        return view('admin.savings.accounts', compact('accounts', 'stats', 'plans', 'status', 'planId', 'search'));
    }

    public function exportAccounts(Request $request, AuditLogger $audit): StreamedResponse
    {
        $rows = $this->filteredAccounts($request)
            ->latest('id')
            ->cursor()
            ->map(fn (SavingsAccount $account) => [
                $account->id,
                $account->number,
                $account->name,
                $account->user?->displayName(),
                $account->user?->phone,
                $account->plan?->name,
                $account->term_days > 0 ? $account->term_days.' days' : 'Flexible',
                (int) $account->principal,
                (int) $account->interest_accrued,
                $account->balance(),
                $account->currency,
                $account->status,
                $account->opened_at?->toDateTimeString(),
                $account->maturity_at?->toDateTimeString(),
            ]);

        $audit->log('admin.savings_accounts_exported', $request->user(), null, [
            'status' => $request->query('status'),
            'plan' => $request->query('plan'),
        ]);

        return $this->csvDownload(
            'atutu-savings-accounts-'.now()->format('Ymd-His').'.csv',
            ['ID', 'Account', 'Name', 'Customer', 'Phone', 'Plan', 'Term', 'Principal', 'Interest accrued', 'Balance', 'Currency', 'Status', 'Opened', 'Maturity'],
            $rows,
        );
    }

    private function filteredAccounts(Request $request): Builder
    {
        $status = (string) $request->query('status', '');
        $planId = $request->query('plan');
        $search = trim((string) $request->query('q', ''));

        return SavingsAccount::query()
            ->with(['user', 'plan'])
            ->when(
                in_array($status, SavingsAccount::STATUSES, true),
                fn ($query) => $query->where('status', $status),
            )
            ->when(
                is_numeric($planId),
                fn ($query) => $query->where('savings_plan_id', (int) $planId),
            )
            ->when($search !== '', function ($query) use ($search) {
                $query->where(function ($query) use ($search) {
                    $query->where('number', 'like', '%'.$search.'%')
                        ->orWhere('name', 'like', '%'.$search.'%')
                        ->orWhereHas('user', fn ($user) => $user
                            ->where('name', 'like', '%'.$search.'%')
                            ->orWhere('phone', 'like', '%'.$search.'%'));
                });
            });
    }

    public function showAccount(SavingsAccount $account): View
    {
        $account->load(['user', 'plan']);

        $transactions = $account->transactions()
            ->latest('id')
            ->paginate(100)
            ->withQueryString();

        $summary = [
            'principal' => (int) $account->principal,
            'interest_accrued' => (int) $account->interest_accrued,
            'interest_paid' => (int) $account->interest_paid,
            'total_deposited' => (int) $account->total_deposited,
            'balance' => $account->balance(),
            'currency' => $account->currency,
        ];

        return view('admin.savings.account', compact('account', 'transactions', 'summary'));
    }

    public function transactions(Request $request): View
    {
        $type = (string) $request->query('type', '');
        $search = trim((string) $request->query('q', ''));

        $transactions = $this->filteredTransactions($request)
            ->latest('id')
            ->paginate(100)
            ->withQueryString();

        $totals = SavingsTransaction::query()
            ->selectRaw('type, sum(amount) as total')
            ->groupBy('type')
            ->pluck('total', 'type');

        $stats = [
            'deposits' => (int) ($totals[SavingsTransaction::TYPE_DEPOSIT] ?? 0),
            'withdrawals' => (int) ($totals[SavingsTransaction::TYPE_WITHDRAWAL] ?? 0),
            'interest' => (int) ($totals[SavingsTransaction::TYPE_INTEREST] ?? 0),
            'entries' => SavingsTransaction::query()->count(),
        ];

        return view('admin.savings.transactions', compact('transactions', 'stats', 'type', 'search'));
    }

    public function exportTransactions(Request $request, AuditLogger $audit): StreamedResponse
    {
        $rows = $this->filteredTransactions($request)
            ->latest('id')
            ->cursor()
            ->map(fn (SavingsTransaction $transaction) => [
                $transaction->id,
                $transaction->created_at?->toDateTimeString(),
                $transaction->type,
                $transaction->account?->number,
                $transaction->account?->name,
                $transaction->user?->displayName(),
                $transaction->user?->phone,
                (int) $transaction->amount,
                (int) $transaction->balance_after,
                $transaction->description,
            ]);

        $audit->log('admin.savings_transactions_exported', $request->user(), null, [
            'type' => $request->query('type'),
            'from' => $request->query('from'),
            'to' => $request->query('to'),
        ]);

        return $this->csvDownload(
            'atutu-savings-transactions-'.now()->format('Ymd-His').'.csv',
            ['ID', 'Date', 'Type', 'Account', 'Account name', 'Customer', 'Phone', 'Amount', 'Balance after', 'Description'],
            $rows,
        );
    }

    private function filteredTransactions(Request $request): Builder
    {
        $type = (string) $request->query('type', '');
        $search = trim((string) $request->query('q', ''));
        [$from, $to] = $this->dateRange($request);

        return SavingsTransaction::query()
            ->with(['account.plan', 'user'])
            ->when(
                in_array($type, SavingsTransaction::TYPES, true),
                fn ($query) => $query->where('type', $type),
            )
            ->when($search !== '', function ($query) use ($search) {
                $query->where(function ($query) use ($search) {
                    $query->whereHas('account', fn ($account) => $account
                        ->where('number', 'like', '%'.$search.'%')
                        ->orWhere('name', 'like', '%'.$search.'%'))
                        ->orWhereHas('user', fn ($user) => $user
                            ->where('name', 'like', '%'.$search.'%')
                            ->orWhere('phone', 'like', '%'.$search.'%'));
                });
            })
            ->when($from !== null, fn ($query) => $query->where('created_at', '>=', $from))
            ->when($to !== null, fn ($query) => $query->where('created_at', '<=', $to));
    }

    public function maturities(Request $request): View
    {
        $window = (string) $request->query('window', '30');

        if (! in_array($window, ['7', '30', '90', 'all'], true)) {
            $window = '30';
        }

        $status = (string) $request->query('status', '');
        $cutoff = $window === 'all' ? null : now()->addDays((int) $window)->endOfDay();

        $accounts = SavingsAccount::query()
            ->with(['user', 'plan'])
            ->whereNotNull('maturity_at')
            ->whereIn('status', $this->openStatuses())
            ->when(
                in_array($status, SavingsAccount::STATUSES, true),
                fn ($query) => $query->where('status', $status),
            )
            ->when($cutoff !== null, fn ($query) => $query->where(function ($query) use ($cutoff) {
                $query->where('maturity_at', '<=', $cutoff)
                    ->orWhere('status', SavingsAccount::STATUS_MATURED);
            }))
            ->orderBy('maturity_at')
            ->paginate(100)
            ->withQueryString();

        $stats = [
            'due_week' => SavingsAccount::query()
                ->where('status', SavingsAccount::STATUS_ACTIVE)
                ->whereBetween('maturity_at', [now(), now()->addDays(7)->endOfDay()])
                ->count(),
            'due_month' => SavingsAccount::query()
                ->where('status', SavingsAccount::STATUS_ACTIVE)
                ->whereBetween('maturity_at', [now(), now()->addDays(30)->endOfDay()])
                ->count(),
            'matured' => SavingsAccount::query()
                ->where('status', SavingsAccount::STATUS_MATURED)
                ->count(),
            'locked_principal' => (int) SavingsAccount::query()
                ->where('status', SavingsAccount::STATUS_ACTIVE)
                ->whereBetween('maturity_at', [now(), now()->addDays(30)->endOfDay()])
                ->sum('principal'),
        ];

        return view('admin.savings.maturities', compact('accounts', 'stats', 'window', 'status'));
    }

    public function interest(Request $request): View
    {
        $open = $this->openStatuses();

        $stats = [
            'accrued' => (int) SavingsAccount::query()
                ->whereIn('status', $open)
                ->sum('interest_accrued'),
            'paid' => (int) SavingsAccount::query()->sum('interest_paid'),
            'credited' => (int) SavingsTransaction::query()
                ->where('type', SavingsTransaction::TYPE_INTEREST)
                ->where('created_at', '>=', now()->subDays(30))
                ->sum('amount'),
            'earning' => SavingsAccount::query()
                ->where('status', SavingsAccount::STATUS_ACTIVE)
                ->count(),
        ];

        $series = $this->dailySeries(
            $request,
            'savings_transactions',
            'created_at',
            'COALESCE(SUM(amount), 0)',
            14,
            fn ($query) => $query->where('type', SavingsTransaction::TYPE_INTEREST),
        );

        $planNames = SavingsPlan::query()->pluck('name', 'id');

        $byPlan = SavingsAccount::query()
            ->whereIn('status', $open)
            ->selectRaw('savings_plan_id, count(*) as accounts, sum(interest_accrued) as accrued')
            ->groupBy('savings_plan_id')
            ->orderByDesc('accrued')
            ->get()
            ->map(fn (SavingsAccount $row) => [
                'label' => $planNames[$row->savings_plan_id] ?? 'Deleted plan',
                'value' => (int) $row->accrued,
            ]);

        $transactions = SavingsTransaction::query()
            ->with(['account.plan', 'user'])
            ->where('type', SavingsTransaction::TYPE_INTEREST)
            ->latest('id')
            ->paginate(100)
            ->withQueryString();

        return view('admin.savings.interest', compact('stats', 'series', 'byPlan', 'transactions'));
    }

    public function reports(Request $request): View
    {
        [$from, $to] = $this->dateRange($request);
        $from = $from ?? now()->subDays(29)->startOfDay();
        $to = $to ?? now()->endOfDay();

        $open = $this->openStatuses();

        $stats = [
            'new_accounts' => SavingsAccount::query()
                ->whereBetween('opened_at', [$from, $to])
                ->count(),
            'deposits' => (int) SavingsTransaction::query()
                ->where('type', SavingsTransaction::TYPE_DEPOSIT)
                ->whereBetween('created_at', [$from, $to])
                ->sum('amount'),
            'withdrawals' => (int) SavingsTransaction::query()
                ->where('type', SavingsTransaction::TYPE_WITHDRAWAL)
                ->whereBetween('created_at', [$from, $to])
                ->sum('amount'),
            'interest' => (int) SavingsTransaction::query()
                ->where('type', SavingsTransaction::TYPE_INTEREST)
                ->whereBetween('created_at', [$from, $to])
                ->sum('amount'),
            'active_now' => SavingsAccount::query()
                ->where('status', SavingsAccount::STATUS_ACTIVE)
                ->count(),
            'balance_now' => (int) SavingsAccount::query()
                ->whereIn('status', $open)
                ->sum('principal')
                + (int) SavingsAccount::query()
                    ->whereIn('status', $open)
                    ->sum('interest_accrued'),
        ];

        $depositSeries = $this->dailySeries(
            $request,
            'savings_transactions',
            'created_at',
            'COALESCE(SUM(amount), 0)',
            14,
            fn ($query) => $query->where('type', SavingsTransaction::TYPE_DEPOSIT),
        );

        $withdrawalSeries = $this->dailySeries(
            $request,
            'savings_transactions',
            'created_at',
            'COALESCE(SUM(amount), 0)',
            14,
            fn ($query) => $query->where('type', SavingsTransaction::TYPE_WITHDRAWAL),
        );

        $planNames = SavingsPlan::query()->pluck('name', 'id');

        $planItems = SavingsAccount::query()
            ->whereIn('status', $open)
            ->selectRaw('savings_plan_id, count(*) as accounts')
            ->groupBy('savings_plan_id')
            ->orderByDesc('accounts')
            ->get()
            ->map(fn (SavingsAccount $row) => [
                'label' => $planNames[$row->savings_plan_id] ?? 'Deleted plan',
                'value' => (int) $row->accounts,
            ]);

        $statusRows = SavingsAccount::query()
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $statusItems = collect(SavingsAccount::STATUSES)
            ->map(fn (string $option) => [
                'label' => ucfirst($option),
                'value' => (int) ($statusRows[$option] ?? 0),
            ])
            ->filter(fn (array $item) => $item['value'] > 0)
            ->values();

        $topSavers = SavingsAccount::query()
            ->whereIn('status', $open)
            ->selectRaw('user_id, sum(principal + interest_accrued) as total')
            ->groupBy('user_id')
            ->orderByDesc('total')
            ->limit(8)
            ->get()
            ->load('user');

        $saverItems = $topSavers->map(fn (SavingsAccount $row) => [
            'label' => $row->user?->displayName() ?? 'Deleted member',
            'value' => (int) $row->total,
        ]);

        return view('admin.savings.reports', compact(
            'stats',
            'depositSeries',
            'withdrawalSeries',
            'planItems',
            'statusItems',
            'saverItems',
            'from',
            'to',
        ));
    }

    public function edit(SavingsPlan $plan): View
    {
        return view('admin.savings.form', compact('plan'));
    }

    public function update(
        Request $request,
        SavingsPlan $plan,
        AuditLogger $audit,
    ): RedirectResponse {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:255'],
            'interest_percent' => ['required', 'numeric', 'min:0', 'max:100'],
            'min_amount' => ['required', 'integer', 'min:1'],
            'max_amount' => ['nullable', 'integer', 'min:1'],
            'allow_early_withdrawal' => ['nullable', 'boolean'],
            'is_active' => ['nullable', 'boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:1000'],
        ]);

        if (
            isset($validated['max_amount'])
            && (int) $validated['max_amount'] < (int) $validated['min_amount']
        ) {
            return back()->withErrors([
                'max_amount' => 'The maximum must be greater than the minimum amount.',
            ])->withInput();
        }

        $before = $plan->only(['interest_bps', 'min_amount', 'max_amount', 'is_active']);

        $plan->forceFill([
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            'interest_bps' => (int) round(((float) $validated['interest_percent']) * 100),
            'min_amount' => (int) $validated['min_amount'],
            'max_amount' => $validated['max_amount'] ?? null,
            'allow_early_withdrawal' => $request->boolean('allow_early_withdrawal'),
            'is_active' => $request->boolean('is_active'),
            'sort_order' => (int) ($validated['sort_order'] ?? $plan->sort_order),
        ])->save();

        $audit->log('admin.savings_plan_updated', $request->user(), $plan, [
            'before' => $before,
            'after' => $plan->only(['interest_bps', 'min_amount', 'max_amount', 'is_active']),
        ]);

        return redirect()
            ->route('admin.savings.plans.index')
            ->with('status', 'Savings plan updated. Existing accounts keep their original rate.');
    }

    public function toggle(Request $request, SavingsPlan $plan, AuditLogger $audit): RedirectResponse
    {
        $plan->forceFill(['is_active' => ! $plan->is_active])->save();

        $audit->log('admin.savings_plan_toggled', $request->user(), $plan, [
            'is_active' => $plan->is_active,
        ]);

        return redirect()
            ->route('admin.savings.plans.index')
            ->with('status', $plan->is_active ? 'Plan is now available.' : 'Plan hidden from customers.');
    }

    /**
     * @return list<string>
     */
    private function openStatuses(): array
    {
        return [SavingsAccount::STATUS_ACTIVE, SavingsAccount::STATUS_MATURED];
    }

    /**
     * @return array<string, int>
     */
    private function overviewStats(): array
    {
        $open = $this->openStatuses();

        return [
            'accounts' => SavingsAccount::query()->count(),
            'open' => SavingsAccount::query()->whereIn('status', $open)->count(),
            'principal' => (int) SavingsAccount::query()
                ->whereIn('status', $open)
                ->sum('principal'),
            'interest' => (int) SavingsAccount::query()
                ->whereIn('status', $open)
                ->sum('interest_accrued'),
            'paid' => (int) SavingsAccount::query()->sum('interest_paid'),
            'deposits' => (int) SavingsTransaction::query()
                ->where('type', SavingsTransaction::TYPE_DEPOSIT)
                ->sum('amount'),
            'matured' => SavingsAccount::query()
                ->where('status', SavingsAccount::STATUS_MATURED)
                ->count(),
        ];
    }
}
