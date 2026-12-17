<?php

namespace App\Modules\Analytics\Services;

use App\Modules\Calls\Models\Call;
use App\Modules\Chat\Models\Message;
use App\Modules\Devices\Models\Device;
use App\Modules\Moments\Models\Moment;
use App\Modules\Notifications\Models\UserNotification;
use App\Modules\Payments\Models\Payment;
use App\Modules\Reports\Models\Report;
use App\Modules\Shop\Models\Order;
use App\Modules\Shop\Models\OrderItem;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AnalyticsService
{
    /**
     * @return array<string, int>
     */
    public function overview(int $days = 7): array
    {
        [$since, $today] = $this->window($days);

        return [
            'users' => User::query()->count(),
            'new_users' => User::query()->where('created_at', '>=', $since)->count(),
            'installs' => Device::query()->where('first_seen_at', '>=', $since)->count(),
            'uninstalls' => Device::query()->where('uninstalled_at', '>=', $since)->count(),
            'active_installs' => Device::query()->whereNull('uninstalled_at')->count(),
            'dau' => $this->dailyActiveUsers($today),
            'messages' => Message::query()->where('created_at', '>=', $since)->count(),
            'calls' => Call::query()->where('created_at', '>=', $since)->count(),
            'active_calls' => Call::query()
                ->whereIn('status', [Call::STATUS_RINGING, Call::STATUS_ACTIVE])
                ->count(),
            'orders' => Order::query()->where('created_at', '>=', $since)->count(),
            'revenue' => (int) Order::query()
                ->where('payment_status', Order::PAYMENT_PAID)
                ->where('created_at', '>=', $since)
                ->sum('total'),
            'payments' => Payment::query()
                ->where('status', Payment::STATUS_SUCCEEDED)
                ->where('created_at', '>=', $since)
                ->count(),
            'topups' => (int) WalletTransaction::query()
                ->onUserWallets()
                ->where('reason', WalletTransaction::REASON_TOPUP)
                ->where('created_at', '>=', $since)
                ->sum('amount'),
            'open_reports' => Report::query()
                ->whereIn('status', [Report::STATUS_OPEN, Report::STATUS_REVIEWING])
                ->count(),
            'moments' => Moment::query()
                ->where('created_at', '>=', $since)
                ->count(),
            'notifications' => UserNotification::query()
                ->where('created_at', '>=', $since)
                ->count(),
        ];
    }

    /**
     * @return Collection<int, array{date: string, label: string, users: int, installs: int, messages: int, calls: int, orders: int, revenue: int}>
     */
    public function series(int $days = 7): Collection
    {
        [$since] = $this->window($days);

        $users = $this->countByDay('users', 'created_at', $since);
        $installs = $this->countByDay('devices', 'first_seen_at', $since);
        $messages = $this->countByDay('messages', 'created_at', $since);
        $calls = $this->countByDay('calls', 'created_at', $since);
        $orders = $this->countByDay('orders', 'created_at', $since);
        $revenue = DB::table('orders')
            ->selectRaw('DATE(created_at) as day, SUM(total) as total')
            ->where('payment_status', Order::PAYMENT_PAID)
            ->where('created_at', '>=', $since)
            ->groupBy('day')
            ->pluck('total', 'day');

        return collect(range($days - 1, 0))->map(function (int $offset) use ($users, $installs, $messages, $calls, $orders, $revenue): array {
            $date = now()->subDays($offset);

            return [
                'date' => $date->toDateString(),
                'label' => $date->format('D j'),
                'users' => (int) ($users[$date->toDateString()] ?? 0),
                'installs' => (int) ($installs[$date->toDateString()] ?? 0),
                'messages' => (int) ($messages[$date->toDateString()] ?? 0),
                'calls' => (int) ($calls[$date->toDateString()] ?? 0),
                'orders' => (int) ($orders[$date->toDateString()] ?? 0),
                'revenue' => (int) ($revenue[$date->toDateString()] ?? 0),
            ];
        })->values();
    }

    /**
     * Members who did something each day: opened the app or sent a message.
     * Both sources are read in one union, because asking day by day would walk
     * the tables once per point on the graph.
     *
     * @return Collection<int, array{date: string, label: string, total: int}>
     */
    public function activeUsersSeries(int $days = 14): Collection
    {
        [$since] = $this->window($days);

        $byDay = DB::query()
            ->fromSub($this->activityQuery($since), 'active')
            ->selectRaw('DATE(occurred_at) as day, COUNT(DISTINCT user_id) as total')
            ->groupBy('day')
            ->pluck('total', 'day');

        return collect(range($days - 1, 0))->map(function (int $offset) use ($byDay): array {
            $date = now()->subDays($offset);

            return [
                'date' => $date->toDateString(),
                'label' => $date->format('D j'),
                'total' => (int) ($byDay[$date->toDateString()] ?? 0),
            ];
        })->values();
    }

    /**
     * How much of the member base keeps coming back. The three counts cover the
     * same actions over different spans, so dau over mau says whether Atutu is a
     * daily habit or a weekly errand.
     *
     * @return array{dau: int, wau: int, mau: int, ratio: int}
     */
    public function stickiness(): array
    {
        $today = CarbonImmutable::now()->startOfDay();

        $dau = $this->activeUsers($today);
        $wau = $this->activeUsers($today->subDays(6));
        $mau = $this->activeUsers($today->subDays(29));

        return [
            'dau' => $dau,
            'wau' => $wau,
            'mau' => $mau,
            'ratio' => $mau === 0 ? 0 : (int) round(($dau / $mau) * 100),
        ];
    }

    /**
     * Weekly sign-up cohorts against the weeks that follow them. A span that has
     * not happened yet is null, so the grid draws an empty box instead of a zero
     * that reads as churn. A week nobody joined in is left out entirely.
     *
     * @return array{spans: list<int>, cohorts: list<array{label: string, size: int, retained: list<int|null>}>, joined: int}
     */
    public function retention(int $cohorts = 6, int $spans = 4): array
    {
        $cohorts = max(1, min(12, $cohorts));
        $spans = max(1, min(8, $spans));

        $first = CarbonImmutable::now()->startOfWeek(CarbonImmutable::MONDAY)->subWeeks($cohorts - 1);
        $this_week = CarbonImmutable::now()->startOfWeek(CarbonImmutable::MONDAY);

        $joined = User::query()
            ->where('created_at', '>=', $first)
            ->get(['id', 'created_at'])
            ->mapWithKeys(fn ($user): array => [
                (int) $user->id => $this->weekIndex(CarbonImmutable::parse((string) $user->created_at), $first),
            ]);

        $sizes = array_fill(0, $cohorts, 0);

        foreach ($joined as $week) {
            if ($week >= 0 && $week < $cohorts) {
                $sizes[$week]++;
            }
        }

        $active = [];

        if ($joined->isNotEmpty()) {
            $seen = DB::query()
                ->fromSub($this->activityQuery($first, $joined->keys()->all()), 'active')
                ->select('user_id', DB::raw('DATE(occurred_at) as day'))
                ->distinct()
                ->get();

            foreach ($seen as $row) {
                $week = $joined->get((int) $row->user_id);
                $offset = $this->weekIndex(CarbonImmutable::parse((string) $row->day), $first);

                if ($week !== null && $offset >= 0) {
                    $active[$week][(int) $row->user_id][$offset] = true;
                }
            }
        }

        return [
            'spans' => range(0, $spans),
            'joined' => $joined->count(),
            'cohorts' => collect(range(0, $cohorts - 1))->map(function (int $week) use ($sizes, $active, $first, $this_week, $spans): array {
                $start = $first->copy()->addWeeks($week);
                $size = $sizes[$week];
                $members = $active[$week] ?? [];

                $retained = collect(range(0, $spans))->map(function (int $span) use ($start, $this_week, $size, $members): ?int {
                    if ($start->copy()->addWeeks($span)->gt($this_week)) {
                        return null;
                    }

                    $held = 0;

                    foreach ($members as $user => $weeks) {
                        if (isset($weeks[$span])) {
                            $held++;
                        }
                    }

                    return $size === 0 ? 0 : (int) round(($held / $size) * 100);
                })->all();

                return [
                    'label' => $start->format('j M'),
                    'size' => $size,
                    'retained' => $retained,
                ];
            })->filter(fn (array $cohort): bool => $cohort['size'] > 0)
                ->values()
                ->all(),
        ];
    }

    /**
     * Where members stall. The bars measure the whole member base so a quiet week
     * still reads, and every step keeps the gates before it, so they only shrink.
     * Each hint repeats its step with the window applied to that step's own event.
     *
     * @return list<array{key: string, label: string, count: int, share: int, dropped: int|null, hint: string}>
     */
    public function conversionFunnel(int $days = 30): array
    {
        $since = CarbonImmutable::now()->startOfDay()->subDays(max(1, min(365, $days)) - 1);

        $steps = [
            ['joined', 'Signed up', 'joined'],
            ['verified', 'Verified the number', 'verified'],
            ['wallet', 'Holds a wallet', 'opened a wallet'],
            ['paid', 'Paid for something', 'paid'],
        ];

        $first = 1;
        $previous = null;
        $rows = [];

        foreach ($steps as $index => [$key, $label, $verb]) {
            $count = $this->funnelQuery($index, null)->count();
            $inWindow = $this->funnelQuery($index, $since)->count();

            $first = $index === 0 ? max(1, $count) : $first;

            $rows[] = [
                'key' => $key,
                'label' => $label,
                'count' => $count,
                'share' => (int) round(($count / $first) * 100),
                'dropped' => $previous === null ? null : max(0, $previous - $count),
                'hint' => $verb.' in the window: '.number_format($inWindow),
            ];

            $previous = $count;
        }

        return $rows;
    }

    /**
     * Which mini apps members reach. A launch row is per member and per app, not
     * per open, so this counts people rather than sessions: an app nobody reaches
     * cannot look popular, and a single power user cannot either.
     *
     * @return array{rows: list<array{slug: string, name: string, members: int, share: int}>, people: int, apps: int}
     */
    public function miniAppUsage(int $days = 30, int $limit = 8): array
    {
        $since = CarbonImmutable::now()->startOfDay()->subDays(max(1, min(365, $days)) - 1);

        $names = DB::table('mini_apps')->pluck('name', 'slug');

        $reached = fn () => DB::table('mini_app_launches')->where('launched_at', '>=', $since);

        $rows = $reached()
            ->selectRaw('slug, COUNT(DISTINCT user_id) as members')
            ->groupBy('slug')
            ->orderByDesc('members')
            ->limit($limit)
            ->get();

        $peak = max(1, (int) $rows->max('members'));

        return [
            'rows' => $rows->map(fn (object $row): array => [
                'slug' => (string) $row->slug,
                'name' => (string) ($names[$row->slug] ?? Str::headline((string) $row->slug)),
                'members' => (int) $row->members,
                'share' => (int) round(((int) $row->members / $peak) * 100),
            ])->all(),
            'people' => (int) $reached()->distinct('user_id')->count('user_id'),
            'apps' => (int) $reached()->distinct('slug')->count('slug'),
        ];
    }

    /**
     * Where the app gets opened, snapped to the nearest catalogued city. Only the
     * coordinates a device reported are read: the town in a member's profile is
     * encrypted, and a grouping over ciphertext would be meaningless anyway.
     *
     * @return array{rows: list<array{name: string, members: int, share: int}>, people: int, platforms: list<array{name: string, devices: int, share: int}>}
     */
    public function geography(int $days = 30): array
    {
        $since = CarbonImmutable::now()->startOfDay()->subDays(max(1, min(365, $days)) - 1);

        $cities = DB::table('cities')
            ->where('is_active', true)
            ->get(['name', 'latitude', 'longitude'])
            ->map(fn (object $city): array => [
                'name' => (string) $city->name,
                'lat' => (float) $city->latitude,
                'lng' => (float) $city->longitude,
            ])
            ->all();

        $points = DB::table('device_locations')
            ->whereNotNull('user_id')
            ->where('captured_at', '>=', $since)
            ->get(['user_id', 'latitude', 'longitude']);

        $buckets = [];

        foreach ($points as $point) {
            $nearest = 'Somewhere else';
            $best = PHP_FLOAT_MAX;

            foreach ($cities as $city) {
                $distance = $this->kilometres((float) $point->latitude, (float) $point->longitude, $city['lat'], $city['lng']);

                if ($distance < $best) {
                    $best = $distance;
                    $nearest = $city['name'];
                }
            }

            if ($best > 80) {
                $nearest = 'Somewhere else';
            }

            $buckets[$nearest][] = (int) $point->user_id;
        }

        $rows = collect($buckets)
            ->map(fn (array $ids, string $name): array => ['name' => $name, 'members' => count(array_unique($ids))])
            ->sortByDesc('members')
            ->values();

        $peak = max(1, (int) $rows->max('members'));

        $platforms = DB::table('devices')
            ->selectRaw('platform, COUNT(*) as devices')
            ->where(fn ($query) => $query->where('first_seen_at', '>=', $since)->orWhere('last_seen_at', '>=', $since))
            ->groupBy('platform')
            ->orderByDesc('devices')
            ->get();

        $platformPeak = max(1, (int) $platforms->max('devices'));

        return [
            'rows' => $rows->map(fn (array $row) => [
                'name' => $row['name'],
                'members' => $row['members'],
                'share' => (int) round(($row['members'] / $peak) * 100),
            ])->all(),
            'people' => (int) $points->pluck('user_id')->unique()->count(),
            'platforms' => $platforms->map(fn (object $row) => [
                'name' => match (strtolower((string) $row->platform)) {
                    'ios' => 'iOS',
                    'android' => 'Android',
                    'web' => 'Web',
                    default => Str::headline((string) $row->platform),
                },
                'devices' => (int) $row->devices,
                'share' => (int) round(((int) $row->devices / $platformPeak) * 100),
            ])->values()->all(),
        ];
    }

    /**
     * @return Collection<int, array{name: string, quantity: int, revenue: int}>
     */
    public function topProducts(int $days = 30, int $limit = 8): Collection
    {
        $since = now()->subDays(max(1, $days))->startOfDay();

        return OrderItem::query()
            ->selectRaw('name, SUM(quantity) as quantity, SUM(line_total) as revenue')
            ->whereHas('order', fn ($query) => $query
                ->where('payment_status', Order::PAYMENT_PAID)
                ->where('created_at', '>=', $since))
            ->groupBy('name')
            ->orderByDesc('quantity')
            ->limit($limit)
            ->get()
            ->map(fn ($row) => [
                'name' => (string) $row->name,
                'quantity' => (int) $row->quantity,
                'revenue' => (int) $row->revenue,
            ]);
    }

    /**
     * @return Collection<string, int>
     */
    public function orderStatuses(): Collection
    {
        return Order::query()
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status')
            ->map(fn ($total) => (int) $total);
    }

    /**
     * @return Collection<string, int>
     */
    public function paymentStatuses(): Collection
    {
        return Payment::query()
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status')
            ->map(fn ($total) => (int) $total);
    }

    /**
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function window(int $days): array
    {
        $days = max(1, min(365, $days));

        return [
            CarbonImmutable::now()->subDays($days - 1)->startOfDay(),
            CarbonImmutable::now()->startOfDay(),
        ];
    }

    private function dailyActiveUsers(CarbonImmutable $today): int
    {
        return $this->activeUsers($today);
    }

    /**
     * Great-circle distance, because a township near the coast would otherwise
     * snap to whichever city the catalog happens to list first.
     */
    private function kilometres(float $fromLat, float $fromLng, float $toLat, float $toLng): float
    {
        $dLat = deg2rad($toLat - $fromLat);
        $dLng = deg2rad($toLng - $fromLng);

        $angle = sin($dLat / 2) ** 2
            + cos(deg2rad($fromLat)) * cos(deg2rad($toLat)) * sin($dLng / 2) ** 2;

        return 2 * 6371.0 * atan2(sqrt($angle), sqrt(1 - $angle));
    }

    /**
     * Whole weeks between a Monday-anchored start and a date. Timestamp maths,
     * because Carbon changed the sign of its diff helpers between major versions.
     */
    private function weekIndex(CarbonImmutable $date, CarbonImmutable $first): int
    {
        $days = (int) round(($date->startOfDay()->getTimestamp() - $first->getTimestamp()) / 86400);

        return intdiv($days, 7);
    }

    private function activeUsers(CarbonImmutable $since): int
    {
        return (int) DB::query()
            ->fromSub($this->activityQuery($since), 'active')
            ->distinct()
            ->count('user_id');
    }

    /**
     * Opening the app or writing a message is what "active" means everywhere in
     * this console, so both come from one union.
     *
     * @param  list<int>|null  $userIds
     */
    private function activityQuery(CarbonImmutable $since, ?array $userIds = null)
    {
        $events = DB::table('device_events')
            ->select('user_id', 'occurred_at')
            ->whereNotNull('user_id')
            ->where('occurred_at', '>=', $since);

        $messages = DB::table('messages')
            ->select('user_id', 'created_at as occurred_at')
            ->where('created_at', '>=', $since);

        if ($userIds !== null) {
            $events->whereIn('user_id', $userIds);
            $messages->whereIn('user_id', $userIds);
        }

        return $events->unionAll($messages);
    }

    /**
     * The member base at one gate of the activation funnel. Passing a window keeps
     * the earlier gates on the whole history and asks only for this step's own
     * event inside it, so a hint can never outcount the bar above it.
     */
    private function funnelQuery(int $step, ?CarbonImmutable $window): Builder
    {
        $query = User::query();

        if ($step === 0) {
            return $window === null ? $query : $query->where('users.created_at', '>=', $window);
        }

        $query->whereNotNull('verified_at');

        if ($step === 1) {
            return $window === null ? $query : $query->where('users.verified_at', '>=', $window);
        }

        $query->whereExists(function ($sub) use ($window): void {
            $sub->select(DB::raw(1))
                ->from('wallets')
                ->whereColumn('wallets.user_id', 'users.id');

            if ($window !== null) {
                $sub->where('wallets.created_at', '>=', $window);
            }
        });

        if ($step === 2) {
            return $query;
        }

        return $query->where(function (Builder $outer) use ($window): void {
            $outer->whereExists(function ($sub) use ($window): void {
                $sub->select(DB::raw(1))
                    ->from('payments')
                    ->whereColumn('payments.user_id', 'users.id')
                    ->where('payments.status', Payment::STATUS_SUCCEEDED);

                if ($window !== null) {
                    $sub->where('payments.paid_at', '>=', $window);
                }
            });

            $outer->orWhereExists(function ($sub) use ($window): void {
                $sub->select(DB::raw(1))
                    ->from('orders')
                    ->whereColumn('orders.user_id', 'users.id')
                    ->where('orders.payment_status', Order::PAYMENT_PAID);

                if ($window !== null) {
                    $sub->where('orders.created_at', '>=', $window);
                }
            });
        });
    }

    /**
     * @return Collection<string, int|string>
     */
    private function countByDay(string $table, string $column, CarbonImmutable $since): Collection
    {
        return DB::table($table)
            ->selectRaw("DATE({$column}) as day, COUNT(*) as total")
            ->where($column, '>=', $since)
            ->groupBy('day')
            ->pluck('total', 'day');
    }
}
