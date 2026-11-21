@extends('admin.layouts.app')

@section('title', 'Trade inquiries')
@section('heading', 'Trade')
@section('subheading', 'Every buyer inquiry sent across offer and want listings')

@section('content')
    @include('admin.trades.partials.tabs')

    <div class="stat-grid">
        <div class="stat">
            <span class="stat-label">Inquiries</span>
            <span class="stat-value">{{ number_format($stats['total']) }}</span>
            <span class="stat-hint">All time</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Pending</span>
            <span class="stat-value">{{ number_format($stats['pending']) }}</span>
            <span class="stat-hint">Awaiting a seller reply</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Accepted</span>
            <span class="stat-value">{{ number_format($stats['accepted']) }}</span>
            <span class="stat-hint">Seller accepted the offer</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Declined</span>
            <span class="stat-value">{{ number_format($stats['declined']) }}</span>
            <span class="stat-hint">Seller turned it down</span>
        </div>
        <div class="stat is-gray">
            <span class="stat-label">Closed</span>
            <span class="stat-value">{{ number_format($stats['closed']) }}</span>
            <span class="stat-hint">Conversation wrapped up</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.trades.inquiries') }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search buyer, listing or message">
                <select class="select" name="status" onchange="this.form.submit()">
                    <option value="all" @selected($status === 'all')>All statuses</option>
                    @foreach (\App\Modules\Trade\Models\TradeInquiry::STATUSES as $option)
                        <option value="{{ $option }}" @selected($status === $option)>{{ ucfirst($option) }}</option>
                    @endforeach
                </select>
                @include('admin.partials.date-filter')
                <button class="btn" type="submit">Filter</button>
                @if ($search !== '' || $status !== 'all' || request('from') || request('to'))
                    <a class="btn btn-muted" href="{{ route('admin.trades.inquiries') }}">Reset</a>
                @endif
            </form>
            <span class="badge is-gray">{{ number_format($inquiries->total()) }} inquiries</span>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Listing</th>
                        <th>Buyer</th>
                        <th>Message</th>
                        <th class="num">Quantity</th>
                        <th class="num">Offer</th>
                        <th>Status</th>
                        <th>Received</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($inquiries as $inquiry)
                        <tr>
                            <td>
                                @if ($inquiry->listing)
                                    <div class="cell-main">
                                        <a href="{{ route('admin.trades.show', $inquiry->listing) }}">{{ $inquiry->listing->title }}</a>
                                    </div>
                                    <div class="cell-sub">{{ ucfirst($inquiry->listing->intent) }} · {{ ucfirst($inquiry->listing->category) }}</div>
                                @else
                                    <span class="badge is-gray">Deleted listing</span>
                                @endif
                            </td>
                            <td>
                                @if ($inquiry->buyer)
                                    <div class="cell-main">
                                        <a href="{{ route('admin.users.show', $inquiry->user_id) }}">{{ $inquiry->buyer->displayName() }}</a>
                                    </div>
                                    <div class="cell-sub mono">{{ $inquiry->buyer->phone }}</div>
                                @else
                                    <span class="badge is-gray">Deleted member</span>
                                @endif
                            </td>
                            <td class="cell-sub">{{ \Illuminate\Support\Str::limit($inquiry->message, 120) }}</td>
                            <td class="num">{{ $inquiry->quantity === null ? '—' : number_format($inquiry->quantity) }}</td>
                            <td class="num">
                                {{ $inquiry->offered_price === null ? '—' : number_format($inquiry->offered_price).' '.($inquiry->listing?->currency ?? '') }}
                            </td>
                            <td>
                                @php
                                    $inquiryBadge = match ($inquiry->status) {
                                        'accepted' => 'is-green',
                                        'declined' => 'is-red',
                                        'closed' => 'is-gray',
                                        default => 'is-amber',
                                    };
                                @endphp
                                <span class="badge {{ $inquiryBadge }}">{{ ucfirst($inquiry->status) }}</span>
                            </td>
                            <td class="cell-sub">{{ $inquiry->created_at?->format('M j, Y H:i') }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="empty">No inquiries match this filter.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $inquiries])
        </div>
    </section>
@endsection
