@extends('admin.layouts.app')

@section('title', 'Taxi history')
@section('heading', 'Taxi')
@section('subheading', 'Every ride request, fare and settlement')

@section('content')
    @include('admin.taxi.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-green">
            <span class="stat-label">Completed</span>
            <span class="stat-value">{{ number_format($stats['completed']) }}</span>
            <span class="stat-hint">Lifetime trips</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Cancelled</span>
            <span class="stat-value">{{ number_format($stats['cancelled']) }}</span>
            <span class="stat-hint">Rider, driver or system</span>
        </div>
        <div class="stat">
            <span class="stat-label">Gross fares</span>
            <span class="stat-value">{{ number_format($stats['gross']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label(config('atutu.taxi.currency', 'MMK')) }} settled</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Commission</span>
            <span class="stat-value">{{ number_format($stats['commission']) }}</span>
            <span class="stat-hint">Platform revenue</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Driver payouts</span>
            <span class="stat-value">{{ number_format($stats['paid_out']) }}</span>
            <span class="stat-hint">Lifetime earnings credited</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Ride history</h2>
            <div style="display:flex;gap:8px;">
                <a class="btn btn-sm" href="{{ route('admin.taxi.rides.export', request()->query()) }}">Export CSV</a>
                <a class="btn btn-sm" href="{{ route('admin.taxi.drivers.index') }}">Drivers</a>
            </div>
        </div>
        <form class="filters" method="GET" action="{{ route('admin.taxi.rides.index') }}">
            <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Code, pickup or dropoff">
            <select class="select" name="status" onchange="this.form.submit()">
                <option value="">All statuses</option>
                @foreach (\App\Modules\Taxi\Models\TaxiRide::STATUSES as $option)
                    <option value="{{ $option }}" @selected($status === $option)>{{ ucfirst(str_replace('_', ' ', $option)) }}</option>
                @endforeach
            </select>
            <button class="btn" type="submit">Filter</button>
        </form>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Ride</th>
                        <th>Rider</th>
                        <th>Driver</th>
                        <th>Route</th>
                        <th class="num">Distance</th>
                        <th class="num">Fare</th>
                        <th>Payment</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($rides as $ride)
                        <tr>
                            <td>
                                <a class="mono" href="{{ route('admin.taxi.rides.show', $ride) }}">{{ $ride->code }}</a>
                                <div class="cell-sub">{{ $ride->created_at?->format('M j, H:i') }}</div>
                            </td>
                            <td>
                                <div class="cell-main">{{ $ride->rider?->displayName() ?? 'Deleted rider' }}</div>
                                <div class="cell-sub mono">{{ $ride->rider?->phone }}</div>
                            </td>
                            <td>
                                @if ($ride->driver)
                                    <div class="cell-main">{{ $ride->driver->user?->displayName() ?? 'Deleted driver' }}</div>
                                    <div class="cell-sub mono">{{ $ride->driver->plate_number }}</div>
                                @else
                                    <span class="cell-sub">—</span>
                                @endif
                            </td>
                            <td>
                                <div class="cell-main">{{ $ride->pickup_address }}</div>
                                <div class="cell-sub">→ {{ $ride->dropoff_address }}</div>
                            </td>
                            <td class="num">{{ number_format((float) $ride->distance_km, 1) }} km</td>
                            <td class="num">
                                <strong>{{ number_format($ride->fare()) }}</strong>
                                @if ($ride->final_fare !== null && $ride->final_fare !== $ride->estimated_fare)
                                    <div class="cell-sub">est. {{ number_format($ride->estimated_fare) }}</div>
                                @endif
                            </td>
                            <td><span class="badge is-gray">{{ ucfirst($ride->payment_method) }}</span></td>
                            <td>
                                <span class="badge {{ $ride->status === 'completed' ? 'is-green' : ($ride->status === 'cancelled' ? 'is-red' : 'is-amber') }}">
                                    {{ ucfirst(str_replace('_', ' ', $ride->status)) }}
                                </span>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="empty">No rides match this filter.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $rides])
        </div>
    </section>
@endsection
