@extends('admin.layouts.app')

@section('title', 'Market prices')
@section('heading', 'Market prices')
@section('subheading', 'Daily commodity prices, community reports and price alerts')

@section('content')
    @include('admin.market-prices.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">Published items</span>
            <span class="stat-value">{{ number_format($stats['items']) }}</span>
            <span class="stat-hint">Across {{ number_format($stats['categories']) }} categories</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Approved prices</span>
            <span class="stat-value">{{ number_format($stats['quotes']) }}</span>
            <span class="stat-hint">{{ number_format($stats['recent'] ?? 0) }} recent entries</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Pending reports</span>
            <span class="stat-value">{{ number_format($stats['pending']) }}</span>
            <span class="stat-hint">{{ number_format($stats['reports_today']) }} community reports today</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Active alerts</span>
            <span class="stat-value">{{ number_format($stats['alerts']) }}</span>
            <span class="stat-hint">Members watching a price</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <div class="panel-heading">
                <h2 class="panel-title">Price entries per day</h2>
                <span class="badge is-gray">Last 14 days</span>
            </div>
            <div class="profile-actions">
                <a class="btn btn-sm" href="{{ route('admin.prices.quotes', ['status' => 'pending']) }}">Review queue</a>
                <a class="btn btn-sm btn-muted" href="{{ route('admin.prices.items') }}">Manage items</a>
            </div>
        </div>
        <div class="panel-body">
            @include('admin.partials.chart', ['series' => $series, 'label' => 'Approved price entries'])
        </div>
    </section>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Catalogue by category</h2>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Category</th>
                            <th>Items</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($categories as $category)
                            <tr>
                                <td>
                                    <div class="cell-main">{{ $category->name }}</div>
                                    <div class="cell-sub">{{ $category->name_myanmar ?: $category->slug }}</div>
                                </td>
                                <td>{{ number_format($category->items_count) }}</td>
                                <td>
                                    <span class="badge {{ $category->is_active ? 'is-green' : 'is-gray' }}">
                                        {{ $category->is_active ? 'Active' : 'Hidden' }}
                                    </span>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="3" class="cell-sub">No categories yet. Run the market prices seeder.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Biggest movers</h2>
                <span class="badge is-gray">{{ $meta['region']['name'] }}</span>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Item</th>
                            <th>Today</th>
                            <th>Change</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse (($meta['movers'] ?? []) as $mover)
                            <tr>
                                <td>
                                    <div class="cell-main">{{ $mover['name'] }}</div>
                                    <div class="cell-sub">{{ $mover['name_mm'] }} · per {{ $mover['unit'] }}</div>
                                </td>
                                <td>{{ \App\Modules\Wallet\Support\Money::format($mover['price'], $mover['currency']) }}</td>
                                <td>
                                    <span class="badge {{ $mover['change'] >= 0 ? 'is-green' : 'is-red' }}">
                                        {{ $mover['change'] >= 0 ? '+' : '' }}{{ number_format($mover['change_percent'], 1) }}%
                                    </span>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="3" class="cell-sub">No priced items yet.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Waiting for review</h2>
            <a class="btn btn-sm btn-muted" href="{{ route('admin.prices.quotes') }}">All price reports</a>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Item</th>
                        <th>Region</th>
                        <th>Price</th>
                        <th>Submitted by</th>
                        <th>Shop</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($pending as $quote)
                        <tr>
                            <td>
                                <div class="cell-main">{{ $quote->item?->name }}</div>
                                <div class="cell-sub">{{ $quote->item?->category?->name }}</div>
                            </td>
                            <td>{{ $quote->region }}</td>
                            <td>{{ \App\Modules\Wallet\Support\Money::price((int) $quote->price, (string) config('market_prices.currency', 'MMK')) }}</td>
                            <td>{{ $quote->submitter?->name ?? '—' }}</td>
                            <td>{{ $quote->shop_name ?? '—' }}</td>
                            <td class="row-actions">
                                <form method="POST" action="{{ route('admin.prices.quotes.approve', $quote) }}">
                                    @csrf
                                    <button class="btn btn-sm" type="submit">Approve</button>
                                </form>
                                <form method="POST" action="{{ route('admin.prices.quotes.reject', $quote) }}">
                                    @csrf
                                    <input type="hidden" name="reason" value="Rejected from overview">
                                    <button class="btn btn-sm btn-muted" type="submit">Reject</button>
                                </form>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="cell-sub">Nothing waiting for review.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Latest published prices</h2>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Recorded</th>
                        <th>Item</th>
                        <th>Region</th>
                        <th>Price</th>
                        <th>Shop</th>
                        <th>Source</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($recent as $quote)
                        <tr>
                            <td>{{ $quote->recorded_on?->format('j M Y') }}</td>
                            <td>
                                <div class="cell-main">{{ $quote->item?->name }}</div>
                                <div class="cell-sub">per {{ $quote->item?->unit }}</div>
                            </td>
                            <td>{{ $quote->region }}</td>
                            <td>{{ \App\Modules\Wallet\Support\Money::price((int) $quote->price, (string) config('market_prices.currency', 'MMK')) }}</td>
                            <td>{{ $quote->shop_name ?? '—' }}</td>
                            <td><span class="badge is-gray">{{ $quote->sourceLabel() }}</span></td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="cell-sub">No prices published yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection
