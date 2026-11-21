<?php

namespace App\Modules\Payments\Http\Controllers;

use App\Http\Controllers\Admin\Concerns\InteractsWithAdminPanel;
use App\Modules\Payments\Http\Resources\PaymentSettlementResource;
use App\Modules\Payments\Models\PaymentSettlement;
use App\Modules\Payments\Services\SettlementService;
use App\Modules\Payments\Support\SettlementModules;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminSettlementController extends Controller
{
    use InteractsWithAdminPanel;

    public function index(Request $request): JsonResponse
    {
        $this->validateFilters($request);

        $query = $this->filtered($request);

        $summary = [
            'count' => (clone $query)->count(),
            'settled' => (clone $query)->where('status', PaymentSettlement::STATUS_SETTLED)->count(),
            'settled_amount' => (int) (clone $query)
                ->where('status', PaymentSettlement::STATUS_SETTLED)
                ->sum('amount'),
            'commission' => (int) (clone $query)
                ->where('status', PaymentSettlement::STATUS_SETTLED)
                ->sum('commission_amount'),
            'failed' => (clone $query)->where('status', PaymentSettlement::STATUS_FAILED)->count(),
            'refunded' => (clone $query)->where('status', PaymentSettlement::STATUS_REFUNDED)->count(),
        ];

        $paginator = $query
            ->with(['payment.user'])
            ->latest('id')
            ->paginate(
                (int) $request->integer('limit', 25),
                ['*'],
                'page',
                max(1, (int) $request->integer('page', 1)),
            );

        return response()->json([
            'data' => collect($paginator->items())
                ->map(fn (PaymentSettlement $settlement) => (new PaymentSettlementResource($settlement))->resolve($request))
                ->values()
                ->all(),
            'summary' => $summary,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'total' => $paginator->total(),
                'has_more' => $paginator->hasMorePages(),
            ],
        ]);
    }

    public function summary(Request $request): JsonResponse
    {
        $this->validateFilters($request);

        $query = $this->filtered($request);

        $byModule = (clone $query)
            ->select('module')
            ->selectRaw('COUNT(*) as count')
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as settled_count', [PaymentSettlement::STATUS_SETTLED])
            ->selectRaw('SUM(CASE WHEN status = ? THEN amount ELSE 0 END) as settled_amount', [PaymentSettlement::STATUS_SETTLED])
            ->selectRaw('SUM(CASE WHEN status = ? THEN commission_amount ELSE 0 END) as commission_amount', [PaymentSettlement::STATUS_SETTLED])
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as failed_count', [PaymentSettlement::STATUS_FAILED])
            ->groupBy('module')
            ->orderByDesc('settled_amount')
            ->get()
            ->map(fn (object $row) => [
                'module' => $row->module,
                'label' => SettlementModules::labels()[$row->module] ?? ucfirst((string) $row->module),
                'count' => (int) $row->count,
                'settled_count' => (int) $row->settled_count,
                'settled_amount' => (int) $row->settled_amount,
                'commission_amount' => (int) $row->commission_amount,
                'failed_count' => (int) $row->failed_count,
            ])
            ->values();

        $byStatus = (clone $query)
            ->select('status')
            ->selectRaw('COUNT(*) as count')
            ->groupBy('status')
            ->orderByDesc('count')
            ->get()
            ->map(fn (object $row) => [
                'status' => $row->status,
                'count' => (int) $row->count,
            ])
            ->values();

        return response()->json([
            'data' => [
                'by_module' => $byModule,
                'by_status' => $byStatus,
                'totals' => [
                    'count' => (clone $query)->count(),
                    'settled_amount' => (int) (clone $query)
                        ->where('status', PaymentSettlement::STATUS_SETTLED)
                        ->sum('amount'),
                    'commission_amount' => (int) (clone $query)
                        ->where('status', PaymentSettlement::STATUS_SETTLED)
                        ->sum('commission_amount'),
                    'currency' => (string) config('atutu.payments.currency', 'ATT'),
                ],
            ],
        ]);
    }

    public function show(Request $request, PaymentSettlement $settlement): JsonResponse
    {
        $settlement->load(['payment.user']);

        return response()->json([
            'data' => (new PaymentSettlementResource($settlement))->resolve($request),
        ]);
    }

    public function export(Request $request, AuditLogger $audit): StreamedResponse
    {
        $this->validateFilters($request);

        $rows = $this->filtered($request)
            ->with(['payment.user'])
            ->orderByDesc('id')
            ->cursor()
            ->map(fn (PaymentSettlement $settlement) => [
                $settlement->id,
                $settlement->payment_id,
                $settlement->reference,
                $settlement->module,
                $settlement->event,
                $settlement->status,
                (int) $settlement->amount,
                (int) $settlement->commission_amount,
                $settlement->currency,
                $settlement->payment?->gateway,
                $settlement->payment?->subject_type === null
                    ? null
                    : class_basename($settlement->payment->subject_type).'#'.$settlement->payment->subject_id,
                $settlement->payment?->user?->displayName(),
                $settlement->error,
                optional($settlement->settled_at)->toDateTimeString(),
                optional($settlement->created_at)->toDateTimeString(),
            ]);

        $audit->log('admin.payment_settlements_exported', $request->user(), null, [
            'module' => $request->query('module'),
            'status' => $request->query('status'),
        ]);

        return $this->csvDownload(
            'atutu-settlements-'.now()->format('Ymd-His').'.csv',
            ['ID', 'Payment ID', 'Reference', 'Module', 'Event', 'Status', 'Amount', 'Commission', 'Currency', 'Gateway', 'Subject', 'Customer', 'Error', 'Settled at', 'Created'],
            $rows,
        );
    }

    public function retry(
        Request $request,
        PaymentSettlement $settlement,
        SettlementService $settlements,
        AuditLogger $audit,
    ): JsonResponse {
        $settlement = $settlements->retry($settlement->load('payment'));

        $audit->log('admin.payment_settlement_retried', $request->user(), $settlement, [
            'payment_id' => $settlement->payment_id,
            'module' => $settlement->module,
        ]);

        return response()->json([
            'data' => (new PaymentSettlementResource($settlement->refresh()->load('payment')))->resolve($request),
        ]);
    }

    /**
     * @return Builder<PaymentSettlement>
     */
    private function filtered(Request $request): Builder
    {
        $search = trim((string) $request->query('q'));
        $module = trim((string) $request->query('module'));

        $query = PaymentSettlement::query()
            ->when($module !== '', fn (Builder $query) => $query->where('module', $module))
            ->when(
                $request->filled('status'),
                fn (Builder $query) => $query->where('status', (string) $request->query('status')),
            )
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $query) use ($search): void {
                    $query->where('reference', 'like', "%{$search}%")
                        ->orWhere('id', 'like', "%{$search}%")
                        ->orWhereHas('payment', function (Builder $payment) use ($search): void {
                            $payment->where('reference', 'like', "%{$search}%")
                                ->orWhere('gateway_reference', 'like', "%{$search}%")
                                ->orWhereHas('user', fn (Builder $user) => $user->matchingSearch($search));
                        });
                });
            });

        return $this->applyDateRange($query, $request, 'created_at');
    }

    private function validateFilters(Request $request): void
    {
        $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'module' => ['nullable', 'string', 'max:40'],
            'status' => ['nullable', Rule::in([
                PaymentSettlement::STATUS_SETTLED,
                PaymentSettlement::STATUS_PENDING,
                PaymentSettlement::STATUS_FAILED,
                PaymentSettlement::STATUS_REFUNDED,
            ])],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'page' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
    }
}
