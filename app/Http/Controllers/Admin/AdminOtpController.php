<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\InteractsWithAdminPanel;
use App\Modules\Auth\Models\PhoneOtp;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminOtpController extends Controller
{
    use InteractsWithAdminPanel;

    private const SEGMENTS = ['all', 'active', 'consumed', 'expired', 'attempts'];

    public function index(Request $request): View
    {
        $stats = $this->globalStats();

        $series = $this->dailySeries($request, 'phone_otps', 'created_at', 'COUNT(*)', 14);

        [$from, $to] = $this->dateRange($request);

        $topPhones = $this->topPhones($this->applyWindow(PhoneOtp::query(), $from, $to), 8);
        $recentOtps = PhoneOtp::query()->latest('id')->take(10)->get();

        $stateItems = collect([
            ['label' => 'Active', 'value' => $stats['active'], 'tone' => 'is-blue'],
            ['label' => 'Verified', 'value' => $stats['consumed'], 'tone' => 'is-green'],
            ['label' => 'Expired unused', 'value' => $stats['expired'], 'tone' => 'is-amber'],
        ]);

        return view('admin.otps.index', compact('stats', 'series', 'topPhones', 'recentOtps', 'stateItems'));
    }

    public function codes(Request $request): View
    {
        return $this->listing($request, 'all');
    }

    public function active(Request $request): View
    {
        return $this->listing($request, 'active');
    }

    public function consumed(Request $request): View
    {
        return $this->listing($request, 'consumed');
    }

    public function expired(Request $request): View
    {
        return $this->listing($request, 'expired');
    }

    public function highAttempts(Request $request): View
    {
        return $this->listing($request, 'attempts');
    }

    public function phones(Request $request): View
    {
        $search = trim((string) $request->query('q'));

        $phones = $this->applyDateRange(PhoneOtp::query(), $request)
            ->when($search !== '', fn (Builder $query) => $query->where('phone', 'like', "%{$search}%"))
            ->selectRaw(
                'phone, COUNT(*) as total, '
                .'SUM(CASE WHEN consumed_at IS NOT NULL THEN 1 ELSE 0 END) as verified, '
                .'SUM(CASE WHEN consumed_at IS NULL AND expires_at < ? THEN 1 ELSE 0 END) as expired, '
                .'MAX(attempts) as max_attempts, MAX(created_at) as last_requested_at',
                [now()],
            )
            ->groupBy('phone')
            ->orderByDesc('total')
            ->paginate(100)
            ->withQueryString();

        $summary = $this->windowStats($request);

        return view('admin.otps.phones', compact('phones', 'search', 'summary'));
    }

    public function reports(Request $request): View
    {
        [$from, $to] = $this->dateRange($request);
        $from = $from ?? now()->subDays(29)->startOfDay();
        $to = $to ?? now()->endOfDay();

        $stats = $this->windowStats($request);

        $series = $this->dailySeries($request, 'phone_otps', 'created_at', 'COUNT(*)', 30);
        $verifiedSeries = $this->dailySeries($request, 'phone_otps', 'consumed_at', 'COUNT(*)', 30);

        $buckets = PhoneOtp::query()
            ->whereBetween('created_at', [$from, $to])
            ->selectRaw(
                "CASE WHEN attempts = 0 THEN '0 attempts' "
                ."WHEN attempts = 1 THEN '1 attempt' "
                ."WHEN attempts = 2 THEN '2 attempts' "
                ."WHEN attempts BETWEEN 3 AND 4 THEN '3–4 attempts' "
                ."ELSE '5+ attempts' END as bucket, COUNT(*) as total"
            )
            ->groupBy('bucket')
            ->pluck('total', 'bucket');

        $bucketOrder = ['0 attempts', '1 attempt', '2 attempts', '3–4 attempts', '5+ attempts'];
        $bucketTones = ['0 attempts' => 'is-green', '1 attempt' => 'is-blue', '2 attempts' => 'is-violet', '3–4 attempts' => 'is-amber', '5+ attempts' => 'is-red'];

        $attemptItems = collect($bucketOrder)
            ->map(fn (string $label) => [
                'label' => $label,
                'value' => (int) ($buckets[$label] ?? 0),
                'tone' => $bucketTones[$label],
            ])
            ->filter(fn (array $item) => $item['value'] > 0)
            ->values();

        $stateItems = collect([
            ['label' => 'Active', 'value' => $stats['active'], 'tone' => 'is-blue'],
            ['label' => 'Verified', 'value' => $stats['consumed'], 'tone' => 'is-green'],
            ['label' => 'Expired unused', 'value' => $stats['expired'], 'tone' => 'is-amber'],
        ]);

        $phoneItems = $this->topPhones(
            PhoneOtp::query()->whereBetween('created_at', [$from, $to]),
            8,
        )->map(fn (PhoneOtp $phone) => [
            'label' => $phone->phone,
            'value' => (int) $phone->total,
            'tone' => (int) $phone->max_attempts >= 3 ? 'is-red' : 'is-blue',
        ]);

        return view('admin.otps.reports', compact(
            'from',
            'to',
            'stats',
            'series',
            'verifiedSeries',
            'attemptItems',
            'stateItems',
            'phoneItems',
        ));
    }

    public function exportList(Request $request, AuditLogger $audit): StreamedResponse
    {
        $segment = $this->resolveSegment((string) $request->query('segment', 'all'));
        $filters = $this->listFilters($request, $segment);

        $rows = $this->filteredOtps($request, $segment, $filters)
            ->orderByDesc('id')
            ->cursor()
            ->map(fn (PhoneOtp $otp) => [
                $otp->id,
                $otp->phone,
                $otp->attempts,
                $otp->consumed_at ? 'consumed' : ($otp->expires_at->isPast() ? 'expired' : 'active'),
                optional($otp->created_at)->toDateTimeString(),
                optional($otp->expires_at)->toDateTimeString(),
                optional($otp->consumed_at)->toDateTimeString(),
            ]);

        $audit->log('admin.otps_exported', $request->user(), null, [
            'segment' => $segment,
            'search' => $filters['search'],
            'state' => $filters['state'],
        ]);

        return $this->csvDownload(
            'atutu-otp-'.$segment.'-'.now()->format('Ymd-His').'.csv',
            ['ID', 'Phone', 'Attempts', 'State', 'Requested', 'Expires', 'Consumed'],
            $rows,
        );
    }

    private function listing(Request $request, string $segment): View
    {
        $config = $this->segmentConfig($segment);
        $filters = $this->listFilters($request, $segment);

        $query = $this->filteredOtps($request, $segment, $filters);

        $otps = (match ($filters['sort']) {
            'oldest' => $query->orderBy('id'),
            'attempts' => $query->orderByDesc('attempts')->orderByDesc('id'),
            default => $query->orderByDesc('id'),
        })
            ->paginate(100)
            ->withQueryString();

        $exportQuery = array_merge($request->except('page'), ['segment' => $segment]);

        return view('admin.otps.codes', [
            'segment' => $segment,
            'config' => $config,
            'filters' => $filters,
            'otps' => $otps,
            'statCards' => $this->listingStats($request, $segment),
            'exportQuery' => $exportQuery,
        ]);
    }

    /**
     * @return array{title: string, heading: string, subheading: string, empty: string, route: string, filters: list<string>}
     */
    private function segmentConfig(string $segment): array
    {
        return match ($segment) {
            'active' => [
                'title' => 'Active OTPs',
                'heading' => 'Active OTPs',
                'subheading' => 'Unused codes that have not expired yet',
                'empty' => 'No active codes match this search.',
                'route' => 'admin.otps.active',
                'filters' => ['search', 'attempts', 'sort', 'dates'],
            ],
            'consumed' => [
                'title' => 'Verified OTPs',
                'heading' => 'Verified OTPs',
                'subheading' => 'Codes that were successfully consumed',
                'empty' => 'No verified codes match this search.',
                'route' => 'admin.otps.consumed',
                'filters' => ['search', 'attempts', 'sort', 'dates'],
            ],
            'expired' => [
                'title' => 'Expired OTPs',
                'heading' => 'Expired OTPs',
                'subheading' => 'Codes that expired without being used',
                'empty' => 'No expired codes match this search.',
                'route' => 'admin.otps.expired',
                'filters' => ['search', 'attempts', 'sort', 'dates'],
            ],
            'attempts' => [
                'title' => 'High attempt OTPs',
                'heading' => 'High attempt OTPs',
                'subheading' => 'Codes requested or retried three or more times',
                'empty' => 'No codes with high attempts match this search.',
                'route' => 'admin.otps.attempts',
                'filters' => ['search', 'state', 'sort', 'dates'],
            ],
            default => [
                'title' => 'All OTP codes',
                'heading' => 'All OTP codes',
                'subheading' => 'Verification codes are stored hashed, so plain codes are never displayed',
                'empty' => 'No OTP records match this search.',
                'route' => 'admin.otps.codes',
                'filters' => ['search', 'state', 'attempts', 'sort', 'dates'],
            ],
        };
    }

    /**
     * @return array{search: string, state: string, min_attempts: int, sort: string}
     */
    private function listFilters(Request $request, string $segment): array
    {
        $search = trim((string) $request->query('q'));
        $state = (string) $request->query('state', 'all');
        $minAttempts = max(0, (int) $request->query('min_attempts', 0));

        if (! in_array($state, ['all', 'active', 'consumed', 'expired'], true)) {
            $state = 'all';
        }

        if ($segment === 'active' || $segment === 'consumed' || $segment === 'expired') {
            $state = $segment;
        }

        if ($segment === 'attempts') {
            $minAttempts = max(3, $minAttempts);
        }

        [$sort] = $this->resolveSort($request, [
            'newest' => 'id',
            'oldest' => 'id',
            'attempts' => 'attempts',
        ], 'newest');

        return [
            'search' => $search,
            'state' => $state,
            'min_attempts' => $minAttempts,
            'sort' => $sort,
        ];
    }

    /**
     * @param  array{search: string, state: string, min_attempts: int, sort: string}  $filters
     */
    private function filteredOtps(Request $request, string $segment, array $filters): Builder
    {
        $query = PhoneOtp::query()
            ->when($filters['search'] !== '', fn (Builder $query) => $query->where('phone', 'like', "%{$filters['search']}%"))
            ->when($filters['min_attempts'] > 0, fn (Builder $query) => $query->where('attempts', '>=', $filters['min_attempts']))
            ->when($filters['state'] === 'consumed', fn (Builder $query) => $query->whereNotNull('consumed_at'))
            ->when($filters['state'] === 'expired', fn (Builder $query) => $query
                ->whereNull('consumed_at')
                ->where('expires_at', '<', now()))
            ->when($filters['state'] === 'active', fn (Builder $query) => $query
                ->whereNull('consumed_at')
                ->where('expires_at', '>=', now()));

        return $this->applyDateRange($query, $request, 'created_at');
    }

    /**
     * @return array{active: int, consumed: int, consumed_today: int, last_24h: int, expired: int, high_attempts: int, distinct_phones: int, total: int, success_rate: int}
     */
    private function globalStats(): array
    {
        $total = PhoneOtp::query()->count();
        $consumed = $total > 0 ? PhoneOtp::query()->whereNotNull('consumed_at')->count() : 0;

        return [
            'active' => PhoneOtp::query()
                ->whereNull('consumed_at')
                ->where('expires_at', '>=', now())
                ->count(),
            'consumed' => $consumed,
            'consumed_today' => PhoneOtp::query()
                ->where('consumed_at', '>=', now()->startOfDay())
                ->count(),
            'last_24h' => PhoneOtp::query()
                ->where('created_at', '>=', now()->subDay())
                ->count(),
            'expired' => PhoneOtp::query()
                ->whereNull('consumed_at')
                ->where('expires_at', '<', now())
                ->count(),
            'high_attempts' => PhoneOtp::query()->where('attempts', '>=', 3)->count(),
            'distinct_phones' => PhoneOtp::query()
                ->where('created_at', '>=', now()->subDays(7))
                ->distinct()
                ->count('phone'),
            'total' => $total,
            'success_rate' => $total > 0 ? (int) round($consumed / $total * 100) : 0,
        ];
    }

    /**
     * @return array{total: int, consumed: int, active: int, expired: int, high_attempts: int, max_attempts: int, distinct_phones: int, success_rate: int}
     */
    private function windowStats(Request $request): array
    {
        $window = $this->applyDateRange(PhoneOtp::query(), $request);

        $total = (clone $window)->count();
        $consumed = (clone $window)->whereNotNull('consumed_at')->count();
        $active = (clone $window)
            ->whereNull('consumed_at')
            ->where('expires_at', '>=', now())
            ->count();
        $expired = (clone $window)
            ->whereNull('consumed_at')
            ->where('expires_at', '<', now())
            ->count();

        return [
            'total' => $total,
            'consumed' => $consumed,
            'active' => $active,
            'expired' => $expired,
            'high_attempts' => (clone $window)->where('attempts', '>=', 3)->count(),
            'max_attempts' => (int) ((clone $window)->max('attempts') ?? 0),
            'distinct_phones' => (clone $window)->distinct()->count('phone'),
            'success_rate' => $total > 0 ? (int) round($consumed / $total * 100) : 0,
        ];
    }

    /**
     * @return Collection<int, PhoneOtp>
     */
    private function topPhones(Builder $query, int $limit): Collection
    {
        return $query
            ->selectRaw(
                'phone, COUNT(*) as total, '
                .'SUM(CASE WHEN consumed_at IS NOT NULL THEN 1 ELSE 0 END) as verified, '
                .'MAX(attempts) as max_attempts'
            )
            ->groupBy('phone')
            ->orderByDesc('total')
            ->take($limit)
            ->get();
    }

    private function applyWindow(Builder $query, ?Carbon $from, ?Carbon $to): Builder
    {
        return $query
            ->when($from !== null, fn (Builder $query) => $query->where('created_at', '>=', $from))
            ->when($to !== null, fn (Builder $query) => $query->where('created_at', '<=', $to));
    }

    /**
     * @return list<array{label: string, value: int, hint: string, tone: string, display?: string}>
     */
    private function listingStats(Request $request, string $segment): array
    {
        $stats = $this->windowStats($request);

        return match ($segment) {
            'active' => [
                ['label' => 'Active codes', 'value' => $stats['active'], 'hint' => 'Unused and not expired', 'tone' => 'is-green'],
                ['label' => 'Codes requested', 'value' => $stats['total'], 'hint' => 'In the selected window', 'tone' => 'is-blue'],
                ['label' => 'Distinct phones', 'value' => $stats['distinct_phones'], 'hint' => 'Requested codes', 'tone' => 'is-violet'],
                ['label' => 'High attempts', 'value' => $stats['high_attempts'], 'hint' => '3 or more attempts', 'tone' => 'is-amber'],
            ],
            'consumed' => [
                ['label' => 'Verified codes', 'value' => $stats['consumed'], 'hint' => 'In the selected window', 'tone' => 'is-green'],
                ['label' => 'Success rate', 'value' => $stats['success_rate'], 'hint' => 'Verified vs requested', 'tone' => 'is-blue', 'display' => $stats['success_rate'].'%'],
                ['label' => 'Distinct phones', 'value' => $stats['distinct_phones'], 'hint' => 'Verified at least once', 'tone' => 'is-violet'],
                ['label' => 'High attempts', 'value' => $stats['high_attempts'], 'hint' => 'Verified after retries', 'tone' => 'is-amber'],
            ],
            'expired' => [
                ['label' => 'Expired unused', 'value' => $stats['expired'], 'hint' => 'In the selected window', 'tone' => 'is-red'],
                ['label' => 'Never verified', 'value' => $stats['total'] - $stats['consumed'], 'hint' => 'Requested but not consumed', 'tone' => 'is-amber'],
                ['label' => 'Distinct phones', 'value' => $stats['distinct_phones'], 'hint' => 'Requested codes', 'tone' => 'is-violet'],
                ['label' => 'Success rate', 'value' => $stats['success_rate'], 'hint' => 'Verified vs requested', 'tone' => 'is-blue', 'display' => $stats['success_rate'].'%'],
            ],
            'attempts' => [
                ['label' => 'High attempts', 'value' => $stats['high_attempts'], 'hint' => '3 or more attempts', 'tone' => 'is-amber'],
                ['label' => 'Max attempts', 'value' => $stats['max_attempts'], 'hint' => 'Worst code in window', 'tone' => 'is-red'],
                ['label' => 'Distinct phones', 'value' => $stats['distinct_phones'], 'hint' => 'Requested codes', 'tone' => 'is-violet'],
                ['label' => 'Codes requested', 'value' => $stats['total'], 'hint' => 'In the selected window', 'tone' => 'is-blue'],
            ],
            default => [
                ['label' => 'Codes', 'value' => $stats['total'], 'hint' => 'In the selected window', 'tone' => 'is-blue'],
                ['label' => 'Verified', 'value' => $stats['consumed'], 'hint' => $stats['success_rate'].'% success rate', 'tone' => 'is-green'],
                ['label' => 'Active', 'value' => $stats['active'], 'hint' => 'Unused and not expired', 'tone' => 'is-violet'],
                ['label' => 'Expired', 'value' => $stats['expired'], 'hint' => 'Unused and past expiry', 'tone' => 'is-red'],
            ],
        };
    }

    private function resolveSegment(string $segment): string
    {
        return in_array($segment, self::SEGMENTS, true) ? $segment : 'all';
    }
}
