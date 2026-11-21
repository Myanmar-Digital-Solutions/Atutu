@extends('admin.layouts.app')

@section('title', 'Taxi invoices')
@section('heading', 'Taxi')
@section('subheading', 'Completed trips, fares, commission and driver payouts')

@section('content')
    @include('admin.taxi.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">Invoices</span>
            <span class="stat-value">{{ number_format($stats['count']) }}</span>
            <span class="stat-hint">Completed rides in this window</span>
        </div>
        <div class="stat">
            <span class="stat-label">Gross fares</span>
            <span class="stat-value">{{ number_format($stats['gross']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label(config('atutu.taxi.currency', 'MMK')) }} billed to riders</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Commission</span>
            <span class="stat-value">{{ number_format($stats['commission']) }}</span>
            <span class="stat-hint">Platform revenue</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Driver payouts</span>
            <span class="stat-value">{{ number_format($stats['payouts']) }}</span>
            <span class="stat-hint">Credited to drivers</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Invoice register</h2>
            <a class="btn btn-sm" href="{{ route('admin.taxi.reports') }}">Reports</a>
        </div>
        <form class="filters" method="GET" action="{{ route('admin.taxi.invoices.index') }}">
            <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Ride code, rider name or phone">
            @include('admin.partials.date-filter')
            <button class="btn" type="submit">Filter</button>
            @if ($search !== '' || request('from') || request('to'))
                <a class="btn btn-muted" href="{{ route('admin.taxi.invoices.index') }}">Reset</a>
            @endif
        </form>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Invoice</th>
                        <th>Rider</th>
                        <th>Driver</th>
                        <th class="num">Fare</th>
                        <th class="num">Commission</th>
                        <th class="num">Driver payout</th>
                        <th>Payment</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($invoices as $ride)
                        <tr>
                            <td>
                                <a class="mono" href="{{ route('admin.taxi.invoices.show', $ride) }}">INV-{{ $ride->code }}</a>
                                <div class="cell-sub">{{ $ride->completed_at?->format('M j, Y H:i') }}</div>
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
                            <td class="num"><strong>{{ number_format((int) $ride->final_fare) }}</strong></td>
                            <td class="num">{{ number_format($ride->platform_fee) }}</td>
                            <td class="num">{{ number_format($ride->driver_earnings) }}</td>
                            <td><span class="badge is-gray">{{ ucfirst($ride->payment_method) }}</span></td>
                            <td><a class="btn btn-sm" href="{{ route('admin.taxi.invoices.show', $ride) }}">View</a></td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="empty">No invoices match this filter.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $invoices])
        </div>
    </section>
@endsection
