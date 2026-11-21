@extends('admin.layouts.app')

@section('title', 'Deliveries')
@section('heading', 'Delivery')
@section('subheading', 'Parcel courier operations board')

@section('content')
    @php
        $tone = fn (string $status) => match ($status) {
            \App\Modules\Delivery\Models\Delivery::STATUS_DELIVERED => 'is-green',
            \App\Modules\Delivery\Models\Delivery::STATUS_CANCELLED, \App\Modules\Delivery\Models\Delivery::STATUS_FAILED => 'is-red',
            \App\Modules\Delivery\Models\Delivery::STATUS_ASSIGNED, \App\Modules\Delivery\Models\Delivery::STATUS_OUT_FOR_DELIVERY => 'is-blue',
            \App\Modules\Delivery\Models\Delivery::STATUS_PICKED_UP, \App\Modules\Delivery\Models\Delivery::STATUS_IN_TRANSIT => 'is-violet',
            default => 'is-amber',
        };
    @endphp

    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">In flight</span>
            <span class="stat-value">{{ number_format($stats['active']) }}</span>
            <span class="stat-hint">{{ number_format($stats['with_driver']) }} assigned to a driver</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Delivered today</span>
            <span class="stat-value">{{ number_format($stats['delivered_today']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::format($stats['gross_fees'], $stats['currency']) }} delivered fees</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Delayed</span>
            <span class="stat-value">{{ number_format($stats['delayed']) }}</span>
            <span class="stat-hint">Active parcels with a pushed ETA</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Failed</span>
            <span class="stat-value">{{ number_format($stats['failed']) }}</span>
            <span class="stat-hint">{{ number_format($stats['cancelled']) }} cancelled · {{ number_format($stats['total']) }} total</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Courier rating</span>
            <span class="stat-value">{{ $stats['avg_rating'] > 0 ? number_format($stats['avg_rating'], 2) : '—' }}</span>
            <span class="stat-hint">{{ number_format($stats['rated']) }} rated deliveries</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.delivery.index') }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search code, recipient, phone, driver or courier">
                <select class="select" name="status" onchange="this.form.submit()">
                    <option value="all" @selected($status === 'all')>All statuses</option>
                    @foreach (\App\Modules\Delivery\Models\Delivery::STATUSES as $key => $label)
                        <option value="{{ $key }}" @selected($status === $key)>{{ $label }}</option>
                    @endforeach
                </select>
                <select class="select" name="courier" onchange="this.form.submit()">
                    <option value="">All courier partners</option>
                    @foreach ($couriers as $option)
                        <option value="{{ $option->id }}" @selected((int) $courier === (int) $option->id)>{{ $option->name }}</option>
                    @endforeach
                </select>
                <select class="select" name="sort" onchange="this.form.submit()">
                    <option value="newest" @selected($sort === 'newest')>Newest first</option>
                    <option value="oldest" @selected($sort === 'oldest')>Oldest first</option>
                    <option value="fee" @selected($sort === 'fee')>Highest fee</option>
                    <option value="eta" @selected($sort === 'eta')>Soonest ETA</option>
                    <option value="rating" @selected($sort === 'rating')>Best rated</option>
                </select>
                @include('admin.partials.date-filter')
                <button class="btn" type="submit">Filter</button>
                @if ($search !== '' || $status !== 'all' || $courier !== null || request('from') || request('to'))
                    <a class="btn btn-muted" href="{{ route('admin.delivery.index') }}">Reset</a>
                @endif
            </form>
            <a class="btn btn-sm" href="{{ route('admin.delivery.export', request()->query()) }}">Export CSV</a>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Tracking</th>
                        <th>Route</th>
                        <th>Courier</th>
                        <th>Shipper</th>
                        <th class="num">Fee</th>
                        <th>ETA</th>
                        <th>Status</th>
                        <th>Created</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($deliveries as $delivery)
                        <tr>
                            <td>
                                <div class="cell-main"><a href="{{ route('admin.delivery.show', $delivery) }}">{{ $delivery->code }}</a></div>
                                <div class="cell-sub">{{ $delivery->service_label }}{{ $delivery->delayed_at ? ' · delayed' : '' }}</div>
                            </td>
                            <td>
                                <div class="cell-main">{{ $delivery->pickup_name }} → {{ $delivery->dropoff_name }}</div>
                                <div class="cell-sub">{{ $delivery->dropoff_address }}</div>
                            </td>
                            <td>
                                <div class="cell-main">{{ $delivery->courierPartner?->name ?? $delivery->courier_name }}</div>
                                <div class="cell-sub">{{ $delivery->driver_name ?: 'No driver yet' }}{{ $delivery->driver_phone ? ' · '.$delivery->driver_phone : '' }}</div>
                            </td>
                            <td>
                                @if ($delivery->user)
                                    <div class="cell-main"><a href="{{ route('admin.users.show', $delivery->user_id) }}">{{ $delivery->user->displayName() }}</a></div>
                                    <div class="cell-sub mono">{{ $delivery->user->phone }}</div>
                                @else
                                    <span class="cell-sub">Deleted member</span>
                                @endif
                            </td>
                            <td class="num">
                                <div class="cell-main">{{ number_format($delivery->fee) }}</div>
                                <div class="cell-sub">{{ \App\Modules\Wallet\Support\Money::label($delivery->currency) }}</div>
                            </td>
                            <td class="cell-sub">{{ $delivery->estimated_delivery_at?->format('M j, H:i') ?? '—' }}</td>
                            <td>
                                <span class="badge {{ $tone($delivery->status) }}">{{ $delivery->statusLabel() }}</span>
                                @if ($delivery->rating)
                                    <div class="cell-sub">{{ $delivery->rating }}/5 rating</div>
                                @endif
                            </td>
                            <td class="cell-sub">{{ $delivery->created_at?->format('M j, H:i') }}</td>
                            <td>
                                <a class="btn btn-sm" href="{{ route('admin.delivery.show', $delivery) }}">View</a>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="9" class="empty">No deliveries match this filter.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $deliveries])
        </div>
    </section>
@endsection
