<?php

namespace App\Http\Controllers\Admin;

use App\Modules\Analytics\Services\AdminAttentionService;
use App\Modules\Analytics\Services\AnalyticsService;
use App\Modules\Calls\Models\Call;
use App\Modules\Chat\Models\Message;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Shop\Models\Order;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\Wallet;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use App\Modules\Wallet\Support\Money;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class AdminDashboardController extends Controller
{
    /**
     * Profit graphs. Points is how many bars the panel draws, and the mask is
     * kept short because a column can be only so wide before labels collide.
     */
    private const PROFIT_RANGES = [
        'daily' => ['label' => 'Daily', 'unit' => 'day', 'points' => 14, 'mask' => 'j M', 'window' => 'Last 14 days'],
        'weekly' => ['label' => 'Weekly', 'unit' => 'week', 'points' => 12, 'mask' => 'j M', 'window' => 'Last 12 weeks'],
        'monthly' => ['label' => 'Monthly', 'unit' => 'month', 'points' => 12, 'mask' => 'M y', 'window' => 'Last 12 months'],
    ];

    /** How far back the KPI sparklines and the growth chart reach. */
    private const PULSE_DAYS = 14;

    public function __invoke(
        Request $request,
        AnalyticsService $analytics,
        AdminAttentionService $attention,
    ): View {
        $wallet = Wallet::query()
            ->where('type', Wallet::TYPE_SYSTEM)
            ->where('code', WalletService::ACCOUNT_PLATFORM_REVENUE)
            ->first();

        $stats = [
            'users' => User::query()->count(),
            'messages' => Message::query()->count(),
            'calls' => Call::query()->count(),
            'orders' => Order::query()->count(),
            'banned_users' => User::query()->whereNotNull('banned_at')->count(),
            'active_calls' => Call::query()
                ->whereIn('status', [Call::STATUS_RINGING, Call::STATUS_ACTIVE])
                ->count(),
        ];

        $pulse = $analytics->series(self::PULSE_DAYS);
        $active = $analytics->activeUsersSeries(self::PULSE_DAYS);
        $profit = $this->profit($request, $wallet);
        $queues = $attention->queues();

        $recentUsers = User::query()->latest('id')->take(8)->get();

        $recentMessages = Message::query()
            ->with(['sender', 'conversation'])
            ->latest('id')
            ->take(8)
            ->get();

        $recentCalls = Call::query()
            ->with(['caller', 'callee'])
            ->latest('id')
            ->take(8)
            ->get();

        return view('admin.dashboard', [
            'stats' => $stats,
            'profit' => $profit,
            'kpis' => $this->kpis($stats, $pulse, $active, $profit),
            'growth' => $this->growth($pulse),
            'queues' => $queues,
            'waiting' => array_sum(array_column($queues, 'count')),
            'waiting_money' => array_sum(array_column($queues, 'amount')),
            'sources' => $attention->revenueBySource($wallet, $profit['since']),
            'desks' => $attention->desks(),
            'recentUsers' => $recentUsers,
            'recentMessages' => $recentMessages,
            'recentCalls' => $recentCalls,
        ]);
    }

    /**
     * What Atutu keeps, read from the platform revenue system account: every
     * fee, commission, membership, suite plan and posting fee lands there, and
     * reversals come back out, so its net movement is the platform's profit.
     *
     * @return array{
     *     range: string,
     *     since: Carbon,
     *     ranges: array<string, string>,
     *     window: string,
     *     per: string,
     *     currency: string,
     *     series: Collection<int, array{label: string, value: int, entries: int, display: string, text: string}>,
     *     total: int,
     *     entries: int,
     *     peak: int,
     *     previous: int,
     *     delta: ?int,
     *     month_to_date: int,
     *     lifetime: int,
     *     average: int,
     * }
     */
    private function profit(Request $request, ?Wallet $wallet): array
    {
        $range = (string) $request->query('profit', 'daily');
        $range = isset(self::PROFIT_RANGES[$range]) ? $range : 'daily';
        $config = self::PROFIT_RANGES[$range];

        $currency = $wallet?->currency ?? Money::walletCode();
        $buckets = $this->profitBuckets($config['unit'], $config['points'], $config['mask']);
        $ledger = $wallet === null ? [] : $this->profitDays($wallet, $buckets[0]['start']);

        $series = collect($buckets)->map(function (array $bucket) use ($ledger, $currency): array {
            $value = 0;
            $entries = 0;

            for ($day = $bucket['start']->copy(); $day->lt($bucket['end']); $day->addDay()) {
                $entry = $ledger[$day->toDateString()] ?? null;

                if ($entry !== null) {
                    $value += $entry['total'];
                    $entries += $entry['entries'];
                }
            }

            return [
                'label' => $bucket['label'],
                'value' => $value,
                'entries' => $entries,
                'display' => $this->compactMoney($value),
                'text' => Money::format($value, $currency),
            ];
        });

        $total = (int) $series->sum('value');
        $previous = $this->profitPrevious($wallet, $buckets, $config['unit'], $config['points']);

        return [
            'range' => $range,
            'since' => $buckets[0]['start'],
            'ranges' => collect(self::PROFIT_RANGES)->map(fn (array $item) => $item['label'])->all(),
            'window' => $config['window'],
            'per' => $config['unit'],
            'currency' => $currency,
            'series' => $series,
            'total' => $total,
            'entries' => (int) $series->sum('entries'),
            'peak' => max(1, (int) $series->map(fn (array $point) => abs($point['value']))->max()),
            'previous' => $previous,
            'delta' => $previous === 0 ? null : (int) round((($total - $previous) / abs($previous)) * 100),
            'month_to_date' => $this->profitNet($wallet, now()->startOfMonth(), null),
            'lifetime' => (int) ($wallet?->balance ?? 0),
            'average' => (int) round($total / max(1, $series->count())),
        ];
    }

    /**
     * Day-level rows, because MySQL and SQLite disagree on week and month
     * expressions and this graph has to read the same on the test bench.
     *
     * @return array<string, array{total: int, entries: int}>
     */
    private function profitDays(Wallet $wallet, Carbon $since): array
    {
        return DB::table('wallet_transactions')
            ->selectRaw(
                'DATE(created_at) as day, SUM(CASE WHEN type = ? THEN amount ELSE -amount END) as total, COUNT(*) as entries',
                [WalletTransaction::TYPE_CREDIT],
            )
            ->where('wallet_id', $wallet->id)
            ->where('created_at', '>=', $since)
            ->groupBy('day')
            ->get()
            ->mapWithKeys(fn (object $row): array => [
                (string) $row->day => ['total' => (int) $row->total, 'entries' => (int) $row->entries],
            ])
            ->all();
    }

    private function profitNet(?Wallet $wallet, Carbon $from, ?Carbon $to): int
    {
        if ($wallet === null) {
            return 0;
        }

        $net = DB::table('wallet_transactions')
            ->selectRaw(
                'SUM(CASE WHEN type = ? THEN amount ELSE -amount END) as net',
                [WalletTransaction::TYPE_CREDIT],
            )
            ->where('wallet_id', $wallet->id)
            ->where('created_at', '>=', $from)
            ->when($to !== null, fn ($query) => $query->where('created_at', '<', $to))
            ->first();

        return (int) ($net->net ?? 0);
    }

    /**
     * The window of the same length that sits immediately before the graph, so
     * the tab can say whether profit is trending up or down.
     *
     * @param  list<array{start: Carbon, end: Carbon, label: string}>  $buckets
     */
    private function profitPrevious(?Wallet $wallet, array $buckets, string $unit, int $points): int
    {
        if ($wallet === null) {
            return 0;
        }

        $start = $buckets[0]['start'];
        $from = match ($unit) {
            'week' => $start->copy()->subWeeks($points),
            'month' => $start->copy()->subMonthsNoOverflow($points),
            default => $start->copy()->subDays($points),
        };

        return $this->profitNet($wallet, $from, $start);
    }

    /**
     * @return list<array{start: Carbon, end: Carbon, label: string}>
     */
    private function profitBuckets(string $unit, int $points, string $mask): array
    {
        $anchor = match ($unit) {
            'week' => now()->startOfWeek(Carbon::MONDAY),
            'month' => now()->startOfMonth(),
            default => now()->startOfDay(),
        };

        return collect(range($points - 1, 0))
            ->map(function (int $offset) use ($anchor, $unit, $mask): array {
                $start = match ($unit) {
                    'week' => $anchor->copy()->subWeeks($offset),
                    'month' => $anchor->copy()->subMonthsNoOverflow($offset),
                    default => $anchor->copy()->subDays($offset),
                };

                $end = match ($unit) {
                    'week' => $start->copy()->addWeek(),
                    'month' => $start->copy()->addMonthNoOverflow(),
                    default => $start->copy()->addDay(),
                };

                return ['start' => $start, 'end' => $end, 'label' => $start->format($mask)];
            })
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, array<string, int|string>>  $pulse
     * @param  Collection<int, array{date: string, label: string, total: int}>  $active
     * @return list<array{label: string, value: string, hint: string, tone: string, delta: int, spark: list<int>, compare: string}>
     */
    private function kpis(array $stats, Collection $pulse, Collection $active, array $profit): array
    {
        $spark = fn (string $key): array => $pulse->pluck($key)
            ->map(fn ($value): int => (int) $value)
            ->all();

        $card = function (string $label, string $value, string $hint, string $tone, array $series, string $compare = 'day on day'): array {
            $last = $series === [] ? 0 : (int) end($series);
            $previous = count($series) > 1 ? (int) $series[count($series) - 2] : $last;

            return [
                'label' => $label,
                'value' => $value,
                'hint' => $hint,
                'tone' => $tone,
                'delta' => $last - $previous,
                'spark' => $series,
                'compare' => $compare,
            ];
        };

        return [
            $card('Members', number_format($stats['users']), 'new since midnight', '', $spark('users')),
            $card('Active members', number_format((int) ($active->last()['total'] ?? 0)), 'opened the app or wrote today', 'is-violet', $active->pluck('total')
                ->map(fn ($value): int => (int) $value)
                ->all()),
            $card('Messages', number_format($stats['messages']), 'sent today', 'is-green', $spark('messages')),
            $card('Calls', number_format($stats['calls']), 'started today', 'is-amber', $spark('calls')),
            $card('Orders', number_format($stats['orders']), 'placed today', 'is-blue', $spark('orders')),
            $card('Profit for Atutu', Money::format($profit['total'], $profit['currency']), 'in this window', 'is-profit', $profit['series']->pluck('value')->all(), $profit['per'].' on '.$profit['per']),
        ];
    }

    /**
     * New members day by day: the line people check to see whether the
     * platform is still growing, with the commerce totals underneath.
     *
     * @param  Collection<int, array<string, int|string>>  $pulse
     * @return array{series: list<array{label: string, value: int, text: string}>, installs: int, orders: int, volume: int}
     */
    private function growth(Collection $pulse): array
    {
        return [
            'series' => $pulse->map(fn (array $day): array => [
                'label' => (string) $day['label'],
                'value' => (int) $day['users'],
                'text' => number_format((int) $day['users']).' new',
            ])->all(),
            'installs' => (int) $pulse->sum('installs'),
            'orders' => (int) $pulse->sum('orders'),
            'volume' => (int) $pulse->sum('revenue'),
        ];
    }

    /**
     * Bar captions have a few pixels to live in, so large sums shrink to k/M/B.
     */
    private function compactMoney(int $amount): string
    {
        $sign = $amount < 0 ? '-' : '';
        $absolute = abs($amount);

        foreach ([1_000_000_000 => 'B', 1_000_000 => 'M', 1_000 => 'k'] as $divisor => $suffix) {
            if ($absolute >= $divisor) {
                return $sign.rtrim(rtrim(number_format($absolute / $divisor, 1, '.', ''), '0'), '.').$suffix;
            }
        }

        return (string) $amount;
    }
}
