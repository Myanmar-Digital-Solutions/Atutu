@extends('admin.layouts.app')

@php
    $scopeLabel = match (true) {
        $intent === \App\Modules\Trade\Models\TradeListing::INTENT_OFFER => 'Trade offers',
        $intent === \App\Modules\Trade\Models\TradeListing::INTENT_WANT => 'Trade wants',
        $state === 'featured' => 'Featured trade listings',
        default => 'Trade',
    };
@endphp

@section('title', $scopeLabel)
@section('heading', 'Trade')
@section('subheading', match (true) {
    $intent === \App\Modules\Trade\Models\TradeListing::INTENT_OFFER => 'Offer listings posted across B2B, B2C and marketplace',
    $intent === \App\Modules\Trade\Models\TradeListing::INTENT_WANT => 'Want listings requested across B2B, B2C and marketplace',
    $state === 'featured' => 'Listings pinned in the app for extra visibility',
    default => 'B2B, B2C and marketplace listings, inquiries and visibility',
})

@section('content')
    @include('admin.trades.partials.tabs')

    <div class="stat-grid">
        <div class="stat">
            <span class="stat-label">{{ $intent === 'all' ? 'Listings' : Str::plural(ucfirst($intent)) }}</span>
            <span class="stat-value">{{ number_format($stats['total']) }}</span>
            <span class="stat-hint">All time</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Active</span>
            <span class="stat-value">{{ number_format($stats['active']) }}</span>
            <span class="stat-hint">Visible in the app</span>
        </div>
        <div class="stat is-gray">
            <span class="stat-label">Closed</span>
            <span class="stat-value">{{ number_format($stats['closed']) }}</span>
            <span class="stat-hint">Closed by the seller</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Expired</span>
            <span class="stat-value">{{ number_format($stats['expired']) }}</span>
            <span class="stat-hint">Past the closing date</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Featured</span>
            <span class="stat-value">{{ number_format($stats['featured']) }}</span>
            <span class="stat-hint">Pinned in the app</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Inquiries</span>
            <span class="stat-value">{{ number_format($stats['inquiries']) }}</span>
            <span class="stat-hint">Across {{ $intent === 'all' ? 'every listing' : 'these '.Str::plural($intent) }}</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Sellers</span>
            <span class="stat-value">{{ number_format($stats['sellers']) }}</span>
            <span class="stat-hint">Members who posted a trade</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">{{ $intent === 'all' ? 'Listings' : Str::plural(ucfirst($intent)) }} per day</h2>
            <a class="btn btn-sm" href="{{ route('admin.trades.export', request()->query()) }}">Export CSV</a>
        </div>
        <div class="panel-body">
            @include('admin.partials.chart', ['series' => $series, 'label' => 'Trade '.($intent === 'all' ? 'listings' : Str::plural($intent))])
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.trades.index') }}">
                @if ($intent !== 'all')
                    <input type="hidden" name="intent" value="{{ $intent }}">
                @endif
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search title, seller, slug or location">
                <select class="select" name="state" onchange="this.form.submit()">
                    <option value="all" @selected($state === 'all')>All states</option>
                    <option value="active" @selected($state === 'active')>Active</option>
                    <option value="paused" @selected($state === 'paused')>Paused</option>
                    <option value="closed" @selected($state === 'closed')>Closed</option>
                    <option value="expired" @selected($state === 'expired')>Expired</option>
                    <option value="featured" @selected($state === 'featured')>Featured</option>
                </select>
                <select class="select" name="type" onchange="this.form.submit()">
                    <option value="all" @selected($tradeType === 'all')>All trade types</option>
                    @foreach (\App\Modules\Trade\Models\TradeListing::TRADE_TYPES as $option)
                        <option value="{{ $option }}" @selected($tradeType === $option)>{{ $option === 'b2b' ? 'B2B' : ($option === 'b2c' ? 'B2C' : 'Marketplace') }}</option>
                    @endforeach
                </select>
                <select class="select" name="category" onchange="this.form.submit()">
                    <option value="all" @selected($category === 'all')>All categories</option>
                    @foreach (\App\Modules\Trade\Models\TradeListing::CATEGORIES as $option)
                        <option value="{{ $option }}" @selected($category === $option)>{{ ucfirst($option) }}</option>
                    @endforeach
                </select>
                <select class="select" name="sort" onchange="this.form.submit()">
                    <option value="newest" @selected($sort === 'newest')>Newest first</option>
                    <option value="oldest" @selected($sort === 'oldest')>Oldest first</option>
                    <option value="views" @selected($sort === 'views')>Most viewed</option>
                    <option value="inquiries" @selected($sort === 'inquiries')>Most inquiries</option>
                    <option value="price" @selected($sort === 'price')>Highest price</option>
                    <option value="ending" @selected($sort === 'ending')>Ending soon</option>
                </select>
                @include('admin.partials.date-filter')
                <button class="btn" type="submit">Filter</button>
                @if ($search !== '' || $state !== 'all' || $tradeType !== 'all' || $category !== 'all' || request('from') || request('to'))
                    <a class="btn btn-muted" href="{{ route('admin.trades.index', ['intent' => $intent]) }}">Reset</a>
                @endif
            </form>
            <span class="badge is-gray">{{ number_format($trades->total()) }} {{ $intent === 'all' ? 'listings' : Str::plural($intent) }}</span>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        @include('admin.partials.sort-header', ['key' => 'newest', 'label' => 'Listing', 'current' => $sort])
                        <th>Seller</th>
                        <th>Type</th>
                        @include('admin.partials.sort-header', ['key' => 'price', 'label' => 'Price', 'current' => $sort, 'numeric' => true])
                        @include('admin.partials.sort-header', ['key' => 'inquiries', 'label' => 'Inquiries', 'current' => $sort, 'numeric' => true])
                        <th>Status</th>
                        @include('admin.partials.sort-header', ['key' => 'ending', 'label' => 'Expires', 'current' => $sort])
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($trades as $trade)
                        <tr>
                            <td>
                                <div class="cell-main">
                                    <a href="{{ route('admin.trades.show', $trade) }}">{{ $trade->title }}</a>
                                    @if ($trade->is_featured)
                                        <span class="badge is-violet tiny">Featured</span>
                                    @endif
                                </div>
                                <div class="cell-sub">{{ $trade->category }}{{ $trade->location ? ' · '.$trade->location : '' }}</div>
                            </td>
                            <td>
                                @if ($trade->seller)
                                    <div class="cell-main"><a href="{{ route('admin.users.show', $trade->user_id) }}">{{ $trade->seller->displayName() }}</a></div>
                                @else
                                    <span class="badge is-gray">Deleted member</span>
                                @endif
                            </td>
                            <td class="cell-sub">
                                {{ $trade->trade_type === 'b2b' ? 'B2B' : ($trade->trade_type === 'b2c' ? 'B2C' : 'Marketplace') }}
                                @if ($intent === 'all')
                                    <div class="cell-sub">{{ ucfirst($trade->intent) }}</div>
                                @endif
                            </td>
                            <td class="num">
                                {{ $trade->price === null ? 'Negotiable' : \App\Modules\Wallet\Support\Money::format($trade->price, $trade->currency) }}
                            </td>
                            <td class="num">{{ number_format($trade->inquiries_count) }}</td>
                            <td>
                                @if ($trade->status === 'closed')
                                    <span class="badge is-gray">Closed</span>
                                @elseif ($trade->status === 'paused')
                                    <span class="badge is-amber">Paused</span>
                                @elseif ($trade->expires_at !== null && $trade->expires_at->isPast())
                                    <span class="badge is-red">Expired</span>
                                @else
                                    <span class="badge is-green">Active</span>
                                @endif
                            </td>
                            <td class="cell-sub">{{ $trade->expires_at?->format('M j, Y') ?? 'No deadline' }}</td>
                            <td>
                                <div class="profile-actions">
                                    <a class="btn btn-sm" href="{{ route('admin.trades.show', $trade) }}">View</a>
                                    <form method="POST" action="{{ route('admin.trades.status', $trade) }}">
                                        @csrf
                                        @if ($trade->status === 'active')
                                            <input type="hidden" name="status" value="paused">
                                            <button class="btn btn-sm" type="submit">Pause</button>
                                        @else
                                            <input type="hidden" name="status" value="active">
                                            <button class="btn btn-sm" type="submit">Activate</button>
                                        @endif
                                    </form>
                                    <form method="POST" action="{{ route('admin.trades.feature', $trade) }}">
                                        @csrf
                                        <button class="btn btn-sm" type="submit">{{ $trade->is_featured ? 'Unfeature' : 'Feature' }}</button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="empty">No {{ $intent === 'all' ? 'trade listings' : Str::plural($intent) }} match this filter.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $trades])
        </div>
    </section>
@endsection
