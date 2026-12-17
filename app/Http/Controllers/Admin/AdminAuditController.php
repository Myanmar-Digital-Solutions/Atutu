<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\InteractsWithAdminPanel;
use App\Modules\Security\Models\AuditLog;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\View\View;

class AdminAuditController extends Controller
{
    use InteractsWithAdminPanel;

    /**
     * Action prefixes grouped into the audit console tabs.
     *
     * @var array<string, list<string>>
     */
    private const CATEGORIES = [
        'overview' => [],
        'all' => [],
        'admin' => ['admin.%'],
        'access' => ['auth.%', 'otp.%', 'account.%', 'session.%', 'device.%'],
        'people' => ['profile.%', 'contacts.%', 'avatar.%', 'push_token.%', 'user.%'],
        'messaging' => ['message.%', 'conversation.%', 'moment.%'],
        'business' => ['vendor.%', 'business.%'],
        'payments' => ['payment_method.%', 'order.%', 'wallet.%', 'membership.%', 'mingalarpar.%', 'savings.%'],
        'exports' => ['%exported%'],
    ];

    public function index(Request $request): View
    {
        $validated = $request->validate([
            'tab' => ['nullable', 'string', 'max:20'],
            'q' => ['nullable', 'string', 'max:100'],
            'action' => ['nullable', 'string', 'max:100'],
            'actor' => ['nullable', 'integer', 'min:1'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ]);

        $tab = (string) ($validated['tab'] ?? 'overview');

        if (! array_key_exists($tab, self::CATEGORIES)) {
            $tab = 'overview';
        }

        $search = trim((string) ($validated['q'] ?? ''));
        $action = trim((string) ($validated['action'] ?? ''));
        $actor = $validated['actor'] ?? null;

        $logs = $this->scoped(AuditLog::query(), $tab)
            ->with('actor')
            ->when($search !== '', function ($query) use ($search): void {
                $query->where(function ($query) use ($search): void {
                    $query->where('action', 'like', "%{$search}%")
                        ->orWhere('ip_address', 'like', "%{$search}%")
                        ->orWhere('request_id', 'like', "%{$search}%")
                        ->orWhere('subject_type', 'like', "%{$search}%");
                });
            })
            ->when($action !== '', fn ($query) => $query->where('action', $action))
            ->when($actor !== null, fn ($query) => $query->where('actor_id', $actor))
            ->when(isset($validated['from']), fn ($query) => $query->whereDate('created_at', '>=', $validated['from']))
            ->when(isset($validated['to']), fn ($query) => $query->whereDate('created_at', '<=', $validated['to']))
            ->latest('id')
            ->paginate(100)
            ->withQueryString();

        $actions = $this->scoped(
            AuditLog::query()->select('action')->distinct(),
            $tab,
        )
            ->orderBy('action')
            ->pluck('action');

        $counts = [];

        foreach (array_keys(self::CATEGORIES) as $category) {
            $counts[$category] = $this->scoped(AuditLog::query(), $category)->count();
        }

        $stats = [
            'total' => $counts['all'],
            'today' => AuditLog::query()
                ->where('created_at', '>=', now()->startOfDay())
                ->count(),
            'admin' => $counts['admin'],
            'actors' => AuditLog::query()
                ->whereNotNull('actor_id')
                ->distinct()
                ->count('actor_id'),
        ];

        $series = $this->dailySeries($request, 'audit_logs', 'created_at', 'COUNT(*)', 14);

        $topActions = AuditLog::query()
            ->selectRaw('action, COUNT(*) as total')
            ->groupBy('action')
            ->orderByDesc('total')
            ->limit(8)
            ->pluck('total', 'action');

        return view('admin.audit.index', compact(
            'logs',
            'actions',
            'counts',
            'stats',
            'tab',
            'search',
            'action',
            'actor',
            'series',
            'topActions',
        ));
    }

    private function scoped(Builder $query, string $tab): Builder
    {
        $patterns = self::CATEGORIES[$tab] ?? [];

        if ($patterns === []) {
            return $query;
        }

        return $query->where(function (Builder $query) use ($patterns): void {
            foreach ($patterns as $pattern) {
                $query->orWhere('action', 'like', $pattern);
            }
        });
    }
}
