@extends('admin.layouts.app')

@section('title', 'Taxi')
@section('heading', 'Taxi')
@section('subheading', 'Driver onboarding, live dispatch and ride operations')

@section('content')
    @include('admin.taxi.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-green">
            <span class="stat-label">Rides today</span>
            <span class="stat-value">{{ number_format($stats['rides_today']) }}</span>
            <span class="stat-hint">Completed since midnight</span>
        </div>
        <div class="stat">
            <span class="stat-label">Gross today</span>
            <span class="stat-value">{{ number_format($stats['gross_today']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label(config('atutu.taxi.currency', 'MMK')) }} fares</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Commission</span>
            <span class="stat-value">{{ number_format($stats['commission_today']) }}</span>
            <span class="stat-hint">Platform revenue today</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Drivers online</span>
            <span class="stat-value">{{ number_format($stats['online']) }}</span>
            <span class="stat-hint">of {{ number_format($stats['approved']) }} approved</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Pending applications</span>
            <span class="stat-value">{{ number_format($stats['pending']) }}</span>
            <span class="stat-hint">Awaiting review</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Live rides</span>
            <span class="stat-value">{{ number_format($stats['active_rides']) }}</span>
            <span class="stat-hint">Searching, assigned or on trip</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Live rides</h2>
            <div style="display:flex;gap:8px;">
                <a class="btn btn-sm" href="{{ route('admin.taxi.live') }}">Live board</a>
                <a class="btn btn-sm" href="{{ route('admin.taxi.rides.index') }}">History</a>
            </div>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Ride</th>
                        <th>Rider</th>
                        <th>Driver</th>
                        <th>Route</th>
                        <th class="num">Fare</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($activeRides as $ride)
                        <tr>
                            <td>
                                <a class="mono" href="{{ route('admin.taxi.rides.show', $ride) }}">{{ $ride->code }}</a>
                                <div class="cell-sub">{{ $ride->created_at?->diffForHumans() }}</div>
                            </td>
                            <td>
                                <a class="cell-main" href="{{ route('admin.users.show', $ride->rider_id) }}">{{ $ride->rider?->displayName() ?? 'Deleted rider' }}</a>
                                <div class="cell-sub mono">{{ $ride->rider?->phone }}</div>
                            </td>
                            <td>
                                @if ($ride->driver)
                                    <div class="cell-main">{{ $ride->driver->user?->displayName() ?? 'Deleted driver' }}</div>
                                    <div class="cell-sub mono">{{ $ride->driver->plate_number }}</div>
                                @else
                                    <span class="badge is-amber">Searching</span>
                                @endif
                            </td>
                            <td>
                                <div class="cell-main">{{ $ride->pickup_address }}</div>
                                <div class="cell-sub">→ {{ $ride->dropoff_address }}</div>
                            </td>
                            <td class="num">{{ number_format($ride->fare()) }}</td>
                            <td><span class="badge {{ $ride->status === 'in_progress' ? 'is-green' : 'is-gray' }}">{{ ucfirst(str_replace('_', ' ', $ride->status)) }}</span></td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="empty">No live rides right now.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Pending driver applications</h2>
            <a class="btn btn-sm" href="{{ route('admin.taxi.drivers.index', ['status' => 'pending']) }}">Review all</a>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Driver</th>
                        <th>Vehicle</th>
                        <th>Licence</th>
                        <th>Applied</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($pendingDrivers as $driver)
                        <tr>
                            <td>
                                <div class="cell-main">{{ $driver->user?->displayName() ?? 'Deleted member' }}</div>
                                <div class="cell-sub mono">{{ $driver->user?->phone }}</div>
                            </td>
                            <td>
                                <div class="cell-main">{{ $driver->vehicle_make }} {{ $driver->vehicle_model }}</div>
                                <div class="cell-sub">{{ $driver->vehicleType?->name }} · {{ $driver->plate_number }}</div>
                            </td>
                            <td class="mono">{{ $driver->license_number }}</td>
                            <td>{{ $driver->created_at?->format('M j, Y') }}</td>
                            <td><span class="badge is-amber">Pending</span></td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="empty">No applications waiting for review.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection
