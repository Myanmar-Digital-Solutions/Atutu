@extends('admin.layouts.app')

@section('title', 'Marketplace sellers')
@section('heading', 'Marketplace')
@section('subheading', 'Who is posting classifieds and how they perform')

@section('content')
    @include('admin.marketplace.partials.tabs')

    <div class="stat-grid">
        <div class="stat">
            <span class="stat-label">Sellers</span>
            <span class="stat-value">{{ number_format($stats['sellers']) }}</span>
            <span class="stat-hint">Posted at least one listing</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Listings</span>
            <span class="stat-value">{{ number_format($stats['listings']) }}</span>
            <span class="stat-hint">Across all sellers</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Visible</span>
            <span class="stat-value">{{ number_format($stats['active']) }}</span>
            <span class="stat-hint">Active and reserved</span>
        </div>
        <div class="stat is-gray">
            <span class="stat-label">Sold</span>
            <span class="stat-value">{{ number_format($stats['sold']) }}</span>
            <span class="stat-hint">Completed sales</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.marketplace.sellers') }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search name, username, phone or email">
                <button class="btn" type="submit">Filter</button>
                @if ($search !== '')
                    <a class="btn btn-muted" href="{{ route('admin.marketplace.sellers') }}">Reset</a>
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
                        <th class="num">Sold</th>
                        <th class="num">Offers</th>
                        <th class="num">Views</th>
                        <th class="num">Favourites</th>
                        <th>Last posted</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($sellers as $seller)
                        <tr>
                            <td>
                                @if ($seller->seller)
                                    <div class="cell-main"><a href="{{ route('admin.users.show', $seller->user_id) }}">{{ $seller->seller->displayName() }}</a></div>
                                    <div class="cell-sub">{{ $seller->seller->phone }}{{ $seller->seller->email ? ' · '.$seller->seller->email : '' }}</div>
                                @else
                                    <span class="badge is-gray">Deleted member</span>
                                @endif
                            </td>
                            <td class="num">
                                {{ number_format($seller->listings_count) }}
                                @if ((int) $seller->featured_count > 0)
                                    <div class="cell-sub">{{ number_format($seller->featured_count) }} featured</div>
                                @endif
                            </td>
                            <td class="num">{{ number_format($seller->sold_count) }}</td>
                            <td class="num">{{ number_format($seller->offers_total) }}</td>
                            <td class="num">{{ number_format($seller->views_total) }}</td>
                            <td class="num">{{ number_format($seller->favorites_total) }}</td>
                            <td class="cell-sub">{{ $seller->last_posted_at ? \Illuminate\Support\Carbon::parse($seller->last_posted_at)->format('M j, Y') : '—' }}</td>
                            <td>
                                <div class="profile-actions">
                                    <a class="btn btn-sm" href="{{ route('admin.marketplace.listings', ['q' => $seller->seller?->name ?: $seller->seller?->username]) }}">Listings</a>
                                </div>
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
