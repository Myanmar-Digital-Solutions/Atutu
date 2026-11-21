@extends('admin.layouts.app')

@section('title', 'Restaurants')
@section('heading', 'Restaurants')
@section('subheading', 'Restaurant storefronts, kitchen load and menu health')

@section('content')
    <div class="stat-grid">
        <div class="stat is-violet">
            <span class="stat-label">Restaurants</span>
            <span class="stat-value">{{ number_format($stats['restaurants']) }}</span>
            <span class="stat-hint">Sellers with a food storefront</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Accepting orders</span>
            <span class="stat-value">{{ number_format($stats['accepting']) }}</span>
            <span class="stat-hint">Kitchen open</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Paused</span>
            <span class="stat-value">{{ number_format($stats['paused']) }}</span>
            <span class="stat-hint">Not taking new orders</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Kitchen queue</span>
            <span class="stat-value">{{ number_format($stats['open_kitchen_orders']) }}</span>
            <span class="stat-hint">Pending, preparing or ready</span>
        </div>
        <div class="stat">
            <span class="stat-label">Food orders today</span>
            <span class="stat-value">{{ number_format($stats['orders_today']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label($currency) }} · placed since midnight</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.restaurants.index') }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search restaurant or slug">
                <select class="select" name="state" onchange="this.form.submit()">
                    <option value="all" @selected($state === 'all')>All restaurants</option>
                    <option value="accepting" @selected($state === 'accepting')>Accepting orders</option>
                    <option value="paused" @selected($state === 'paused')>Paused</option>
                    <option value="suspended" @selected($state === 'suspended')>Suspended</option>
                </select>
                <button class="btn btn-sm" type="submit">Filter</button>
            </form>
            <a class="btn btn-sm btn-primary" href="{{ route('admin.restaurants.create') }}">New restaurant</a>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Restaurant</th>
                        <th>Status</th>
                        <th>Kitchen</th>
                        <th class="num">Menu</th>
                        <th class="num">Min order</th>
                        <th class="num">Prep</th>
                        <th>Fulfilment</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($rows as $vendor)
                        <tr>
                            <td>
                                <a class="cell-main" href="{{ route('admin.restaurants.show', $vendor) }}">{{ $vendor->name }}</a>
                                <div class="cell-sub mono">{{ $vendor->slug }}</div>
                            </td>
                            <td>
                                <span class="badge {{ match ($vendor->status) {
                                    'active' => 'is-green',
                                    'pending' => 'is-amber',
                                    'suspended' => 'is-red',
                                    default => 'is-gray',
                                } }}">{{ ucfirst($vendor->status) }}</span>
                            </td>
                            <td>
                                <span class="badge {{ $vendor->accepts_orders ? 'is-green' : 'is-amber' }}">
                                    {{ $vendor->accepts_orders ? 'Open' : 'Paused' }}
                                </span>
                            </td>
                            <td class="num">
                                {{ number_format((int) $vendor->menu_categories_count) }} categories
                                <div class="cell-sub">{{ number_format((int) $vendor->products_count) }} items</div>
                            </td>
                            <td class="num">{{ number_format((int) $vendor->min_order_amount) }}</td>
                            <td class="num">{{ (int) $vendor->preparation_minutes }} min</td>
                            <td class="cell-sub">
                                {{ $vendor->pickup_enabled !== false ? 'Pickup' : '—' }}
                                {{ $vendor->delivery_enabled !== false ? '· Delivery' : '' }}
                            </td>
                            <td>
                                <form method="POST" action="{{ route('admin.restaurants.accepting', $vendor) }}">
                                    @csrf
                                    <button class="btn btn-sm" type="submit">
                                        {{ $vendor->accepts_orders ? 'Pause' : 'Open' }}
                                    </button>
                                </form>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="empty">No restaurants match this filter.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @include('admin.partials.pagination', ['paginator' => $rows])
    </section>
@endsection
