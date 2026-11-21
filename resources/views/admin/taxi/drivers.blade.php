@extends('admin.layouts.app')

@section('title', 'Taxi drivers')
@section('heading', 'Taxi')
@section('subheading', 'Applications, approvals and on-road availability')

@section('content')
    @include('admin.taxi.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">Drivers</span>
            <span class="stat-value">{{ number_format($stats['total']) }}</span>
            <span class="stat-hint">Registered on the platform</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Approved</span>
            <span class="stat-value">{{ number_format($stats['approved']) }}</span>
            <span class="stat-hint">Can accept ride requests</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Pending</span>
            <span class="stat-value">{{ number_format($stats['pending']) }}</span>
            <span class="stat-hint">Awaiting review</span>
        </div>
        <div class="stat">
            <span class="stat-label">Online now</span>
            <span class="stat-value">{{ number_format($stats['online']) }}</span>
            <span class="stat-hint">Any status, location sharing on</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Driver roster</h2>
            <div style="display:flex;gap:8px;">
                <a class="btn btn-sm" href="{{ route('admin.taxi.vehicle-types') }}">Fare settings</a>
                <a class="btn btn-sm" href="{{ route('admin.taxi.pricing-rules') }}">Pricing rules</a>
            </div>
        </div>
        <form class="filters" method="GET" action="{{ route('admin.taxi.drivers.index') }}">
            <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Name, phone, plate or licence">
            <select class="select" name="status" onchange="this.form.submit()">
                <option value="">All statuses</option>
                @foreach (\App\Modules\Taxi\Models\TaxiDriver::STATUSES as $option)
                    <option value="{{ $option }}" @selected($status === $option)>{{ ucfirst($option) }}</option>
                @endforeach
            </select>
            <button class="btn" type="submit">Filter</button>
        </form>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Driver</th>
                        <th>Vehicle</th>
                        <th>Licence</th>
                        <th class="num">Rating</th>
                        <th class="num">Rides</th>
                        <th>Availability</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($drivers as $driver)
                        <tr>
                            <td>
                                <div class="cell-main">{{ $driver->user?->displayName() ?? 'Deleted member' }}</div>
                                <div class="cell-sub mono">{{ $driver->user?->phone }}</div>
                            </td>
                            <td>
                                <div class="cell-main">{{ $driver->vehicle_make }} {{ $driver->vehicle_model }}</div>
                                <div class="cell-sub">{{ $driver->vehicleType?->name }} · {{ $driver->vehicle_color }} · {{ $driver->plate_number }}</div>
                            </td>
                            <td>
                                <div class="cell-main mono">{{ $driver->license_number }}</div>
                                <div class="cell-sub">{{ $driver->license_expiry?->format('M j, Y') ?? 'No expiry on file' }}</div>
                            </td>
                            <td class="num">
                                <strong>{{ number_format((float) $driver->rating_avg, 2) }}</strong>
                                <div class="cell-sub">{{ $driver->ratings_count }} ratings</div>
                            </td>
                            <td class="num">
                                {{ number_format($driver->completed_rides) }}
                                <div class="cell-sub">{{ $driver->cancelled_rides }} cancelled</div>
                            </td>
                            <td>
                                <span class="badge {{ $driver->online ? 'is-green' : 'is-gray' }}">
                                    {{ $driver->online ? 'Online' : 'Offline' }}
                                </span>
                            </td>
                            <td>
                                <span class="badge {{ $driver->status === 'approved' ? 'is-green' : ($driver->status === 'pending' ? 'is-amber' : 'is-red') }}">
                                    {{ ucfirst($driver->status) }}
                                </span>
                                @if ($driver->rejection_reason)
                                    <div class="cell-sub">{{ $driver->rejection_reason }}</div>
                                @endif
                            </td>
                            <td>
                                <div style="display:flex;flex-direction:column;gap:6px;min-width:180px;">
                                    @if ($driver->status !== 'approved')
                                        <form method="POST" action="{{ route('admin.taxi.drivers.approve', $driver) }}">
                                            @csrf
                                            <button class="btn btn-sm" type="submit">Approve</button>
                                        </form>
                                    @endif
                                    @if ($driver->status !== 'rejected')
                                        <form method="POST" action="{{ route('admin.taxi.drivers.reject', $driver) }}" style="display:flex;gap:6px;">
                                            @csrf
                                            <input class="input" type="text" name="reason" maxlength="255" placeholder="Rejection reason" required>
                                            <button class="btn btn-sm btn-muted" type="submit">Reject</button>
                                        </form>
                                    @endif
                                    @if ($driver->status === 'approved')
                                        <form method="POST" action="{{ route('admin.taxi.drivers.suspend', $driver) }}">
                                            @csrf
                                            <button class="btn btn-sm btn-muted" type="submit">Suspend</button>
                                        </form>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="empty">No driver applications match this filter.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $drivers])
        </div>
    </section>
@endsection
