@extends('admin.layouts.app')

@section('title', 'Mingalarpar offers')
@section('heading', 'Mingalarpar')
@section('subheading', 'Discount offers published by partner merchants')

@section('content')
    @php
        $currency = \App\Modules\Wallet\Support\Money::label((string) config('mingalarpar.currency', 'MMK'));
    @endphp

    @include('admin.mingalarpar.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">Offers</span>
            <span class="stat-value">{{ number_format($stats['total']) }}</span>
            <span class="stat-hint">All offers on record</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Published</span>
            <span class="stat-value">{{ number_format($stats['published']) }}</span>
            <span class="stat-hint">Visible to cardholders</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Pending review</span>
            <span class="stat-value">{{ number_format($stats['pending']) }}</span>
            <span class="stat-hint">{{ number_format($stats['scheduled']) }} scheduled</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Featured</span>
            <span class="stat-value">{{ number_format($stats['featured']) }}</span>
            <span class="stat-hint">Highlighted in the catalogue</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.mingalarpar.offers') }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Offer title, terms or merchant">
                <select class="select" name="status" onchange="this.form.submit()">
                    <option value="all" @selected($status === 'all')>All statuses</option>
                    @foreach (\App\Modules\Mingalarpar\Models\MarketOffer::STATUSES as $option)
                        <option value="{{ $option }}" @selected($status === $option)>{{ ucfirst($option) }}</option>
                    @endforeach
                </select>
                <select class="select" name="category" onchange="this.form.submit()">
                    <option value="0">All categories</option>
                    @foreach ($categories as $category)
                        <option value="{{ $category->id }}" @selected($categoryId === $category->id)>{{ $category->name }}</option>
                    @endforeach
                </select>
                <select class="select" name="sort" onchange="this.form.submit()">
                    <option value="newest" @selected($sortKey === 'newest')>Newest first</option>
                    <option value="redemptions" @selected($sortKey === 'redemptions')>Most redeemed</option>
                    <option value="ending" @selected($sortKey === 'ending')>Ending soon</option>
                </select>
                <button class="btn" type="submit">Filter</button>
                @if ($search !== '' || $status !== 'all' || $categoryId > 0 || $sortKey !== 'newest')
                    <a class="btn btn-muted" href="{{ route('admin.mingalarpar.offers') }}">Reset</a>
                @endif
            </form>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Offer</th>
                        <th>Merchant</th>
                        <th>Category</th>
                        <th>Discount</th>
                        <th class="num">Min spend</th>
                        <th>Status</th>
                        <th class="num">Redemptions</th>
                        <th>Window</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($offers as $offer)
                        @php
                            $discount = match ($offer->discount_type) {
                                \App\Modules\Mingalarpar\Models\MarketOffer::DISCOUNT_PERCENT => $offer->discount_value.'%',
                                \App\Modules\Mingalarpar\Models\MarketOffer::DISCOUNT_FIXED => \App\Modules\Wallet\Support\Money::format((int) $offer->discount_value, $currency),
                                default => \Illuminate\Support\Str::headline((string) $offer->discount_type),
                            };
                        @endphp
                        <tr>
                            <td>
                                <a class="cell-main" href="{{ route('admin.mingalarpar.offers.show', $offer) }}">{{ $offer->title }}</a>
                                @if ($offer->is_featured)
                                    <span class="badge is-violet">Featured</span>
                                @endif
                                <div class="cell-sub mono">{{ $offer->slug }}</div>
                            </td>
                            <td>
                                <div class="cell-main">{{ $offer->merchant?->name ?? 'Deleted merchant' }}</div>
                                <div class="cell-sub">{{ ucfirst((string) $offer->merchant?->status) }}</div>
                            </td>
                            <td class="cell-sub">{{ $offer->category?->name ?? 'Uncategorised' }}</td>
                            <td>{{ $discount }}</td>
                            <td class="num">{{ number_format((int) $offer->min_spend) }}</td>
                            <td>
                                <span class="badge {{ match ($offer->status) {
                                    'published' => 'is-green',
                                    'pending' => 'is-amber',
                                    'scheduled' => 'is-blue',
                                    'suspended' => 'is-red',
                                    default => 'is-gray',
                                } }}">{{ ucfirst($offer->status) }}</span>
                                @if ($offer->review_note)
                                    <div class="cell-sub">{{ \Illuminate\Support\Str::limit($offer->review_note, 40) }}</div>
                                @endif
                            </td>
                            <td class="num">{{ number_format($offer->redemptions_count) }}</td>
                            <td class="cell-sub">
                                {{ $offer->starts_at?->format('M j, Y') ?? 'Anytime' }}
                                →
                                {{ $offer->ends_at?->format('M j, Y') ?? 'Open' }}
                            </td>
                            <td>
                                <div style="display:flex;gap:6px;flex-wrap:wrap;">
                                    <a class="btn btn-sm btn-muted" href="{{ route('admin.mingalarpar.offers.show', $offer) }}">Review</a>
                                    <form method="POST" action="{{ route('admin.mingalarpar.offers.feature', $offer) }}">
                                        @csrf
                                        <button class="btn btn-sm btn-muted" type="submit">{{ $offer->is_featured ? 'Unfeature' : 'Feature' }}</button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="9" class="empty">No offers match these filters.</td>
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
