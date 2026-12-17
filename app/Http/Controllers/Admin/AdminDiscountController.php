<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\InteractsWithAdminPanel;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Shop\Models\Discount;
use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Models\ShopCategory;
use App\Modules\Shop\Models\Vendor;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminDiscountController extends Controller
{
    use InteractsWithAdminPanel;

    public function index(Request $request): View
    {
        $search = trim((string) $request->query('q'));
        $status = (string) $request->query('status', 'all');
        $scope = (string) $request->query('scope', 'all');

        if (! in_array($status, ['all', 'active', 'inactive', 'expired', 'upcoming'], true)) {
            $status = 'all';
        }

        if (! in_array($scope, ['all', ...Discount::SCOPES], true)) {
            $scope = 'all';
        }

        [$sort] = $this->resolveSort($request, [
            'priority' => 'priority',
            'newest' => 'id',
            'oldest' => 'id',
            'expiring' => 'ends_at',
        ], 'priority');

        $discounts = $this->filteredDiscounts($request, $search, $status, $scope)
            ->when($sort === 'newest', fn (Builder $q) => $q->orderByDesc('id'))
            ->when($sort === 'oldest', fn (Builder $q) => $q->orderBy('id'))
            ->when($sort === 'expiring', fn (Builder $q) => $q->orderBy('ends_at'))
            ->when($sort === 'priority', fn (Builder $q) => $q->orderByDesc('priority')->orderByDesc('id'))
            ->paginate(100)
            ->withQueryString();

        $stats = [
            'all' => Discount::query()->count(),
            'active' => Discount::query()->active()->count(),
            'paused' => Discount::query()->where('is_active', false)->count(),
            'expired' => Discount::query()->whereNotNull('ends_at')->where('ends_at', '<', now())->count(),
            'upcoming' => Discount::query()->whereNotNull('starts_at')->where('starts_at', '>', now())->count(),
            'expiring_7d' => Discount::query()->where('is_active', true)->whereNotNull('ends_at')
                ->whereBetween('ends_at', [now(), now()->addDays(7)])->count(),
        ];

        $scopeBreakdown = Discount::query()
            ->selectRaw('applies_to, COUNT(*) as total')
            ->groupBy('applies_to')
            ->pluck('total', 'applies_to')
            ->map(fn ($total, $key) => ['label' => ucfirst((string) $key), 'value' => (int) $total])
            ->values();

        $series = $this->dailySeries($request, 'discounts', 'created_at', 'COUNT(*)', 14);

        return view('admin.promotions.discounts.index', compact(
            'discounts',
            'search',
            'status',
            'scope',
            'sort',
            'stats',
            'scopeBreakdown',
            'series',
        ));
    }

    public function exportList(Request $request, AuditLogger $audit): StreamedResponse
    {
        $search = trim((string) $request->query('q'));
        $status = (string) $request->query('status', 'all');
        $scope = (string) $request->query('scope', 'all');

        $rows = $this->filteredDiscounts($request, $search, $status, $scope)
            ->orderByDesc('priority')
            ->orderByDesc('id')
            ->cursor()
            ->map(fn (Discount $discount) => [
                $discount->id,
                $discount->name,
                $discount->type,
                $discount->value,
                $discount->applies_to,
                $discount->min_subtotal,
                $discount->max_discount,
                $discount->priority,
                $discount->is_active ? 'active' : 'paused',
                optional($discount->starts_at)->toDateTimeString(),
                optional($discount->ends_at)->toDateTimeString(),
            ]);

        $audit->log('admin.discounts_exported', $request->user(), null, [
            'search' => $search,
            'status' => $status,
        ]);

        return $this->csvDownload(
            'atutu-discounts-'.now()->format('Ymd-His').'.csv',
            ['ID', 'Name', 'Type', 'Value', 'Scope', 'Min spend', 'Max discount', 'Priority', 'Status', 'Starts', 'Ends'],
            $rows,
        );
    }

    public function show(Discount $discount): View
    {
        $discount->load(['category', 'product', 'vendor']);

        $matchedProducts = Product::query()
            ->when($discount->applies_to === Discount::APPLIES_CATEGORY && $discount->shop_category_id, fn (Builder $q) => $q->where('shop_category_id', $discount->shop_category_id))
            ->when($discount->applies_to === Discount::APPLIES_PRODUCT && $discount->product_id, fn (Builder $q) => $q->whereKey($discount->product_id))
            ->when($discount->applies_to === Discount::APPLIES_VENDOR && $discount->vendor_id, fn (Builder $q) => $q->where('vendor_id', $discount->vendor_id))
            ->orderBy('name')
            ->take(50)
            ->get();

        return view('admin.promotions.discounts.show', [
            'discount' => $discount,
            'matchedProducts' => $matchedProducts,
        ]);
    }

    public function toggle(Request $request, Discount $discount, AuditLogger $audit): RedirectResponse
    {
        $discount->forceFill(['is_active' => ! $discount->is_active])->save();

        $audit->log('admin.discount_toggled', $request->user(), $discount, [
            'name' => $discount->name,
            'is_active' => $discount->is_active,
        ]);

        return back()->with('status', 'Discount "'.$discount->name.'" is now '.($discount->is_active ? 'active' : 'paused').'.');
    }

    /**
     * @return Builder<Discount>
     */
    private function filteredDiscounts(Request $request, string $search, string $status, string $scope): Builder
    {
        $query = Discount::query()
            ->when($search !== '', fn (Builder $query) => $query->where('name', 'like', '%'.$search.'%'))
            ->when($status === 'active', fn (Builder $query) => $query->active())
            ->when($status === 'inactive', fn (Builder $query) => $query->where('is_active', false))
            ->when($status === 'expired', fn (Builder $query) => $query
                ->whereNotNull('ends_at')
                ->where('ends_at', '<', now()))
            ->when($status === 'upcoming', fn (Builder $query) => $query
                ->whereNotNull('starts_at')
                ->where('starts_at', '>', now()))
            ->when($scope !== 'all', fn (Builder $query) => $query->where('applies_to', $scope));

        return $this->applyDateRange($query, $request, 'created_at');
    }

    public function create(): View
    {
        return view('admin.promotions.discounts.form', [
            'discount' => new Discount([
                'type' => Discount::TYPE_PERCENT,
                'value' => 10,
                'min_subtotal' => 0,
                'applies_to' => Discount::APPLIES_ALL,
                'priority' => 0,
                'is_active' => true,
            ]),
            'categories' => ShopCategory::query()->orderBy('name')->get(),
            'products' => Product::query()->orderBy('name')->limit(200)->get(['id', 'name']),
            'vendors' => Vendor::query()->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function store(Request $request, AuditLogger $audit): RedirectResponse
    {
        $discount = Discount::query()->create($this->validated($request));

        $audit->log('admin.discount_created', $request->user(), $discount, [
            'name' => $discount->name,
            'value' => $discount->value,
        ]);

        return redirect()
            ->route('admin.discounts.index')
            ->with('status', 'Discount "'.$discount->name.'" created.');
    }

    public function edit(Discount $discount): View
    {
        return view('admin.promotions.discounts.form', [
            'discount' => $discount,
            'categories' => ShopCategory::query()->orderBy('name')->get(),
            'products' => Product::query()->orderBy('name')->limit(200)->get(['id', 'name']),
            'vendors' => Vendor::query()->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function update(Request $request, Discount $discount, AuditLogger $audit): RedirectResponse
    {
        $discount->fill($this->validated($request))->save();

        $audit->log('admin.discount_updated', $request->user(), $discount, [
            'name' => $discount->name,
            'value' => $discount->value,
        ]);

        return redirect()
            ->route('admin.discounts.index')
            ->with('status', 'Discount "'.$discount->name.'" updated.');
    }

    public function destroy(Request $request, Discount $discount, AuditLogger $audit): RedirectResponse
    {
        $audit->log('admin.discount_deleted', $request->user(), $discount, ['name' => $discount->name]);

        $discount->delete();

        return back()->with('status', 'Discount "'.$discount->name.'" removed.');
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request): array
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:500'],
            'type' => ['required', Rule::in(Discount::TYPES)],
            'value' => ['required', 'integer', 'min:1', $request->input('type') === Discount::TYPE_PERCENT ? 'max:100' : 'max:100000000'],
            'min_subtotal' => ['nullable', 'integer', 'min:0'],
            'max_discount' => ['nullable', 'integer', 'min:1'],
            'applies_to' => ['required', Rule::in(Discount::SCOPES)],
            'shop_category_id' => ['nullable', 'integer', 'exists:shop_categories,id', 'required_if:applies_to,category'],
            'product_id' => ['nullable', 'integer', 'exists:products,id', 'required_if:applies_to,product'],
            'vendor_id' => ['nullable', 'integer', 'exists:vendors,id', 'required_if:applies_to,vendor'],
            'priority' => ['nullable', 'integer', 'min:0', 'max:1000'],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date', 'after_or_equal:starts_at'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $validated['min_subtotal'] = (int) ($validated['min_subtotal'] ?? 0);
        $validated['priority'] = (int) ($validated['priority'] ?? 0);
        $validated['is_active'] = (bool) ($validated['is_active'] ?? false);
        $validated['shop_category_id'] = $validated['applies_to'] === Discount::APPLIES_CATEGORY
            ? $validated['shop_category_id'] : null;
        $validated['product_id'] = $validated['applies_to'] === Discount::APPLIES_PRODUCT
            ? $validated['product_id'] : null;
        $validated['vendor_id'] = $validated['applies_to'] === Discount::APPLIES_VENDOR
            ? $validated['vendor_id'] : null;

        return $validated;
    }
}
