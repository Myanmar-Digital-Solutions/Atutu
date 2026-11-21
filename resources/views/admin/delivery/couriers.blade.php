@extends('admin.layouts.app')

@section('title', 'Courier partners')
@section('heading', 'Delivery')
@section('subheading', 'Member-owned courier partners and their delivery rates')

@section('content')
    <div class="stat-grid">
        <div class="stat is-green">
            <span class="stat-label">Active partners</span>
            <span class="stat-value">{{ number_format($stats['active']) }}</span>
            <span class="stat-hint">Bookable in the delivery app</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Pending review</span>
            <span class="stat-value">{{ number_format($stats['pending']) }}</span>
            <span class="stat-hint">
                <a href="{{ route('admin.delivery.couriers.index', ['status' => 'pending']) }}">Review applications</a>
            </span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Partner deliveries</span>
            <span class="stat-value">{{ number_format($stats['deliveries']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::format($stats['gross_fees'], config('delivery.currency', 'MMK')) }} delivered fees</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Suspended</span>
            <span class="stat-value">{{ number_format($stats['suspended']) }}</span>
            <span class="stat-hint">{{ number_format($stats['rejected']) }} rejected · {{ number_format($stats['total']) }} total</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Applied today</span>
            <span class="stat-value">{{ number_format($stats['applied_today']) }}</span>
            <span class="stat-hint">New courier partner profiles</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.delivery.couriers.index') }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search partner, phone, owner or business">
                <select class="select" name="status" onchange="this.form.submit()">
                    <option value="all" @selected($status === 'all')>All statuses</option>
                    @foreach (\App\Modules\Delivery\Models\CourierPartner::STATUSES as $key => $label)
                        <option value="{{ $key }}" @selected($status === $key)>{{ $label }}</option>
                    @endforeach
                </select>
                <select class="select" name="sort" onchange="this.form.submit()">
                    <option value="newest" @selected($sort === 'newest')>Newest first</option>
                    <option value="oldest" @selected($sort === 'oldest')>Oldest first</option>
                    <option value="name" @selected($sort === 'name')>Name A–Z</option>
                    <option value="deliveries" @selected($sort === 'deliveries')>Most deliveries</option>
                </select>
                @include('admin.partials.date-filter')
                <button class="btn" type="submit">Filter</button>
                @if ($search !== '' || $status !== 'all' || request('from') || request('to'))
                    <a class="btn btn-muted" href="{{ route('admin.delivery.couriers.index') }}">Reset</a>
                @endif
            </form>
            <a class="btn btn-sm" href="{{ route('admin.delivery.couriers.export', request()->query()) }}">Export CSV</a>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Partner</th>
                        <th>Business profile</th>
                        <th>Contact</th>
                        <th class="num">Rates ({{ \App\Modules\Wallet\Support\Money::label(config('delivery.currency', 'MMK')) }})</th>
                        <th class="num">Deliveries</th>
                        <th>Status</th>
                        <th>Applied</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($partners as $partner)
                        <tr>
                            <td>
                                <div class="cell-main">
                                    <span class="delivery-dot" style="display:inline-block;width:9px;height:9px;border-radius:50%;background:{{ $partner->color ?: '#0f766e' }};margin-right:6px;"></span>
                                    {{ $partner->name }}
                                </div>
                                <div class="cell-sub">{{ $partner->tagline ?: '—' }}</div>
                            </td>
                            <td>
                                @if ($partner->vendor)
                                    <div class="cell-main">{{ $partner->vendor->name }}</div>
                                    <div class="cell-sub">
                                        {{ ucfirst($partner->vendor->status) }}
                                        @if ($partner->user)
                                            · <a href="{{ route('admin.users.show', $partner->user_id) }}">{{ $partner->user->displayName() }}</a>
                                        @endif
                                    </div>
                                @else
                                    <span class="cell-sub">No business profile</span>
                                @endif
                            </td>
                            <td>
                                <div class="cell-main">{{ $partner->phone }}</div>
                                <div class="cell-sub mono">{{ $partner->user?->phone }}</div>
                            </td>
                            <td class="num">
                                <div class="cell-main">{{ number_format($partner->base_fee) }} base</div>
                                <div class="cell-sub">{{ number_format($partner->per_kg) }} / kg · {{ number_format($partner->per_km) }} / km</div>
                            </td>
                            <td class="num">{{ number_format((int) $partner->deliveries_count) }}</td>
                            <td>
                                @php
                                    $tone = match ($partner->status) {
                                        \App\Modules\Delivery\Models\CourierPartner::STATUS_ACTIVE => 'is-green',
                                        \App\Modules\Delivery\Models\CourierPartner::STATUS_PENDING => 'is-amber',
                                        \App\Modules\Delivery\Models\CourierPartner::STATUS_SUSPENDED => 'is-red',
                                        default => 'is-gray',
                                    };
                                @endphp
                                <span class="badge {{ $tone }}">{{ $partner->statusLabel() }}</span>
                                @if ($partner->review_note)
                                    <div class="cell-sub">{{ $partner->review_note }}</div>
                                @endif
                            </td>
                            <td class="cell-sub">{{ $partner->created_at?->format('M j, Y') }}</td>
                            <td>
                                <div class="quick-actions" style="display:flex;flex-wrap:wrap;gap:6px;align-items:center;">
                                    @if (in_array($partner->status, [\App\Modules\Delivery\Models\CourierPartner::STATUS_PENDING, \App\Modules\Delivery\Models\CourierPartner::STATUS_REJECTED], true))
                                        <form method="POST" action="{{ route('admin.delivery.couriers.review', $partner) }}">
                                            @csrf
                                            <input type="hidden" name="action" value="approve">
                                            <button class="btn btn-sm btn-primary" type="submit" onclick="return confirm('Approve this courier partner?');">Approve</button>
                                        </form>
                                        <form method="POST" action="{{ route('admin.delivery.couriers.review', $partner) }}" style="display:flex;gap:4px;align-items:center;">
                                            @csrf
                                            <input type="hidden" name="action" value="reject">
                                            <input class="input" name="note" maxlength="500" placeholder="Rejection reason" required style="min-width:130px;">
                                            <button class="btn btn-sm btn-muted" type="submit" onclick="return confirm('Reject this courier partner?');">Reject</button>
                                        </form>
                                    @elseif ($partner->status === \App\Modules\Delivery\Models\CourierPartner::STATUS_ACTIVE)
                                        <form method="POST" action="{{ route('admin.delivery.couriers.review', $partner) }}">
                                            @csrf
                                            <input type="hidden" name="action" value="suspend">
                                            <button class="btn btn-sm btn-muted" type="submit" onclick="return confirm('Suspend this courier partner?');">Suspend</button>
                                        </form>
                                    @elseif ($partner->status === \App\Modules\Delivery\Models\CourierPartner::STATUS_SUSPENDED)
                                        <form method="POST" action="{{ route('admin.delivery.couriers.review', $partner) }}">
                                            @csrf
                                            <input type="hidden" name="action" value="reactivate">
                                            <button class="btn btn-sm btn-primary" type="submit" onclick="return confirm('Reactivate this courier partner?');">Reactivate</button>
                                        </form>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="empty">No courier partners match this filter.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $partners])
        </div>
    </section>
@endsection
