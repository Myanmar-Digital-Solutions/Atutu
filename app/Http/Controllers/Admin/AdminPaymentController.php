<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\InteractsWithAdminPanel;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Services\HostedPaymentService;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Shop\Models\Order;
use App\Modules\Wallet\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminPaymentController extends Controller
{
    use InteractsWithAdminPanel;

    public function index(Request $request, HostedPaymentService $hosted): View
    {
        $stats = $this->paymentStats();

        $recentPayments = Payment::query()
            ->with(['user', 'paymentMethod'])
            ->latest('id')
            ->limit(8)
            ->get();

        $pendingTopUps = Payment::query()
            ->where('gateway', 'manual')
            ->where('status', Payment::STATUS_PENDING);

        $attention = [
            'topups' => (clone $pendingTopUps)->count(),
            'topup_amount' => (int) (clone $pendingTopUps)->sum('amount'),
            'methods' => PaymentMethod::query()
                ->where('status', PaymentMethod::STATUS_PENDING_REVIEW)
                ->count(),
            'refunded_30d' => Payment::query()
                ->where('status', Payment::STATUS_REFUNDED)
                ->where('refunded_at', '>=', now()->subDays(30))
                ->count(),
            'refunded_30d_amount' => (int) Payment::query()
                ->where('status', Payment::STATUS_REFUNDED)
                ->where('refunded_at', '>=', now()->subDays(30))
                ->sum('amount'),
        ];

        $gatewayItems = Payment::query()
            ->select('gateway')
            ->selectRaw('COALESCE(SUM(CASE WHEN status = ? THEN amount ELSE 0 END), 0) as volume', [Payment::STATUS_SUCCEEDED])
            ->groupBy('gateway')
            ->orderByDesc('volume')
            ->limit(5)
            ->get()
            ->map(fn (Payment $row) => [
                'label' => $row->gateway,
                'value' => (int) $row->volume,
            ])
            ->values();

        $series = $this->dailySeries($request, 'payments', 'created_at', 'COUNT(*)', 14);
        $volumeSeries = $this->dailySeries($request, 'payments', 'created_at', 'COALESCE(SUM(amount),0)', 14);

        $hostedEnabled = (bool) config('atutu.payments.hosted.wave.enabled', false);
        $hostedMode = $hostedEnabled ? $hosted->mode() : null;

        return view('admin.payments.index', compact(
            'stats',
            'recentPayments',
            'attention',
            'gatewayItems',
            'series',
            'volumeSeries',
            'hostedEnabled',
            'hostedMode',
        ));
    }

    public function transactions(Request $request): View
    {
        [$search, $status, $gateway, $sort] = $this->transactionFilters($request);

        $query = $this->filteredPayments($request, $search, $status, $gateway);

        $summary = [
            'count' => (clone $query)->count(),
            'volume' => (int) (clone $query)->where('status', Payment::STATUS_SUCCEEDED)->sum('amount'),
            'refunded' => (int) (clone $query)->where('status', Payment::STATUS_REFUNDED)->sum('amount'),
            'failed' => (clone $query)->where('status', Payment::STATUS_FAILED)->count(),
        ];

        $payments = $query
            ->when($sort === 'oldest', fn (Builder $q) => $q->orderBy('id'))
            ->when($sort === 'amount', fn (Builder $q) => $q->orderByDesc('amount'))
            ->when($sort === 'newest', fn (Builder $q) => $q->orderByDesc('id'))
            ->paginate(25)
            ->withQueryString();

        $gateways = $this->gatewayOptions();

        return view('admin.payments.transactions', compact(
            'payments',
            'search',
            'status',
            'gateway',
            'gateways',
            'sort',
            'summary',
        ));
    }

    public function refunds(Request $request): View
    {
        $search = trim((string) $request->query('q'));
        $gateway = (string) $request->query('gateway', 'all');

        $query = Payment::query()
            ->with(['user', 'paymentMethod'])
            ->where('status', Payment::STATUS_REFUNDED)
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $query) use ($search): void {
                    $query->where('gateway_reference', 'like', "%{$search}%")
                        ->orWhere('description', 'like', "%{$search}%")
                        ->orWhere('id', 'like', "%{$search}%")
                        ->orWhereHas('user', function (Builder $query) use ($search): void {
                            $query->matchingSearch($search);
                        });
                });
            })
            ->when($gateway !== 'all' && $gateway !== '', fn (Builder $query) => $query->where('gateway', $gateway));

        $this->applyDateRange($query, $request, 'refunded_at');

        $refunds = $query
            ->orderByDesc('refunded_at')
            ->orderByDesc('id')
            ->paginate(25)
            ->withQueryString();

        $refundedCount = Payment::query()->where('status', Payment::STATUS_REFUNDED)->count();
        $chargedCount = Payment::query()
            ->whereIn('status', [Payment::STATUS_SUCCEEDED, Payment::STATUS_REFUNDED])
            ->count();

        $stats = [
            'count' => $refundedCount,
            'amount' => (int) Payment::query()->where('status', Payment::STATUS_REFUNDED)->sum('amount'),
            'today' => (int) Payment::query()
                ->where('status', Payment::STATUS_REFUNDED)
                ->where('refunded_at', '>=', now()->startOfDay())
                ->sum('amount'),
            'rate' => $chargedCount > 0 ? round($refundedCount / $chargedCount * 100, 1) : 0.0,
        ];

        $gateways = $this->gatewayOptions();

        return view('admin.payments.refunds', compact(
            'refunds',
            'search',
            'gateway',
            'gateways',
            'stats',
        ));
    }

    public function topUps(Request $request): View
    {
        $search = trim((string) $request->query('q'));

        $topUps = Payment::query()
            ->with(['user', 'paymentMethod'])
            ->where('gateway', 'manual')
            ->where('status', Payment::STATUS_PENDING)
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $query) use ($search): void {
                    $query->where('gateway_reference', 'like', "%{$search}%")
                        ->orWhere('description', 'like', "%{$search}%")
                        ->orWhere('id', 'like', "%{$search}%")
                        ->orWhereHas('user', function (Builder $query) use ($search): void {
                            $query->matchingSearch($search);
                        });
                });
            })
            ->latest('id')
            ->paginate(25)
            ->withQueryString();

        $manual = fn (): Builder => Payment::query()->where('gateway', 'manual');

        $stats = [
            'pending' => (clone $manual())->where('status', Payment::STATUS_PENDING)->count(),
            'pending_amount' => (int) (clone $manual())->where('status', Payment::STATUS_PENDING)->sum('amount'),
            'approved_today' => (clone $manual())
                ->where('status', Payment::STATUS_SUCCEEDED)
                ->where('reviewed_at', '>=', now()->startOfDay())
                ->count(),
            'rejected_today' => (clone $manual())
                ->where('status', Payment::STATUS_FAILED)
                ->where('reviewed_at', '>=', now()->startOfDay())
                ->count(),
        ];

        return view('admin.payments.topups', compact('topUps', 'search', 'stats'));
    }

    public function methods(Request $request): View
    {
        $search = trim((string) $request->query('q'));
        $status = (string) $request->query('status', 'all');
        $type = (string) $request->query('type', 'all');

        $statuses = [
            PaymentMethod::STATUS_ACTIVE,
            PaymentMethod::STATUS_PENDING_REVIEW,
            PaymentMethod::STATUS_REJECTED,
            PaymentMethod::STATUS_REVOKED,
        ];
        $types = [
            PaymentMethod::TYPE_CARD,
            PaymentMethod::TYPE_MOBILE_WALLET,
            PaymentMethod::TYPE_BANK,
        ];

        if (! in_array($status, ['all', ...$statuses], true)) {
            $status = 'all';
        }

        if (! in_array($type, ['all', ...$types], true)) {
            $type = 'all';
        }

        $methods = PaymentMethod::query()
            ->with(['user', 'reviewer'])
            ->when($status !== 'all', fn (Builder $query) => $query->where('status', $status))
            ->when($type !== 'all', fn (Builder $query) => $query->where('type', $type))
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $query) use ($search): void {
                    $query->where('provider', 'like', "%{$search}%")
                        ->orWhere('brand', 'like', "%{$search}%")
                        ->orWhere('holder_name', 'like', "%{$search}%")
                        ->orWhere('last4', 'like', "%{$search}%")
                        ->orWhereHas('user', function (Builder $query) use ($search): void {
                            $query->matchingSearch($search);
                        });
                });
            })
            ->orderByRaw("case when status = 'pending_review' then 0 else 1 end")
            ->latest('id')
            ->paginate(25)
            ->withQueryString();

        $stats = [
            'total' => PaymentMethod::query()->count(),
            'active' => PaymentMethod::query()->where('status', PaymentMethod::STATUS_ACTIVE)->count(),
            'pending' => PaymentMethod::query()->where('status', PaymentMethod::STATUS_PENDING_REVIEW)->count(),
            'rejected' => PaymentMethod::query()->where('status', PaymentMethod::STATUS_REJECTED)->count(),
            'revoked' => PaymentMethod::query()->where('status', PaymentMethod::STATUS_REVOKED)->count(),
        ];

        return view('admin.payments.methods', compact(
            'methods',
            'search',
            'status',
            'type',
            'statuses',
            'types',
            'stats',
        ));
    }

    public function gateways(Request $request): View
    {
        $query = $this->applyDateRange(Payment::query(), $request, 'created_at');

        $rows = $query
            ->select('gateway')
            ->selectRaw('COUNT(*) as payments_count')
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as succeeded_count', [Payment::STATUS_SUCCEEDED])
            ->selectRaw('SUM(CASE WHEN status = ? THEN amount ELSE 0 END) as succeeded_volume', [Payment::STATUS_SUCCEEDED])
            ->selectRaw('SUM(CASE WHEN status = ? THEN amount ELSE 0 END) as refunded_volume', [Payment::STATUS_REFUNDED])
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as failed_count', [Payment::STATUS_FAILED])
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as pending_count', [Payment::STATUS_PENDING])
            ->selectRaw('MAX(created_at) as last_seen_at')
            ->groupBy('gateway')
            ->orderByDesc('succeeded_volume')
            ->get();

        $stats = [
            'gateways' => $rows->count(),
            'volume' => (int) $rows->sum('succeeded_volume'),
            'refunded' => (int) $rows->sum('refunded_volume'),
            'pending' => (int) $rows->sum('pending_count'),
        ];

        $items = $rows
            ->map(fn ($row) => [
                'label' => $row->gateway,
                'value' => (int) $row->succeeded_volume,
            ])
            ->values();

        return view('admin.payments.gateways', compact('rows', 'stats', 'items'));
    }

    public function reports(Request $request): View
    {
        [$from, $to] = $this->dateRange($request);
        $from = $from ?? now()->subDays(29)->startOfDay();
        $to = $to ?? now()->endOfDay();

        $window = Payment::query()->whereBetween('created_at', [$from, $to]);

        $total = (clone $window)->count();
        $succeededCount = (clone $window)->where('status', Payment::STATUS_SUCCEEDED)->count();
        $succeededVolume = (int) (clone $window)->where('status', Payment::STATUS_SUCCEEDED)->sum('amount');
        $refundedVolume = (int) (clone $window)->where('status', Payment::STATUS_REFUNDED)->sum('amount');

        $stats = [
            'payments' => $total,
            'succeeded' => $succeededVolume,
            'refunds' => $refundedVolume,
            'net' => $succeededVolume - $refundedVolume,
            'success_rate' => $total > 0 ? round($succeededCount / $total * 100, 1) : 0.0,
            'average' => $succeededCount > 0 ? (int) round($succeededVolume / $succeededCount) : 0,
            'customers' => (clone $window)->distinct()->count('user_id'),
        ];

        $series = $this->dailySeries($request, 'payments', 'created_at', 'COUNT(*)', 30);
        $volumeSeries = $this->dailySeries(
            $request,
            'payments',
            'created_at',
            'COALESCE(SUM(amount),0)',
            30,
            fn ($query) => $query->where('status', Payment::STATUS_SUCCEEDED),
        );
        $refundSeries = $this->dailySeries(
            $request,
            'payments',
            'refunded_at',
            'COALESCE(SUM(amount),0)',
            30,
            fn ($query) => $query->where('status', Payment::STATUS_REFUNDED),
        );

        $statusItems = collect(Payment::STATUSES)
            ->map(fn (string $status) => [
                'label' => ucfirst($status),
                'value' => (clone $window)->where('status', $status)->count(),
            ])
            ->values();

        $gatewayItems = (clone $window)
            ->select('gateway')
            ->selectRaw('COALESCE(SUM(CASE WHEN status = ? THEN amount ELSE 0 END), 0) as volume', [Payment::STATUS_SUCCEEDED])
            ->groupBy('gateway')
            ->orderByDesc('volume')
            ->limit(6)
            ->get()
            ->map(fn ($row) => [
                'label' => $row->gateway,
                'value' => (int) $row->volume,
            ])
            ->values();

        $topCustomers = (clone $window)
            ->with('user')
            ->where('status', Payment::STATUS_SUCCEEDED)
            ->select('user_id')
            ->selectRaw('SUM(amount) as total')
            ->groupBy('user_id')
            ->orderByDesc('total')
            ->limit(6)
            ->get();

        return view('admin.payments.reports', compact(
            'from',
            'to',
            'stats',
            'series',
            'volumeSeries',
            'refundSeries',
            'statusItems',
            'gatewayItems',
            'topCustomers',
        ));
    }

    public function exportList(Request $request, AuditLogger $audit): StreamedResponse
    {
        [$search, $status, $gateway] = $this->transactionFilters($request);

        $rows = $this->filteredPayments($request, $search, $status, $gateway)
            ->orderByDesc('id')
            ->cursor()
            ->map(fn (Payment $payment) => [
                $payment->id,
                $payment->user_id,
                $payment->user?->displayName(),
                $payment->gateway,
                $payment->gateway_reference,
                $payment->amount,
                $payment->currency,
                $payment->status,
                $payment->description,
                optional($payment->paid_at)->toDateTimeString(),
                optional($payment->refunded_at)->toDateTimeString(),
                optional($payment->created_at)->toDateTimeString(),
            ]);

        $audit->log('admin.payments_exported', $request->user(), null, [
            'status' => $status,
            'gateway' => $gateway,
        ]);

        return $this->csvDownload(
            'atutu-payments-'.now()->format('Ymd-His').'.csv',
            ['ID', 'Member ID', 'Customer', 'Gateway', 'Reference', 'Amount', 'Currency', 'Status', 'Description', 'Paid at', 'Refunded at', 'Created'],
            $rows,
        );
    }

    /**
     * @return array{0: string, 1: string, 2: string, 3: string}
     */
    private function transactionFilters(Request $request): array
    {
        $search = trim((string) $request->query('q'));
        $status = (string) $request->query('status', 'all');
        $gateway = (string) $request->query('gateway', 'all');

        if (! in_array($status, ['all', ...Payment::STATUSES], true)) {
            $status = 'all';
        }

        [$sort] = $this->resolveSort($request, [
            'newest' => 'id',
            'oldest' => 'id',
            'amount' => 'amount',
        ], 'newest');

        return [$search, $status, $gateway, $sort];
    }

    /**
     * @return array<string, int>
     */
    private function paymentStats(): array
    {
        return [
            'succeeded' => (int) Payment::query()->where('status', Payment::STATUS_SUCCEEDED)->sum('amount'),
            'refunded' => (int) Payment::query()->where('status', Payment::STATUS_REFUNDED)->sum('amount'),
            'failed' => Payment::query()->where('status', Payment::STATUS_FAILED)->count(),
            'pending' => Payment::query()->where('status', Payment::STATUS_PENDING)->count(),
            'today' => (int) Payment::query()->where('created_at', '>=', now()->startOfDay())->sum('amount'),
            'avg' => (int) round((float) Payment::query()->where('status', Payment::STATUS_SUCCEEDED)->avg('amount')),
        ];
    }

    /**
     * @return Collection<int, string>
     */
    private function gatewayOptions(): Collection
    {
        return Payment::query()
            ->select('gateway')
            ->whereNotNull('gateway')
            ->distinct()
            ->orderBy('gateway')
            ->pluck('gateway');
    }

    /**
     * @return Builder<Payment>
     */
    private function filteredPayments(Request $request, string $search, string $status, string $gateway): Builder
    {
        $query = Payment::query()
            ->with(['user', 'paymentMethod'])
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $query) use ($search): void {
                    $query->where('gateway_reference', 'like', "%{$search}%")
                        ->orWhere('description', 'like', "%{$search}%")
                        ->orWhere('id', 'like', "%{$search}%")
                        ->orWhereHas('user', function (Builder $query) use ($search): void {
                            $query->matchingSearch($search);
                        });
                });
            })
            ->when($status !== 'all', fn (Builder $query) => $query->where('status', $status))
            ->when($gateway !== 'all' && $gateway !== '', fn (Builder $query) => $query->where('gateway', $gateway));

        return $this->applyDateRange($query, $request, 'created_at');
    }

    public function show(Payment $payment): View
    {
        $payment->load(['user', 'paymentMethod']);

        $subject = $payment->subject;
        $order = $subject instanceof Order ? $subject : null;

        $customerPaid = (int) Payment::query()
            ->where('user_id', $payment->user_id)
            ->where('status', Payment::STATUS_SUCCEEDED)
            ->sum('amount');
        $customerFailed = Payment::query()
            ->where('user_id', $payment->user_id)
            ->where('status', Payment::STATUS_FAILED)
            ->count();
        $customerRefunded = (int) Payment::query()
            ->where('user_id', $payment->user_id)
            ->where('status', Payment::STATUS_REFUNDED)
            ->sum('amount');
        $customerPayments = Payment::query()
            ->where('user_id', $payment->user_id)
            ->latest('id')
            ->take(5)
            ->get();

        return view('admin.payments.show', compact(
            'payment',
            'subject',
            'order',
            'customerPaid',
            'customerFailed',
            'customerRefunded',
            'customerPayments',
        ));
    }

    public function refund(
        Request $request,
        Payment $payment,
        PaymentService $payments,
        AuditLogger $audit,
        NotificationService $notifications,
    ): RedirectResponse {
        if (! $payment->isSucceeded()) {
            return back()->with('status', 'Only successful payments can be refunded.');
        }

        if ($payment->gateway === 'wallet') {
            return back()->with('status', 'Wallet-funded payments are refunded by cancelling the order.');
        }

        $validated = $request->validate([
            'amount' => ['nullable', 'integer', 'min:1', 'max:'.$payment->amount],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        try {
            $refunded = $payments->refund(
                $payment,
                isset($validated['amount']) ? (int) $validated['amount'] : null,
                $validated['reason'] ?? 'Refunded by administrator',
            );
        } catch (\Illuminate\Validation\ValidationException $exception) {
            return back()->with('status', collect($exception->errors())->flatten()->first() ?? 'The refund could not be completed.');
        }

        $audit->log('admin.payment_refunded', $request->user(), $payment, [
            'amount' => $validated['amount'] ?? $payment->amount,
        ]);

        $notifications->notify(
            $payment->user_id,
            'payment.refunded',
            'Payment refunded',
            'A payment of '.Money::format($validated['amount'] ?? $payment->amount, $payment->currency).' was refunded.',
            ['payment_id' => $payment->id],
        );

        return back()->with('status', 'Payment #'.$payment->id.' has been refunded.');
    }
}
