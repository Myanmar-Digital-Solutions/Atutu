@extends('admin.layouts.app')

@section('title', 'Trade sellers')
@section('heading', 'Trade')
@section('subheading', 'Every member publishing trade listings, ranked by activity')

@section('content')
    @include('admin.trades.partials.tabs')

    <div class="stat-grid">
        <div class="stat">
            <span class="stat-label">Sellers</span>
            <span class="stat-value">{{ number_format($stats['sellers']) }}</span>
            <span class="stat-hint">Members who posted a trade</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Listings</span>
            <span class="stat-value">{{ number_format($stats['listings']) }}</span>
            <span class="stat-hint">Across every seller</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Active</span>
            <span class="stat-value">{{ number_format($stats['active']) }}</span>
            <span class="stat-hint">Visible in the app</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Featured</span>
            <span class="stat-value">{{ number_format($stats['featured']) }}</span>
            <span class="stat-hint">Pinned in the app</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Inquiries</span>
            <span class="stat-value">{{ number_format($stats['inquiries']) }}</span>
            <span class="stat-hint">Sent to sellers</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.trades.sellers') }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search seller name, phone, username or email">
                <button class="btn" type="submit">Filter</button>
                @if ($search !== '')
                    <a class="btn btn-muted" href="{{ route('admin.trades.sellers') }}">Reset</a>
                @endif
            </form>
            <span class="badge is-gray">{{ number_format($sellers->total()) }} sellers</span>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Seller</th>
                        <th class="num">Listings</th>
                        <th class="num">Active</th>
                        <th class="num">Featured</th>
                        <th class="num">Views</th>
                        <th class="num">Inquiries</th>
                        <th>Last posted</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($sellers as $seller)
                        <tr>
                            <td>
                                @if ($seller->seller)
                                    <div class="cell-main">
                                        <a href="{{ route('admin.users.show', $seller->user_id) }}">{{ $seller->seller->displayName() }}</a>
                                    </div>
                                    <div class="cell-sub mono">{{ $seller->seller->phone }}</div>
                                @else
                                    <span class="badge is-gray">Deleted member</span>
                                @endif
                            </td>
                            <td class="num">{{ number_format($seller->listings_count) }}</td>
                            <td class="num">{{ number_format($seller->active_count) }}</td>
                            <td class="num">{{ number_format($seller->featured_count) }}</td>
                            <td class="num">{{ number_format($seller->views_total) }}</td>
                            <td class="num">{{ number_format($seller->inquiries_total) }}</td>
                            <td class="cell-sub">
                                {{ $seller->last_posted_at ? \Illuminate\Support\Carbon::parse($seller->last_posted_at)->diffForHumans() : '—' }}
                            </td>
                            <td>
                                @if ($seller->seller)
                                    <a class="btn btn-sm" href="{{ route('admin.users.show', $seller->user_id) }}">View profile</a>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="empty">No sellers match this filter.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $sellers])
        </div>
    </section>
@endsection
