@extends('admin.layouts.app')

@section('title', 'Mini apps')
@section('heading', 'Mini apps')
@section('subheading', 'Registry, local businesses, promotions, areas and bus routes')

@section('content')
    @include('admin.miniapps.partials.tabs')

    <div class="stat-grid">
        <div class="stat">
            <span class="stat-label">Mini apps</span>
            <span class="stat-value">{{ number_format($stats['apps']) }}</span>
            <span class="stat-hint">{{ number_format($stats['active_apps']) }} active</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Businesses</span>
            <span class="stat-value">{{ number_format($stats['businesses']) }}</span>
            <span class="stat-hint">{{ number_format($stats['active_businesses']) }} active</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Featured</span>
            <span class="stat-value">{{ number_format($stats['featured_businesses']) }}</span>
            <span class="stat-hint">Highlighted businesses</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Promotions</span>
            <span class="stat-value">{{ number_format($stats['promotions']) }}</span>
            <span class="stat-hint">{{ number_format($stats['active_promotions']) }} running now</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Areas</span>
            <span class="stat-value">{{ number_format($stats['areas']) }}</span>
            <span class="stat-hint">Neighbourhood coverage</span>
        </div>
        <div class="stat is-gray">
            <span class="stat-label">Bus routes</span>
            <span class="stat-value">{{ number_format($stats['bus_routes']) }}</span>
            <span class="stat-hint">Transit lines listed</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">New businesses per day</h2>
            <div class="profile-actions">
                <a class="btn btn-sm" href="{{ route('admin.miniapps.businesses') }}">All businesses</a>
                <a class="btn btn-sm" href="{{ route('admin.miniapps.promotions') }}">All promotions</a>
            </div>
        </div>
        <div class="panel-body">
            @include('admin.partials.chart', ['series' => $series, 'label' => 'New businesses'])
        </div>
    </section>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Recent businesses</h2>
                <a class="btn btn-sm" href="{{ route('admin.miniapps.businesses') }}">View all</a>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Business</th>
                            <th class="num">Promotions</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($recentBusinesses as $business)
                            <tr>
                                <td>
                                    <div class="cell-main">
                                        <a href="{{ route('admin.miniapps.businesses.show', $business) }}">{{ $business->name }}</a>
                                        @if ($business->is_featured)
                                            <span class="badge is-violet tiny">Featured</span>
                                        @endif
                                    </div>
                                    <div class="cell-sub">{{ ucfirst($business->category) }}{{ $business->area ? ' · '.$business->area->name : '' }}</div>
                                </td>
                                <td class="num">{{ number_format($business->promotions_count) }}</td>
                                <td>
                                    @if ($business->is_active)
                                        <span class="badge is-green">Active</span>
                                    @else
                                        <span class="badge is-gray">Hidden</span>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="3" class="empty">No businesses yet.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Latest promotions</h2>
                <a class="btn btn-sm" href="{{ route('admin.miniapps.promotions', ['state' => 'active']) }}">Running now</a>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Promotion</th>
                            <th>Business</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($recentPromotions as $promotion)
                            <tr>
                                <td>
                                    <div class="cell-main">{{ $promotion->title }}</div>
                                    <div class="cell-sub">{{ $promotion->discount_label ?: ($promotion->code ?: 'No code') }}</div>
                                </td>
                                <td class="cell-sub">{{ $promotion->business?->name ?? 'Platform-wide' }}</td>
                                <td>
                                    @if (! $promotion->is_active)
                                        <span class="badge is-gray">Paused</span>
                                    @elseif ($promotion->ends_at !== null && $promotion->ends_at->isPast())
                                        <span class="badge is-red">Expired</span>
                                    @elseif ($promotion->starts_at !== null && $promotion->starts_at->isFuture())
                                        <span class="badge is-amber">Scheduled</span>
                                    @else
                                        <span class="badge is-green">Active</span>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="3" class="empty">No promotions yet.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Businesses by category</h2>
            <a class="btn btn-sm" href="{{ route('admin.miniapps.businesses') }}">Browse businesses</a>
        </div>
        <div class="panel-body">
            @include('admin.partials.bar-list', ['items' => $categoryItems])
        </div>
    </section>
@endsection
