@extends('admin.layouts.app')

@section('title', 'Taxi fixed routes')
@section('heading', 'Taxi')
@section('subheading', 'Airport transfers and flat-price city routes')

@section('content')
    @include('admin.taxi.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">Fixed routes</span>
            <span class="stat-value">{{ number_format($stats['routes']) }}</span>
            <span class="stat-hint">Airport and city routes</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Active</span>
            <span class="stat-value">{{ number_format($stats['active']) }}</span>
            <span class="stat-hint">Bookable right now</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Average fare</span>
            <span class="stat-value">{{ number_format($stats['average_fare']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label(config('atutu.taxi.currency', 'MMK')) }} flat price</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Bidirectional</span>
            <span class="stat-value">{{ number_format($stats['bidirectional']) }}</span>
            <span class="stat-hint">Work both directions</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.taxi.fixed-routes') }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search route, code or address">
                <select class="select" name="state" onchange="this.form.submit()">
                    <option value="all" @selected($state === 'all')>All routes</option>
                    <option value="active" @selected($state === 'active')>Bookable</option>
                    <option value="hidden" @selected($state === 'hidden')>Hidden</option>
                </select>
                <button class="btn btn-sm" type="submit">Filter</button>
                @if ($search !== '' || $state !== 'all')
                    <a class="btn btn-sm btn-muted" href="{{ route('admin.taxi.fixed-routes') }}">Reset</a>
                @endif
            </form>
            <div style="display:flex;gap:8px;">
                <a class="btn btn-sm" href="{{ route('admin.taxi.vehicle-types') }}">Fares</a>
                <a class="btn btn-sm btn-primary" href="{{ route('admin.taxi.fixed-routes.create') }}">New route</a>
            </div>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Route</th>
                        <th>Pickup</th>
                        <th>Drop-off</th>
                        <th class="num">Radius</th>
                        <th class="num">Fare</th>
                        <th>Vehicle</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($routes as $route)
                        <tr>
                            <td>
                                <div class="cell-main">{{ $route->name }}</div>
                                <div class="cell-sub mono">{{ $route->code }}</div>
                            </td>
                            <td>
                                <div class="cell-main">{{ $route->pickup_address }}</div>
                                <div class="cell-sub mono">{{ $route->pickup_lat }}, {{ $route->pickup_lng }}</div>
                            </td>
                            <td>
                                <div class="cell-main">{{ $route->dropoff_address }}</div>
                                <div class="cell-sub mono">{{ $route->dropoff_lat }}, {{ $route->dropoff_lng }}</div>
                            </td>
                            <td class="num">
                                {{ number_format($route->pickup_radius_m) }} / {{ number_format($route->dropoff_radius_m) }} m
                            </td>
                            <td class="num">
                                {{ number_format($route->fare) }}
                                <div class="cell-sub">{{ \App\Modules\Wallet\Support\Money::label($route->currency) }}</div>
                            </td>
                            <td>
                                {{ $route->vehicleType?->name ?? 'Any type' }}
                                <div class="cell-sub">{{ $route->bidirectional ? 'Both directions' : 'One way' }}</div>
                            </td>
                            <td>
                                <span class="badge {{ $route->is_active ? 'is-green' : 'is-gray' }}">
                                    {{ $route->is_active ? 'Bookable' : 'Hidden' }}
                                </span>
                            </td>
                            <td>
                                <div style="display:flex;gap:8px;">
                                    <a class="btn btn-sm" href="{{ route('admin.taxi.fixed-routes.edit', $route) }}">Edit</a>
                                    <form method="POST" action="{{ route('admin.taxi.fixed-routes.toggle', $route) }}">
                                        @csrf
                                        <button class="btn btn-sm btn-muted" type="submit">{{ $route->is_active ? 'Hide' : 'Show' }}</button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8">
                                <div class="cell-sub">No fixed routes yet. Create an airport or city route to offer flat fares.</div>
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $routes])
        </div>
    </section>
@endsection
