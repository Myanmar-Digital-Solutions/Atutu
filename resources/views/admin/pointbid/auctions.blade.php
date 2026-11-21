@extends('admin.layouts.app')

@section('title', 'PointBid auctions')
@section('heading', 'PointBid')
@section('subheading', 'Ascending auctions and their bids')

@section('content')
    @include('admin.pointbid.partials.tabs')

    <div class="stat-grid">
        <div class="stat">
            <span class="stat-label">Auctions</span>
            <span class="stat-value">{{ number_format($stats['total']) }}</span>
            <span class="stat-hint">All time</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Open</span>
            <span class="stat-value">{{ number_format($stats['open']) }}</span>
            <span class="stat-hint">Accepting bids</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Awaiting confirmation</span>
            <span class="stat-value">{{ number_format($stats['closed']) }}</span>
            <span class="stat-hint">Winner and seller must confirm</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Settled</span>
            <span class="stat-value">{{ number_format($stats['settled']) }}</span>
            <span class="stat-hint">Confirmed sales</span>
        </div>
        <div class="stat is-gray">
            <span class="stat-label">Cancelled / voided</span>
            <span class="stat-value">{{ number_format($stats['cancelled'] + $stats['voided']) }}</span>
            <span class="stat-hint">No sale completed</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Bids</span>
            <span class="stat-value">{{ number_format($stats['bids']) }}</span>
            <span class="stat-hint">Across every auction</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.pointbid.auctions') }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search listing or seller">
                <select class="select" name="status" onchange="this.form.submit()">
                    <option value="all" @selected($status === 'all')>All statuses</option>
                    @foreach (\App\Modules\PointBid\Models\PointBidAuction::STATUSES as $option)
                        <option value="{{ $option }}" @selected($status === $option)>{{ ucfirst($option) }}</option>
                    @endforeach
                </select>
                @include('admin.partials.date-filter')
                <button class="btn" type="submit">Filter</button>
                @if ($search !== '' || $status !== 'all' || request('from') || request('to'))
                    <a class="btn btn-sm" href="{{ route('admin.pointbid.auctions') }}">Reset</a>
                @endif
            </form>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Auction</th>
                        <th>Listing</th>
                        <th>Seller</th>
                        <th class="num">Current bid</th>
                        <th class="num">Bids</th>
                        <th>Ends</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($auctions as $auction)
                        <tr>
                            <td>
                                <div class="cell-main"><a href="{{ route('admin.pointbid.auctions.show', $auction) }}">#{{ $auction->id }}</a></div>
                                <div class="cell-sub">
                                    Starts {{ \App\Modules\Wallet\Support\Money::format((int) $auction->starting_bid, $auction->currency) }}
                                    · +{{ number_format((int) $auction->min_increment) }}
                                </div>
                            </td>
                            <td class="cell-sub">
                                @if ($auction->listing)
                                    <a href="{{ route('admin.marketplace.listings.show', $auction->marketplace_listing_id) }}">{{ \Illuminate\Support\Str::limit($auction->listing->title, 40) }}</a>
                                @else
                                    Deleted listing
                                @endif
                            </td>
                            <td class="cell-sub">
                                @if ($auction->seller)
                                    <a href="{{ route('admin.users.show', $auction->seller_id) }}">{{ $auction->seller->displayName() }}</a>
                                @else
                                    Deleted seller
                                @endif
                            </td>
                            <td class="num">
                                {{ $auction->current_bid === null ? '—' : \App\Modules\Wallet\Support\Money::format((int) $auction->current_bid, $auction->currency) }}
                                @if ($auction->currentBid?->user)
                                    <div class="cell-sub">{{ $auction->currentBid->user->displayName() }}</div>
                                @endif
                            </td>
                            <td class="num">{{ number_format((int) $auction->bids_count) }}</td>
                            <td class="cell-sub">{{ $auction->ends_at?->format('M j, Y H:i') ?? '—' }}</td>
                            <td>
                                @php
                                    $badge = match ($auction->status) {
                                        \App\Modules\PointBid\Models\PointBidAuction::STATUS_OPEN => 'is-green',
                                        \App\Modules\PointBid\Models\PointBidAuction::STATUS_SETTLED => 'is-blue',
                                        \App\Modules\PointBid\Models\PointBidAuction::STATUS_CLOSED => 'is-amber',
                                        default => 'is-gray',
                                    };
                                @endphp
                                <span class="badge {{ $badge }}">{{ ucfirst($auction->status) }}</span>
                                @if ($auction->winner)
                                    <div class="cell-sub">won by {{ $auction->winner->displayName() }}</div>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="empty">No auctions match these filters.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @include('admin.partials.pagination', ['paginator' => $auctions])
    </section>
@endsection
