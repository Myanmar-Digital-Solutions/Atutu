<?php

namespace App\Modules\Analytics\Services;

use App\Modules\Calls\Models\Call;
use App\Modules\Chat\Models\Message;
use App\Modules\Devices\Models\Device;
use App\Modules\Devices\Models\DeviceEvent;
use App\Modules\Moments\Models\Moment;
use App\Modules\Notifications\Models\UserNotification;
use App\Modules\Payments\Models\Payment;
use App\Modules\Reports\Models\Report;
use App\Modules\Shop\Models\Order;
use App\Modules\Shop\Models\OrderItem;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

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
     * @return Collection<int, array{date: string, label: string, users: int, installs: int, messages: int, orders: int, revenue: int}>
     */
    public function series(int $days = 7): Collection
    {
        [$since] = $this->window($days);

        $users = $this->countByDay('users', 'created_at', $since);
        $installs = $this->countByDay('devices', 'first_seen_at', $since);
        $messages = $this->countByDay('messages', 'created_at', $since);
        $orders = $this->countByDay('orders', 'created_at', $since);
        $revenue = DB::table('orders')
            ->selectRaw('DATE(created_at) as day, SUM(total) as total')
            ->where('payment_status', Order::PAYMENT_PAID)
            ->where('created_at', '>=', $since)
            ->groupBy('day')
            ->pluck('total', 'day');

        return collect(range($days - 1, 0))->map(function (int $offset) use ($users, $installs, $messages, $orders, $revenue): array {
            $date = now()->subDays($offset);

            return [
                'date' => $date->toDateString(),
                'label' => $date->format('D j'),
                'users' => (int) ($users[$date->toDateString()] ?? 0),
                'installs' => (int) ($installs[$date->toDateString()] ?? 0),
                'messages' => (int) ($messages[$date->toDateString()] ?? 0),
                'orders' => (int) ($orders[$date->toDateString()] ?? 0),
                'revenue' => (int) ($revenue[$date->toDateString()] ?? 0),
            ];
        })->values();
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
        $events = DeviceEvent::query()
            ->select('user_id')
            ->whereNotNull('user_id')
            ->where('occurred_at', '>=', $today);

        $senders = Message::query()
            ->select('user_id')
            ->where('created_at', '>=', $today);

        return (int) DB::query()
            ->fromSub($events->union($senders), 'active')
            ->distinct()
            ->count('user_id');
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
