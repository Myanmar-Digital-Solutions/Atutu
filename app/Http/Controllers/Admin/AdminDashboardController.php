<?php

namespace App\Http\Controllers\Admin;

use App\Modules\Calls\Models\Call;
use App\Modules\Chat\Models\Conversation;
use App\Modules\Chat\Models\Message;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Users\Models\User;
use Illuminate\Support\Collection;
use Illuminate\View\View;

class AdminDashboardController extends Controller
{
    public function __invoke(): View
    {
        $today = now()->startOfDay();
        $weekAgo = now()->subDays(6)->startOfDay();

        $stats = [
            'users' => User::query()->count(),
            'users_today' => User::query()->where('created_at', '>=', $today)->count(),
            'banned_users' => User::query()->whereNotNull('banned_at')->count(),
            'conversations' => Conversation::query()->count(),
            'messages' => Message::query()->count(),
            'messages_today' => Message::query()->where('created_at', '>=', $today)->count(),
            'calls' => Call::query()->count(),
            'calls_today' => Call::query()->where('created_at', '>=', $today)->count(),
            'active_calls' => Call::query()
                ->whereIn('status', [Call::STATUS_RINGING, Call::STATUS_ACTIVE])
                ->count(),
        ];

        $messageSeries = Message::query()
            ->selectRaw('DATE(created_at) as day, COUNT(*) as total')
            ->where('created_at', '>=', $weekAgo)
            ->groupBy('day')
            ->pluck('total', 'day');

        $days = $this->buildMessageSeries($messageSeries);

        $recentUsers = User::query()->latest('id')->take(6)->get();

        $recentMessages = Message::query()
            ->with(['sender', 'conversation'])
            ->latest('id')
            ->take(8)
            ->get();

        $recentCalls = Call::query()
            ->with(['caller', 'callee'])
            ->latest('id')
            ->take(6)
            ->get();

        return view('admin.dashboard', compact(
            'stats',
            'days',
            'recentUsers',
            'recentMessages',
            'recentCalls',
        ));
    }

    /**
     * @param  Collection<string, int|string>  $messageSeries
     * @return Collection<int, array{label: string, total: int}>
     */
    private function buildMessageSeries(Collection $messageSeries): Collection
    {
        return collect(range(6, 0))->map(function (int $offset) use ($messageSeries): array {
            $date = now()->subDays($offset);

            return [
                'label' => $date->format('D j'),
                'total' => (int) ($messageSeries[$date->toDateString()] ?? 0),
            ];
        });
    }
}
