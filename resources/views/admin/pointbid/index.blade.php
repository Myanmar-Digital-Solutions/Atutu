@extends('admin.layouts.app')

@section('title', 'PointBid')
@section('heading', 'PointBid')
@section('subheading', 'Ascending auctions, private deals and win/loss streaks')

@section('content')
    @include('admin.pointbid.partials.tabs')

    <div class="stat-grid">
        <div class="stat">
            <span class="stat-label">Auctions</span>
            <span class="stat-value">{{ number_format($stats['auctions']) }}</span>
            <span class="stat-hint">{{ number_format($stats['open_auctions']) }} open now</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Bids</span>
            <span class="stat-value">{{ number_format($stats['bids']) }}</span>
            <span class="stat-hint">Across every auction</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Private deals</span>
            <span class="stat-value">{{ number_format($stats['deals']) }}</span>
            <span class="stat-hint">{{ number_format($stats['awaiting_deals']) }} awaiting confirmation</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Confirmed volume</span>
            <span class="stat-value">{{ number_format($stats['confirmed_volume']) }}</span>
            <span class="stat-hint">{{ number_format($stats['confirmed_deals']) }} closed sales</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Players</span>
            <span class="stat-value">{{ number_format($stats['players']) }}</span>
            <span class="stat-hint">{{ number_format($stats['events']) }} win/loss events</span>
        </div>
        <div class="stat is-gray">
            <span class="stat-label">Commission earned</span>
            <span class="stat-value">{{ number_format($stats['commission']) }}</span>
            <span class="stat-hint">Confirmed deals</span>
        </div>
    </div>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Bids per day</h2>
                <a class="btn btn-sm" href="{{ route('admin.pointbid.auctions') }}">All auctions</a>
            </div>
            <div class="panel-body">
                @include('admin.partials.chart', ['series' => $bidSeries, 'label' => 'PointBid auction bids'])
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Play events per day</h2>
                <a class="btn btn-sm" href="{{ route('admin.pointbid.leaderboard') }}">Leaderboard</a>
            </div>
            <div class="panel-body">
                @include('admin.partials.chart', ['series' => $eventSeries, 'label' => 'PointBid win/loss events'])
            </div>
        </section>
    </div>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Recent auctions</h2>
                <a class="btn btn-sm" href="{{ route('admin.pointbid.auctions') }}">View all</a>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Listing</th>
                            <th class="num">Bid</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($recentAuctions as $auction)
                            <tr>
                                <td>
                                    <div class="cell-main">
                                        <a href="{{ route('admin.pointbid.auctions.show', $auction) }}">#{{ $auction->id }}</a>
                                        {{ \Illuminate\Support\Str::limit($auction->listing?->title ?? 'Deleted listing', 42) }}
                                    </div>
                                    <div class="cell-sub">{{ $auction->seller?->displayName() ?? 'Deleted seller' }} · {{ number_format((int) $auction->bids_count) }} bids</div>
                                </td>
                                <td class="num">
                                    {{ $auction->current_bid === null ? '—' : \App\Modules\Wallet\Support\Money::format((int) $auction->current_bid, $auction->currency) }}
                                </td>
                                <td>
                                    @php
                                        $auctionBadge = match ($auction->status) {
                                            \App\Modules\PointBid\Models\PointBidAuction::STATUS_OPEN => 'is-green',
                                            \App\Modules\PointBid\Models\PointBidAuction::STATUS_SETTLED => 'is-blue',
                                            \App\Modules\PointBid\Models\PointBidAuction::STATUS_CANCELLED,
                                            \App\Modules\PointBid\Models\PointBidAuction::STATUS_VOIDED => 'is-gray',
                                            default => 'is-amber',
                                        };
                                    @endphp
                                    <span class="badge {{ $auctionBadge }}">{{ ucfirst($auction->status) }}</span>
                                    @if ($auction->status === \App\Modules\PointBid\Models\PointBidAuction::STATUS_OPEN)
                                        <div class="cell-sub">ends {{ $auction->ends_at?->format('M j, H:i') ?? '—' }}</div>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="3" class="empty">No auctions yet.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Recent private deals</h2>
                <a class="btn btn-sm" href="{{ route('admin.pointbid.deals') }}">View all</a>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Listing</th>
                            <th class="num">Price</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($recentDeals as $deal)
                            <tr>
                                <td>
                                    <div class="cell-main">
                                        <a href="{{ route('admin.pointbid.deals.show', $deal) }}">#{{ $deal->id }}</a>
                                        {{ \Illuminate\Support\Str::limit($deal->listing?->title ?? 'Deleted listing', 42) }}
                                    </div>
                                    <div class="cell-sub">
                                        {{ $deal->seller?->displayName() ?? 'Deleted seller' }}
                                        → {{ $deal->buyer?->displayName() ?? 'Deleted buyer' }}
                                    </div>
                                </td>
                                <td class="num">
                                    {{ $deal->final_price === null ? '—' : \App\Modules\Wallet\Support\Money::format((int) $deal->final_price, $deal->currency) }}
                                </td>
                                <td>
                                    @php
                                        $dealBadge = match ($deal->status) {
                                            \App\Modules\PointBid\Models\PointBidPrivateTransaction::STATUS_CONFIRMED => 'is-green',
                                            \App\Modules\PointBid\Models\PointBidPrivateTransaction::STATUS_AWAITING => 'is-amber',
                                            default => 'is-gray',
                                        };
                                    @endphp
                                    <span class="badge {{ $dealBadge }}">{{ str_replace('_', ' ', $deal->status) }}</span>
                                    @if ($deal->auction)
                                        <div class="cell-sub">via auction #{{ $deal->auction->id }}</div>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="3" class="empty">No private deals yet.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Top players</h2>
            <a class="btn btn-sm" href="{{ route('admin.pointbid.leaderboard') }}">Full leaderboard</a>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th class="num">#</th>
                        <th>Player</th>
                        <th class="num">Score</th>
                        <th class="num">W / L</th>
                        <th class="num">Streak</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($topPlayers as $stat)
                        <tr>
                            <td class="num">{{ $loop->iteration }}</td>
                            <td>
                                @if ($stat->user)
                                    <div class="cell-main"><a href="{{ route('admin.users.show', $stat->user_id) }}">{{ $stat->user->displayName() }}</a></div>
                                    <div class="cell-sub">{{ $stat->user->phone }}</div>
                                @else
                                    <span class="badge is-gray">Deleted member</span>
                                @endif
                            </td>
                            <td class="num">{{ number_format((int) $stat->score) }}</td>
                            <td class="num">{{ number_format((int) $stat->wins) }} / {{ number_format((int) $stat->losses) }}</td>
                            <td class="num">{{ number_format((int) $stat->current_streak) }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="empty">No plays recorded yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection
