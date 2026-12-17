<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\InteractsWithAdminPanel;
use App\Modules\Economy\Models\IncomeProfile;
use App\Modules\Economy\Services\IncomeService;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Admin console for the income universe: platform-wide earnings health,
 * per-stream totals, the high-earner leaderboard and moderation of the
 * public income profiles that power it.
 */
class AdminEconomyController extends Controller
{
    use InteractsWithAdminPanel;

    public function index(Request $request, IncomeService $income): View
    {
        [$sort, $column, $direction] = $this->resolveSort($request, [
            'newest' => 'id',
            'updated' => 'updated_at',
            'goal' => 'monthly_goal',
        ], 'newest');

        $filters = $this->filters($request);
        $period = $this->period($request);

        $profiles = $this->filtered($filters)
            ->orderBy($column, $direction)
            ->paginate(100)
            ->withQueryString();

        [$from, $to] = match ($period) {
            '30d' => [now()->subDays(30), null],
            '12m' => [now()->subMonths(12), null],
            default => [null, null],
        };

        return view('admin.economy.index', [
            'profiles' => $profiles,
            'stats' => $income->platformStats(),
            'categories' => $income->platformCategories($from, $to),
            'leaderboard' => $income->platformLeaderboard($period === 'all' ? '12m' : $period, null, 10),
            'sort' => $sort,
            'period' => $period,
            'catalog' => collect($income->catalog())->keyBy('key'),
        ] + $filters);
    }

    public function show(Request $request, IncomeProfile $profile, IncomeService $income): View
    {
        $profile->load('user');
        $user = $profile->user;

        abort_if($user === null, 404);

        return view('admin.economy.show', [
            'profile' => $profile,
            'member' => $user,
            'summary' => $income->summary($user),
            'rank' => $income->platformRank($user),
            'catalog' => collect($income->catalog())->keyBy('key'),
        ]);
    }

    public function visibility(
        Request $request,
        IncomeProfile $profile,
        AuditLogger $audit,
    ): RedirectResponse {
        $validated = $request->validate([
            'is_public' => ['required', 'boolean'],
        ]);

        $profile->forceFill(['is_public' => (bool) $validated['is_public']])->save();

        $audit->log('admin.income_profile_visibility', $request->user(), $profile, [
            'is_public' => (bool) $validated['is_public'],
        ]);

        return back()->with('status', 'Income profile is now '.($profile->is_public ? 'public' : 'private').'.');
    }

    public function amounts(
        Request $request,
        IncomeProfile $profile,
        AuditLogger $audit,
    ): RedirectResponse {
        $validated = $request->validate([
            'show_amounts' => ['required', 'boolean'],
        ]);

        $profile->forceFill(['show_amounts' => (bool) $validated['show_amounts']])->save();

        $audit->log('admin.income_profile_amounts', $request->user(), $profile, [
            'show_amounts' => (bool) $validated['show_amounts'],
        ]);

        return back()->with('status', 'Leaderboard amounts are now '.($profile->show_amounts ? 'shown' : 'hidden').'.');
    }

    public function export(Request $request, IncomeService $income, AuditLogger $audit): StreamedResponse
    {
        $filters = $this->filters($request);

        $rows = $this->filtered($filters)
            ->with('user')
            ->orderByDesc('id')
            ->cursor()
            ->map(function (IncomeProfile $profile) use ($income): array {
                $summary = $profile->user === null ? null : $income->summary($profile->user);

                return [
                    $profile->id,
                    $profile->user?->displayName(),
                    $profile->user?->username,
                    $profile->user?->phone,
                    $profile->headline,
                    implode(', ', $profile->categories ?? []),
                    $profile->is_public ? 'public' : 'private',
                    $profile->show_amounts ? 'shown' : 'hidden',
                    $profile->monthly_goal === null ? '' : (int) $profile->monthly_goal,
                    $profile->currency,
                    (int) ($summary['totals']['lifetime'] ?? 0),
                    (int) ($summary['totals']['last_30_days'] ?? 0),
                    $summary['totals']['tier']['label'] ?? '',
                    optional($profile->created_at)->toDateTimeString(),
                    optional($profile->updated_at)->toDateTimeString(),
                ];
            });

        $audit->log('admin.income_profiles_exported', $request->user(), null, $filters);

        return $this->csvDownload(
            'atutu-income-profiles-'.now()->format('Ymd-His').'.csv',
            ['ID', 'Member', 'Username', 'Phone', 'Headline', 'Categories', 'Visibility', 'Amounts', 'Monthly goal', 'Currency', 'Lifetime income', 'Last 30 days', 'Tier', 'Created', 'Updated'],
            $rows,
        );
    }

    public function exportEarnings(Request $request, IncomeService $income, AuditLogger $audit): StreamedResponse
    {
        $period = $this->period($request);

        [$from, $to] = match ($period) {
            '30d' => [now()->subDays(30), null],
            '12m' => [now()->subMonths(12), null],
            default => [null, null],
        };

        $rows = collect($income->platformCategories($from, $to))
            ->map(fn (array $category): array => [
                $category['key'],
                $category['label'],
                (int) $category['amount'],
                (int) $category['count'],
                number_format(((int) $category['share_bps']) / 100, 2).'%',
            ]);

        $audit->log('admin.income_categories_exported', $request->user(), null, ['period' => $period]);

        return $this->csvDownload(
            'atutu-income-streams-'.$period.'-'.now()->format('Ymd-His').'.csv',
            ['Stream', 'Label', 'Net income', 'Payouts', 'Share'],
            $rows,
        );
    }

    /**
     * @return array{q: string, state: string, amounts: string, goal: string}
     */
    private function filters(Request $request): array
    {
        $state = (string) $request->query('state', 'all');

        if (! in_array($state, ['all', 'public', 'private'], true)) {
            $state = 'all';
        }

        $amounts = (string) $request->query('amounts', 'all');

        if (! in_array($amounts, ['all', 'shown', 'hidden'], true)) {
            $amounts = 'all';
        }

        $goal = (string) $request->query('goal', 'all');

        if (! in_array($goal, ['all', 'set', 'unset'], true)) {
            $goal = 'all';
        }

        return [
            'q' => trim((string) $request->query('q')),
            'state' => $state,
            'amounts' => $amounts,
            'goal' => $goal,
        ];
    }

    private function period(Request $request): string
    {
        $period = (string) $request->query('period', '30d');

        return in_array($period, ['30d', '12m', 'all'], true) ? $period : '30d';
    }

    /**
     * @param  array{q: string, state: string, amounts: string, goal: string}  $filters
     */
    private function filtered(array $filters): Builder
    {
        return IncomeProfile::query()
            ->with('user')
            ->when($filters['q'] !== '', function (Builder $query) use ($filters): void {
                $term = '%'.mb_strtolower($filters['q']).'%';

                $query->where(function (Builder $query) use ($term): void {
                    $query->whereRaw('lower(headline) like ?', [$term])
                        ->orWhereHas('user', function (Builder $query) use ($term): void {
                            $query->whereRaw('lower(name) like ?', [$term])
                                ->orWhereRaw('lower(username) like ?', [$term])
                                ->orWhere('phone', 'like', '%'.$term.'%');
                        });
                });
            })
            ->when($filters['state'] === 'public', fn (Builder $query) => $query->where('is_public', true))
            ->when($filters['state'] === 'private', fn (Builder $query) => $query->where('is_public', false))
            ->when($filters['amounts'] === 'shown', fn (Builder $query) => $query->where('show_amounts', true))
            ->when($filters['amounts'] === 'hidden', fn (Builder $query) => $query->where('show_amounts', false))
            ->when($filters['goal'] === 'set', fn (Builder $query) => $query->whereNotNull('monthly_goal')->where('monthly_goal', '>', 0))
            ->when($filters['goal'] === 'unset', fn (Builder $query) => $query->where(fn (Builder $query) => $query->whereNull('monthly_goal')->orWhere('monthly_goal', 0)));
    }
}
