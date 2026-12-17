<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\InteractsWithAdminPanel;
use App\Modules\Bills\Models\BillPayment;
use App\Modules\Bills\Models\BillProduct;
use App\Modules\Bills\Models\BillProvider;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminBillsController extends Controller
{
    use InteractsWithAdminPanel;

    public function index(Request $request): View
    {
        $paid = BillPayment::query()->where('status', BillPayment::STATUS_PAID);
        $categoryCounts = BillProvider::query()
            ->selectRaw('category, COUNT(*) as total')
            ->groupBy('category')
            ->pluck('total', 'category');

        $stats = [
            'providers' => BillProvider::query()->count(),
            'active_providers' => BillProvider::query()->where('is_active', true)->count(),
            'products' => BillProduct::query()->count(),
            'active_products' => BillProduct::query()->where('is_active', true)->count(),
            'payments' => BillPayment::query()->count(),
            'payments_today' => BillPayment::query()->where('created_at', '>=', Carbon::today())->count(),
            'paid_total' => (int) (clone $paid)->sum('total'),
            'paid_today' => (int) (clone $paid)->where('paid_at', '>=', Carbon::today())->sum('total'),
            'failed' => BillPayment::query()->where('status', BillPayment::STATUS_FAILED)->count(),
        ];

        $categoryItems = collect(BillProvider::CATEGORIES)
            ->map(fn (array $meta, string $key) => [
                'key' => $key,
                'label' => $meta['label'],
                'total' => (int) ($categoryCounts[$key] ?? 0),
            ])
            ->values();

        $providers = BillProvider::query()
            ->withCount(['products', 'payments'])
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        $recentPayments = BillPayment::query()
            ->with(['user', 'provider', 'product'])
            ->latest('id')
            ->limit(8)
            ->get();

        $series = $this->dailySeries(
            $request,
            'bill_payments',
            'created_at',
            'COALESCE(SUM(total), 0)',
            14,
            fn ($query) => $query->where('status', BillPayment::STATUS_PAID),
        );

        return view('admin.bills.index', compact(
            'stats',
            'categoryItems',
            'providers',
            'recentPayments',
            'series',
        ));
    }

    public function providers(Request $request): View
    {
        $filters = $this->providerFilters($request);

        $providers = BillProvider::query()
            ->withCount(['products', 'payments'])
            ->when($filters['q'] !== '', function (Builder $query) use ($filters): void {
                $term = '%'.addcslashes($filters['q'], '%_\\').'%';

                $query->where(function (Builder $query) use ($term): void {
                    $query->where('name', 'like', $term)
                        ->orWhere('slug', 'like', $term)
                        ->orWhere('description', 'like', $term);
                });
            })
            ->when($filters['category'] !== 'all', fn (Builder $query) => $query->where('category', $filters['category']))
            ->when($filters['state'] === 'active', fn (Builder $query) => $query->where('is_active', true))
            ->when($filters['state'] === 'hidden', fn (Builder $query) => $query->where('is_active', false))
            ->orderBy('sort_order')
            ->orderBy('name')
            ->paginate(100)
            ->withQueryString();

        $products = BillProduct::query()
            ->with('provider')
            ->orderBy('bill_provider_id')
            ->orderBy('type')
            ->orderBy('sort_order')
            ->orderBy('amount')
            ->get();

        $stats = [
            'providers' => BillProvider::query()->count(),
            'active' => BillProvider::query()->where('is_active', true)->count(),
            'products' => BillProduct::query()->count(),
            'active_products' => BillProduct::query()->where('is_active', true)->count(),
        ];

        return view('admin.bills.providers', compact(
            'providers',
            'products',
            'stats',
            'filters',
        ));
    }

    public function toggleProvider(Request $request, BillProvider $provider, AuditLogger $audit): RedirectResponse
    {
        $provider->forceFill(['is_active' => ! $provider->is_active])->save();

        $audit->log('admin.bill_provider_toggled', $request->user(), $provider, [
            'is_active' => $provider->is_active,
        ]);

        return back()->with('status', 'Provider "'.$provider->name.'" '.($provider->is_active ? 'activated' : 'hidden').'.');
    }

    public function toggleProduct(Request $request, BillProduct $product, AuditLogger $audit): RedirectResponse
    {
        $product->forceFill(['is_active' => ! $product->is_active])->save();

        $audit->log('admin.bill_product_toggled', $request->user(), $product, [
            'is_active' => $product->is_active,
        ]);

        return back()->with('status', 'Product "'.$product->name.'" '.($product->is_active ? 'activated' : 'hidden').'.');
    }

    public function payments(Request $request): View
    {
        $filters = $this->paymentFilters($request);

        $payments = $this->paymentQuery($request, $filters)
            ->paginate(100)
            ->withQueryString();

        $paid = BillPayment::query()->where('status', BillPayment::STATUS_PAID);

        $stats = [
            'total' => BillPayment::query()->count(),
            'paid_total' => (int) (clone $paid)->sum('total'),
            'paid_today' => (int) (clone $paid)->where('paid_at', '>=', Carbon::today())->sum('total'),
            'failed' => BillPayment::query()->where('status', BillPayment::STATUS_FAILED)->count(),
        ];

        $providers = BillProvider::query()->orderBy('name')->get(['id', 'name']);

        return view('admin.bills.payments', compact('payments', 'stats', 'providers', 'filters'));
    }

    public function export(Request $request, AuditLogger $audit): StreamedResponse
    {
        $filters = $this->paymentFilters($request);

        $rows = $this->paymentQuery($request, $filters)
            ->cursor()
            ->map(fn (BillPayment $payment) => [
                $payment->reference,
                $payment->user?->displayName(),
                $payment->user?->phone,
                $payment->provider?->name,
                $payment->product?->name,
                $payment->kind,
                $payment->account_number,
                $payment->customer_name,
                $payment->amount,
                $payment->fee,
                $payment->total,
                $payment->currency,
                $payment->status,
                optional($payment->paid_at)->toDateTimeString(),
                optional($payment->created_at)->toDateTimeString(),
            ]);

        $audit->log('admin.bill_payments_exported', $request->user(), null, $filters);

        return $this->csvDownload(
            'atutu-bill-payments-'.now()->format('Ymd-His').'.csv',
            ['Reference', 'Member', 'Phone', 'Provider', 'Product', 'Kind', 'Account', 'Customer', 'Amount', 'Fee', 'Total', 'Currency', 'Status', 'Paid at', 'Created'],
            $rows,
        );
    }

    private function paymentQuery(Request $request, array $filters): Builder
    {
        $query = BillPayment::query()
            ->with(['user', 'provider', 'product'])
            ->when($filters['q'] !== '', function (Builder $query) use ($filters): void {
                $term = '%'.addcslashes($filters['q'], '%_\\').'%';

                $query->where(function (Builder $query) use ($term): void {
                    $query->where('reference', 'like', $term)
                        ->orWhere('account_number', 'like', $term)
                        ->orWhere('customer_name', 'like', $term)
                        ->orWhereHas('user', function (Builder $user) use ($term): void {
                            $user->where('name', 'like', $term)->orWhere('phone', 'like', $term);
                        })
                        ->orWhereHas('provider', fn (Builder $provider) => $provider->where('name', 'like', $term));
                });
            })
            ->when($filters['provider'] !== null, fn (Builder $query) => $query->where('bill_provider_id', $filters['provider']))
            ->when($filters['kind'] !== 'all', fn (Builder $query) => $query->where('kind', $filters['kind']))
            ->when($filters['status'] !== 'all', fn (Builder $query) => $query->where('status', $filters['status']))
            ->when($filters['sort'] === 'oldest', fn (Builder $query) => $query->orderBy('id'))
            ->when($filters['sort'] === 'amount', fn (Builder $query) => $query->orderByDesc('total'))
            ->when($filters['sort'] === 'newest', fn (Builder $query) => $query->orderByDesc('id'));

        $this->applyDateRange($query, $request);

        return $query;
    }

    /**
     * @return array{q: string, category: string, state: string}
     */
    private function providerFilters(Request $request): array
    {
        $category = (string) $request->query('category', 'all');

        if ($category !== 'all' && ! array_key_exists($category, BillProvider::CATEGORIES)) {
            $category = 'all';
        }

        $state = (string) $request->query('state', 'all');

        if (! in_array($state, ['all', 'active', 'hidden'], true)) {
            $state = 'all';
        }

        return [
            'q' => trim((string) $request->query('q')),
            'category' => $category,
            'state' => $state,
        ];
    }

    /**
     * @return array{q: string, provider: ?int, kind: string, status: string, sort: string}
     */
    private function paymentFilters(Request $request): array
    {
        $kind = (string) $request->query('kind', 'all');

        if (! in_array($kind, [BillPayment::KIND_TOPUP, BillPayment::KIND_DATA, BillPayment::KIND_BILL], true)) {
            $kind = 'all';
        }

        $status = (string) $request->query('status', 'all');

        if (! in_array($status, [BillPayment::STATUS_PAID, BillPayment::STATUS_FAILED, BillPayment::STATUS_REFUNDED], true)) {
            $status = 'all';
        }

        $sort = (string) $request->query('sort', 'newest');

        if (! in_array($sort, ['newest', 'oldest', 'amount'], true)) {
            $sort = 'newest';
        }

        $provider = $request->integer('provider');

        return [
            'q' => trim((string) $request->query('q')),
            'provider' => $provider > 0 ? $provider : null,
            'kind' => $kind,
            'status' => $status,
            'sort' => $sort,
        ];
    }
}
