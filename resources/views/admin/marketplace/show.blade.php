@extends('admin.layouts.app')

@section('title', 'Listing #'.$listing->id)
@section('heading', 'Marketplace')
@section('subheading', $listing->title.' · '.($listing->seller?->displayName() ?? 'Deleted member').' · posted '.$listing->created_at?->format('M j, Y H:i'))

@section('content')
    @include('admin.marketplace.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">Views</span>
            <span class="stat-value">{{ number_format($listing->views_count) }}</span>
            <span class="stat-hint">Listing visits</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Favourites</span>
            <span class="stat-value">{{ number_format($listing->favorites_count) }}</span>
            <span class="stat-hint">Saved by buyers</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Offers</span>
            <span class="stat-value">{{ number_format($listing->offers->count()) }}</span>
            <span class="stat-hint">{{ number_format($listing->offers->where('status', 'pending')->count()) }} pending</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Price</span>
            <span class="stat-value">
                @if ($listing->price_type === \App\Modules\Marketplace\Models\MarketplaceListing::PRICE_FREE)
                    Free
                @elseif ($listing->price_type === \App\Modules\Marketplace\Models\MarketplaceListing::PRICE_CONTACT || $listing->price === null)
                    Contact
                @else
                    {{ number_format($listing->price) }}
                @endif
            </span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label($listing->currency) }} · {{ ucfirst($listing->listing_type) }}</span>
        </div>
    </div>

    <section class="panel">
        <div class="profile">
            <div class="profile-id">
                @if ($imageUrls->isNotEmpty())
                    <img class="thumb" src="{{ $imageUrls->first() }}" alt="">
                @endif
                <div>
                    <div class="profile-name">
                        {{ $listing->title }}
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
                        <span class="badge {{ $listing->listing_type === \App\Modules\Marketplace\Models\MarketplaceListing::TYPE_WANTED ? 'is-amber' : 'is-blue' }}">{{ ucfirst($listing->listing_type) }}</span>
                        @if ($listing->is_featured)
                            <span class="badge is-violet">Featured</span>
                        @endif
                    </div>
                    <div class="profile-sub">{{ ucfirst(str_replace('_', ' ', $listing->category)) }}{{ $listing->location ? ' · '.$listing->location : '' }}</div>
                </div>
            </div>
            <div class="profile-actions">
                <a class="btn" href="{{ route('admin.marketplace.listings') }}">Back to listings</a>
                <form method="POST" action="{{ route('admin.marketplace.listings.status', $listing) }}">
                    @csrf
                    @if ($listing->status === \App\Modules\Marketplace\Models\MarketplaceListing::STATUS_PAUSED)
                        <input type="hidden" name="status" value="active">
                        <button class="btn" type="submit">Activate listing</button>
                    @else
                        <input type="hidden" name="status" value="paused">
                        <button class="btn" type="submit">Pause listing</button>
                    @endif
                </form>
                @if ($listing->status !== \App\Modules\Marketplace\Models\MarketplaceListing::STATUS_SOLD)
                    <form method="POST" action="{{ route('admin.marketplace.listings.status', $listing) }}">
                        @csrf
                        <input type="hidden" name="status" value="sold">
                        <button class="btn" type="submit">Mark sold</button>
                    </form>
                @endif
                <form method="POST" action="{{ route('admin.marketplace.listings.feature', $listing) }}">
                    @csrf
                    <button class="btn" type="submit">{{ $listing->is_featured ? 'Unfeature' : 'Feature' }}</button>
                </form>
                <form method="POST" action="{{ route('admin.marketplace.listings.destroy', $listing) }}" onsubmit="return confirm('Delete this listing, its images, offers and favourites?');">
                    @csrf
                    @method('DELETE')
                    <button class="btn btn-danger" type="submit">Delete</button>
                </form>
            </div>
        </div>

        <div class="detail-grid">
            <div>
                <div class="detail-label">Seller</div>
                <div class="detail-value">
                    @if ($listing->seller)
                        <a href="{{ route('admin.users.show', $listing->user_id) }}">{{ $listing->seller->displayName() }}</a>
                    @else
                        Deleted member
                    @endif
                </div>
            </div>
            <div>
                <div class="detail-label">Listing type</div>
                <div class="detail-value">{{ ucfirst($listing->listing_type) }}</div>
            </div>
            <div>
                <div class="detail-label">Category</div>
                <div class="detail-value">{{ ucfirst(str_replace('_', ' ', $listing->category)) }}</div>
            </div>
            <div>
                <div class="detail-label">Condition</div>
                <div class="detail-value">{{ $listing->condition ? ucfirst(str_replace('_', ' ', $listing->condition)) : '—' }}</div>
            </div>
            <div>
                <div class="detail-label">Price</div>
                <div class="detail-value">
                    @if ($listing->price_type === \App\Modules\Marketplace\Models\MarketplaceListing::PRICE_FREE)
                        Free
                    @elseif ($listing->price_type === \App\Modules\Marketplace\Models\MarketplaceListing::PRICE_CONTACT || $listing->price === null)
                        Contact seller
                    @else
                        {{ \App\Modules\Wallet\Support\Money::format($listing->price, $listing->currency) }}
                        @if ($listing->price_type === \App\Modules\Marketplace\Models\MarketplaceListing::PRICE_NEGOTIABLE)
                            <span class="badge is-gray tiny">Negotiable</span>
                        @endif
                    @endif
                </div>
            </div>
            <div>
                <div class="detail-label">Quantity</div>
                <div class="detail-value">{{ $listing->quantity === null ? '—' : number_format($listing->quantity) }}</div>
            </div>
            <div>
                <div class="detail-label">Brand / model</div>
                <div class="detail-value">{{ trim(($listing->brand ?? '').' '.($listing->model ?? '')) ?: '—' }}</div>
            </div>
            <div>
                <div class="detail-label">Location</div>
                <div class="detail-value">{{ $listing->location ?: '—' }}</div>
            </div>
            <div>
                <div class="detail-label">Delivery</div>
                <div class="detail-value">
                    @if (! empty($listing->delivery_options))
                        {{ collect($listing->delivery_options)->map(fn ($option) => ucfirst(str_replace('_', ' ', $option)))->implode(', ') }}
                    @else
                        —
                    @endif
                </div>
            </div>
            <div>
                <div class="detail-label">Contact</div>
                <div class="detail-value">{{ $listing->contact_phone ?: '—' }}{{ $listing->contact_email ? ' · '.$listing->contact_email : '' }}</div>
            </div>
            <div>
                <div class="detail-label">Engagement</div>
                <div class="detail-value">{{ number_format($listing->views_count) }} views · {{ number_format($listing->favorites_count) }} favourites · {{ number_format($listing->offers->count()) }} offers</div>
            </div>
            <div>
                <div class="detail-label">Expires</div>
                <div class="detail-value">{{ $listing->expires_at?->format('M j, Y H:i') ?? 'No deadline' }}</div>
            </div>
            <div>
                <div class="detail-label">Sold</div>
                <div class="detail-value">{{ $listing->sold_at?->format('M j, Y H:i') ?? '—' }}</div>
            </div>
            <div>
                <div class="detail-label">Slug</div>
                <div class="detail-value mono">{{ $listing->slug }}</div>
            </div>
        </div>
    </section>

    @if ($imageUrls->isNotEmpty())
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Images</h2>
                <span class="badge is-gray">{{ number_format($imageUrls->count()) }}</span>
            </div>
            <div class="panel-body">
                <div style="display:flex;flex-wrap:wrap;gap:12px;">
                    @foreach ($imageUrls as $url)
                        <a href="{{ $url }}" target="_blank" rel="noopener noreferrer">
                            <img class="thumb" style="width:132px;height:132px;flex:0 0 132px;" src="{{ $url }}" alt="">
                        </a>
                    @endforeach
                </div>
            </div>
        </section>
    @endif

    @if ($listing->isPrivate())
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">PointBid private mode</h2>
                <div class="profile-actions">
                    <a class="btn btn-sm" href="{{ route('admin.pointbid.auctions', ['q' => $listing->title]) }}">Auctions</a>
                    <a class="btn btn-sm" href="{{ route('admin.pointbid.deals', ['q' => $listing->title]) }}">Private deals</a>
                </div>
            </div>
            <div class="panel-body">
                <div class="detail-grid">
                    <div>
                        <div class="detail-label">Latest auction</div>
                        <div class="detail-value">
                            @if ($auction)
                                <a href="{{ route('admin.pointbid.auctions.show', $auction) }}">#{{ $auction->id }} · {{ ucfirst($auction->status) }}</a>
                                <div class="cell-sub">
                                    {{ $auction->current_bid === null ? 'No bids' : \App\Modules\Wallet\Support\Money::format((int) $auction->current_bid, $auction->currency) }}
                                    · {{ number_format((int) $auction->bids_count) }} bids
                                    @if ($auction->reserve_price !== null)
                                        · reserve {{ number_format((int) $auction->reserve_price) }}
                                    @endif
                                </div>
                            @else
                                No auction yet
                            @endif
                        </div>
                    </div>
                    <div>
                        <div class="detail-label">Private deal</div>
                        <div class="detail-value">
                            @if ($privateDeal)
                                <a href="{{ route('admin.pointbid.deals.show', $privateDeal) }}">#{{ $privateDeal->id }} · {{ str_replace('_', ' ', ucfirst($privateDeal->status)) }}</a>
                                <div class="cell-sub">{{ $privateDeal->final_price === null ? 'Price hidden' : \App\Modules\Wallet\Support\Money::format((int) $privateDeal->final_price, $privateDeal->currency) }}</div>
                            @else
                                No private deal yet
                            @endif
                        </div>
                    </div>
                    <div>
                        <div class="detail-label">Predictions</div>
                        <div class="detail-value">{{ number_format($predictionCount) }}</div>
                    </div>
                </div>
            </div>
        </section>
    @endif

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Description</h2>
        </div>
        <div class="panel-body">
            <p style="white-space: pre-wrap; margin: 0;">{{ $listing->description ?: 'No description.' }}</p>
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Offers</h2>
            <span class="badge is-gray">{{ number_format($listing->offers->count()) }}</span>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Buyer</th>
                        <th class="num">Amount</th>
                        <th>Message</th>
                        <th>Status</th>
                        <th>Received</th>
                        <th>Update</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($listing->offers as $offer)
                        <tr>
                            <td>
                                @if ($offer->buyer)
                                    <div class="cell-main"><a href="{{ route('admin.users.show', $offer->user_id) }}">{{ $offer->buyer->displayName() }}</a></div>
                                    <div class="cell-sub">{{ $offer->buyer->phone }}</div>
                                @else
                                    <span class="badge is-gray">Deleted member</span>
                                @endif
                            </td>
                            <td class="num">{{ \App\Modules\Wallet\Support\Money::format($offer->amount, $offer->currency) }}</td>
                            <td class="cell-sub">{{ \Illuminate\Support\Str::limit($offer->message, 120) ?: '—' }}</td>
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
                            <td class="cell-sub">{{ $offer->created_at?->format('M j, Y H:i') }}</td>
                            <td>
                                <form class="filters" method="POST" action="{{ route('admin.marketplace.offers.status', $offer) }}">
                                    @csrf
                                    <select class="select" name="status">
                                        @foreach (\App\Modules\Marketplace\Models\MarketplaceOffer::STATUSES as $option)
                                            <option value="{{ $option }}" @selected($offer->status === $option)>{{ ucfirst($option) }}</option>
                                        @endforeach
                                    </select>
                                    <button class="btn btn-sm" type="submit">Save</button>
                                </form>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="empty">No offers yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection
