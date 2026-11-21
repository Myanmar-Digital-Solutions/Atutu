@extends('admin.layouts.app')

@section('title', 'Coupons')
@section('heading', 'Shop')
@section('subheading', 'Promo codes customers redeem at checkout')

@section('content')
    @include('admin.shop.partials.tabs')

    <div class="stat-grid">
        <div class="stat">
            <span class="stat-label">Coupons</span>
            <span class="stat-value">{{ number_format($stats['all']) }}</span>
            <span class="stat-hint">All promo codes</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Active</span>
            <span class="stat-value">{{ number_format($stats['active']) }}</span>
            <span class="stat-hint">Redeemable right now</span>
        </div>
        <div class="stat is-gray">
            <span class="stat-label">Paused</span>
            <span class="stat-value">{{ number_format($stats['paused']) }}</span>
            <span class="stat-hint">Switched off manually</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Platform issued</span>
            <span class="stat-value">{{ number_format($stats['platform_issued']) }}</span>
            <span class="stat-hint">{{ number_format($stats['vendor_issued']) }} by sellers</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Expired</span>
            <span class="stat-value">{{ number_format($stats['expired']) }}</span>
            <span class="stat-hint">Past their end date</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Expiring ≤ 7 days</span>
            <span class="stat-value">{{ number_format($stats['expiring_7d']) }}</span>
            <span class="stat-hint">{{ number_format($stats['upcoming']) }} upcoming</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Discount given</span>
            <span class="stat-value">{{ number_format($stats['discount_given']) }}</span>
            <span class="stat-hint">{{ number_format($stats['redemptions']) }} redemptions</span>
        </div>
    </div>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Redemptions</h2>
                <a class="btn btn-sm" href="{{ route('admin.coupons.export', request()->query()) }}">Export CSV</a>
            </div>
            <div class="panel-body">
                @include('admin.partials.chart', ['series' => $series, 'label' => 'Redemptions'])
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">By scope</h2>
            </div>
            <div class="panel-body">
                @include('admin.partials.bar-list', ['items' => $scopeBreakdown])
            </div>
        </section>
    </div>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.coupons.index') }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search code or name">
                <select class="select" name="status" onchange="this.form.submit()">
                    <option value="all" @selected($status === 'all')>All statuses</option>
                    <option value="active" @selected($status === 'active')>Active</option>
                    <option value="inactive" @selected($status === 'inactive')>Paused</option>
                    <option value="expired" @selected($status === 'expired')>Expired</option>
                    <option value="upcoming" @selected($status === 'upcoming')>Upcoming</option>
                </select>
                <select class="select" name="scope" onchange="this.form.submit()">
                    <option value="all" @selected($scope === 'all')>All scopes</option>
                    @foreach (\App\Modules\Shop\Models\Coupon::SCOPES as $option)
                        <option value="{{ $option }}" @selected($scope === $option)>{{ ucfirst($option) }}</option>
                    @endforeach
                </select>
                <select class="select" name="issuer" onchange="this.form.submit()">
                    <option value="all" @selected($issuer === 'all')>All issuers</option>
                    <option value="platform" @selected($issuer === 'platform')>Platform</option>
                    <option value="vendor" @selected($issuer === 'vendor')>Vendor</option>
                </select>
                <select class="select" name="sort" onchange="this.form.submit()">
                    <option value="newest" @selected($sort === 'newest')>Newest first</option>
                    <option value="oldest" @selected($sort === 'oldest')>Oldest first</option>
                    <option value="code" @selected($sort === 'code')>Code A–Z</option>
                    <option value="used" @selected($sort === 'used')>Most used</option>
                    <option value="expiring" @selected($sort === 'expiring')>Ending soon</option>
                </select>
                @include('admin.partials.date-filter')
                <button class="btn" type="submit">Filter</button>
                @if ($search !== '' || $status !== 'all' || $scope !== 'all' || $issuer !== 'all' || request('from') || request('to'))
                    <a class="btn btn-muted" href="{{ route('admin.coupons.index') }}">Reset</a>
                @endif
            </form>
            <a class="btn btn-primary" href="{{ route('admin.coupons.create') }}">New coupon</a>
        </div>

        <form id="coupon-bulk-form" class="panel-body" method="POST" action="{{ route('admin.coupons.bulk') }}" style="display:flex;gap:8px;align-items:center;">
            @csrf
            <span class="cell-sub">With selected:</span>
            <button class="btn btn-sm" type="submit" name="action" value="activate">Activate</button>
            <button class="btn btn-sm btn-muted" type="submit" name="action" value="pause">Pause</button>
        </form>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th><input type="checkbox" aria-label="Select all coupons" onclick="document.querySelectorAll('.coupon-bulk-check').forEach((box) => { box.checked = this.checked; })"></th>
                        <th>Code</th>
                        <th>Discount</th>
                        <th>Applies to</th>
                        <th class="num">Min spend</th>
                        <th class="num">Used</th>
                        <th>Window</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($coupons as $coupon)
                        <tr>
                            <td><input class="coupon-bulk-check" type="checkbox" name="ids[]" value="{{ $coupon->id }}" form="coupon-bulk-form" aria-label="Select {{ $coupon->code }}"></td>
                            <td>
                                <div class="cell-main mono"><a href="{{ route('admin.coupons.show', $coupon) }}">{{ $coupon->code }}</a></div>
                                <div class="cell-sub">{{ $coupon->name }}</div>
                                <span class="badge {{ $coupon->issuer === \App\Modules\Shop\Models\Coupon::ISSUER_VENDOR ? 'is-amber' : 'is-blue' }}">{{ $coupon->isVendorIssued() ? 'Vendor' : 'Platform' }}</span>
                            </td>
                            <td>
                                <span class="badge is-green">{{ $coupon->label() }}</span>
                                @if ($coupon->members_only)
                                    <span class="badge is-violet">Members</span>
                                @endif
                                @if ($coupon->max_discount)
                                    <div class="cell-sub">max {{ number_format($coupon->max_discount) }}</div>
                                @endif
                            </td>
                            <td class="cell-sub">
                                {{ $coupon->scopeLabel() }}
                                @if ($coupon->applies_to === 'category' && $coupon->category)
                                    · {{ $coupon->category->name }}
                                @elseif ($coupon->applies_to === 'product' && $coupon->product)
                                    · {{ $coupon->product->name }}
                                @elseif ($coupon->applies_to === 'vendor' && $coupon->vendor)
                                    · {{ $coupon->vendor->name }}
                                @endif
                            </td>
                            <td class="num">{{ number_format($coupon->min_subtotal) }}</td>
                            <td class="num">{{ number_format($coupon->used_count) }} / {{ $coupon->usage_limit ? number_format($coupon->usage_limit) : '∞' }}</td>
                            <td class="cell-sub">
                                {{ $coupon->starts_at?->format('M j') ?? 'Any' }}
                                –
                                {{ $coupon->ends_at?->format('M j, Y') ?? 'No end' }}
                            </td>
                            <td>
                                @if ($coupon->is_active)
                                    <span class="badge is-green">Active</span>
                                @else
                                    <span class="badge is-gray">Paused</span>
                                @endif
                            </td>
                            <td>
                                <div class="profile-actions">
                                    <a class="btn btn-sm" href="{{ route('admin.coupons.show', $coupon) }}">View</a>
                                    <a class="btn btn-sm" href="{{ route('admin.coupons.edit', $coupon) }}">Edit</a>
                                    <form method="POST" action="{{ route('admin.coupons.duplicate', $coupon) }}">
                                        @csrf
                                        <button class="btn btn-sm" type="submit">Duplicate</button>
                                    </form>
                                    <form method="POST" action="{{ route('admin.coupons.toggle', $coupon) }}">
                                        @csrf
                                        <button class="btn btn-sm" type="submit">{{ $coupon->is_active ? 'Pause' : 'Activate' }}</button>
                                    </form>
                                    <form method="POST" action="{{ route('admin.coupons.destroy', $coupon) }}" onsubmit="return confirm('Delete this coupon? Existing orders keep their discount.');">
                                        @csrf
                                        @method('DELETE')
                                        <button class="btn btn-sm btn-danger" type="submit">Delete</button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="9" class="empty">No coupons yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $coupons])
        </div>
    </section>
@endsection
