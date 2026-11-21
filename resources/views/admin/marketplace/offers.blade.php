@extends('admin.layouts.app')

@section('title', 'Marketplace offers')
@section('heading', 'Marketplace')
@section('subheading', 'Every bid sent to a marketplace listing')

@section('content')
    @include('admin.marketplace.partials.tabs')

    <div class="stat-grid">
        <div class="stat">
            <span class="stat-label">Offers</span>
            <span class="stat-value">{{ number_format($stats['total']) }}</span>
            <span class="stat-hint">All time</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Pending</span>
            <span class="stat-value">{{ number_format($stats['pending']) }}</span>
            <span class="stat-hint">Awaiting a decision</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Accepted</span>
            <span class="stat-value">{{ number_format($stats['accepted']) }}</span>
            <span class="stat-hint">{{ number_format($stats['value']) }} in accepted offers</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Declined</span>
            <span class="stat-value">{{ number_format($stats['declined']) }}</span>
            <span class="stat-hint">{{ number_format($stats['withdrawn']) }} withdrawn</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.marketplace.offers') }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search buyer, listing or message">
                <select class="select" name="status" onchange="this.form.submit()">
                    <option value="all" @selected($status === 'all')>All statuses</option>
                    @foreach (\App\Modules\Marketplace\Models\MarketplaceOffer::STATUSES as $option)
                        <option value="{{ $option }}" @selected($status === $option)>{{ ucfirst($option) }}</option>
                    @endforeach
                </select>
                @include('admin.partials.date-filter')
                <button class="btn" type="submit">Filter</button>
                @if ($search !== '' || $status !== 'all' || request('from') || request('to'))
                    <a class="btn btn-muted" href="{{ route('admin.marketplace.offers') }}">Reset</a>
                @endif
            </form>
            <div class="profile-actions">
                <span class="badge is-gray">{{ number_format($offers->total()) }} offers</span>
                <a class="btn btn-sm" href="{{ route('admin.marketplace.offers.export', request()->query()) }}">Export CSV</a>
            </div>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Buyer</th>
                        <th>Listing</th>
                        <th class="num">Amount</th>
                        <th>Message</th>
                        <th>Status</th>
                        <th>Received</th>
                        <th>Update</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($offers as $offer)
                        <tr>
                            <td>
                                @if ($offer->buyer)
                                    <div class="cell-main"><a href="{{ route('admin.users.show', $offer->user_id) }}">{{ $offer->buyer->displayName() }}</a></div>
                                    <div class="cell-sub">{{ $offer->buyer->phone }}</div>
                                @else
                                    <span class="badge is-gray">Deleted member</span>
                                @endif
                            </td>
                            <td>
                                @if ($offer->listing)
                                    <div class="cell-main"><a href="{{ route('admin.marketplace.listings.show', $offer->marketplace_listing_id) }}">{{ $offer->listing->title }}</a></div>
                                    <div class="cell-sub">{{ $offer->listing->seller?->displayName() ?? 'Deleted seller' }}</div>
                                @else
                                    <span class="badge is-gray">Deleted listing</span>
                                @endif
                            </td>
                            <td class="num">{{ \App\Modules\Wallet\Support\Money::format($offer->amount, $offer->currency) }}</td>
                            <td class="cell-sub">{{ \Illuminate\Support\Str::limit($offer->message, 100) ?: '—' }}</td>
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
                            <td colspan="7" class="empty">No offers match this filter.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $offers])
        </div>
    </section>
@endsection
