@extends('admin.layouts.app')

@section('title', 'Marketplace')
@section('heading', 'Marketplace')
@section('subheading', 'Classifieds listings, offers and sellers')

@section('content')
    @include('admin.marketplace.partials.tabs')

    <div class="stat-grid">
        <div class="stat">
            <span class="stat-label">Listings</span>
            <span class="stat-value">{{ number_format($stats['listings']) }}</span>
            <span class="stat-hint">{{ number_format($stats['sellers']) }} sellers</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Visible</span>
            <span class="stat-value">{{ number_format($stats['active']) }}</span>
            <span class="stat-hint">Active and reserved</span>
        </div>
        <div class="stat is-gray">
            <span class="stat-label">Sold</span>
            <span class="stat-value">{{ number_format($stats['sold']) }}</span>
            <span class="stat-hint">Closed as sold</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Featured</span>
            <span class="stat-value">{{ number_format($stats['featured']) }}</span>
            <span class="stat-hint">Pinned in the app</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Offers</span>
            <span class="stat-value">{{ number_format($stats['offers']) }}</span>
            <span class="stat-hint">{{ number_format($stats['pending_offers']) }} pending</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Engagement</span>
            <span class="stat-value">{{ number_format($stats['views']) }}</span>
            <span class="stat-hint">{{ number_format($stats['favorites']) }} favourites</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Listings per day</h2>
            <div class="profile-actions">
                <a class="btn btn-sm" href="{{ route('admin.marketplace.listings') }}">All listings</a>
                <a class="btn btn-sm" href="{{ route('admin.marketplace.offers') }}">All offers</a>
                <a class="btn btn-sm" href="{{ route('admin.marketplace.listings.export', request()->query()) }}">Export listings</a>
            </div>
        </div>
        <div class="panel-body">
            @include('admin.partials.chart', ['series' => $series, 'label' => 'Marketplace listings'])
        </div>
    </section>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Recent listings</h2>
                <a class="btn btn-sm" href="{{ route('admin.marketplace.listings') }}">View all</a>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Listing</th>
                            <th class="num">Views</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($recentListings as $listing)
                            <tr>
                                <td>
                                    <div class="cell-main">
                                        <a href="{{ route('admin.marketplace.listings.show', $listing) }}">{{ $listing->title }}</a>
                                        @if ($listing->is_featured)
                                            <span class="badge is-violet tiny">Featured</span>
                                        @endif
                                    </div>
                                    <div class="cell-sub">{{ $listing->seller?->displayName() ?? 'Deleted member' }} · {{ ucfirst(str_replace('_', ' ', $listing->category)) }}</div>
                                </td>
                                <td class="num">{{ number_format($listing->views_count) }}</td>
                                <td>
                                    @if ($listing->status === \App\Modules\Marketplace\Models\MarketplaceListing::STATUS_SOLD)
                                        <span class="badge is-gray">Sold</span>
                                    @elseif ($listing->status === \App\Modules\Marketplace\Models\MarketplaceListing::STATUS_RESERVED)
                                        <span class="badge is-amber">Reserved</span>
                                    @elseif ($listing->status === \App\Modules\Marketplace\Models\MarketplaceListing::STATUS_PAUSED)
                                        <span class="badge is-gray">Paused</span>
                                    @elseif ($listing->isExpired())
                                        <span class="badge is-red">Expired</span>
                                    @else
                                        <span class="badge is-green">Active</span>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="3" class="empty">No listings yet.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Latest offers</h2>
                <a class="btn btn-sm" href="{{ route('admin.marketplace.offers', ['status' => \App\Modules\Marketplace\Models\MarketplaceOffer::STATUS_PENDING]) }}">Pending queue</a>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Buyer</th>
                            <th>Listing</th>
                            <th class="num">Offer</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($recentOffers as $offer)
                            <tr>
                                <td>
                                    @if ($offer->buyer)
                                        <div class="cell-main"><a href="{{ route('admin.users.show', $offer->user_id) }}">{{ $offer->buyer->displayName() }}</a></div>
                                    @else
                                        <span class="badge is-gray">Deleted member</span>
                                    @endif
                                </td>
                                <td class="cell-sub">
                                    @if ($offer->listing)
                                        <a href="{{ route('admin.marketplace.listings.show', $offer->marketplace_listing_id) }}">{{ \Illuminate\Support\Str::limit($offer->listing->title, 40) }}</a>
                                    @else
                                        Deleted listing
                                    @endif
                                </td>
                                <td class="num">{{ \App\Modules\Wallet\Support\Money::format($offer->amount, $offer->currency) }}</td>
                                <td>
                                    @php
                                        $offerBadge = match ($offer->status) {
                                            'accepted' => 'is-green',
                                            'declined' => 'is-red',
                                            'withdrawn' => 'is-gray',
                                            default => 'is-amber',
                                        };
                                    @endphp
                                    <span class="badge {{ $offerBadge }}">{{ ucfirst($offer->status) }}</span>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="4" class="empty">No offers yet.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Listings by category</h2>
            <a class="btn btn-sm" href="{{ route('admin.marketplace.listings') }}">Browse listings</a>
        </div>
        <div class="panel-body">
            @include('admin.partials.bar-list', ['items' => $categoryItems])
        </div>
    </section>
@endsection
