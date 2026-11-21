@extends('admin.layouts.app')

@section('title', 'Trade products')
@section('heading', 'Trade')
@section('subheading', 'Wholesale catalog moderation across every supplier organization')

@section('content')
    @include('admin.trades.partials.tabs')

    <div class="stat-grid">
        <div class="stat">
            <span class="stat-label">Products</span>
            <span class="stat-value">{{ number_format($stats['total']) }}</span>
            <span class="stat-hint">All statuses</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Active</span>
            <span class="stat-value">{{ number_format($stats['active']) }}</span>
            <span class="stat-hint">Visible in the catalog</span>
        </div>
        <div class="stat is-gray">
            <span class="stat-label">Draft</span>
            <span class="stat-value">{{ number_format($stats['draft']) }}</span>
            <span class="stat-hint">Not published yet</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Paused</span>
            <span class="stat-value">{{ number_format($stats['paused']) }}</span>
            <span class="stat-hint">Hidden by the supplier</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Archived</span>
            <span class="stat-value">{{ number_format($stats['archived']) }}</span>
            <span class="stat-hint">Retired from trading</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Featured</span>
            <span class="stat-value">{{ number_format($stats['featured']) }}</span>
            <span class="stat-hint">Pinned in search</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.trades.products') }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search product, slug or organization">
                <select class="select" name="status" onchange="this.form.submit()">
                    <option value="all" @selected($status === 'all')>All statuses</option>
                    @foreach (\App\Modules\Trade\Models\TradeProduct::STATUSES as $option)
                        <option value="{{ $option }}" @selected($status === $option)>{{ ucfirst($option) }}</option>
                    @endforeach
                </select>
                <select class="select" name="channel" onchange="this.form.submit()">
                    <option value="all" @selected($channel === 'all')>All channels</option>
                    @foreach (\App\Modules\Trade\Models\TradeProduct::CHANNELS as $option)
                        <option value="{{ $option }}" @selected($channel === $option)>{{ strtoupper($option) }}</option>
                    @endforeach
                </select>
                <select class="select" name="featured" onchange="this.form.submit()">
                    <option value="all" @selected($featured === 'all')>Featured &amp; standard</option>
                    <option value="featured" @selected($featured === 'featured')>Featured only</option>
                    <option value="standard" @selected($featured === 'standard')>Standard only</option>
                </select>
                <select class="select" name="sort" onchange="this.form.submit()">
                    <option value="newest" @selected($sort === 'newest')>Newest</option>
                    <option value="oldest" @selected($sort === 'oldest')>Oldest</option>
                    <option value="views" @selected($sort === 'views')>Most viewed</option>
                    <option value="price" @selected($sort === 'price')>Highest price</option>
                </select>
                <button class="btn" type="submit">Filter</button>
                @if ($search !== '' || $status !== 'all' || $channel !== 'all' || $featured !== 'all' || $sort !== 'newest')
                    <a class="btn btn-muted" href="{{ route('admin.trades.products') }}">Reset</a>
                @endif
            </form>
            <span class="badge is-gray">{{ number_format($products->total()) }} products</span>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Product</th>
                        <th>Organization</th>
                        <th>Category</th>
                        <th>Price range</th>
                        <th class="num">Tiers</th>
                        <th class="num">Views</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($products as $product)
                        @php($divisor = 10 ** max(0, (int) $product->currency_exponent))
                        <tr>
                            <td>
                                <div class="cell-main">{{ $product->title }}</div>
                                <div class="cell-sub mono">{{ $product->slug }} · {{ strtoupper($product->channel) }}</div>
                                @if ($product->is_featured)
                                    <span class="badge is-violet">Featured</span>
                                @endif
                            </td>
                            <td>
                                @if ($product->organization)
                                    <div class="cell-main">{{ $product->organization->name }}</div>
                                    <div class="cell-sub">
                                        {{ ucfirst($product->organization->kind) }}
                                        · {{ $product->organization->verification_status }}
                                    </div>
                                @else
                                    <span class="badge is-gray">Deleted organization</span>
                                @endif
                            </td>
                            <td class="cell-sub">
                                {{ $product->categoryRef?->name_en ?? ucfirst(str_replace('_', ' ', $product->category)) }}
                            </td>
                            <td class="cell-sub">
                                @if ($product->price_min === null)
                                    On request
                                @else
                                    {{ number_format($product->price_min / $divisor, (int) $product->currency_exponent) }}
                                    @if ($product->price_max !== null && $product->price_max !== $product->price_min)
                                        – {{ number_format($product->price_max / $divisor, (int) $product->currency_exponent) }}
                                    @endif
                                    {{ \App\Modules\Wallet\Support\Money::label($product->currency) }}
                                    @if ($product->unit)
                                        / {{ $product->unit }}
                                    @endif
                                @endif
                            </td>
                            <td class="num">{{ number_format($product->tiers->count()) }}</td>
                            <td class="num">{{ number_format((int) $product->views_count) }}</td>
                            <td>
                                @php($productBadge = match ($product->status) {
                                    'active' => 'is-green',
                                    'draft' => 'is-gray',
                                    'paused' => 'is-amber',
                                    default => 'is-red',
                                })
                                <span class="badge {{ $productBadge }}">{{ ucfirst($product->status) }}</span>
                            </td>
                            <td>
                                <form method="POST" action="{{ route('admin.trades.products.status', $product) }}"
                                      style="display:flex;gap:6px;align-items:center;margin-bottom:6px;">
                                    @csrf
                                    <select class="select" name="status" style="min-width:120px;">
                                        @foreach (\App\Modules\Trade\Models\TradeProduct::STATUSES as $option)
                                            <option value="{{ $option }}" @selected($product->status === $option)>{{ ucfirst($option) }}</option>
                                        @endforeach
                                    </select>
                                    <button class="btn btn-sm" type="submit">Apply</button>
                                </form>
                                <form method="POST" action="{{ route('admin.trades.products.feature', $product) }}">
                                    @csrf
                                    <button class="btn btn-sm {{ $product->is_featured ? 'btn-muted' : '' }}" type="submit">
                                        {{ $product->is_featured ? 'Unfeature' : 'Feature' }}
                                    </button>
                                </form>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="empty">No products match this filter.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $products])
        </div>
    </section>
@endsection
