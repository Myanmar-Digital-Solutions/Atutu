@extends('admin.layouts.app')

@section('title', 'Market price reports')
@section('heading', 'Market prices · Price reports')
@section('subheading', 'Publish prices and review community contributions')

@section('content')
    @include('admin.market-prices.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-amber">
            <span class="stat-label">Pending review</span>
            <span class="stat-value">{{ number_format($stats['pending']) }}</span>
            <span class="stat-hint">Community reports waiting</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Approved</span>
            <span class="stat-value">{{ number_format($stats['approved']) }}</span>
            <span class="stat-hint">Live price entries</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Rejected</span>
            <span class="stat-value">{{ number_format($stats['rejected']) }}</span>
            <span class="stat-hint">Hidden from the app</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Community reports</span>
            <span class="stat-value">{{ number_format($stats['community']) }}</span>
            <span class="stat-hint">Submitted by members</span>
        </div>
    </div>

    <section class="panel" id="quote-form">
        <div class="panel-head">
            <div class="panel-heading">
                <h2 class="panel-title">Publish a price</h2>
                <span class="badge is-gray">Admin entry</span>
            </div>
        </div>
        <form method="POST" action="{{ route('admin.prices.quotes.store') }}">
            @csrf
            <div class="panel-body">
                <div class="form-grid">
                    <div class="field">
                        <label>Item</label>
                        <select class="select" name="item_id" required>
                            @php($selectedItem = (int) old('item_id'))
                            @foreach ($items as $item)
                                <option value="{{ $item->id }}" @selected($selectedItem === $item->id)>{{ $item->category?->name }} · {{ $item->name }} ({{ $item->unit }})</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="field">
                        <label>Region</label>
                        <select class="select" name="region" required>
                            @foreach ($regions as $region)
                                <option value="{{ $region['key'] }}" @selected(old('region', config('market_prices.default_region')) === $region['key'])>{{ $region['name'] }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="field">
                        <label>Price ({{ \App\Modules\Wallet\Support\Money::label($currency) }})</label>
                        <input class="input" type="number" name="price" value="{{ old('price') }}" min="1" step="1" required>
                        <span class="cell-sub">What a buyer pays out — the buy side.</span>
                    </div>
                    <div class="field">
                        <label>Sell price (optional)</label>
                        <input class="input" type="number" name="sell_price" value="{{ old('sell_price') }}" min="1" step="1" placeholder="Leave empty for single-priced items">
                        <span class="cell-sub">What the dealer sells at, when the item has two sides.</span>
                    </div>
                    <div class="field">
                        <label>Recorded on</label>
                        <input class="input" type="date" name="recorded_on" value="{{ old('recorded_on', now()->toDateString()) }}" max="{{ now()->toDateString() }}" required>
                    </div>
                    <div class="field">
                        <label>Reading clock (Myanmar time, optional)</label>
                        <input class="input" type="datetime-local" name="recorded_at" value="{{ old('recorded_at') }}" max="{{ now(config('market_prices.timezone', 'Asia/Yangon'))->format('Y-m-d\TH:i') }}">
                        <span class="cell-sub">Two readings on one day move the price twice — leave empty for a daily figure.</span>
                    </div>
                    <div class="field">
                        <label>Shop (optional)</label>
                        <input class="input" name="shop_name" value="{{ old('shop_name') }}" maxlength="120" placeholder="Market or shop name">
                    </div>
                    <div class="field">
                        <label>Latitude</label>
                        <input class="input" name="latitude" value="{{ old('latitude') }}" placeholder="16.8409">
                    </div>
                    <div class="field">
                        <label>Longitude</label>
                        <input class="input" name="longitude" value="{{ old('longitude') }}" placeholder="96.1735">
                    </div>
                    <div class="field">
                        <label>Note (optional)</label>
                        <input class="input" name="note" value="{{ old('note') }}" maxlength="255">
                    </div>
                </div>
            </div>
            <div class="panel-foot">
                <button class="btn" type="submit">Publish price</button>
            </div>
        </form>
    </section>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.prices.quotes') }}">
                <select class="select" name="status" onchange="this.form.submit()">
                    <option value="all" @selected($filters['status'] === 'all')>Any status</option>
                    <option value="pending" @selected($filters['status'] === 'pending')>Pending</option>
                    <option value="approved" @selected($filters['status'] === 'approved')>Approved</option>
                    <option value="rejected" @selected($filters['status'] === 'rejected')>Rejected</option>
                </select>
                <select class="select" name="source" onchange="this.form.submit()">
                    <option value="">Any source</option>
                    @foreach (config('market_prices.sources', []) as $sourceKey => $sourceLabel)
                        <option value="{{ $sourceKey }}" @selected($filters['source'] === $sourceKey)>{{ $sourceLabel }}</option>
                    @endforeach
                </select>
                <select class="select" name="region" onchange="this.form.submit()">
                    <option value="">All regions</option>
                    @foreach ($regions as $region)
                        <option value="{{ $region['key'] }}" @selected($filters['region'] === $region['key'])>{{ $region['name'] }}</option>
                    @endforeach
                </select>
                <select class="select" name="item" onchange="this.form.submit()">
                    <option value="">All items</option>
                    @foreach ($items as $item)
                        <option value="{{ $item->id }}" @selected((string) $filters['item'] === (string) $item->id)>{{ $item->name }}</option>
                    @endforeach
                </select>
                <input class="input" type="search" name="q" value="{{ $filters['q'] }}" placeholder="Search shop">
                @include('admin.partials.date-filter')
                <button class="btn" type="submit">Filter</button>
                @if ($filters['status'] !== 'all' || $filters['source'] !== '' || $filters['region'] !== '' || $filters['item'] !== '' || $filters['q'] !== '' || $filters['from'] !== '' || $filters['to'] !== '')
                    <a class="btn btn-muted" href="{{ route('admin.prices.quotes') }}">Reset</a>
                @endif
            </form>
            <div style="display:flex;gap:8px;align-items:center;">
                <a class="btn btn-sm" href="{{ route('admin.prices.quotes.export', request()->query()) }}">Export CSV</a>
                <span class="badge is-gray">{{ number_format($quotes->total()) }} entries</span>
            </div>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Recorded</th>
                        <th>Item</th>
                        <th>Region</th>
                        <th>Price</th>
                        <th>Sell</th>
                        <th>Shop</th>
                        <th>Source</th>
                        <th>Status</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($quotes as $quote)
                        <tr>
                            <td>
                                <div class="cell-main">{{ $quote->recorded_on?->format('j M Y') }}</div>
                                <div class="cell-sub">@if ($quote->recorded_at){{ $quote->readingAt()?->format('H:i') }} MT @else {{ $quote->created_at?->format('H:i') }} @endif</div>
                            </td>
                            <td>
                                <div class="cell-main">{{ $quote->item?->name }}</div>
                                <div class="cell-sub">{{ $quote->item?->category?->name }} · per {{ $quote->item?->unit }}</div>
                            </td>
                            <td>{{ collect($regions)->firstWhere('key', $quote->region)['name'] ?? $quote->region }}</td>
                            @php($rowCurrency = $quote->item?->priceCurrency() ?? $currency)
                            <td>{{ \App\Modules\Wallet\Support\Money::format($quote->price, $rowCurrency) }}</td>
                            <td>{{ $quote->sell_price === null ? '—' : \App\Modules\Wallet\Support\Money::format($quote->sell_price, $rowCurrency) }}</td>
                            <td>
                                <div class="cell-main">{{ $quote->shop_name ?: '—' }}</div>
                                @if ($quote->submitter)
                                    <div class="cell-sub">by {{ $quote->submitter->name }}</div>
                                @endif
                            </td>
                            <td><span class="badge is-gray">{{ $quote->sourceLabel() }}</span></td>
                            <td>
                                @if ($quote->status === \App\Modules\MarketPrices\Models\MarketPriceQuote::STATUS_PENDING)
                                    <span class="badge is-amber">Pending</span>
                                @elseif ($quote->status === \App\Modules\MarketPrices\Models\MarketPriceQuote::STATUS_APPROVED)
                                    <span class="badge is-green">Approved</span>
                                @else
                                    <span class="badge is-red">Rejected</span>
                                    @if ($quote->rejection_reason)
                                        <div class="cell-sub">{{ $quote->rejection_reason }}</div>
                                    @endif
                                @endif
                            </td>
                            <td class="row-actions">
                                @if ($quote->status === \App\Modules\MarketPrices\Models\MarketPriceQuote::STATUS_PENDING)
                                    <form method="POST" action="{{ route('admin.prices.quotes.approve', $quote) }}">
                                        @csrf
                                        <button class="btn btn-sm" type="submit">Approve</button>
                                    </form>
                                    <form method="POST" action="{{ route('admin.prices.quotes.reject', $quote) }}">
                                        @csrf
                                        <input type="hidden" name="reason" value="Rejected by admin">
                                        <button class="btn btn-sm btn-muted" type="submit">Reject</button>
                                    </form>
                                @endif
                                <form method="POST" action="{{ route('admin.prices.quotes.destroy', $quote) }}" onsubmit="return confirm('Delete this price entry?')">
                                    @csrf
                                    @method('DELETE')
                                    <button class="btn btn-sm btn-muted" type="submit">Delete</button>
                                </form>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="9" class="cell-sub">No price reports match the filters.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $quotes])
        </div>
    </section>
@endsection
