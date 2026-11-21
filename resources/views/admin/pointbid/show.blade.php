@extends('admin.layouts.app')

@section('title', 'Auction #'.$auction->id)
@section('heading', 'PointBid')
@section('subheading', ($auction->listing?->title ?? 'Deleted listing').' · '.($auction->seller?->displayName() ?? 'Deleted seller'))

@section('content')
    @include('admin.pointbid.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">Current bid</span>
            <span class="stat-value">{{ $auction->current_bid === null ? '—' : number_format((int) $auction->current_bid) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label($auction->currency) }} · {{ number_format((int) $auction->bids_count) }} bids</span>
        </div>
        <div class="stat">
            <span class="stat-label">Starting bid</span>
            <span class="stat-value">{{ number_format((int) $auction->starting_bid) }}</span>
            <span class="stat-hint">Increment {{ number_format((int) $auction->min_increment) }}</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Reserve</span>
            <span class="stat-value">{{ $auction->reserve_price === null ? 'None' : number_format((int) $auction->reserve_price) }}</span>
            <span class="stat-hint">{{ $auction->reserve_price === null ? 'Highest bid wins' : ($auction->reserveMet() ? 'Met' : 'Not met') }}</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Extensions</span>
            <span class="stat-value">{{ number_format((int) $auction->extension_count) }}</span>
            <span class="stat-hint">Anti-snipe</span>
        </div>
    </div>

    <section class="panel">
        <div class="profile">
            <div class="profile-id">
                <div>
                    <div class="profile-name">
                        Auction #{{ $auction->id }}
                        @php
                            $statusBadge = match ($auction->status) {
                                \App\Modules\PointBid\Models\PointBidAuction::STATUS_OPEN => 'is-green',
                                \App\Modules\PointBid\Models\PointBidAuction::STATUS_SETTLED => 'is-blue',
                                \App\Modules\PointBid\Models\PointBidAuction::STATUS_CLOSED => 'is-amber',
                                default => 'is-gray',
                            };
                        @endphp
                        <span class="badge {{ $statusBadge }}">{{ ucfirst($auction->status) }}</span>
                        @if ($auction->close_reason)
                            <span class="badge is-gray tiny">{{ str_replace('_', ' ', $auction->close_reason) }}</span>
                        @endif
                    </div>
                    <div class="profile-sub">
                        @if ($auction->listing)
                            <a href="{{ route('admin.marketplace.listings.show', $auction->marketplace_listing_id) }}">{{ $auction->listing->title }}</a>
                        @else
                            Listing deleted
                        @endif
                    </div>
                </div>
            </div>
            <div class="profile-actions">
                <a class="btn" href="{{ route('admin.pointbid.auctions') }}">Back to auctions</a>
                @if ($auction->transaction)
                    <a class="btn" href="{{ route('admin.pointbid.deals.show', $auction->transaction) }}">Private deal #{{ $auction->transaction->id }}</a>
                @endif
                @if ($auction->status === \App\Modules\PointBid\Models\PointBidAuction::STATUS_OPEN)
                    <form method="POST" action="{{ route('admin.pointbid.auctions.cancel', $auction) }}" onsubmit="return confirm('Cancel this auction and void every active bid?');">
                        @csrf
                        <button class="btn btn-danger" type="submit">Cancel auction</button>
                    </form>
                @endif
            </div>
        </div>

        <div class="detail-grid">
            <div>
                <div class="detail-label">Seller</div>
                <div class="detail-value">
                    @if ($auction->seller)
                        <a href="{{ route('admin.users.show', $auction->seller_id) }}">{{ $auction->seller->displayName() }}</a>
                    @else
                        Deleted member
                    @endif
                </div>
            </div>
            <div>
                <div class="detail-label">Winner</div>
                <div class="detail-value">
                    @if ($auction->winner)
                        <a href="{{ route('admin.users.show', $auction->winner_id) }}">{{ $auction->winner->displayName() }}</a>
                    @else
                        —
                    @endif
                </div>
            </div>
            <div>
                <div class="detail-label">Winning bid</div>
                <div class="detail-value">{{ $auction->winning_bid_id === null ? '—' : '#'.$auction->winning_bid_id }}</div>
            </div>
            <div>
                <div class="detail-label">Starts</div>
                <div class="detail-value">{{ $auction->starts_at?->format('M j, Y H:i') ?? 'Immediately' }}</div>
            </div>
            <div>
                <div class="detail-label">Ends</div>
                <div class="detail-value">{{ $auction->ends_at?->format('M j, Y H:i') ?? '—' }}</div>
            </div>
            <div>
                <div class="detail-label">Closed</div>
                <div class="detail-value">{{ $auction->closed_at?->format('M j, Y H:i') ?? '—' }}</div>
            </div>
            <div>
                <div class="detail-label">Settled</div>
                <div class="detail-value">{{ $auction->settled_at?->format('M j, Y H:i') ?? '—' }}</div>
            </div>
            <div>
                <div class="detail-label">Final price</div>
                <div class="detail-value">
                    {{ $auction->transaction?->final_price === null ? '—' : \App\Modules\Wallet\Support\Money::format((int) $auction->transaction->final_price, $auction->currency) }}
                </div>
            </div>
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Bids</h2>
            <span class="badge is-gray">{{ number_format($auction->bids->count()) }}</span>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Bidder</th>
                        <th class="num">Amount</th>
                        <th>Status</th>
                        <th>Placed</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($auction->bids->sortByDesc('id') as $bid)
                        <tr>
                            <td>
                                @if ($bid->user)
                                    <div class="cell-main"><a href="{{ route('admin.users.show', $bid->user_id) }}">{{ $bid->user->displayName() }}</a></div>
                                    <div class="cell-sub">{{ $bid->user->phone }}</div>
                                @else
                                    <span class="badge is-gray">Deleted member</span>
                                @endif
                            </td>
                            <td class="num">{{ \App\Modules\Wallet\Support\Money::format((int) $bid->amount, $auction->currency) }}</td>
                            <td>
                                @php
                                    $bidBadge = match ($bid->status) {
                                        \App\Modules\PointBid\Models\PointBidAuctionBid::STATUS_WON => 'is-green',
                                        \App\Modules\PointBid\Models\PointBidAuctionBid::STATUS_ACTIVE => 'is-blue',
                                        \App\Modules\PointBid\Models\PointBidAuctionBid::STATUS_OUTBID => 'is-amber',
                                        default => 'is-gray',
                                    };
                                @endphp
                                <span class="badge {{ $bidBadge }}">{{ ucfirst($bid->status) }}</span>
                            </td>
                            <td class="cell-sub">{{ $bid->placed_at?->format('M j, Y H:i') ?? $bid->created_at?->format('M j, Y H:i') }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="4" class="empty">No bids placed.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection
