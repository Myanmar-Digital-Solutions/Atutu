@extends('admin.layouts.app')

@section('title', 'Business add-on purchases')
@section('heading', 'Business accounts')
@section('subheading', 'Add-on purchases, renewals and expiry')

@section('content')
    @include('admin.business.partials.tabs')

    @php($currency = $stats['currency'])

    <div class="stat-grid">
        <div class="stat is-green">
            <span class="stat-label">Active purchases</span>
            <span class="stat-value">{{ number_format($stats['addon_purchases']) }}</span>
            <span class="stat-hint">Currently applied to vendors</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Expiring soon</span>
            <span class="stat-value">{{ number_format($stats['addon_purchases_expiring']) }}</span>
            <span class="stat-hint">Within 7 days</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Add-on revenue</span>
            <span class="stat-value">{{ number_format($stats['addon_revenue']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label($currency) }} lifetime</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.business.purchases.index') }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search vendor, owner or add-on">
                <select class="select" name="status" onchange="this.form.submit()">
                    <option value="all" @selected($status === 'all')>All purchases</option>
                    <option value="active" @selected($status === 'active')>Active</option>
                    <option value="expired" @selected($status === 'expired')>Expired</option>
                    <option value="cancelled" @selected($status === 'cancelled')>Cancelled</option>
                </select>
                <button class="btn" type="submit">Filter</button>
                @if ($search !== '' || $status !== 'all')
                    <a class="btn btn-muted" href="{{ route('admin.business.purchases.index') }}">Reset</a>
                @endif
            </form>
            <a class="btn btn-sm" href="{{ route('admin.business.addons.index') }}">Manage add-ons</a>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Add-on</th>
                        <th>Vendor</th>
                        <th class="num">Paid</th>
                        <th class="num">Ends</th>
                        <th class="num">Renewals</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($purchases as $purchase)
                        @php($badge = match (true) {
                            $purchase->status === 'expired' => 'is-gray',
                            $purchase->status === 'cancelled' => 'is-amber',
                            $purchase->ends_at !== null && $purchase->ends_at->isPast() => 'is-red',
                            default => 'is-green',
                        })
                        <tr>
                            <td>
                                <div class="cell-main">{{ $purchase->addon?->name ?? 'Add-on #'.$purchase->business_addon_id }}</div>
                                <div class="cell-sub">{{ \Illuminate\Support\Str::headline((string) $purchase->addon?->effect_key) }}</div>
                            </td>
                            <td>
                                <div class="cell-main">{{ $purchase->vendor?->name ?? 'Vendor #'.$purchase->vendor_id }}</div>
                                <div class="cell-sub">{{ $purchase->user?->displayName() }}</div>
                            </td>
                            <td class="num">{{ number_format((int) $purchase->price_paid) }} <span class="cell-sub">{{ \App\Modules\Wallet\Support\Money::label($purchase->currency) }}</span></td>
                            <td class="num">
                                {{ $purchase->ends_at?->format('M j, Y') ?? '—' }}
                                <div class="cell-sub">{{ $purchase->daysRemaining() }} days left</div>
                            </td>
                            <td class="num">
                                {{ number_format((int) $purchase->renewal_count) }}
                                <div class="cell-sub">{{ $purchase->auto_renew ? 'Auto-renew on' : 'Auto-renew off' }}</div>
                            </td>
                            <td>
                                <span class="badge {{ $badge }}">{{ ucfirst($purchase->status) }}</span>
                                @if ((int) $purchase->renewal_failures > 0)
                                    <div class="cell-sub">{{ $purchase->renewal_failures }} failed renewals</div>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="empty">No add-on purchases match these filters.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $purchases])
        </div>
    </section>
@endsection
