@extends('admin.layouts.app')

@section('title', 'PointBid private deals')
@section('heading', 'PointBid')
@section('subheading', 'Dual-confirmation private sales from auctions and sealed offers')

@section('content')
    @include('admin.pointbid.partials.tabs')

    <div class="stat-grid">
        <div class="stat">
            <span class="stat-label">Deals</span>
            <span class="stat-value">{{ number_format($stats['total']) }}</span>
            <span class="stat-hint">All time</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Awaiting confirmation</span>
            <span class="stat-value">{{ number_format($stats[\App\Modules\PointBid\Models\PointBidPrivateTransaction::STATUS_AWAITING]) }}</span>
            <span class="stat-hint">Seller and buyer</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Confirmed</span>
            <span class="stat-value">{{ number_format($stats[\App\Modules\PointBid\Models\PointBidPrivateTransaction::STATUS_CONFIRMED]) }}</span>
            <span class="stat-hint">Completed sales</span>
        </div>
        <div class="stat is-gray">
            <span class="stat-label">Cancelled</span>
            <span class="stat-value">{{ number_format($stats[\App\Modules\PointBid\Models\PointBidPrivateTransaction::STATUS_CANCELLED]) }}</span>
            <span class="stat-hint">Listing reopened</span>
        </div>
        <div class="stat is-gray">
            <span class="stat-label">Expired</span>
            <span class="stat-value">{{ number_format($stats[\App\Modules\PointBid\Models\PointBidPrivateTransaction::STATUS_EXPIRED]) }}</span>
            <span class="stat-hint">No confirmation in time</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.pointbid.deals') }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search listing, seller or buyer">
                <select class="select" name="status" onchange="this.form.submit()">
                    <option value="all" @selected($status === 'all')>All statuses</option>
                    @foreach (\App\Modules\PointBid\Models\PointBidPrivateTransaction::STATUSES as $option)
                        <option value="{{ $option }}" @selected($status === $option)>{{ ucfirst(str_replace('_', ' ', $option)) }}</option>
                    @endforeach
                </select>
                @include('admin.partials.date-filter')
                <button class="btn" type="submit">Filter</button>
                @if ($search !== '' || $status !== 'all' || request('from') || request('to'))
                    <a class="btn btn-sm" href="{{ route('admin.pointbid.deals') }}">Reset</a>
                @endif
            </form>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Deal</th>
                        <th>Listing</th>
                        <th>Seller → buyer</th>
                        <th>Source</th>
                        <th class="num">Final price</th>
                        <th>Deadline</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($deals as $deal)
                        <tr>
                            <td>
                                <div class="cell-main"><a href="{{ route('admin.pointbid.deals.show', $deal) }}">#{{ $deal->id }}</a></div>
                                <div class="cell-sub">{{ $deal->created_at?->format('M j, Y H:i') }}</div>
                            </td>
                            <td class="cell-sub">
                                @if ($deal->listing)
                                    <a href="{{ route('admin.marketplace.listings.show', $deal->marketplace_listing_id) }}">{{ \Illuminate\Support\Str::limit($deal->listing->title, 36) }}</a>
                                @else
                                    Deleted listing
                                @endif
                            </td>
                            <td class="cell-sub">
                                {{ $deal->seller?->displayName() ?? 'Deleted seller' }}
                                → {{ $deal->buyer?->displayName() ?? 'Deleted buyer' }}
                            </td>
                            <td class="cell-sub">
                                @if ($deal->auction)
                                    <a href="{{ route('admin.pointbid.auctions.show', $deal->auction) }}">Auction #{{ $deal->auction->id }}</a>
                                @elseif ($deal->offer)
                                    Sealed offer #{{ $deal->pointbid_private_offer_id }}
                                @else
                                    —
                                @endif
                            </td>
                            <td class="num">{{ $deal->final_price === null ? '—' : \App\Modules\Wallet\Support\Money::format((int) $deal->final_price, $deal->currency) }}</td>
                            <td class="cell-sub">{{ $deal->confirmation_deadline?->format('M j, H:i') ?? '—' }}</td>
                            <td>
                                @php
                                    $badge = match ($deal->status) {
                                        \App\Modules\PointBid\Models\PointBidPrivateTransaction::STATUS_CONFIRMED => 'is-green',
                                        \App\Modules\PointBid\Models\PointBidPrivateTransaction::STATUS_AWAITING => 'is-amber',
                                        default => 'is-gray',
                                    };
                                @endphp
                                <span class="badge {{ $badge }}">{{ str_replace('_', ' ', ucfirst($deal->status)) }}</span>
                                <div class="cell-sub">
                                    {{ $deal->seller_confirmed_at ? 'Seller ✓' : 'Seller pending' }}
                                    · {{ $deal->buyer_confirmed_at ? 'Buyer ✓' : 'Buyer pending' }}
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="empty">No private deals match these filters.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @include('admin.partials.pagination', ['paginator' => $deals])
    </section>
@endsection
