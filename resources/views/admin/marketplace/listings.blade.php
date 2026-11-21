@extends('admin.layouts.app')

@section('title', 'Marketplace listings')
@section('heading', 'Marketplace')
@section('subheading', 'Sell and wanted posts across every category')

@section('content')
    @include('admin.marketplace.partials.tabs')

    <div class="stat-grid">
        <div class="stat">
            <span class="stat-label">Listings</span>
            <span class="stat-value">{{ number_format($stats['total']) }}</span>
            <span class="stat-hint">All time</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Visible</span>
            <span class="stat-value">{{ number_format($stats['active']) }}</span>
            <span class="stat-hint">Active and reserved</span>
        </div>
        <div class="stat is-gray">
            <span class="stat-label">Sold</span>
            <span class="stat-value">{{ number_format($stats['sold']) }}</span>
            <span class="stat-hint">Marked as sold</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Featured</span>
            <span class="stat-value">{{ number_format($stats['featured']) }}</span>
            <span class="stat-hint">Pinned in the app</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Offers</span>
            <span class="stat-value">{{ number_format($stats['offers']) }}</span>
            <span class="stat-hint">Across all listings</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.marketplace.listings') }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search title, brand, seller or location">
                <select class="select" name="state" onchange="this.form.submit()">
                    <option value="all" @selected($state === 'all')>All states</option>
                    <option value="active" @selected($state === 'active')>Active</option>
                    <option value="reserved" @selected($state === 'reserved')>Reserved</option>
                    <option value="sold" @selected($state === 'sold')>Sold</option>
                    <option value="paused" @selected($state === 'paused')>Paused</option>
                    <option value="expired" @selected($state === 'expired')>Expired</option>
                    <option value="featured" @selected($state === 'featured')>Featured</option>
                </select>
                <select class="select" name="type" onchange="this.form.submit()">
                    <option value="all" @selected($type === 'all')>All types</option>
                    @foreach (\App\Modules\Marketplace\Models\MarketplaceListing::LISTING_TYPES as $option)
                        <option value="{{ $option }}" @selected($type === $option)>{{ ucfirst($option) }}</option>
                    @endforeach
                </select>
                <select class="select" name="category" onchange="this.form.submit()">
                    <option value="all" @selected($category === 'all')>All categories</option>
                    @foreach (\App\Modules\Marketplace\Models\MarketplaceListing::CATEGORIES as $option)
                        <option value="{{ $option }}" @selected($category === $option)>{{ ucfirst(str_replace('_', ' ', $option)) }}</option>
                    @endforeach
                </select>
                <select class="select" name="price_type" onchange="this.form.submit()">
                    <option value="all" @selected($priceType === 'all')>Any price type</option>
                    @foreach (\App\Modules\Marketplace\Models\MarketplaceListing::PRICE_TYPES as $option)
                        <option value="{{ $option }}" @selected($priceType === $option)>{{ ucfirst($option) }}</option>
                    @endforeach
                </select>
                <select class="select" name="sort" onchange="this.form.submit()">
                    <option value="newest" @selected($sort === 'newest')>Newest first</option>
                    <option value="oldest" @selected($sort === 'oldest')>Oldest first</option>
                    <option value="views" @selected($sort === 'views')>Most viewed</option>
                    <option value="favorites" @selected($sort === 'favorites')>Most favourite</option>
                    <option value="offers" @selected($sort === 'offers')>Most offers</option>
                    <option value="price" @selected($sort === 'price')>Highest price</option>
                    <option value="ending" @selected($sort === 'ending')>Ending soon</option>
                </select>
                @include('admin.partials.date-filter')
                <button class="btn" type="submit">Filter</button>
                @if ($search !== '' || $state !== 'all' || $type !== 'all' || $category !== 'all' || $priceType !== 'all' || request('from') || request('to'))
                    <a class="btn btn-muted" href="{{ route('admin.marketplace.listings') }}">Reset</a>
                @endif
            </form>
            <div class="profile-actions">
                <span class="badge is-gray">{{ number_format($listings->total()) }} listings</span>
                <a class="btn btn-sm" href="{{ route('admin.marketplace.listings.export', request()->query()) }}">Export CSV</a>
            </div>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Listing</th>
                        <th>Seller</th>
                        <th>Type</th>
                        <th class="num">Price</th>
                        <th class="num">Offers</th>
                        <th class="num">Views</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($listings as $listing)
                        <tr>
                            <td>
                                <div class="cell-main">
                                    <a href="{{ route('admin.marketplace.listings.show', $listing) }}">{{ $listing->title }}</a>
                                    @if ($listing->is_featured)
                                        <span class="badge is-violet tiny">Featured</span>
                                    @endif
                                </div>
                                <div class="cell-sub">{{ ucfirst(str_replace('_', ' ', $listing->category)) }}{{ $listing->location ? ' · '.$listing->location : '' }}</div>
                            </td>
                            <td>
                                @if ($listing->seller)
                                    <div class="cell-main"><a href="{{ route('admin.users.show', $listing->user_id) }}">{{ $listing->seller->displayName() }}</a></div>
                                    <div class="cell-sub">{{ $listing->seller->phone }}</div>
                                @else
                                    <span class="badge is-gray">Deleted member</span>
                                @endif
                            </td>
                            <td class="cell-sub">{{ ucfirst($listing->listing_type) }}</td>
                            <td class="num">
                                @if ($listing->price_type === \App\Modules\Marketplace\Models\MarketplaceListing::PRICE_FREE)
                                    Free
                                @elseif ($listing->price_type === \App\Modules\Marketplace\Models\MarketplaceListing::PRICE_CONTACT || $listing->price === null)
                                    Contact
                                @else
                                    {{ \App\Modules\Wallet\Support\Money::format($listing->price, $listing->currency) }}
                                @endif
                            </td>
                            <td class="num">{{ number_format($listing->offers_count) }}</td>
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
                            <td>
                                <div class="profile-actions">
                                    <a class="btn btn-sm" href="{{ route('admin.marketplace.listings.show', $listing) }}">View</a>
                                    <form method="POST" action="{{ route('admin.marketplace.listings.status', $listing) }}">
                                        @csrf
                                        @if ($listing->status === \App\Modules\Marketplace\Models\MarketplaceListing::STATUS_PAUSED)
                                            <input type="hidden" name="status" value="active">
                                            <button class="btn btn-sm" type="submit">Activate</button>
                                        @else
                                            <input type="hidden" name="status" value="paused">
                                            <button class="btn btn-sm" type="submit">Pause</button>
                                        @endif
                                    </form>
                                    <form method="POST" action="{{ route('admin.marketplace.listings.feature', $listing) }}">
                                        @csrf
                                        <button class="btn btn-sm" type="submit">{{ $listing->is_featured ? 'Unfeature' : 'Feature' }}</button>
                                    </form>
                                    <form method="POST" action="{{ route('admin.marketplace.listings.destroy', $listing) }}" onsubmit="return confirm('Delete this listing, its images, offers and favourites?');">
                                        @csrf
                                        @method('DELETE')
                                        <button class="btn btn-sm btn-danger" type="submit">Delete</button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="empty">No listings match this filter.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $listings])
        </div>
    </section>
@endsection
