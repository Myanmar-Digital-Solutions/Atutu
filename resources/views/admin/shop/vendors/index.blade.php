@extends('admin.layouts.app')

@section('title', 'Shop vendors')
@section('heading', 'Shop')
@section('subheading', 'Every seller with a shop in the marketplace')

@section('content')
    @include('admin.shop.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-green">
            <span class="stat-label">Active vendors</span>
            <span class="stat-value">{{ number_format($totals['active']) }}</span>
            <span class="stat-hint">Shops currently selling</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Awaiting review</span>
            <span class="stat-value">{{ number_format($totals['pending']) }}</span>
            <span class="stat-hint">
                <a href="{{ route('admin.vendors.index', ['status' => 'pending']) }}">Review applications</a>
            </span>
        </div>
        <div class="stat">
            <span class="stat-label">Vendor products</span>
            <span class="stat-value">{{ number_format($totals['products']) }}</span>
            <span class="stat-hint">Listed by sellers</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Vendor earnings</span>
            <span class="stat-value">{{ number_format($totals['earnings']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label(config('atutu.shop.currency', 'MMK')) }} paid to wallets</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Suspended</span>
            <span class="stat-value">{{ number_format($totals['suspended']) }}</span>
            <span class="stat-hint">{{ number_format($totals['all']) }} shops total</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Vendor orders</span>
            <span class="stat-value">{{ number_format($totals['orders']) }}</span>
            <span class="stat-hint">{{ number_format($totals['gross']) }} gross</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Pending payouts</span>
            <span class="stat-value">{{ number_format($totals['pending_payout']) }}</span>
            <span class="stat-hint">{{ number_format($totals['commission']) }} commission collected</span>
        </div>
        <div class="stat">
            <span class="stat-label">Verified shops</span>
            <span class="stat-value">{{ number_format($totals['verified']) }}</span>
            <span class="stat-hint">Badged in the app</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">New shops</h2>
            <a class="btn btn-sm" href="{{ route('admin.vendors.export', request()->query()) }}">Export CSV</a>
        </div>
        <div class="panel-body">
            @include('admin.partials.chart', ['series' => $series, 'label' => 'New vendors'])
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.vendors.index') }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search shop, slug, phone or exact owner">
                <select class="select" name="status" onchange="this.form.submit()">
                    <option value="all" @selected($status === 'all')>All statuses</option>
                    @foreach (\App\Modules\Shop\Models\Vendor::STATUSES as $option)
                        <option value="{{ $option }}" @selected($status === $option)>{{ ucfirst($option) }}</option>
                    @endforeach
                </select>
                <select class="select" name="verified" onchange="this.form.submit()">
                    <option value="all" @selected($verified === 'all')>Any verification</option>
                    <option value="verified" @selected($verified === 'verified')>Verified only</option>
                    <option value="unverified" @selected($verified === 'unverified')>Unverified only</option>
                </select>
                <select class="select" name="link" onchange="this.form.submit()">
                    <option value="all" @selected($link === 'all')>Any business link</option>
                    <option value="linked" @selected($link === 'linked')>Linked business</option>
                    <option value="unlinked" @selected($link === 'unlinked')>No business</option>
                </select>
                <select class="select" name="payout" onchange="this.form.submit()">
                    <option value="all" @selected($payout === 'all')>Any payout method</option>
                    @foreach (\App\Modules\Shop\Models\Vendor::PAYOUT_METHODS as $option)
                        <option value="{{ $option }}" @selected($payout === $option)>{{ ucfirst($option) }}</option>
                    @endforeach
                </select>
                <select class="select" name="sort" onchange="this.form.submit()">
                    <option value="newest" @selected($sort === 'newest')>Newest first</option>
                    <option value="oldest" @selected($sort === 'oldest')>Oldest first</option>
                    <option value="name" @selected($sort === 'name')>Name A–Z</option>
                    <option value="products" @selected($sort === 'products')>Most products</option>
                    <option value="orders" @selected($sort === 'orders')>Most orders</option>
                    <option value="revenue" @selected($sort === 'revenue')>Highest sales</option>
                    <option value="payout" @selected($sort === 'payout')>Largest pending payout</option>
                </select>
                @include('admin.partials.date-filter')
                <button class="btn" type="submit">Filter</button>
                @if ($search !== '' || $status !== 'all' || $verified !== 'all' || $link !== 'all' || $payout !== 'all' || request('from') || request('to'))
                    <a class="btn btn-muted" href="{{ route('admin.vendors.index') }}">Reset</a>
                @endif
            </form>
            <span class="badge is-gray">{{ number_format($vendors->total()) }} vendors</span>
        </div>

        <form method="POST" action="{{ route('admin.vendors.bulk') }}" id="vendors-bulk">
            @csrf
            <div class="bulk-bar">
                <select class="select" name="action" required>
                    <option value="activate">Activate selected</option>
                    <option value="suspend">Suspend selected</option>
                    <option value="verify">Verify selected</option>
                    <option value="unverify">Remove verification</option>
                </select>
                <button class="btn btn-sm btn-primary" type="submit" onclick="return confirm('Apply this action to the selected shops?');">Apply to selected</button>
                <span class="help">Suspended shops are hidden from the marketplace; verified shops show a badge in the app.</span>
            </div>

            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th class="check-cell"><input type="checkbox" id="vendors-check-all" aria-label="Select all vendors"></th>
                            <th>Shop</th>
                            <th>Owner</th>
                            <th>Businesses</th>
                            <th class="num">Products</th>
                            <th class="num">Orders</th>
                            <th class="num">Gross ({{ \App\Modules\Wallet\Support\Money::label(config('atutu.shop.currency', 'MMK')) }})</th>
                            <th class="num">Pending payout</th>
                            <th>Status</th>
                            <th class="num">Commission</th>
                            <th>Joined</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($vendors as $vendor)
                            <tr>
                                <td class="check-cell"><input type="checkbox" name="ids[]" value="{{ $vendor->id }}" aria-label="Select {{ $vendor->name }}"></td>
                                <td>
                                    <div class="user-cell">
                                        @if ($vendor->logo_url)
                                            <img class="thumb" src="{{ $vendor->logo_url }}" alt="">
                                        @endif
                                        <div>
                                            <div class="cell-main">
                                                <a href="{{ route('admin.vendors.show', $vendor) }}">{{ $vendor->name }}</a>
                                                @if ($vendor->is_verified)
                                                    <span class="badge is-violet tiny">Verified</span>
                                                @endif
                                            </div>
                                            <div class="cell-sub mono">{{ $vendor->slug }}</div>
                                        </div>
                                    </div>
                                </td>
                                <td>
                                    @if ($vendor->user)
                                        <div class="cell-main"><a href="{{ route('admin.users.show', $vendor->user_id) }}">{{ $vendor->user->displayName() }}</a></div>
                                        <div class="cell-sub mono">{{ $vendor->phone ?: $vendor->user->phone }}</div>
                                    @else
                                        <span class="cell-sub">Deleted member</span>
                                    @endif
                                </td>
                                <td>
                                    @forelse ($vendor->businesses as $business)
                                        <div class="cell-main">
                                            <a href="{{ route('admin.miniapps.businesses.show', $business) }}">{{ $business->name }}</a>
                                        </div>
                                    @empty
                                        <span class="cell-sub">—</span>
                                    @endforelse
                                </td>
                                <td class="num">{{ number_format($vendor->products_count) }}</td>
                                <td class="num">{{ number_format((int) $vendor->orders_count) }}</td>
                                <td class="num">{{ number_format((int) $vendor->gross_sales) }}</td>
                                <td class="num">{{ number_format((int) $vendor->pending_payout) }}</td>
                                <td>
                                    <span class="badge {{ $vendor->status === \App\Modules\Shop\Models\Vendor::STATUS_ACTIVE ? 'is-green' : 'is-amber' }}">
                                        {{ ucfirst($vendor->status) }}
                                    </span>
                                </td>
                                <td class="num cell-sub">{{ $vendor->effectiveCommissionRate() }}%</td>
                                <td class="cell-sub">{{ $vendor->created_at?->format('M j, Y') }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="11" class="empty">No vendors match this filter.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </form>

        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $vendors])
        </div>
    </section>

    <script>
        (function () {
            var all = document.getElementById('vendors-check-all');
            if (!all) { return; }
            all.addEventListener('change', function () {
                document.querySelectorAll('#vendors-bulk input[name="ids[]"]').forEach(function (box) {
                    box.checked = all.checked;
                });
            });
        })();
    </script>
@endsection
