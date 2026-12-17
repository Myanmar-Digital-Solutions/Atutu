<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\InteractsWithAdminPanel;
use App\Modules\Memberships\Models\LoyaltyAccount;
use App\Modules\Memberships\Models\LoyaltyTransaction;
use App\Modules\Memberships\Services\LoyaltyService;
use App\Modules\Rewards\Support\TierProgram;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminLoyaltyController extends Controller
{
    use InteractsWithAdminPanel;

    private const REASONS = [
        LoyaltyTransaction::REASON_EARNED,
        LoyaltyTransaction::REASON_REDEEMED,
        LoyaltyTransaction::REASON_REFUNDED,
        LoyaltyTransaction::REASON_REVERSED,
        LoyaltyTransaction::REASON_ADJUSTMENT,
    ];

    private const SOURCES = [
        LoyaltyTransaction::SOURCE_ORDER,
        LoyaltyTransaction::SOURCE_DONATION,
        LoyaltyTransaction::SOURCE_MEMBERSHIP,
        LoyaltyTransaction::SOURCE_WALLET_TRANSFER,
        LoyaltyTransaction::SOURCE_WALLET_PAYMENT,
    ];

    public function index(Request $request): View
    {
        $stats = [
            'outstanding' => (int) LoyaltyAccount::query()->sum('points_balance'),
            'members' => LoyaltyAccount::query()->where('points_balance', '>', 0)->count(),
            'lifetime' => (int) LoyaltyAccount::query()->sum('lifetime_points'),
            'redeemed' => (int) abs((int) LoyaltyTransaction::query()->where('reason', LoyaltyTransaction::REASON_REDEEMED)->sum('points')),
            'adjustments_30d' => LoyaltyTransaction::query()
                ->where('reason', LoyaltyTransaction::REASON_ADJUSTMENT)
                ->where('created_at', '>=', now()->subDays(30))
                ->count(),
            'avg' => (int) round((float) LoyaltyAccount::query()->avg('points_balance')),
        ];

        $topAccounts = LoyaltyAccount::query()
            ->with('user')
            ->where('points_balance', '>', 0)
            ->orderByDesc('points_balance')
            ->take(8)
            ->get()
            ->map(fn (LoyaltyAccount $account) => [
                'label' => $account->user?->displayName() ?? 'User #'.$account->user_id,
                'value' => (int) $account->points_balance,
            ]);

        $series = $this->dailySeries($request, 'loyalty_transactions', 'created_at', 'COUNT(*)', 14);

        $tierBreakdown = $this->tierBreakdown();

        $recentTransactions = LoyaltyTransaction::query()
            ->with(['user', 'order'])
            ->latest('id')
            ->limit(8)
            ->get();

        return view('admin.loyalty.index', compact(
            'stats',
            'topAccounts',
            'series',
            'tierBreakdown',
            'recentTransactions',
        ));
    }

    public function accounts(Request $request): View
    {
        $search = trim((string) $request->query('q'));
        $minBalance = (int) $request->query('min_balance', 0);

        [$sort] = $this->resolveSort($request, [
            'balance' => 'points_balance',
            'lifetime' => 'lifetime_points',
            'spend' => 'lifetime_spend',
            'newest' => 'id',
            'oldest' => 'id',
        ], 'balance');

        $accounts = LoyaltyAccount::query()
            ->with('user')
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $query) use ($search): void {
                    if (ctype_digit($search)) {
                        $query->where('user_id', (int) $search);
                    }

                    $query->orWhereHas('user', function (Builder $query) use ($search): void {
                        $query->where('name', 'like', '%'.$search.'%');
                    });
                });
            })
            ->when($minBalance > 0, fn (Builder $query) => $query->where('points_balance', '>=', $minBalance))
            ->when($sort === 'lifetime', fn (Builder $q) => $q->orderByDesc('lifetime_points'))
            ->when($sort === 'spend', fn (Builder $q) => $q->orderByDesc('lifetime_spend'))
            ->when($sort === 'newest', fn (Builder $q) => $q->orderByDesc('id'))
            ->when($sort === 'oldest', fn (Builder $q) => $q->orderBy('id'))
            ->when($sort === 'balance', fn (Builder $q) => $q->orderByDesc('points_balance'))
            ->paginate(100)
            ->withQueryString();

        $stats = [
            'linked' => LoyaltyAccount::query()->count(),
            'holders' => LoyaltyAccount::query()->where('points_balance', '>', 0)->count(),
            'outstanding' => (int) LoyaltyAccount::query()->sum('points_balance'),
            'avg' => (int) round((float) LoyaltyAccount::query()->avg('points_balance')),
        ];

        return view('admin.loyalty.accounts', compact('accounts', 'search', 'minBalance', 'sort', 'stats'));
    }

    public function exportList(Request $request, AuditLogger $audit): StreamedResponse
    {
        $search = trim((string) $request->query('q'));
        $minBalance = (int) $request->query('min_balance', 0);

        $rows = LoyaltyAccount::query()
            ->with('user')
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $query) use ($search): void {
                    if (ctype_digit($search)) {
                        $query->where('user_id', (int) $search);
                    }

                    $query->orWhereHas('user', function (Builder $query) use ($search): void {
                        $query->where('name', 'like', '%'.$search.'%');
                    });
                });
            })
            ->when($minBalance > 0, fn (Builder $query) => $query->where('points_balance', '>=', $minBalance))
            ->orderByDesc('points_balance')
            ->cursor()
            ->map(fn (LoyaltyAccount $account) => [
                $account->id,
                $account->user_id,
                $account->user?->displayName(),
                $account->user?->phone,
                $account->points_balance,
                $account->lifetime_points,
                $account->lifetime_spend,
                optional($account->created_at)->toDateTimeString(),
            ]);

        $audit->log('admin.loyalty_exported', $request->user(), null, ['search' => $search]);

        return $this->csvDownload(
            'atutu-loyalty-'.now()->format('Ymd-His').'.csv',
            ['ID', 'Member ID', 'Customer', 'Phone', 'Points balance', 'Lifetime points', 'Lifetime spend', 'Opened'],
            $rows,
        );
    }

    public function transactions(Request $request): View
    {
        $search = trim((string) $request->query('q'));
        $reason = $this->allowedFilter($request->query('reason'), self::REASONS);
        $source = $this->allowedFilter($request->query('source'), self::SOURCES);

        [$sort] = $this->resolveSort($request, [
            'newest' => 'id',
            'oldest' => 'id',
            'points' => 'points',
        ], 'newest');

        $transactions = $this->transactionQuery($request, $search, $reason, $source)
            ->with(['user', 'order'])
            ->when($sort === 'oldest', fn (Builder $q) => $q->orderBy('id'))
            ->when($sort === 'newest', fn (Builder $q) => $q->orderByDesc('id'))
            ->when($sort === 'points', fn (Builder $q) => $q->orderByDesc('points'))
            ->paginate(100)
            ->withQueryString();

        $totals = $this->transactionQuery($request, $search, $reason, $source)
            ->selectRaw('COUNT(*) as entries, COALESCE(SUM(CASE WHEN points > 0 THEN points ELSE 0 END), 0) as issued, COALESCE(SUM(CASE WHEN points < 0 THEN -points ELSE 0 END), 0) as spent, COALESCE(SUM(points), 0) as net')
            ->first();

        $stats = [
            'entries' => (int) ($totals->entries ?? 0),
            'issued' => (int) ($totals->issued ?? 0),
            'spent' => (int) ($totals->spent ?? 0),
            'net' => (int) ($totals->net ?? 0),
        ];

        return view('admin.loyalty.transactions', compact(
            'transactions',
            'search',
            'reason',
            'source',
            'sort',
            'stats',
        ));
    }

    public function exportTransactions(Request $request, AuditLogger $audit): StreamedResponse
    {
        $search = trim((string) $request->query('q'));
        $reason = $this->allowedFilter($request->query('reason'), self::REASONS);
        $source = $this->allowedFilter($request->query('source'), self::SOURCES);

        $rows = $this->transactionQuery($request, $search, $reason, $source)
            ->with('user')
            ->orderByDesc('id')
            ->cursor()
            ->map(fn (LoyaltyTransaction $transaction) => [
                $transaction->id,
                $transaction->user_id,
                $transaction->user?->displayName(),
                $transaction->points,
                $transaction->balance_after,
                $transaction->reason,
                $transaction->source,
                $transaction->source_id,
                $transaction->order_id,
                $transaction->note,
                optional($transaction->created_at)->toDateTimeString(),
            ]);

        $audit->log('admin.loyalty_transactions_exported', $request->user(), null, [
            'reason' => $reason,
            'source' => $source,
        ]);

        return $this->csvDownload(
            'atutu-loyalty-transactions-'.now()->format('Ymd-His').'.csv',
            ['ID', 'Member ID', 'Customer', 'Points', 'Balance after', 'Reason', 'Source', 'Source ID', 'Order ID', 'Note', 'Created'],
            $rows,
        );
    }

    public function redemptions(Request $request): View
    {
        $search = trim((string) $request->query('q'));

        $base = $this->redemptionQuery($request, $search);

        $redemptions = (clone $base)
            ->with(['user', 'order'])
            ->latest('id')
            ->paginate(100)
            ->withQueryString();

        $totals = (clone $base)
            ->selectRaw('COUNT(*) as entries, COALESCE(SUM(points), 0) as points, COUNT(DISTINCT user_id) as members, COUNT(DISTINCT order_id) as orders')
            ->first();

        $points = abs((int) ($totals->points ?? 0));
        $entries = (int) ($totals->entries ?? 0);

        $stats = [
            'entries' => $entries,
            'points' => $points,
            'value' => $points * max(0, (int) config('atutu.loyalty.point_value', 1)),
            'members' => (int) ($totals->members ?? 0),
            'orders' => (int) ($totals->orders ?? 0),
            'avg' => $entries > 0 ? (int) round($points / $entries) : 0,
        ];

        $topRedeemers = (clone $base)
            ->selectRaw('user_id, SUM(points) as redeemed')
            ->groupBy('user_id')
            ->orderBy('redeemed')
            ->limit(8)
            ->get();

        $redeemers = User::query()
            ->whereIn('id', $topRedeemers->pluck('user_id'))
            ->get()
            ->keyBy('id');

        $topRedeemers = $topRedeemers
            ->map(fn ($row) => [
                'label' => $redeemers->get($row->user_id)?->displayName() ?? 'User #'.$row->user_id,
                'value' => abs((int) $row->redeemed),
            ])
            ->values();

        return view('admin.loyalty.redemptions', compact('redemptions', 'search', 'stats', 'topRedeemers'));
    }

    public function exportRedemptions(Request $request, AuditLogger $audit): StreamedResponse
    {
        $search = trim((string) $request->query('q'));

        $rows = $this->redemptionQuery($request, $search)
            ->with('user')
            ->orderByDesc('id')
            ->cursor()
            ->map(fn (LoyaltyTransaction $transaction) => [
                $transaction->id,
                $transaction->user_id,
                $transaction->user?->displayName(),
                abs((int) $transaction->points),
                $transaction->order_id,
                $transaction->note,
                optional($transaction->created_at)->toDateTimeString(),
            ]);

        $audit->log('admin.loyalty_redemptions_exported', $request->user(), null, ['search' => $search]);

        return $this->csvDownload(
            'atutu-loyalty-redemptions-'.now()->format('Ymd-His').'.csv',
            ['ID', 'Member ID', 'Customer', 'Points redeemed', 'Order ID', 'Note', 'Created'],
            $rows,
        );
    }

    public function tiers(): View
    {
        $tiers = TierProgram::tiers();
        $rows = $this->tierRows($tiers);

        $stats = [
            'tiers' => count($tiers),
            'members' => (int) $rows->sum('members'),
            'top' => (int) ($rows->last()['members'] ?? 0),
            'points' => (int) $rows->sum('points'),
            'spend' => (int) $rows->sum('spend'),
            'average' => (int) round((float) LoyaltyAccount::query()->avg('lifetime_spend')),
        ];

        return view('admin.loyalty.tiers', compact('tiers', 'rows', 'stats'));
    }

    public function reports(Request $request): View
    {
        $base = $this->applyDateRange(LoyaltyTransaction::query(), $request);

        $totals = (clone $base)
            ->selectRaw('COUNT(*) as entries, COALESCE(SUM(CASE WHEN points > 0 THEN points ELSE 0 END), 0) as issued, COALESCE(SUM(CASE WHEN points < 0 THEN -points ELSE 0 END), 0) as spent, COUNT(DISTINCT user_id) as members')
            ->first();

        $entries = (int) ($totals->entries ?? 0);
        $issued = (int) ($totals->issued ?? 0);
        $spent = (int) ($totals->spent ?? 0);
        $members = (int) ($totals->members ?? 0);

        $stats = [
            'entries' => $entries,
            'issued' => $issued,
            'spent' => $spent,
            'net' => $issued - $spent,
            'members' => $members,
            'avg' => $members > 0 ? (int) round(($issued - $spent) / $members) : 0,
        ];

        $issuedSeries = $this->dailySeries(
            $request,
            'loyalty_transactions',
            'created_at',
            'COALESCE(SUM(CASE WHEN points > 0 THEN points ELSE 0 END), 0)',
            30,
        );

        $spentSeries = $this->dailySeries(
            $request,
            'loyalty_transactions',
            'created_at',
            'COALESCE(SUM(CASE WHEN points < 0 THEN -points ELSE 0 END), 0)',
            30,
        );

        $sourceBreakdown = (clone $base)
            ->selectRaw('COALESCE(source, reason) as bucket, COUNT(*) as entries, COALESCE(SUM(CASE WHEN points > 0 THEN points ELSE 0 END), 0) as issued, COALESCE(SUM(CASE WHEN points < 0 THEN -points ELSE 0 END), 0) as spent')
            ->groupByRaw('COALESCE(source, reason)')
            ->orderByDesc('entries')
            ->get();

        $topEarners = (clone $base)
            ->where('points', '>', 0)
            ->selectRaw('user_id, SUM(points) as earned')
            ->groupBy('user_id')
            ->orderByDesc('earned')
            ->limit(8)
            ->get();

        $earners = User::query()
            ->whereIn('id', $topEarners->pluck('user_id'))
            ->get()
            ->keyBy('id');

        $topEarners = $topEarners
            ->map(fn ($row) => [
                'label' => $earners->get($row->user_id)?->displayName() ?? 'User #'.$row->user_id,
                'value' => (int) $row->earned,
            ])
            ->values();

        return view('admin.loyalty.reports', compact(
            'stats',
            'issuedSeries',
            'spentSeries',
            'sourceBreakdown',
            'topEarners',
        ));
    }

    public function exportReports(Request $request, AuditLogger $audit): StreamedResponse
    {
        $rows = $this->applyDateRange(LoyaltyTransaction::query(), $request)
            ->selectRaw('COALESCE(source, reason) as bucket, COUNT(*) as entries, COALESCE(SUM(CASE WHEN points > 0 THEN points ELSE 0 END), 0) as issued, COALESCE(SUM(CASE WHEN points < 0 THEN -points ELSE 0 END), 0) as spent')
            ->groupByRaw('COALESCE(source, reason)')
            ->orderByDesc('entries')
            ->cursor()
            ->map(fn ($row) => [
                $row->bucket,
                (int) $row->entries,
                (int) $row->issued,
                (int) $row->spent,
                (int) $row->issued - (int) $row->spent,
            ]);

        $audit->log('admin.loyalty_reports_exported', $request->user(), null, [
            'from' => $request->query('from'),
            'to' => $request->query('to'),
        ]);

        return $this->csvDownload(
            'atutu-loyalty-report-'.now()->format('Ymd-His').'.csv',
            ['Source', 'Entries', 'Issued', 'Spent', 'Net'],
            $rows,
        );
    }

    public function settings(): View
    {
        $settings = [
            'point_value' => (int) config('atutu.loyalty.point_value', 1),
            'earn_amount' => (int) config('atutu.loyalty.earn_amount', 1000),
            'points_per_amount' => (int) config('atutu.loyalty.points_per_amount', 1),
            'max_redeem_percent' => (int) config('atutu.loyalty.max_redeem_percent', 50),
            'history_limit' => (int) config('atutu.loyalty.history_limit', 30),
            'currency' => (string) config('atutu.memberships.currency', 'MMK'),
        ];

        $tiers = TierProgram::tiers();

        return view('admin.loyalty.settings', compact('settings', 'tiers'));
    }

    public function show(Request $request, User $user): View
    {
        $account = LoyaltyAccount::query()->where('user_id', $user->id)->first();

        $reason = (string) $request->query('reason', 'all');
        $search = trim((string) $request->query('q'));

        $transactions = LoyaltyTransaction::query()
            ->where('user_id', $user->id)
            ->when($reason !== 'all' && $reason !== '', fn (Builder $q) => $q->where('reason', $reason))
            ->when($search !== '', fn (Builder $q) => $q->where('note', 'like', '%'.$search.'%'))
            ->when($request->query('from') || $request->query('to'), fn (Builder $q) => $this->applyDateRange($q, $request))
            ->with('order')
            ->latest('id')
            ->paginate(100)
            ->withQueryString();

        $stats = [
            'balance' => (int) ($account?->points_balance ?? 0),
            'lifetime' => (int) ($account?->lifetime_points ?? 0),
            'spend' => (int) ($account?->lifetime_spend ?? 0),
            'earned' => (int) LoyaltyTransaction::query()->where('user_id', $user->id)->where('points', '>', 0)->sum('points'),
            'spent' => (int) abs((int) LoyaltyTransaction::query()->where('user_id', $user->id)->where('points', '<', 0)->sum('points')),
            'entries' => LoyaltyTransaction::query()->where('user_id', $user->id)->count(),
        ];

        $tier = TierProgram::summary((int) ($account?->lifetime_spend ?? 0));

        $reasons = LoyaltyTransaction::query()
            ->where('user_id', $user->id)
            ->select('reason')
            ->whereNotNull('reason')
            ->distinct()
            ->orderBy('reason')
            ->pluck('reason');

        return view('admin.loyalty.show', compact(
            'user',
            'account',
            'transactions',
            'stats',
            'reasons',
            'reason',
            'search',
            'tier',
        ));
    }

    public function adjust(
        Request $request,
        User $user,
        LoyaltyService $loyalty,
        AuditLogger $audit,
    ): RedirectResponse {
        $validated = $request->validate([
            'points' => ['required', 'integer', 'not_in:0', 'min:-1000000', 'max:1000000'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $transaction = $loyalty->adjust(
            $user,
            (int) $validated['points'],
            $validated['note'] ?? 'Adjusted by admin',
        );

        $audit->log('admin.loyalty_adjusted', $request->user(), $user, [
            'points' => $transaction->points,
            'balance_after' => $transaction->balance_after,
        ]);

        return back()->with(
            'status',
            'Adjusted '.$transaction->points.' points for user #'.$user->id.'.',
        );
    }

    /**
     * @param  list<string>  $allowed
     */
    private function allowedFilter(mixed $value, array $allowed): string
    {
        $value = (string) $value;

        return in_array($value, $allowed, true) ? $value : 'all';
    }

    /**
     * @return Builder<LoyaltyTransaction>
     */
    private function transactionQuery(Request $request, string $search, string $reason, string $source): Builder
    {
        return LoyaltyTransaction::query()
            ->when($reason !== 'all', fn (Builder $q) => $q->where('reason', $reason))
            ->when($source !== 'all', fn (Builder $q) => $q->where('source', $source))
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $query) use ($search): void {
                    $query->where('note', 'like', '%'.$search.'%');

                    if (ctype_digit($search)) {
                        $query->orWhere('user_id', (int) $search)
                            ->orWhere('id', (int) $search);
                    }

                    $query->orWhereHas('user', function (Builder $query) use ($search): void {
                        $query->where('name', 'like', '%'.$search.'%');
                    });
                });
            })
            ->when($request->query('from') || $request->query('to'), fn (Builder $q) => $this->applyDateRange($q, $request));
    }

    /**
     * @return Builder<LoyaltyTransaction>
     */
    private function redemptionQuery(Request $request, string $search): Builder
    {
        return LoyaltyTransaction::query()
            ->where('reason', LoyaltyTransaction::REASON_REDEEMED)
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $query) use ($search): void {
                    $query->where('note', 'like', '%'.$search.'%');

                    if (ctype_digit($search)) {
                        $query->orWhere('user_id', (int) $search)
                            ->orWhere('order_id', (int) $search);
                    }

                    $query->orWhereHas('user', function (Builder $query) use ($search): void {
                        $query->where('name', 'like', '%'.$search.'%');
                    });
                });
            })
            ->when($request->query('from') || $request->query('to'), fn (Builder $q) => $this->applyDateRange($q, $request));
    }

    /**
     * @return list<array{label: string, value: int}>
     */
    private function tierBreakdown(): array
    {
        return $this->tierRows(TierProgram::tiers())
            ->map(fn (array $row) => ['label' => $row['name'], 'value' => $row['members']])
            ->values()
            ->all();
    }

    /**
     * @param  list<array{key: string, name: string, min_spend: int, multiplier: float}>  $tiers
     * @return Collection<int, array<string, mixed>>
     */
    private function tierRows(array $tiers): Collection
    {
        $total = max(1, (int) LoyaltyAccount::query()->count());

        return collect($tiers)->map(function (array $tier, int $index) use ($tiers, $total): array {
            $next = $tiers[$index + 1]['min_spend'] ?? null;

            $query = LoyaltyAccount::query()->where('lifetime_spend', '>=', $tier['min_spend']);

            if ($next !== null) {
                $query->where('lifetime_spend', '<', $next);
            }

            $members = (clone $query)->count();

            return [
                'key' => $tier['key'],
                'name' => $tier['name'],
                'min_spend' => $tier['min_spend'],
                'next_spend' => $next,
                'multiplier' => $tier['multiplier'],
                'members' => $members,
                'points' => (int) (clone $query)->sum('points_balance'),
                'spend' => (int) (clone $query)->sum('lifetime_spend'),
                'share' => (int) round($members / $total * 100),
            ];
        });
    }
}
