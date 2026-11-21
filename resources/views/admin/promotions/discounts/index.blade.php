@extends('admin.layouts.app')

@section('title', 'Discounts')
@section('heading', 'Shop')
@section('subheading', 'Shop-wide, category, product or seller deals applied without a code')

@section('content')
    @include('admin.shop.partials.tabs')

    <div class="stat-grid">
        <div class="stat">
            <span class="stat-label">Discounts</span>
            <span class="stat-value">{{ number_format($stats['all']) }}</span>
            <span class="stat-hint">Automatic offers</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Active</span>
            <span class="stat-value">{{ number_format($stats['active']) }}</span>
            <span class="stat-hint">Applied at checkout</span>
        </div>
        <div class="stat is-gray">
            <span class="stat-label">Paused</span>
            <span class="stat-value">{{ number_format($stats['paused']) }}</span>
            <span class="stat-hint">Switched off manually</span>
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
    </div>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">New discounts</h2>
                <a class="btn btn-sm" href="{{ route('admin.discounts.export', request()->query()) }}">Export CSV</a>
            </div>
            <div class="panel-body">
                @include('admin.partials.chart', ['series' => $series, 'label' => 'Discounts created'])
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
            <form class="filters" method="GET" action="{{ route('admin.discounts.index') }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search discount name">
                <select class="select" name="status" onchange="this.form.submit()">
                    <option value="all" @selected($status === 'all')>All statuses</option>
                    <option value="active" @selected($status === 'active')>Active</option>
                    <option value="inactive" @selected($status === 'inactive')>Paused</option>
                    <option value="expired" @selected($status === 'expired')>Expired</option>
                    <option value="upcoming" @selected($status === 'upcoming')>Upcoming</option>
                </select>
                <select class="select" name="scope" onchange="this.form.submit()">
                    <option value="all" @selected($scope === 'all')>All scopes</option>
                    @foreach (\App\Modules\Shop\Models\Discount::SCOPES as $option)
                        <option value="{{ $option }}" @selected($scope === $option)>{{ ucfirst($option) }}</option>
                    @endforeach
                </select>
                <select class="select" name="sort" onchange="this.form.submit()">
                    <option value="priority" @selected($sort === 'priority')>Priority</option>
                    <option value="newest" @selected($sort === 'newest')>Newest first</option>
                    <option value="oldest" @selected($sort === 'oldest')>Oldest first</option>
                    <option value="expiring" @selected($sort === 'expiring')>Ending soon</option>
                </select>
                @include('admin.partials.date-filter')
                <button class="btn" type="submit">Filter</button>
                @if ($search !== '' || $status !== 'all' || $scope !== 'all' || request('from') || request('to'))
                    <a class="btn btn-muted" href="{{ route('admin.discounts.index') }}">Reset</a>
                @endif
            </form>
            <a class="btn btn-primary" href="{{ route('admin.discounts.create') }}">New discount</a>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Name</th>
                        <th>Discount</th>
                        <th>Applies to</th>
                        <th class="num">Min spend</th>
                        <th class="num">Priority</th>
                        <th>Window</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($discounts as $discount)
                        <tr>
                            <td>
                                <div class="cell-main"><a href="{{ route('admin.discounts.show', $discount) }}">{{ $discount->name }}</a></div>
                                <div class="cell-sub">{{ $discount->description }}</div>
                            </td>
                            <td>
                                <span class="badge is-green">{{ $discount->label() }}</span>
                                @if ($discount->max_discount)
                                    <div class="cell-sub">max {{ number_format($discount->max_discount) }}</div>
                                @endif
                            </td>
                            <td class="cell-sub">
                                {{ $discount->scopeLabel() }}
                                @if ($discount->applies_to === 'category' && $discount->category)
                                    · {{ $discount->category->name }}
                                @elseif ($discount->applies_to === 'product' && $discount->product)
                                    · {{ $discount->product->name }}
                                @elseif ($discount->applies_to === 'vendor' && $discount->vendor)
                                    · {{ $discount->vendor->name }}
                                @endif
                            </td>
                            <td class="num">{{ number_format($discount->min_subtotal) }}</td>
                            <td class="num">{{ $discount->priority }}</td>
                            <td class="cell-sub">
                                {{ $discount->starts_at?->format('M j') ?? 'Any' }}
                                –
                                {{ $discount->ends_at?->format('M j, Y') ?? 'No end' }}
                            </td>
                            <td>
                                @if ($discount->is_active)
                                    <span class="badge is-green">Active</span>
                                @else
                                    <span class="badge is-gray">Paused</span>
                                @endif
                            </td>
                            <td>
                                <div class="profile-actions">
                                    <a class="btn btn-sm" href="{{ route('admin.discounts.show', $discount) }}">View</a>
                                    <a class="btn btn-sm" href="{{ route('admin.discounts.edit', $discount) }}">Edit</a>
                                    <form method="POST" action="{{ route('admin.discounts.toggle', $discount) }}">
                                        @csrf
                                        <button class="btn btn-sm" type="submit">{{ $discount->is_active ? 'Pause' : 'Activate' }}</button>
                                    </form>
                                    <form method="POST" action="{{ route('admin.discounts.destroy', $discount) }}" onsubmit="return confirm('Delete this automatic discount?');">
                                        @csrf
                                        @method('DELETE')
                                        <button class="btn btn-sm btn-danger" type="submit">Delete</button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="empty">No automatic discounts yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $discounts])
        </div>
    </section>
@endsection
