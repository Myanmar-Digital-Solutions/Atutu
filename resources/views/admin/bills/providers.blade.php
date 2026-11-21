@extends('admin.layouts.app')

@section('title', 'Bills providers')
@section('heading', 'Mobile & Bills')
@section('subheading', 'Billers, packages and visibility')

@section('content')
    @include('admin.bills.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">Providers</span>
            <span class="stat-value">{{ number_format($stats['providers']) }}</span>
            <span class="stat-hint">{{ number_format($stats['active']) }} active</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Products</span>
            <span class="stat-value">{{ number_format($stats['products']) }}</span>
            <span class="stat-hint">{{ number_format($stats['active_products']) }} active</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.bills.providers') }}">
                <input class="input" type="search" name="q" value="{{ $filters['q'] }}" placeholder="Search provider, slug or description">
                <select class="select" name="category" onchange="this.form.submit()">
                    <option value="all" @selected($filters['category'] === 'all')>All categories</option>
                    @foreach (\App\Modules\Bills\Models\BillProvider::CATEGORIES as $key => $meta)
                        <option value="{{ $key }}" @selected($filters['category'] === $key)>{{ $meta['label'] }}</option>
                    @endforeach
                </select>
                <select class="select" name="state" onchange="this.form.submit()">
                    <option value="all" @selected($filters['state'] === 'all')>All statuses</option>
                    <option value="active" @selected($filters['state'] === 'active')>Active</option>
                    <option value="hidden" @selected($filters['state'] === 'hidden')>Hidden</option>
                </select>
                <button class="btn" type="submit">Filter</button>
                @if ($filters['q'] !== '' || $filters['category'] !== 'all' || $filters['state'] !== 'all')
                    <a class="btn btn-muted" href="{{ route('admin.bills.providers') }}">Reset</a>
                @endif
            </form>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Provider</th>
                        <th>Category</th>
                        <th class="num">Products</th>
                        <th class="num">Payments</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($providers as $provider)
                        <tr>
                            <td>
                                <div class="cell-main">
                                    <span class="delivery-dot" style="display:inline-block;width:9px;height:9px;border-radius:50%;background:{{ $provider->color ?: '#0e7490' }};margin-right:6px;"></span>
                                    {{ $provider->name }}
                                </div>
                                <div class="cell-sub mono">{{ $provider->slug }}</div>
                            </td>
                            <td class="cell-sub">{{ $provider->categoryMeta()['label'] }}</td>
                            <td class="num">{{ number_format((int) $provider->products_count) }}</td>
                            <td class="num">{{ number_format((int) $provider->payments_count) }}</td>
                            <td>
                                <form method="POST" action="{{ route('admin.bills.providers.toggle', $provider) }}">
                                    @csrf
                                    <button class="badge badge-button {{ $provider->is_active ? 'is-green' : 'is-gray' }}" type="submit" title="{{ $provider->is_active ? 'Hide from members' : 'Show to members' }}">
                                        {{ $provider->is_active ? 'Active' : 'Hidden' }}
                                    </button>
                                </form>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="empty">No providers match this filter.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $providers])
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <div class="panel-heading">
                <h2 class="panel-title">Top-up and data packages</h2>
                <span class="badge is-gray">{{ number_format($products->count()) }}</span>
            </div>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Product</th>
                        <th>Provider</th>
                        <th>Type</th>
                        <th class="num">Amount</th>
                        <th class="num">Validity</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($products as $product)
                        <tr>
                            <td>
                                <div class="cell-main">{{ $product->name }}</div>
                                <div class="cell-sub mono">{{ $product->sku }}</div>
                            </td>
                            <td class="cell-sub">{{ $product->provider?->name ?? '—' }}</td>
                            <td>
                                <span class="badge {{ $product->isData() ? 'is-violet' : 'is-blue' }}">{{ $product->isData() ? 'Data' : 'Top-up' }}</span>
                            </td>
                            <td class="num">{{ number_format($product->amount) }}</td>
                            <td class="num">{{ $product->validity_days ? $product->validity_days.' d' : '—' }}</td>
                            <td>
                                <form method="POST" action="{{ route('admin.bills.products.toggle', $product) }}">
                                    @csrf
                                    <button class="badge badge-button {{ $product->is_active ? 'is-green' : 'is-gray' }}" type="submit" title="{{ $product->is_active ? 'Hide from members' : 'Show to members' }}">
                                        {{ $product->is_active ? 'Active' : 'Hidden' }}
                                    </button>
                                </form>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="empty">No products yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection
