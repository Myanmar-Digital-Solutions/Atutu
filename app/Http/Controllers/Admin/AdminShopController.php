<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\InteractsWithAdminPanel;
use App\Modules\MarketPrices\Models\MarketPriceItem;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Payments\Models\Payment;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Shop\Http\Controllers\CatalogController;
use App\Modules\Shop\Models\Order;
use App\Modules\Shop\Models\OrderItem;
use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Models\ProductRoyaltySplit;
use App\Modules\Shop\Models\Publisher;
use App\Modules\Shop\Models\ShopCategory;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Shop\Services\CheckoutService;
use App\Modules\Shop\Services\FulfillmentService;
use App\Modules\Shop\Services\RoyaltyService;
use App\Modules\Shop\Support\DigitalProductStorage;
use App\Modules\Shop\Support\ProductImageStorage;
use App\Modules\Wallet\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminShopController extends Controller
{
    use InteractsWithAdminPanel;

    public function index(Request $request): View
    {
        return $this->productCatalog($request, 'all');
    }

    public function overview(Request $request): View
    {
        $currency = (string) config('atutu.shop.currency', 'MMK');
        $openStatuses = [Order::STATUS_PENDING, Order::STATUS_PROCESSING, Order::STATUS_SHIPPED];
        $paidStatus = Order::PAYMENT_PAID;

        $stats = [
            'products' => Product::query()->count(),
            'active_products' => Product::query()->where('is_active', true)->count(),
            'low_stock' => Product::query()->where('stock_quantity', '>', 0)->where('stock_quantity', '<=', 5)->count(),
            'out_of_stock' => Product::query()->where('stock_quantity', '<=', 0)->count(),
            'orders' => Order::query()->count(),
            'open_orders' => Order::query()->whereIn('status', $openStatuses)->count(),
            'revenue' => (int) Order::query()->where('payment_status', $paidStatus)->sum('total'),
            'today_revenue' => (int) Order::query()
                ->where('payment_status', $paidStatus)
                ->where('created_at', '>=', now()->startOfDay())
                ->sum('total'),
            'customers' => Order::query()->whereNotNull('user_id')->distinct()->count('user_id'),
            'vendors' => Vendor::query()->count(),
            'pending_vendors' => Vendor::query()->where('status', Vendor::STATUS_PENDING)->count(),
        ];

        $series = $this->dailySeries($request, 'orders', 'created_at', 'COALESCE(SUM(total),0)', 14);

        $topProducts = OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->leftJoin('products', 'products.id', '=', 'order_items.product_id')
            ->whereNotIn('orders.status', [Order::STATUS_CANCELLED, Order::STATUS_REFUNDED])
            ->where('orders.created_at', '>=', now()->subDays(30))
            ->selectRaw('order_items.product_id, COALESCE(products.name, order_items.name) as name, SUM(order_items.quantity) as units')
            ->groupBy('order_items.product_id', 'order_items.name', 'products.name')
            ->orderByDesc('units')
            ->take(6)
            ->get()
            ->map(fn ($row) => ['label' => (string) $row->name, 'value' => (int) $row->units])
            ->all();

        $recentOrders = Order::query()->with('user')->latest('id')->take(8)->get();
        $pendingVendors = Vendor::query()
            ->with('user')
            ->where('status', Vendor::STATUS_PENDING)
            ->latest('id')
            ->take(6)
            ->get();
        $newProducts = Product::query()->with('vendor')->latest('id')->take(6)->get();

        return view('admin.shop.index', compact(
            'currency',
            'stats',
            'series',
            'topProducts',
            'recentOrders',
            'pendingVendors',
            'newProducts',
        ));
    }

    public function music(Request $request): View
    {
        return $this->productCatalog($request, Product::TYPE_MUSIC);
    }

    public function ebooks(Request $request): View
    {
        return $this->productCatalog($request, Product::TYPE_EBOOK);
    }

    private function productCatalog(Request $request, string $defaultType): View
    {
        $type = (string) $request->query('type', $defaultType);

        if (! in_array($type, ['all', ...Product::TYPES], true)) {
            $type = $defaultType;
        }

        // Keep the resolved type in the query string so pagination, sorting and
        // the export link stay scoped to the same catalog section.
        $request->query->set('type', $type);

        $search = trim((string) $request->query('q'));
        $category = (int) $request->query('category', 0);
        $vendorFilter = (int) $request->query('vendor', 0);
        $status = (string) $request->query('status', 'all');

        if (! in_array($status, ['all', 'active', 'hidden', 'out', 'low'], true)) {
            $status = 'all';
        }

        [$sort] = $this->resolveSort($request, [
            'newest' => 'id',
            'oldest' => 'id',
            'name' => 'name',
            'price' => 'price',
            'stock' => 'stock_quantity',
        ], 'newest');

        $products = $this->filteredProducts($request, $search, $category, $vendorFilter, $status, $type)
            ->when($sort === 'oldest', fn (Builder $q) => $q->orderBy('id'))
            ->when($sort === 'name', fn (Builder $q) => $q->orderBy('name'))
            ->when($sort === 'price', fn (Builder $q) => $q->orderByDesc('price'))
            ->when($sort === 'stock', fn (Builder $q) => $q->orderBy('stock_quantity'))
            ->when($sort === 'newest', fn (Builder $q) => $q->orderByDesc('id'))
            ->paginate(20)
            ->withQueryString();

        $categories = ShopCategory::query()
            ->withCount('products')
            ->orderBy('position')
            ->orderBy('name')
            ->get();

        $vendors = Vendor::query()->orderBy('name')->get(['id', 'name']);

        $typed = fn (): Builder => Product::query()
            ->when($type !== 'all', fn (Builder $query) => $query->where('product_type', $type));

        $stats = [
            'total' => $typed()->count(),
            'active' => $typed()->where('is_active', true)->count(),
            'hidden' => $typed()->where('is_active', false)->count(),
            'categories' => ShopCategory::query()->count(),
            'avg_price' => (int) round((float) $typed()->avg('price')),
        ];

        if ($type === 'all') {
            $stats['out'] = Product::query()->where('stock_quantity', '<=', 0)->count();
            $stats['low'] = Product::query()->where('stock_quantity', '>', 0)->where('stock_quantity', '<=', 5)->count();
        }

        $categoryBreakdown = ShopCategory::query()
            ->withCount(['products' => fn ($query) => $query
                ->when($type !== 'all', fn ($query) => $query->where('product_type', $type))])
            ->orderByDesc('products_count')
            ->take(10)
            ->get()
            ->map(fn (ShopCategory $shopCategory) => ['label' => $shopCategory->name, 'value' => (int) $shopCategory->products_count]);

        $series = $this->dailySeries(
            $request,
            'products',
            'created_at',
            'COUNT(*)',
            14,
            $type !== 'all' ? fn ($query) => $query->where('product_type', $type) : null,
        );

        $viewMode = $request->query('view') === 'grid' ? 'grid' : 'list';

        $attention = $typed()
            ->whereNotIn('product_type', [Product::TYPE_MUSIC, Product::TYPE_EBOOK])
            ->where('stock_quantity', '<=', 5)
            ->orderBy('stock_quantity')
            ->orderBy('name')
            ->get(['id', 'name', 'sku', 'stock_quantity', 'is_active']);
        $attentionTotal = $attention->count();
        $attention = $attention->take(8);

        $salesWindow = now()->subDays(30);
        $salesQuery = fn (): Builder => OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->leftJoin('products', 'products.id', '=', 'order_items.product_id')
            ->whereNotIn('orders.status', [Order::STATUS_CANCELLED, Order::STATUS_REFUNDED])
            ->where('orders.created_at', '>=', $salesWindow)
            ->when($type !== 'all', fn (Builder $query) => $query->where('order_items.product_type', $type));

        $revenue30 = (int) $salesQuery()->sum('order_items.line_total');

        $topSellers = $salesQuery()
            ->selectRaw('order_items.product_id, COALESCE(products.name, order_items.name) as name, SUM(order_items.quantity) as units, SUM(order_items.line_total) as revenue')
            ->groupBy('order_items.product_id', 'order_items.name', 'products.name')
            ->orderByDesc('units')
            ->take(5)
            ->get();

        return view('admin.shop.products.index', compact(
            'products',
            'categories',
            'vendors',
            'search',
            'category',
            'vendorFilter',
            'status',
            'sort',
            'type',
            'stats',
            'categoryBreakdown',
            'series',
            'viewMode',
            'attention',
            'attentionTotal',
            'topSellers',
            'revenue30',
        ));
    }

    public function exportProducts(Request $request, AuditLogger $audit): StreamedResponse
    {
        $search = trim((string) $request->query('q'));
        $category = (int) $request->query('category', 0);
        $vendorFilter = (int) $request->query('vendor', 0);
        $status = (string) $request->query('status', 'all');
        $type = (string) $request->query('type', 'all');

        if (! in_array($type, ['all', ...Product::TYPES], true)) {
            $type = 'all';
        }

        $rows = $this->filteredProducts($request, $search, $category, $vendorFilter, $status, $type)
            ->orderByDesc('id')
            ->cursor()
            ->map(fn (Product $product) => [
                $product->id,
                $product->name,
                $product->sku,
                $product->product_type ?? Product::TYPE_PHYSICAL,
                $product->category?->name,
                $product->vendor?->name,
                $product->price,
                $product->currency,
                $product->stock_quantity,
                $product->is_active ? 'active' : 'hidden',
                optional($product->created_at)->toDateTimeString(),
            ]);

        $audit->log('admin.products_exported', $request->user(), null, [
            'search' => $search,
            'status' => $status,
            'type' => $type,
        ]);

        return $this->csvDownload(
            'atutu-'.($type === 'all' ? 'products' : $type).'-'.now()->format('Ymd-His').'.csv',
            ['ID', 'Name', 'SKU', 'Type', 'Category', 'Vendor', 'Price', 'Currency', 'Stock', 'Status', 'Created'],
            $rows,
        );
    }

    public function bulkProducts(Request $request, AuditLogger $audit): RedirectResponse
    {
        $validated = $request->validate([
            'action' => ['required', 'in:activate,deactivate,delete'],
            'ids' => ['required', 'array', 'min:1', 'max:200'],
            'ids.*' => ['integer'],
        ]);

        $products = Product::query()->whereKey($this->selectedIds($request))->get();

        foreach ($products as $product) {
            if ($validated['action'] === 'delete') {
                $product->delete();
                $audit->log('admin.product_deleted', $request->user(), $product, ['batch' => true, 'name' => $product->name]);

                continue;
            }

            $product->forceFill(['is_active' => $validated['action'] === 'activate'])->save();
            $audit->log('admin.product_updated', $request->user(), $product, [
                'batch' => true,
                'is_active' => $product->is_active,
            ]);
        }

        Cache::forget(CatalogController::CATEGORIES_CACHE_KEY);

        return back()->with('status', ucfirst($validated['action']).' applied to '.$products->count().' product(s).');
    }

    public function show(Request $request, Product $product): View
    {
        $product->load(['category', 'vendor', 'reviews.user']);

        $lineQuery = fn () => OrderItem::query()->where('product_id', $product->id);

        $sales = $lineQuery()
            ->selectRaw('SUM(quantity) as units, SUM(line_total) as gross, SUM(commission_amount) as commission, SUM(vendor_amount) as earnings')
            ->first();

        $recentSales = $lineQuery()
            ->with('order')
            ->latest('id')
            ->take(10)
            ->get();

        $related = $product->shop_category_id !== null
            ? Product::query()
                ->with(['category', 'vendor'])
                ->where('shop_category_id', $product->shop_category_id)
                ->whereKeyNot($product->id)
                ->orderByDesc('is_active')
                ->orderByDesc('id')
                ->take(6)
                ->get()
            : collect();

        $unitsSeries = $this->dailySeries(
            $request,
            'order_items',
            'created_at',
            'COALESCE(SUM(quantity),0)',
            14,
            fn ($query) => $query->where('product_id', $product->id),
        );

        $revenueSeries = $this->dailySeries(
            $request,
            'order_items',
            'created_at',
            'COALESCE(SUM(line_total),0)',
            14,
            fn ($query) => $query->where('product_id', $product->id),
        );

        $ordersCount = $lineQuery()->distinct()->count('order_id');
        $gross = (int) ($sales->gross ?? 0);
        $units = (int) ($sales->units ?? 0);
        $lastSaleAt = $lineQuery()->latest('created_at')->first()?->created_at;
        $units30 = (int) $lineQuery()->where('created_at', '>=', now()->subDays(30))->sum('quantity');
        $avgDailyUnits = $units30 > 0 ? $units30 / 30 : 0.0;

        $insights = [
            'orders' => $ordersCount,
            'aov' => $ordersCount > 0 ? (int) round($gross / $ordersCount) : null,
            'last_sale_at' => $lastSaleAt,
            'units_30d' => $units30,
            'days_of_cover' => $avgDailyUnits > 0 ? (int) floor($product->stock_quantity / $avgDailyUnits) : null,
            'commission_rate' => $product->vendor
                ? $product->vendor->effectiveCommissionRate()
                : Vendor::platformFeePercent(),
            'stock_value' => $product->price * $product->stock_quantity,
        ];
        $insights['commission_per_unit'] = (int) round($product->price * $insights['commission_rate'] / 100);
        $insights['net_per_unit'] = max(0, $product->price - $insights['commission_per_unit']);

        $payoutBreakdown = $lineQuery()
            ->selectRaw('payout_status, SUM(line_total) as total')
            ->groupBy('payout_status')
            ->pluck('total', 'payout_status')
            ->map(fn ($total, $state) => [
                'label' => ucfirst((string) $state),
                'value' => (int) $total,
                'tone' => match ($state) {
                    OrderItem::PAYOUT_CREDITED => 'is-green',
                    OrderItem::PAYOUT_REVERSED => '',
                    default => 'is-amber',
                },
            ])
            ->values()
            ->all();

        $ratingDistribution = collect([5, 4, 3, 2, 1])
            ->map(fn (int $stars) => [
                'label' => $stars.' star',
                'value' => $product->reviews->where('rating', $stars)->count(),
                'tone' => $stars >= 4 ? 'is-green' : ($stars >= 3 ? 'is-amber' : ''),
            ])
            ->all();

        return view('admin.shop.products.show', compact(
            'product',
            'sales',
            'recentSales',
            'unitsSeries',
            'revenueSeries',
            'insights',
            'payoutBreakdown',
            'ratingDistribution',
            'related',
        ));
    }

    private function filteredProducts(Request $request, string $search, int $category, int $vendorFilter, string $status, string $type = 'all'): Builder
    {
        $query = Product::query()
            ->with(['category', 'vendor'])
            ->when($type !== 'all', fn (Builder $query) => $query->where('product_type', $type))
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $query) use ($search): void {
                    $query->where('name', 'like', "%{$search}%")
                        ->orWhere('sku', 'like', "%{$search}%")
                        ->orWhere('slug', 'like', "%{$search}%");
                });
            })
            ->when($category > 0, fn (Builder $query) => $query->where('shop_category_id', $category))
            ->when($vendorFilter > 0, fn (Builder $query) => $query->where('vendor_id', $vendorFilter))
            ->when($status === 'active', fn (Builder $query) => $query->where('is_active', true))
            ->when($status === 'hidden', fn (Builder $query) => $query->where('is_active', false))
            ->when($status === 'out', fn (Builder $query) => $query->where('stock_quantity', '<=', 0))
            ->when($status === 'low', fn (Builder $query) => $query->where('stock_quantity', '>', 0)->where('stock_quantity', '<=', 5));

        return $this->applyDateRange($query, $request, 'created_at');
    }

    public function create(): View
    {
        return view('admin.shop.products.form', [
            'product' => new Product([
                'is_active' => true,
                'currency' => config('atutu.shop.currency', 'MMK'),
                'condition' => Product::CONDITION_NEW,
            ]),
            'categories' => $this->productCategories(),
            'vendors' => $this->productVendors(),
            'publishers' => $this->productPublishers(),
            'masterItems' => $this->masterItems(),
            'royaltySplits' => collect(),
        ]);
    }

    public function store(Request $request, AuditLogger $audit, DigitalProductStorage $storage, ProductImageStorage $images, RoyaltyService $royalties): RedirectResponse
    {
        $product = new Product($this->validated($request));
        $this->assertDigitalFile($request, $product);
        $this->assertImage($request);
        $product->save();

        $this->storeDigitalFile($request, $product, $storage);
        $this->storeImage($request, $product, $images);
        $this->syncRoyaltyCredits($request, $product, $royalties);
        Cache::forget(CatalogController::CATEGORIES_CACHE_KEY);

        $audit->log('admin.product_created', $request->user(), $product, [
            'name' => $product->name,
            'price' => $product->price,
        ]);

        return redirect()
            ->route('admin.shop.products.index')
            ->with('status', 'Product "'.$product->name.'" created.');
    }

    public function edit(Product $product): View
    {
        return view('admin.shop.products.form', [
            'product' => $product,
            'categories' => $this->productCategories(),
            'vendors' => $this->productVendors(),
            'publishers' => $this->productPublishers(),
            'masterItems' => $this->masterItems(),
            'royaltySplits' => $product->royaltySplits()
                ->with(['user:id,name,phone', 'publisher:id,name'])
                ->get(),
        ]);
    }

    private function productCategories(): Collection
    {
        return ShopCategory::query()->orderBy('position')->orderBy('name')->get();
    }

    private function masterItems(): Collection
    {
        return MarketPriceItem::query()
            ->with('category:id,slug,name,name_myanmar')
            ->orderBy('name')
            ->get(['id', 'category_id', 'name', 'name_myanmar', 'unit', 'unit_myanmar']);
    }

    private function productVendors(): Collection
    {
        return Vendor::query()
            ->orderBy('name')
            ->get(['id', 'name', 'status']);
    }

    private function productPublishers(): Collection
    {
        return Publisher::query()
            ->orderBy('name')
            ->get(['id', 'name', 'status']);
    }

    private function syncRoyaltyCredits(Request $request, Product $product, RoyaltyService $royalties): void
    {
        if (! $request->has('credits')) {
            return;
        }

        if (! $product->isEbook()) {
            ProductRoyaltySplit::query()->where('product_id', $product->id)->delete();

            return;
        }

        $validated = $request->validate([
            'credits' => ['nullable', 'array', 'max:20'],
            'credits.*.role' => ['required', Rule::in(ProductRoyaltySplit::ROLES)],
            'credits.*.name' => ['nullable', 'string', 'max:160'],
            'credits.*.user_phone' => ['nullable', 'string', 'max:20'],
            'credits.*.publisher_id' => ['nullable', 'integer', 'exists:publishers,id'],
            'credits.*.share_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
        ]);

        $rows = collect($validated['credits'] ?? [])
            ->filter(fn ($row): bool => is_array($row) && (
                trim((string) ($row['name'] ?? '')) !== ''
                || trim((string) ($row['user_phone'] ?? '')) !== ''
                || (float) ($row['share_percent'] ?? 0) > 0
            ))
            ->values()
            ->all();

        $royalties->syncSplits($product, $rows);
    }

    public function update(Request $request, Product $product, AuditLogger $audit, DigitalProductStorage $storage, ProductImageStorage $images, RoyaltyService $royalties): RedirectResponse
    {
        $product->fill($this->validated($request, $product));
        $this->assertDigitalFile($request, $product);
        $this->assertImage($request);
        $product->save();

        $this->storeDigitalFile($request, $product, $storage);
        $this->storeImage($request, $product, $images);
        $this->syncRoyaltyCredits($request, $product, $royalties);
        Cache::forget(CatalogController::CATEGORIES_CACHE_KEY);

        $audit->log('admin.product_updated', $request->user(), $product, [
            'name' => $product->name,
            'price' => $product->price,
        ]);

        return redirect()
            ->route('admin.shop.products.index')
            ->with('status', 'Product "'.$product->name.'" updated.');
    }

    public function destroy(Request $request, Product $product, AuditLogger $audit): RedirectResponse
    {
        $product->delete();
        Cache::forget(CatalogController::CATEGORIES_CACHE_KEY);

        $audit->log('admin.product_deleted', $request->user(), $product, [
            'name' => $product->name,
        ]);

        return back()->with('status', 'Product "'.$product->name.'" removed from the catalog.');
    }

    public function toggleActive(Request $request, Product $product, AuditLogger $audit): RedirectResponse
    {
        $product->forceFill(['is_active' => ! $product->is_active])->save();
        Cache::forget(CatalogController::CATEGORIES_CACHE_KEY);

        $audit->log('admin.product_updated', $request->user(), $product, [
            'is_active' => $product->is_active,
            'quick_action' => 'visibility',
        ]);

        return back()->with('status', 'Product "'.$product->name.'" is now '.($product->is_active ? 'live' : 'hidden').'.');
    }

    public function updateStock(Request $request, Product $product, AuditLogger $audit): RedirectResponse
    {
        $validated = $request->validate([
            'stock_quantity' => ['required', 'integer', 'min:0', 'max:1000000'],
        ]);

        $product->forceFill(['stock_quantity' => (int) $validated['stock_quantity']])->save();
        Cache::forget(CatalogController::CATEGORIES_CACHE_KEY);

        $audit->log('admin.product_updated', $request->user(), $product, [
            'stock_quantity' => $product->stock_quantity,
            'quick_action' => 'stock',
        ]);

        return back()->with('status', 'Stock for "'.$product->name.'" set to '.number_format($product->stock_quantity).'.');
    }

    public function updatePrice(Request $request, Product $product, AuditLogger $audit): RedirectResponse
    {
        $validated = $request->validate([
            'price' => ['required', 'integer', 'min:0', 'max:1000000000'],
        ]);

        $product->forceFill(['price' => (int) $validated['price']])->save();
        Cache::forget(CatalogController::CATEGORIES_CACHE_KEY);

        $audit->log('admin.product_updated', $request->user(), $product, [
            'price' => $product->price,
            'quick_action' => 'price',
        ]);

        return back()->with('status', 'Price for "'.$product->name.'" set to '.Money::format($product->price, $product->currency).'.');
    }

    public function duplicate(Request $request, Product $product, AuditLogger $audit): RedirectResponse
    {
        $copy = $product->replicate([
            'slug',
            'sku',
            'digital_path',
            'digital_file_name',
            'digital_mime',
            'digital_size',
            'duration_seconds',
        ]);
        $copy->name = Str::limit($product->name.' (copy)', 160, '');
        $copy->slug = $this->uniqueSlug(Str::slug($copy->name) ?: 'product-copy', null);
        $copy->sku = $product->sku !== null
            ? $this->uniqueSku(Str::limit($product->sku, 70, '').'-COPY', null)
            : null;
        $copy->is_active = false;
        $copy->save();

        Cache::forget(CatalogController::CATEGORIES_CACHE_KEY);

        $audit->log('admin.product_created', $request->user(), $copy, [
            'name' => $copy->name,
            'price' => $copy->price,
            'duplicated_from' => $product->id,
        ]);

        return redirect()
            ->route('admin.shop.products.edit', $copy)
            ->with('status', 'Duplicated "'.$product->name.'" as a hidden draft.');
    }

    public function storeCategory(Request $request, AuditLogger $audit): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:500'],
            'position' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $slug = Str::slug($validated['name']);
        $slug = $slug !== '' ? $slug : 'category';

        if (ShopCategory::query()
            ->whereRaw('LOWER(name) = ?', [mb_strtolower(trim($validated['name']))])
            ->exists()) {
            throw ValidationException::withMessages([
                'name' => 'A category with this name already exists.',
            ]);
        }

        if (ShopCategory::query()->where('slug', $slug)->exists()) {
            throw ValidationException::withMessages([
                'name' => 'A category with a very similar name already exists. Pick a distinct name.',
            ]);
        }

        $category = ShopCategory::query()->create([
            'name' => $validated['name'],
            'slug' => $slug,
            'description' => $validated['description'] ?? null,
            'position' => (int) ($validated['position'] ?? 0),
            'is_active' => (bool) ($validated['is_active'] ?? true),
        ]);
        Cache::forget(CatalogController::CATEGORIES_CACHE_KEY);

        $audit->log('admin.shop_category_created', $request->user(), $category, [
            'name' => $category->name,
        ]);

        return back()->with('status', 'Category "'.$category->name.'" created.');
    }

    public function updateCategory(Request $request, ShopCategory $category, AuditLogger $audit): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:500'],
            'position' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $duplicate = ShopCategory::query()
            ->whereRaw('LOWER(name) = ?', [mb_strtolower(trim($validated['name']))])
            ->whereKeyNot($category->id)
            ->exists();

        if ($duplicate) {
            throw ValidationException::withMessages([
                'name' => 'A category with this name already exists.',
            ]);
        }

        $category->fill([
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            'position' => (int) ($validated['position'] ?? 0),
            'is_active' => (bool) ($validated['is_active'] ?? false),
        ])->save();

        Cache::forget(CatalogController::CATEGORIES_CACHE_KEY);

        $audit->log('admin.shop_category_updated', $request->user(), $category, [
            'name' => $category->name,
        ]);

        return back()->with('status', 'Category "'.$category->name.'" updated.');
    }

    public function destroyCategory(Request $request, ShopCategory $category, AuditLogger $audit): RedirectResponse
    {
        $name = $category->name;
        $category->delete();
        Cache::forget(CatalogController::CATEGORIES_CACHE_KEY);

        $audit->log('admin.shop_category_deleted', $request->user(), $category, [
            'name' => $name,
        ]);

        return back()->with('status', 'Category "'.$name.'" deleted. Its products are now uncategorised.');
    }

    public function orders(Request $request): View
    {
        $search = trim((string) $request->query('q'));
        $status = (string) $request->query('status', 'all');
        $paymentStatus = (string) $request->query('payment_status', 'all');
        $vendorFilter = (int) $request->query('vendor', 0);

        if (! in_array($status, ['all', ...Order::STATUSES], true)) {
            $status = 'all';
        }

        if (! in_array($paymentStatus, ['all', Order::PAYMENT_UNPAID, Order::PAYMENT_PAID, Order::PAYMENT_REFUNDED], true)) {
            $paymentStatus = 'all';
        }

        [$sort] = $this->resolveSort($request, [
            'newest' => 'id',
            'oldest' => 'id',
            'total' => 'total',
        ], 'newest');

        $orders = $this->filteredOrders($request, $search, $status, $paymentStatus, $vendorFilter)
            ->when($sort === 'oldest', fn (Builder $q) => $q->orderBy('id'))
            ->when($sort === 'total', fn (Builder $q) => $q->orderByDesc('total'))
            ->when($sort === 'newest', fn (Builder $q) => $q->orderByDesc('id'))
            ->paginate(25)
            ->withQueryString();

        $vendors = Vendor::query()->orderBy('name')->get(['id', 'name']);

        $stats = [
            'paid' => (int) Order::query()->where('payment_status', Order::PAYMENT_PAID)->sum('total'),
            'open' => Order::query()
                ->whereIn('status', [Order::STATUS_PENDING, Order::STATUS_PROCESSING, Order::STATUS_SHIPPED])
                ->count(),
            'today' => Order::query()->where('created_at', '>=', now()->startOfDay())->count(),
            'today_total' => (int) Order::query()->where('created_at', '>=', now()->startOfDay())->sum('total'),
            'avg' => (int) round((float) Order::query()->avg('total')),
            'discounts' => (int) Order::query()->sum('discount_total'),
            'points' => (int) Order::query()->sum('points_discount'),
            'cancelled' => Order::query()->where('status', Order::STATUS_CANCELLED)->count(),
            'refunded' => Order::query()->where('payment_status', Order::PAYMENT_REFUNDED)->count(),
        ];

        $series = $this->dailySeries($request, 'orders', 'created_at', 'COUNT(*)', 14);
        $revenueSeries = $this->dailySeries($request, 'orders', 'created_at', 'COALESCE(SUM(total),0)', 14);

        return view('admin.shop.orders.index', compact(
            'orders',
            'search',
            'status',
            'paymentStatus',
            'vendorFilter',
            'vendors',
            'sort',
            'stats',
            'series',
            'revenueSeries',
        ));
    }

    public function exportOrders(Request $request, AuditLogger $audit): StreamedResponse
    {
        $search = trim((string) $request->query('q'));
        $status = (string) $request->query('status', 'all');
        $paymentStatus = (string) $request->query('payment_status', 'all');
        $vendorFilter = (int) $request->query('vendor', 0);

        $rows = $this->filteredOrders($request, $search, $status, $paymentStatus, $vendorFilter)
            ->orderByDesc('id')
            ->cursor()
            ->map(fn (Order $order) => [
                $order->id,
                $order->number,
                $order->user?->displayName(),
                $order->user_id,
                $order->status,
                $order->payment_status,
                $order->subtotal,
                $order->discount_total,
                $order->coupon_code,
                $order->points_discount,
                $order->total,
                $order->currency,
                optional($order->paid_at)->toDateTimeString(),
                optional($order->created_at)->toDateTimeString(),
            ]);

        $audit->log('admin.orders_exported', $request->user(), null, [
            'status' => $status,
            'payment_status' => $paymentStatus,
        ]);

        return $this->csvDownload(
            'atutu-orders-'.now()->format('Ymd-His').'.csv',
            ['ID', 'Number', 'Customer', 'Customer ID', 'Status', 'Payment', 'Subtotal', 'Discount', 'Coupon', 'Points', 'Total', 'Currency', 'Paid at', 'Placed'],
            $rows,
        );
    }

    private function filteredOrders(Request $request, string $search, string $status, string $paymentStatus, int $vendorFilter): Builder
    {
        $query = Order::query()
            ->with('user')
            ->withCount('items')
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $query) use ($search): void {
                    $query->where('number', 'like', "%{$search}%")
                        ->orWhere('id', 'like', "%{$search}%")
                        ->orWhereHas('user', function (Builder $query) use ($search): void {
                            $query->matchingSearch($search);
                        });
                });
            })
            ->when($status !== 'all', fn (Builder $query) => $query->where('status', $status))
            ->when($paymentStatus !== 'all', fn (Builder $query) => $query->where('payment_status', $paymentStatus))
            ->when($vendorFilter > 0, fn (Builder $query) => $query->whereHas('items', fn (Builder $query) => $query->where('vendor_id', $vendorFilter)));

        return $this->applyDateRange($query, $request, 'created_at');
    }

    public function showOrder(Order $order): View
    {
        $order->load(['user', 'items.vendor', 'items.product', 'events.actor', 'paymentMethod', 'coupon']);

        $customerSpent = (int) Order::query()
            ->where('user_id', $order->user_id)
            ->where('payment_status', Order::PAYMENT_PAID)
            ->sum('total');

        $customerOrders = Order::query()->where('user_id', $order->user_id)->count();

        $vendorTotals = $order->items
            ->groupBy('vendor_id')
            ->map(fn ($items) => [
                'gross' => (int) $items->sum('line_total'),
                'commission' => (int) $items->sum('commission_amount'),
                'payout' => (int) $items->sum('vendor_amount'),
                'names' => $items->pluck('vendor.name')->filter()->unique()->implode(', '),
            ]);

        $payments = Payment::query()
            ->where('user_id', $order->user_id)
            ->latest('id')
            ->take(5)
            ->get();

        return view('admin.shop.orders.show', compact('order', 'customerSpent', 'customerOrders', 'vendorTotals', 'payments'));
    }

    public function updateOrder(
        Request $request,
        Order $order,
        CheckoutService $checkout,
        AuditLogger $audit,
        NotificationService $notifications,
        FulfillmentService $fulfillments,
    ): RedirectResponse {
        $validated = $request->validate([
            'status' => ['required', Rule::in([
                Order::STATUS_PROCESSING,
                Order::STATUS_SHIPPED,
                Order::STATUS_COMPLETED,
                Order::STATUS_CANCELLED,
            ])],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        if ($validated['status'] === Order::STATUS_CANCELLED) {
            if (! $order->canBeCancelled()) {
                return back()->with('status', 'This order can no longer be cancelled.');
            }

            $order = $checkout->cancel($order, $order->user);
        } else {
            if (in_array($order->status, [Order::STATUS_CANCELLED, Order::STATUS_REFUNDED], true)) {
                return back()->with('status', 'Cancelled orders cannot change status.');
            }

            $order->forceFill(['status' => $validated['status']])->save();
            $fulfillments->syncFromOrderStatus($order, $validated['status']);

            $order->events()->create([
                'status' => $validated['status'],
                'note' => $validated['note'] ?? 'Status updated by administrator',
                'actor_id' => $request->user()->id,
                'created_at' => now(),
            ]);

            $notifications->notify(
                $order->user_id,
                'order.status',
                'Order '.$order->number.' updated',
                'Your order is now '.$validated['status'].'.',
                ['order_id' => $order->id, 'status' => $order->status],
            );
        }

        $audit->log('admin.order_status_updated', $request->user(), $order, [
            'status' => $order->status,
        ]);

        return back()->with('status', 'Order '.$order->number.' is now '.$order->status.'.');
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, ?Product $product = null): array
    {
        $productId = $product?->id;

        $validated = $request->validate([
            'shop_category_id' => ['nullable', 'integer', 'exists:shop_categories,id'],
            'item_id' => ['nullable', 'integer', 'exists:market_price_items,id'],
            'vendor_id' => ['nullable', 'integer', 'exists:vendors,id'],
            'publisher_id' => ['nullable', 'integer', 'exists:publishers,id'],
            'name' => ['required', 'string', 'max:160'],
            'slug' => [
                'nullable',
                'string',
                'max:180',
                'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/',
                Rule::unique('products', 'slug')->ignore($productId),
            ],
            'description' => ['nullable', 'string', 'max:5000'],
            'sku' => [
                'nullable',
                'string',
                'max:80',
                Rule::unique('products', 'sku')->ignore($productId),
            ],
            'product_type' => ['nullable', Rule::in(Product::TYPES)],
            'price' => ['required', 'integer', 'min:0', 'max:1000000000'],
            'sale_price' => ['nullable', 'integer', 'min:0', 'max:1000000000', 'lt:price'],
            'sale_ends_at' => ['nullable', 'date'],
            'currency' => ['nullable', 'string', 'size:3'],
            'stock_quantity' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'brand' => ['nullable', 'string', 'max:120'],
            'condition' => ['nullable', Rule::in(Product::CONDITIONS)],
            'weight_grams' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'width_cm' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'height_cm' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'length_cm' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'tags' => ['nullable', 'string', 'max:500'],
            'warranty_info' => ['nullable', 'string', 'max:255'],
            'return_policy' => ['nullable', 'string', 'max:500'],
            'duration_seconds' => ['nullable', 'integer', 'min:0', 'max:86400'],
            'image_url' => ['nullable', 'url', 'max:500'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $slug = isset($validated['slug']) && $validated['slug'] !== ''
            ? $validated['slug']
            : Str::slug($validated['name']);

        if ($slug === '') {
            $slug = 'product';
        }

        $validated['slug'] = $this->uniqueSlug($slug, $productId);
        $validated['item_id'] = $validated['item_id'] ?? null;
        $validated['currency'] = strtoupper($validated['currency'] ?? config('atutu.shop.currency', 'MMK'));
        $validated['is_active'] = (bool) ($validated['is_active'] ?? false);
        $validated['product_type'] = $validated['product_type']
            ?? $product?->product_type
            ?? Product::TYPE_PHYSICAL;
        $validated['condition'] = $validated['condition'] ?? Product::CONDITION_NEW;
        $validated['stock_quantity'] = $validated['product_type'] === Product::TYPE_PHYSICAL
            ? (int) ($validated['stock_quantity'] ?? 0)
            : 0;
        $validated['publisher_id'] = $validated['product_type'] === Product::TYPE_EBOOK
            ? ($validated['publisher_id'] ?? null)
            : null;

        $validated['tags'] = $this->parseTags($validated['tags'] ?? null);
        $validated['duration_seconds'] = $validated['product_type'] === Product::TYPE_MUSIC
            ? ($validated['duration_seconds'] ?? null)
            : null;

        return $validated;
    }

    /**
     * Accepts a comma separated string from the admin form.
     *
     * @return list<string>|null
     */
    private function parseTags(?string $value): ?array
    {
        if ($value === null || trim($value) === '') {
            return null;
        }

        $tags = collect(explode(',', $value))
            ->map(fn (string $tag): string => Str::limit(trim($tag), 40, ''))
            ->filter()
            ->unique()
            ->take(20)
            ->values()
            ->all();

        return $tags === [] ? null : $tags;
    }

    private function assertDigitalFile(Request $request, Product $product): void
    {
        if (! $request->hasFile('digital_file')) {
            return;
        }

        if (! $product->isDigital()) {
            throw ValidationException::withMessages([
                'digital_file' => ['Only music and book products accept a digital file.'],
            ]);
        }

        $maxKb = max(1024, (int) config('atutu.shop.digital_max_kb', 102400));
        $request->validate([
            'digital_file' => ['file', 'max:'.$maxKb, 'mimes:'.($product->isMusic() ? 'mp3' : 'pdf,epub')],
        ]);
    }

    private function storeDigitalFile(Request $request, Product $product, DigitalProductStorage $storage): void
    {
        if (! $request->hasFile('digital_file')) {
            return;
        }

        $this->assertDigitalFile($request, $product);

        $stored = $storage->store($request->file('digital_file'), $product);
        $previous = $product->digital_path;

        $product->forceFill([
            'digital_path' => $stored['path'],
            'digital_file_name' => $stored['name'],
            'digital_mime' => $stored['mime'],
            'digital_size' => $stored['size'],
        ])->save();

        if ($previous !== null && $previous !== $stored['path']) {
            $storage->delete($previous);
        }
    }

    private function assertImage(Request $request): void
    {
        if (! $request->hasFile('image')) {
            return;
        }

        $request->validate([
            'image' => ['image', 'mimes:jpg,jpeg,png,webp', 'max:'.ProductImageStorage::MAX_KB],
        ]);
    }

    /**
     * An uploaded photo wins over the Image URL field and replaces the file
     * this form stored previously.
     */
    private function storeImage(Request $request, Product $product, ProductImageStorage $images): void
    {
        if (! $request->hasFile('image')) {
            return;
        }

        $this->assertImage($request);

        $previous = $product->image_url;

        $product->forceFill([
            'image_url' => $images->store($request->file('image'), $product),
        ])->save();

        $images->delete($previous);
    }

    private function uniqueSlug(string $base, ?int $ignoreId): string
    {
        $slug = $base;
        $suffix = 2;

        while (Product::withTrashed()
            ->where('slug', $slug)
            ->when($ignoreId !== null, fn ($query) => $query->whereKeyNot($ignoreId))
            ->exists()) {
            $slug = $base.'-'.$suffix++;
        }

        return $slug;
    }

    private function uniqueSku(string $base, ?int $ignoreId): string
    {
        $sku = $base;
        $suffix = 2;

        while (Product::withTrashed()
            ->where('sku', $sku)
            ->when($ignoreId !== null, fn ($query) => $query->whereKeyNot($ignoreId))
            ->exists()) {
            $sku = Str::limit($base, 74, '').'-'.$suffix++;
        }

        return $sku;
    }
}
