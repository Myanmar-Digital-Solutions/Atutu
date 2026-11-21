@extends('admin.layouts.app')

@php
    $catalogRoute = match ($type) {
        'music' => 'admin.shop.music.index',
        'ebook' => 'admin.shop.ebooks.index',
        default => 'admin.shop.products.index',
    };
    $typeLabel = match ($type) {
        'music' => 'Music',
        'ebook' => 'eBooks',
        default => 'Shop catalog',
    };
    $currency = config('atutu.shop.currency', 'MMK');

    $removeFilter = function (array $keys): string {
        $params = request()->query();
        foreach ($keys as $key) {
            unset($params[$key]);
        }
        unset($params['page']);

        return request()->url().($params ? '?'.http_build_query($params) : '');
    };

    $chips = [];
    if ($search !== '') {
        $chips[] = ['label' => 'Search: “'.$search.'”', 'url' => $removeFilter(['q'])];
    }
    if ($type !== 'all') {
        $chips[] = ['label' => 'Type: '.($type === 'ebook' ? 'eBooks' : ucfirst($type)), 'url' => $removeFilter(['type'])];
    }
    if ($category > 0) {
        $chips[] = ['label' => 'Category: '.($categories->firstWhere('id', $category)?->name ?? '#'.$category), 'url' => $removeFilter(['category'])];
    }
    if ($vendorFilter > 0) {
        $chips[] = ['label' => 'Seller: '.($vendors->firstWhere('id', $vendorFilter)?->name ?? '#'.$vendorFilter), 'url' => $removeFilter(['vendor'])];
    }
    if ($status !== 'all') {
        $statusChipLabels = ['active' => 'Live', 'hidden' => 'Hidden', 'out' => 'Out of stock', 'low' => 'Low stock'];
        $chips[] = ['label' => 'Status: '.($statusChipLabels[$status] ?? $status), 'url' => $removeFilter(['status'])];
    }
    if (request('from') || request('to')) {
        $chips[] = ['label' => 'Dates: '.(request('from') ?: '…').' → '.(request('to') ?: '…'), 'url' => $removeFilter(['from', 'to'])];
    }

    $hasFilters = $search !== '' || $category > 0 || $vendorFilter > 0 || $status !== 'all' || $type !== 'all' || request('from') || request('to');
    $listUrl = request()->url().'?'.http_build_query(array_merge(request()->query(), ['view' => 'list']));
    $gridUrl = request()->url().'?'.http_build_query(array_merge(request()->query(), ['view' => 'grid']));
    $topPeak = max(1, (int) ($topSellers->max('units') ?? 1));
@endphp

@section('title', $typeLabel)
@section('heading', 'Shop')
@section('subheading', $typeLabel.' · '.($type === 'all' ? 'Products, categories and stock' : ucfirst($type === 'ebook' ? 'ebooks' : $type).' catalog, files and visibility'))

@section('content')
    @include('admin.shop.partials.tabs')

    <div class="stat-grid catalog-stats">
        <div class="stat">
            <div class="stat-head">
                <span class="stat-label">{{ $type === 'all' ? 'Products' : $typeLabel }}</span>
                <span class="stat-icon">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 2 3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4Z"/><path d="M3 6h18"/><path d="M16 10a4 4 0 0 1-8 0"/></svg>
                </span>
            </div>
            <span class="stat-value">{{ number_format($stats['total']) }}</span>
            <span class="stat-hint">Across every seller</span>
        </div>
        <div class="stat is-green">
            <div class="stat-head">
                <span class="stat-label">Live</span>
                <span class="stat-icon">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m2 12 4-4 4 4-4 4Z"/><path d="m9 12 4-4 4 4-4 4Z"/><path d="m16 12 4-4 4 4-4 4Z"/></svg>
                </span>
            </div>
            <span class="stat-value">{{ number_format($stats['active']) }}</span>
            <span class="stat-hint">Visible in the app</span>
        </div>
        <div class="stat is-amber">
            <div class="stat-head">
                <span class="stat-label">Hidden</span>
                <span class="stat-icon">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9.9 4.2A10.6 10.6 0 0 1 12 4c7 0 10 8 10 8a17.6 17.6 0 0 1-3.1 4.3"/><path d="M6.6 6.6C3.4 8.4 2 12 2 12s3 8 10 8a10.4 10.4 0 0 0 5.4-1.4"/><path d="M9.9 9.9a3 3 0 0 0 4.2 4.2"/><path d="m2 2 20 20"/></svg>
                </span>
            </div>
            <span class="stat-value">{{ number_format($stats['hidden']) }}</span>
            <span class="stat-hint">Delisted by seller or admin</span>
        </div>
        @if ($type === 'all')
            <div class="stat is-red">
                <div class="stat-head">
                    <span class="stat-label">Out of stock</span>
                    <span class="stat-icon">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="m15 9-6 6"/><path d="m9 9 6 6"/></svg>
                    </span>
                </div>
                <span class="stat-value">{{ number_format($stats['out']) }}</span>
                <span class="stat-hint">Cannot be purchased</span>
            </div>
            <div class="stat is-violet">
                <div class="stat-head">
                    <span class="stat-label">Low stock</span>
                    <span class="stat-icon">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10.3 3.9 1.8 18a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0Z"/><path d="M12 9v4"/><path d="M12 17h.01"/></svg>
                    </span>
                </div>
                <span class="stat-value">{{ number_format($stats['low']) }}</span>
                <span class="stat-hint">5 units or fewer</span>
            </div>
        @endif
        <div class="stat is-blue">
            <div class="stat-head">
                <span class="stat-label">Avg price</span>
                <span class="stat-icon">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m20.6 13.4-7.2 7.2a2 2 0 0 1-2.8 0L3 13V3h10l7.6 7.6a2 2 0 0 1 0 2.8Z"/><circle cx="7.5" cy="7.5" r="1.2"/></svg>
                </span>
            </div>
            <span class="stat-value">{{ number_format($stats['avg_price']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label($currency) }} per product</span>
        </div>
        <div class="stat is-teal">
            <div class="stat-head">
                <span class="stat-label">30-day revenue</span>
                <span class="stat-icon">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 3v18h18"/><path d="m7 15 4-5 3 3 5-7"/></svg>
                </span>
            </div>
            <span class="stat-value">{{ number_format($revenue30) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label($currency) }} gross in the last 30 days</span>
        </div>
    </div>

    @if ($attention->isNotEmpty())
        <section class="catalog-alert" aria-label="Stock attention">
            <span class="catalog-alert-icon">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10.3 3.9 1.8 18a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0Z"/><path d="M12 9v4"/><path d="M12 17h.01"/></svg>
            </span>
            <div class="catalog-alert-body">
                <strong>{{ number_format($attentionTotal) }} product{{ $attentionTotal === 1 ? '' : 's' }} need stock attention</strong>
                <div class="catalog-alert-list">
                    @foreach ($attention as $item)
                        <a class="alert-pill {{ $item->stock_quantity <= 0 ? 'is-red' : 'is-amber' }}" href="{{ route('admin.shop.products.edit', $item) }}">
                            {{ $item->name }}
                            <span>{{ $item->stock_quantity <= 0 ? 'Out of stock' : $item->stock_quantity.' left' }}</span>
                        </a>
                    @endforeach
                    @if ($attentionTotal > $attention->count())
                        <a class="alert-more" href="{{ route($catalogRoute, array_merge(request()->query(), ['status' => 'low', 'view' => $viewMode])) }}">+{{ number_format($attentionTotal - $attention->count()) }} more</a>
                    @endif
                </div>
            </div>
            <a class="btn btn-sm" href="{{ route($catalogRoute, array_merge(request()->query(), ['status' => 'low', 'view' => $viewMode])) }}">Review stock</a>
        </section>
    @endif

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">New products</h2>
                <a class="btn btn-sm" href="{{ route('admin.shop.products.export', request()->query()) }}">Export CSV</a>
            </div>
            <div class="panel-body">
                @include('admin.partials.chart', ['series' => $series, 'label' => 'Products listed'])
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Products by category</h2>
                <span class="badge is-gray">{{ number_format($stats['categories']) }} categories</span>
            </div>
            <div class="panel-body">
                @include('admin.partials.bar-list', ['items' => $categoryBreakdown])
            </div>
        </section>
    </div>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Categories</h2>
                <span class="badge is-gray">{{ number_format($categories->count()) }}</span>
            </div>
            <div class="panel-body flush">
                @forelse ($categories as $item)
                    <div class="category-row">
                        <span class="category-dot" style="--hue: {{ (($loop->index + 1) * 47) % 360 }}"></span>
                        <div class="list-main">
                            <div class="cell-main">{{ $item->name }}</div>
                            <div class="cell-sub">{{ $item->products_count }} products · {{ $item->is_active ? 'visible' : 'hidden' }}</div>
                        </div>
                        <div class="profile-actions">
                            <button class="btn btn-sm" type="button" onclick="document.getElementById('category-edit-{{ $item->id }}').toggleAttribute('hidden')">Edit</button>
                            <form method="POST" action="{{ route('admin.shop.categories.destroy', $item) }}" onsubmit="return confirm('Delete this category? Products stay in the catalog without a category.');">
                                @csrf
                                @method('DELETE')
                                <button class="btn btn-sm btn-danger" type="submit">Delete</button>
                            </form>
                        </div>
                    </div>
                    <form method="POST" action="{{ route('admin.shop.categories.update', $item) }}" id="category-edit-{{ $item->id }}" hidden>
                        @csrf
                        @method('PUT')
                        <div class="form-grid" style="padding: 12px 20px;">
                            <div class="field">
                                <label for="cat-name-{{ $item->id }}">Name</label>
                                <input class="input" id="cat-name-{{ $item->id }}" type="text" name="name" maxlength="120" value="{{ $item->name }}" required>
                            </div>
                            <div class="field">
                                <label for="cat-position-{{ $item->id }}">Position</label>
                                <input class="input" id="cat-position-{{ $item->id }}" type="number" name="position" min="0" value="{{ $item->position }}">
                            </div>
                            <div class="field full">
                                <label for="cat-description-{{ $item->id }}">Description</label>
                                <input class="input" id="cat-description-{{ $item->id }}" type="text" name="description" maxlength="500" value="{{ $item->description }}">
                            </div>
                            <div class="field full">
                                <label class="check-cell">
                                    <input type="checkbox" name="is_active" value="1" @checked($item->is_active)>
                                    <span>Visible to customers</span>
                                </label>
                            </div>
                        </div>
                        <div class="form-actions" style="padding: 0 20px 16px;">
                            <button class="btn btn-sm btn-primary" type="submit">Save category</button>
                        </div>
                    </form>
                @empty
                    <div class="empty">No categories yet.</div>
                @endforelse
            </div>

            <form method="POST" action="{{ route('admin.shop.categories.store') }}">
                @csrf
                <div class="form-grid">
                    <div class="field">
                        <label for="category-name">New category</label>
                        <input class="input" id="category-name" type="text" name="name" maxlength="120" required>
                    </div>
                    <div class="field">
                        <label for="category-position">Position</label>
                        <input class="input" id="category-position" type="number" name="position" min="0" value="0">
                    </div>
                    <div class="field full">
                        <label for="category-description">Description</label>
                        <input class="input" id="category-description" type="text" name="description" maxlength="500">
                    </div>
                </div>
                <div class="form-actions">
                    <button class="btn btn-primary" type="submit">Add category</button>
                </div>
            </form>
        </section>

        <div class="stack">
            <section class="panel">
                <div class="panel-head">
                    <h2 class="panel-title">Catalog health</h2>
                    @if ($attentionTotal > 0)
                        <span class="badge is-amber">Needs stock attention</span>
                    @else
                        <span class="badge is-green">Healthy</span>
                    @endif
                </div>
                <div class="panel-body">
                    <div class="detail-grid" style="padding: 0;">
                        <div>
                            <div class="detail-label">Products listed</div>
                            <div class="detail-value">{{ number_format($products->total()) }}</div>
                        </div>
                        <div>
                            <div class="detail-label">Currency</div>
                            <div class="detail-value">{{ \App\Modules\Wallet\Support\Money::label($currency) }}</div>
                        </div>
                        <div>
                            <div class="detail-label">Shipping fee</div>
                            <div class="detail-value">{{ number_format(config('atutu.shop.shipping_fee', 0)) }}</div>
                        </div>
                        <div>
                            <div class="detail-label">Max per cart line</div>
                            <div class="detail-value">{{ number_format(config('atutu.shop.max_quantity', 99)) }}</div>
                        </div>
                    </div>

                    <div class="status-mix" aria-label="Catalog status mix">
                        @php
                            $mixTotal = max(1, (int) $stats['total']);
                            $mixLive = (int) round((int) $stats['active'] / $mixTotal * 100);
                            $mixOut = isset($stats['out']) ? (int) round((int) $stats['out'] / $mixTotal * 100) : 0;
                        @endphp
                        <div class="status-mix-bar">
                            <span class="is-live" style="width: {{ $mixLive }}%"></span>
                            <span class="is-out" style="width: {{ $mixOut }}%"></span>
                            <span class="is-hidden" style="width: {{ max(0, 100 - $mixLive - $mixOut) }}%"></span>
                        </div>
                        <div class="status-mix-legend">
                            <span><i class="legend-dot"></i>Live</span>
                            <span><i class="legend-dot is-amber"></i>Out of stock</span>
                            <span><i class="legend-dot is-gray"></i>Hidden</span>
                        </div>
                    </div>

                    <div class="form-actions" style="padding: 16px 0 0;">
                        <a class="btn btn-primary" href="{{ route('admin.shop.products.create') }}">New product</a>
                        <a class="btn" href="{{ route('admin.shop.orders.index') }}">View orders</a>
                    </div>
                </div>
            </section>

            <section class="panel">
                <div class="panel-head">
                    <h2 class="panel-title">Top sellers</h2>
                    <span class="badge is-gray">Last 30 days</span>
                </div>
                <div class="panel-body flush">
                    @forelse ($topSellers as $seller)
                        <div class="top-seller">
                            <span class="top-seller-rank">{{ $loop->iteration }}</span>
                            <div class="top-seller-main">
                                <div class="top-seller-name">
                                    @if ($seller->product_id)
                                        <a href="{{ route('admin.shop.products.show', $seller->product_id) }}">{{ $seller->name }}</a>
                                    @else
                                        {{ $seller->name }}
                                    @endif
                                </div>
                                <div class="meter">
                                    <span style="width: {{ max(4, (int) round((int) $seller->units / $topPeak * 100)) }}%"></span>
                                </div>
                            </div>
                            <div class="top-seller-value">
                                <strong>{{ number_format((int) $seller->units) }}</strong>
                                <span>units · {{ \App\Modules\Wallet\Support\Money::format((int) $seller->revenue, $currency) }}</span>
                            </div>
                        </div>
                    @empty
                        <div class="empty">No sales in the last 30 days.</div>
                    @endforelse
                </div>
            </section>
        </div>
    </div>

    <section class="panel catalog-panel">
        <div class="panel-head catalog-head">
            <form class="filters" method="GET" action="{{ route($catalogRoute) }}">
                <input type="hidden" name="view" value="{{ $viewMode }}">
                <div class="filter-search">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.4-3.4"/></svg>
                    <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search name, SKU or slug" data-auto-search>
                </div>
                <select class="select" name="type" onchange="this.form.submit()">
                    <option value="all" @selected($type === 'all')>All types</option>
                    <option value="physical" @selected($type === 'physical')>Physical products</option>
                    <option value="music" @selected($type === 'music')>Music</option>
                    <option value="ebook" @selected($type === 'ebook')>eBooks</option>
                </select>
                <select class="select" name="category" onchange="this.form.submit()">
                    <option value="0">All categories</option>
                    @foreach ($categories as $item)
                        <option value="{{ $item->id }}" @selected($category === $item->id)>{{ $item->name }}</option>
                    @endforeach
                </select>
                <select class="select" name="vendor" onchange="this.form.submit()">
                    <option value="0">All sellers</option>
                    @foreach ($vendors as $seller)
                        <option value="{{ $seller->id }}" @selected($vendorFilter === $seller->id)>{{ $seller->name }}</option>
                    @endforeach
                </select>
                <select class="select" name="status" onchange="this.form.submit()">
                    <option value="all" @selected($status === 'all')>All statuses</option>
                    <option value="active" @selected($status === 'active')>Live</option>
                    <option value="hidden" @selected($status === 'hidden')>Hidden</option>
                    <option value="out" @selected($status === 'out')>Out of stock</option>
                    <option value="low" @selected($status === 'low')>Low stock</option>
                </select>
                <select class="select" name="sort" onchange="this.form.submit()">
                    <option value="newest" @selected($sort === 'newest')>Newest first</option>
                    <option value="oldest" @selected($sort === 'oldest')>Oldest first</option>
                    <option value="name" @selected($sort === 'name')>Name A–Z</option>
                    <option value="price" @selected($sort === 'price')>Highest price</option>
                    <option value="stock" @selected($sort === 'stock')>Lowest stock</option>
                </select>
                @include('admin.partials.date-filter')
                <button class="btn" type="submit">Filter</button>
                @if ($hasFilters)
                    <a class="btn btn-muted" href="{{ route($catalogRoute, ['view' => $viewMode]) }}">Reset</a>
                @endif
            </form>

            <div class="catalog-head-meta">
                <span class="badge is-gray">{{ number_format($products->total()) }} products</span>
                <div class="view-switch" role="group" aria-label="Catalog layout">
                    <a class="view-btn {{ $viewMode === 'list' ? 'is-active' : '' }}" href="{{ $listUrl }}" title="List view" aria-label="List view">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M8 6h13"/><path d="M8 12h13"/><path d="M8 18h13"/><path d="M3 6h.01"/><path d="M3 12h.01"/><path d="M3 18h.01"/></svg>
                    </a>
                    <a class="view-btn {{ $viewMode === 'grid' ? 'is-active' : '' }}" href="{{ $gridUrl }}" title="Grid view" aria-label="Grid view">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="3" width="7" height="7" rx="1.6"/><rect x="14" y="3" width="7" height="7" rx="1.6"/><rect x="3" y="14" width="7" height="7" rx="1.6"/><rect x="14" y="14" width="7" height="7" rx="1.6"/></svg>
                    </a>
                </div>
            </div>
        </div>

        @if ($chips)
            <div class="active-filters">
                <span class="active-filters-label">Filters</span>
                @foreach ($chips as $chip)
                    <a class="filter-chip" href="{{ $chip['url'] }}">
                        {{ $chip['label'] }}
                        <span aria-hidden="true">×</span>
                    </a>
                @endforeach
            </div>
        @endif

        <form method="POST" action="{{ route('admin.shop.products.bulk') }}" id="products-bulk">
            @csrf
            <div class="bulk-bar">
                <span class="bulk-count" data-bulk-count>0 selected</span>
                <select class="select" name="action" required>
                    <option value="activate">Publish selected</option>
                    <option value="deactivate">Hide selected</option>
                    <option value="delete">Delete selected</option>
                </select>
                <button class="btn btn-sm btn-primary" type="submit" onclick="return confirm('Apply this action to the selected products?');">Apply to selected</button>
                <label class="bulk-select">
                    <input type="checkbox" data-select-all>
                    <span>Select page</span>
                </label>
                <span class="help">Bulk actions update the mobile catalog instantly.</span>
            </div>
        </form>

        @if ($viewMode === 'grid')
            <div class="product-grid">
                @forelse ($products as $product)
                    <article class="product-card {{ $product->is_active ? '' : 'is-hidden' }}" data-product-card>
                        <div class="product-card-media">
                            @if ($product->image_url)
                                <img class="product-card-image" src="{{ $product->image_url }}" alt="">
                            @else
                                <span class="thumb-fallback is-large" style="--hue: {{ ($product->id * 47) % 360 }}">{{ mb_strtoupper(mb_substr($product->name, 0, 1)) }}</span>
                            @endif
                            <input class="card-check" type="checkbox" name="ids[]" form="products-bulk" value="{{ $product->id }}" aria-label="Select {{ $product->name }}">
                            <span class="status-pill {{ ! $product->is_active ? 'is-gray' : ($product->inStock() ? 'is-green' : 'is-amber') }}">
                                <span class="dot"></span>{{ ! $product->is_active ? 'Hidden' : ($product->inStock() ? 'Live' : 'Out of stock') }}
                            </span>
                        </div>
                        <div class="product-card-body">
                            <a class="product-card-name" href="{{ route('admin.shop.products.show', $product) }}">{{ $product->name }}</a>
                            <div class="cell-sub mono">{{ $product->sku ?: $product->slug }}</div>
                            <div class="product-card-meta">
                                <span>{{ $product->category?->name ?? 'Uncategorised' }}</span>
                                <span>{{ $product->vendor?->name ?? 'Platform' }}</span>
                            </div>
                            <div class="product-card-foot">
                                <div>
                                    @if ($product->isOnSale())
                                        <span class="price-now">{{ number_format($product->effectivePrice()) }}</span>
                                        <span class="price-was">{{ number_format($product->price) }}</span>
                                    @else
                                        <span class="price-now">{{ number_format($product->price) }}</span>
                                    @endif
                                    <span class="price-currency">{{ \App\Modules\Wallet\Support\Money::label($product->currency) }}</span>
                                </div>
                                @if ($product->isDigital())
                                    <span class="badge is-violet tiny">Digital</span>
                                @else
                                    <span class="stock-inline {{ $product->stock_quantity <= 0 ? 'is-red' : ($product->stock_quantity <= 5 ? 'is-amber' : '') }}">{{ number_format($product->stock_quantity) }} in stock</span>
                                @endif
                            </div>
                            <div class="row-actions card-actions">
                                <a class="icon-btn" href="{{ route('admin.shop.products.edit', $product) }}" title="Edit product" aria-label="Edit {{ $product->name }}">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 20h9"/><path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4Z"/></svg>
                                </a>
                                <button class="icon-btn" type="button" title="Quick edit price, stock or visibility" aria-label="Quick edit {{ $product->name }}"
                                    data-quick-edit
                                    data-name="{{ $product->name }}"
                                    data-price="{{ $product->price }}"
                                    data-stock="{{ $product->stock_quantity }}"
                                    data-price-url="{{ route('admin.shop.products.price', $product) }}"
                                    data-stock-url="{{ route('admin.shop.products.stock', $product) }}"
                                    data-toggle-url="{{ route('admin.shop.products.toggle', $product) }}"
                                    data-edit-url="{{ route('admin.shop.products.edit', $product) }}">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 21v-7"/><path d="M4 10V3"/><path d="M12 21v-9"/><path d="M12 8V3"/><path d="M20 21v-5"/><path d="M20 12V3"/><path d="M1 14h6"/><path d="M9 8h6"/><path d="M17 16h6"/></svg>
                                </button>
                                <form method="POST" action="{{ route('admin.shop.products.toggle', $product) }}">
                                    @csrf
                                    <button class="icon-btn" type="submit" title="{{ $product->is_active ? 'Hide product' : 'Publish product' }}" aria-label="{{ $product->is_active ? 'Hide' : 'Publish' }} {{ $product->name }}">
                                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3-7 10-7 10 7 10 7-3 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/></svg>
                                    </button>
                                </form>
                                <form method="POST" action="{{ route('admin.shop.products.duplicate', $product) }}">
                                    @csrf
                                    <button class="icon-btn" type="submit" title="Duplicate as draft" aria-label="Duplicate {{ $product->name }}">
                                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="9" y="9" width="11" height="11" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></svg>
                                    </button>
                                </form>
                                <form method="POST" action="{{ route('admin.shop.products.destroy', $product) }}" onsubmit="return confirm('Remove this product from the catalog?');">
                                    @csrf
                                    @method('DELETE')
                                    <button class="icon-btn is-danger" type="submit" title="Delete product" aria-label="Delete {{ $product->name }}">
                                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 6h18"/><path d="M8 6V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6"/><path d="M10 11v6"/><path d="M14 11v6"/></svg>
                                    </button>
                                </form>
                            </div>
                        </div>
                    </article>
                @empty
                    <div class="empty empty-rich">
                        <strong>No products match these filters</strong>
                        <span>Try widening the search or resetting the filters.</span>
                        <a class="btn btn-sm" href="{{ route($catalogRoute, ['view' => $viewMode]) }}">Reset filters</a>
                    </div>
                @endforelse
            </div>
        @else
            <div class="table-wrap">
                <table class="table table-products">
                    <thead>
                        <tr>
                            <th class="check-cell"><input type="checkbox" data-select-all form="products-bulk" aria-label="Select all products"></th>
                            @include('admin.partials.sort-header', ['key' => 'name', 'label' => 'Product', 'current' => $sort])
                            <th>Seller</th>
                            <th>Category</th>
                            @include('admin.partials.sort-header', ['key' => 'price', 'label' => 'Price', 'current' => $sort, 'numeric' => true])
                            @include('admin.partials.sort-header', ['key' => 'stock', 'label' => 'Stock', 'current' => $sort, 'numeric' => true])
                            <th>Status</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($products as $product)
                            <tr data-product-row>
                                <td class="check-cell"><input type="checkbox" name="ids[]" form="products-bulk" value="{{ $product->id }}" aria-label="Select {{ $product->name }}"></td>
                                <td>
                                    <div class="user-cell">
                                        @if ($product->image_url)
                                            <img class="thumb" src="{{ $product->image_url }}" alt="">
                                        @else
                                            <span class="thumb thumb-fallback" style="--hue: {{ ($product->id * 47) % 360 }}">{{ mb_strtoupper(mb_substr($product->name, 0, 1)) }}</span>
                                        @endif
                                        <div>
                                            <div class="cell-main">
                                                <a href="{{ route('admin.shop.products.show', $product) }}">{{ $product->name }}</a>
                                                @if ($product->product_type === 'music')
                                                    <span class="badge is-blue tiny">Music</span>
                                                @elseif ($product->product_type === 'ebook')
                                                    <span class="badge is-violet tiny">eBook</span>
                                                @endif
                                                @if ($product->isOnSale())
                                                    <span class="badge is-amber tiny">Sale</span>
                                                @endif
                                            </div>
                                            <div class="cell-sub mono">{{ $product->sku ?: $product->slug }}</div>
                                        </div>
                                    </div>
                                </td>
                                <td>
                                    @if ($product->vendor)
                                        <div class="cell-main"><a href="{{ route('admin.vendors.show', $product->vendor) }}">{{ $product->vendor->name }}</a></div>
                                    @else
                                        <span class="badge is-gray">Platform</span>
                                    @endif
                                </td>
                                <td class="cell-sub">{{ $product->category?->name ?? 'Uncategorised' }}</td>
                                <td class="num">
                                    @if ($product->isOnSale())
                                        <div class="price-now">{{ number_format($product->effectivePrice()) }}</div>
                                        <div class="price-was">{{ number_format($product->price) }}</div>
                                    @else
                                        <div class="price-now">{{ number_format($product->price) }}</div>
                                    @endif
                                    <div class="price-currency">{{ \App\Modules\Wallet\Support\Money::label($product->currency) }}</div>
                                </td>
                                <td>
                                    @if ($product->isDigital())
                                        <span class="badge is-violet tiny">Digital</span>
                                    @else
                                        <div class="stock-cell">
                                            <span class="stock-number {{ $product->stock_quantity <= 0 ? 'is-red' : ($product->stock_quantity <= 5 ? 'is-amber' : '') }}">{{ number_format($product->stock_quantity) }}</span>
                                            <div class="meter {{ $product->stock_quantity <= 0 ? 'is-red' : ($product->stock_quantity <= 5 ? 'is-amber' : 'is-green') }}">
                                                <span style="width: {{ min(100, max(4, (int) round($product->stock_quantity / 60 * 100))) }}%"></span>
                                            </div>
                                        </div>
                                    @endif
                                </td>
                                <td>
                                    @if (! $product->is_active)
                                        <span class="status-pill is-gray"><span class="dot"></span>Hidden</span>
                                    @elseif ($product->inStock())
                                        <span class="status-pill is-green"><span class="dot"></span>Live</span>
                                    @else
                                        <span class="status-pill is-amber"><span class="dot"></span>Out of stock</span>
                                    @endif
                                </td>
                                <td>
                                    <div class="row-actions">
                                        <a class="icon-btn" href="{{ route('admin.shop.products.show', $product) }}" title="View product" aria-label="View {{ $product->name }}">
                                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3-7 10-7 10 7 10 7-3 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/></svg>
                                        </a>
                                        <button class="icon-btn" type="button" title="Quick edit price, stock or visibility" aria-label="Quick edit {{ $product->name }}"
                                            data-quick-edit
                                            data-name="{{ $product->name }}"
                                            data-price="{{ $product->price }}"
                                            data-stock="{{ $product->stock_quantity }}"
                                            data-price-url="{{ route('admin.shop.products.price', $product) }}"
                                            data-stock-url="{{ route('admin.shop.products.stock', $product) }}"
                                            data-toggle-url="{{ route('admin.shop.products.toggle', $product) }}"
                                            data-edit-url="{{ route('admin.shop.products.edit', $product) }}">
                                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 21v-7"/><path d="M4 10V3"/><path d="M12 21v-9"/><path d="M12 8V3"/><path d="M20 21v-5"/><path d="M20 12V3"/><path d="M1 14h6"/><path d="M9 8h6"/><path d="M17 16h6"/></svg>
                                        </button>
                                        <a class="icon-btn" href="{{ route('admin.shop.products.edit', $product) }}" title="Edit product" aria-label="Edit {{ $product->name }}">
                                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 20h9"/><path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4Z"/></svg>
                                        </a>
                                        <form method="POST" action="{{ route('admin.shop.products.toggle', $product) }}">
                                            @csrf
                                            <button class="icon-btn" type="submit" title="{{ $product->is_active ? 'Hide product' : 'Publish product' }}" aria-label="{{ $product->is_active ? 'Hide' : 'Publish' }} {{ $product->name }}">
                                                @if ($product->is_active)
                                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9.9 4.2A10.6 10.6 0 0 1 12 4c7 0 10 8 10 8a17.6 17.6 0 0 1-3.1 4.3"/><path d="M6.6 6.6C3.4 8.4 2 12 2 12s3 8 10 8a10.4 10.4 0 0 0 5.4-1.4"/><path d="M9.9 9.9a3 3 0 0 0 4.2 4.2"/><path d="m2 2 20 20"/></svg>
                                                @else
                                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3-7 10-7 10 7 10 7-3 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/></svg>
                                                @endif
                                            </button>
                                        </form>
                                        <form method="POST" action="{{ route('admin.shop.products.duplicate', $product) }}">
                                            @csrf
                                            <button class="icon-btn" type="submit" title="Duplicate as draft" aria-label="Duplicate {{ $product->name }}">
                                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="9" y="9" width="11" height="11" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></svg>
                                            </button>
                                        </form>
                                        <form method="POST" action="{{ route('admin.shop.products.destroy', $product) }}" onsubmit="return confirm('Remove this product from the catalog?');">
                                            @csrf
                                            @method('DELETE')
                                            <button class="icon-btn is-danger" type="submit" title="Delete product" aria-label="Delete {{ $product->name }}">
                                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 6h18"/><path d="M8 6V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6"/><path d="M10 11v6"/><path d="M14 11v6"/></svg>
                                            </button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="8">
                                    <div class="empty empty-rich">
                                        <strong>No products match these filters</strong>
                                        <span>Try widening the search or resetting the filters.</span>
                                        <a class="btn btn-sm" href="{{ route($catalogRoute, ['view' => $viewMode]) }}">Reset filters</a>
                                    </div>
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        @endif

        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $products])
        </div>
    </section>

    <dialog class="quick-dialog" id="quick-edit" aria-labelledby="quick-edit-title">
        <div class="quick-head">
            <div>
                <span class="quick-kicker">Quick edit</span>
                <h2 id="quick-edit-title" data-quick-name>Product</h2>
            </div>
            <button class="icon-btn" type="button" data-quick-close aria-label="Close quick edit">×</button>
        </div>
        <div class="quick-body">
            <form method="POST" class="quick-form" data-quick-price-form>
                @csrf
                <label class="field">
                    <span>Price ({{ \App\Modules\Wallet\Support\Money::label($currency) }})</span>
                    <input class="input" type="number" name="price" min="0" step="1" required data-quick-price>
                </label>
                <button class="btn btn-primary btn-sm" type="submit">Save price</button>
            </form>
            <form method="POST" class="quick-form" data-quick-stock-form>
                @csrf
                <label class="field">
                    <span>Stock quantity</span>
                    <input class="input" type="number" name="stock_quantity" min="0" step="1" required data-quick-stock>
                </label>
                <button class="btn btn-primary btn-sm" type="submit">Save stock</button>
            </form>
            <div class="quick-links">
                <a class="btn btn-sm" data-quick-open href="#">Open full editor</a>
                <form method="POST" data-quick-toggle-form>
                    @csrf
                    <button class="btn btn-sm" type="submit" data-quick-toggle>Toggle visibility</button>
                </form>
            </div>
            <p class="help">Changes apply immediately and are audit-logged.</p>
        </div>
    </dialog>

    <script>
        (function () {
            var boxes = function () {
                return Array.prototype.slice.call(document.querySelectorAll('input[name="ids[]"][form="products-bulk"]'));
            };
            var countEl = document.querySelector('[data-bulk-count]');
            var bulkBar = document.querySelector('.bulk-bar');

            function refreshSelection() {
                var all = boxes();
                var selected = all.filter(function (box) { return box.checked; }).length;

                if (countEl) {
                    countEl.textContent = selected + ' selected';
                }
                if (bulkBar) {
                    bulkBar.classList.toggle('has-selection', selected > 0);
                }
                document.querySelectorAll('[data-select-all]').forEach(function (el) {
                    el.checked = selected > 0 && selected === all.length;
                    el.indeterminate = selected > 0 && selected < all.length;
                });
                document.querySelectorAll('tr[data-product-row]').forEach(function (row) {
                    var box = row.querySelector('input[name="ids[]"]');
                    row.classList.toggle('is-selected', !!(box && box.checked));
                });
                document.querySelectorAll('[data-product-card]').forEach(function (card) {
                    var box = card.querySelector('input[name="ids[]"]');
                    card.classList.toggle('is-selected', !!(box && box.checked));
                });
            }

            boxes().forEach(function (box) {
                box.addEventListener('change', refreshSelection);
            });
            document.querySelectorAll('[data-select-all]').forEach(function (el) {
                el.addEventListener('change', function () {
                    boxes().forEach(function (box) { box.checked = el.checked; });
                    refreshSelection();
                });
            });
            refreshSelection();

            var search = document.querySelector('[data-auto-search]');
            if (search) {
                var timer;
                search.addEventListener('input', function () {
                    clearTimeout(timer);
                    timer = setTimeout(function () {
                        if (search.form) {
                            search.form.submit();
                        }
                    }, 650);
                });
            }

            var dialog = document.getElementById('quick-edit');
            if (dialog && typeof dialog.showModal === 'function') {
                var nameEl = dialog.querySelector('[data-quick-name]');
                var priceForm = dialog.querySelector('[data-quick-price-form]');
                var stockForm = dialog.querySelector('[data-quick-stock-form]');
                var toggleForm = dialog.querySelector('[data-quick-toggle-form]');
                var priceInput = dialog.querySelector('[data-quick-price]');
                var stockInput = dialog.querySelector('[data-quick-stock]');
                var openLink = dialog.querySelector('[data-quick-open]');

                document.querySelectorAll('[data-quick-edit]').forEach(function (btn) {
                    btn.addEventListener('click', function () {
                        nameEl.textContent = btn.dataset.name;
                        priceForm.action = btn.dataset.priceUrl;
                        stockForm.action = btn.dataset.stockUrl;
                        toggleForm.action = btn.dataset.toggleUrl;
                        openLink.href = btn.dataset.editUrl;
                        priceInput.value = btn.dataset.price;
                        stockInput.value = btn.dataset.stock;
                        dialog.showModal();
                        priceInput.focus();
                    });
                });

                dialog.querySelectorAll('[data-quick-close]').forEach(function (btn) {
                    btn.addEventListener('click', function () { dialog.close(); });
                });
                dialog.addEventListener('click', function (event) {
                    if (event.target === dialog) {
                        dialog.close();
                    }
                });
            }
        })();
    </script>
@endsection
