@extends('admin.layouts.app')

@section('title', 'Business subscribers')
@section('heading', 'Business accounts')
@section('subheading', 'Subscribers, renewals and cancellation controls')

@section('content')
    @include('admin.business.partials.tabs')

    @php($currency = $stats['currency'])

    <div class="stat-grid">
        <div class="stat is-green">
            <span class="stat-label">Active</span>
            <span class="stat-value">{{ number_format($stats['active']) }}</span>
            <span class="stat-hint">{{ number_format($stats['auto_renew']) }} on auto-renew</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Expiring soon</span>
            <span class="stat-value">{{ number_format($stats['expiring']) }}</span>
            <span class="stat-hint">Within 7 days</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Pending cancellation</span>
            <span class="stat-value">{{ number_format($stats['cancelled']) }}</span>
            <span class="stat-hint">Stops at period end</span>
        </div>
        <div class="stat">
            <span class="stat-label">Expired</span>
            <span class="stat-value">{{ number_format($stats['expired']) }}</span>
            <span class="stat-hint">All-time</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Revenue</span>
            <span class="stat-value">{{ number_format($stats['revenue']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label($currency) }} lifetime · {{ number_format($stats['revenue_30d']) }} last 30 days</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.business.subscribers.index') }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search vendor or owner">
                <select class="select" name="status" onchange="this.form.submit()">
                    <option value="all" @selected($status === 'all')>All subscribers</option>
                    <option value="active" @selected($status === 'active')>Active</option>
                    <option value="expiring" @selected($status === 'expiring')>Expiring in 7 days</option>
                    <option value="cancelled" @selected($status === 'cancelled')>Pending cancellation</option>
                    <option value="expired" @selected($status === 'expired')>Expired</option>
                </select>
                <button class="btn" type="submit">Filter</button>
                @if ($search !== '' || $status !== 'all')
                    <a class="btn btn-muted" href="{{ route('admin.business.subscribers.index') }}">Reset</a>
                @endif
            </form>
            <a class="btn btn-sm" href="{{ route('admin.business.export', request()->query()) }}">Export CSV</a>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Vendor</th>
                        <th>Plan</th>
                        <th>Status</th>
                        <th class="num">Ends</th>
                        <th class="num">Renewals</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($subscriptions as $subscription)
                        @php($badge = match (true) {
                            $subscription->status === 'expired' => 'is-gray',
                            $subscription->cancelled_at !== null => 'is-amber',
                            $subscription->ends_at !== null && $subscription->ends_at->isPast() => 'is-red',
                            default => 'is-green',
                        })
                        <tr>
                            <td>
                                <div class="cell-main">{{ $subscription->vendor?->name ?? 'Vendor #'.$subscription->vendor_id }}</div>
                                <div class="cell-sub">{{ $subscription->user?->displayName() }}</div>
                            </td>
                            <td>
                                <div>{{ $subscription->plan?->name ?? '—' }}</div>
                                <div class="cell-sub">{{ \App\Modules\Wallet\Support\Money::format((int) $subscription->price_paid, $subscription->currency) }}</div>
                            </td>
                            <td>
                                <span class="badge {{ $badge }}">{{ ucfirst($subscription->status) }}</span>
                                <div class="cell-sub">
                                    {{ $subscription->auto_renew ? 'Auto-renew on' : 'Auto-renew off' }}
                                    @if ((int) $subscription->renewal_failures > 0)
                                        · {{ $subscription->renewal_failures }} failed
                                    @endif
                                </div>
                            </td>
                            <td class="num">
                                {{ $subscription->ends_at?->format('M j, Y') ?? '—' }}
                                <div class="cell-sub">{{ $subscription->daysRemaining() }} days left</div>
                            </td>
                            <td class="num">{{ number_format((int) $subscription->renewal_count) }}</td>
                            <td>
                                <div style="display:flex;gap:6px;flex-wrap:wrap;align-items:center;">
                                    <form method="POST" action="{{ route('admin.business.subscriptions.status', $subscription) }}" style="display:flex;gap:4px;">
                                        @csrf
                                        <input type="hidden" name="action" value="extend">
                                        <input class="input" style="width:70px;" type="number" name="days" min="1" max="365" value="30">
                                        <button class="btn btn-sm btn-muted" type="submit">Extend</button>
                                    </form>
                                    <form method="POST" action="{{ route('admin.business.subscriptions.status', $subscription) }}">
                                        @csrf
                                        <input type="hidden" name="action" value="{{ $subscription->auto_renew ? 'auto_renew_off' : 'auto_renew_on' }}">
                                        <button class="btn btn-sm btn-muted" type="submit">{{ $subscription->auto_renew ? 'Disable renew' : 'Enable renew' }}</button>
                                    </form>
                                    @if ($subscription->cancelled_at !== null)
                                        <form method="POST" action="{{ route('admin.business.subscriptions.status', $subscription) }}">
                                            @csrf
                                            <input type="hidden" name="action" value="resume">
                                            <button class="btn btn-sm" type="submit">Resume</button>
                                        </form>
                                    @elseif ($subscription->status === 'active')
                                        <form method="POST" action="{{ route('admin.business.subscriptions.status', $subscription) }}">
                                            @csrf
                                            <input type="hidden" name="action" value="cancel">
                                            <button class="btn btn-sm btn-muted" type="submit">Cancel</button>
                                        </form>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="empty">No subscriptions match these filters.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $subscriptions])
        </div>
    </section>
@endsection
