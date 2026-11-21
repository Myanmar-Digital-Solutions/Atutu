@extends('admin.layouts.app')

@section('title', 'Mingalarpar redemptions')
@section('heading', 'Mingalarpar')
@section('subheading', 'Every card discount claimed at a partner merchant')

@section('content')
    @php($currency = \App\Modules\Wallet\Support\Money::label((string) config('mingalarpar.currency', 'MMK')))

    @include('admin.mingalarpar.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">Redemptions</span>
            <span class="stat-value">{{ number_format($stats['total']) }}</span>
            <span class="stat-hint">All claims on record</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Completed</span>
            <span class="stat-value">{{ number_format($stats['completed']) }}</span>
            <span class="stat-hint">Validated at the counter</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Open codes</span>
            <span class="stat-value">{{ number_format($stats['active']) }}</span>
            <span class="stat-hint">Awaiting validation</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Bill review</span>
            <span class="stat-value">{{ number_format($stats['pending']) }}</span>
            <span class="stat-hint">Waiting for approval</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Card savings</span>
            <span class="stat-value">{{ number_format($stats['savings']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label($currency) }} · avg {{ number_format($stats['average']) }} per redemption</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.mingalarpar.redemptions') }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Reference, cardholder, merchant or offer">
                <select class="select" name="status" onchange="this.form.submit()">
                    <option value="all" @selected($status === 'all')>All statuses</option>
                    @foreach (\App\Modules\Mingalarpar\Models\MarketRedemption::STATUSES as $option)
                        <option value="{{ $option }}" @selected($status === $option)>{{ ucfirst($option) }}</option>
                    @endforeach
                </select>
                <select class="select" name="sort" onchange="this.form.submit()">
                    <option value="newest" @selected($sortKey === 'newest')>Newest first</option>
                    <option value="savings" @selected($sortKey === 'savings')>Largest discount</option>
                    <option value="bill" @selected($sortKey === 'bill')>Largest bill</option>
                </select>
                @include('admin.partials.date-filter')
                <button class="btn" type="submit">Filter</button>
                @if ($search !== '' || $status !== 'all' || $sortKey !== 'newest' || request('from') || request('to'))
                    <a class="btn btn-muted" href="{{ route('admin.mingalarpar.redemptions') }}">Reset</a>
                @endif
                <a class="btn btn-muted" href="{{ route('admin.mingalarpar.redemptions.export', request()->only(['q', 'status', 'from', 'to'])) }}">Export CSV</a>
            </form>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Reference</th>
                        <th>Cardholder</th>
                        <th>Merchant</th>
                        <th>Offer</th>
                        <th class="num">Bill</th>
                        <th class="num">Discount</th>
                        <th class="num">Final</th>
                        <th>Status</th>
                        <th>Created</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($redemptions as $redemption)
                        <tr>
                            <td>
                                <a class="mono" href="{{ route('admin.mingalarpar.redemptions.show', $redemption) }}">{{ $redemption->reference }}</a>
                                <div class="cell-sub">{{ $redemption->tier_name }} tier</div>
                            </td>
                            <td>
                                <div class="cell-main">{{ $redemption->user?->displayName() ?? 'Deleted member' }}</div>
                                <div class="cell-sub mono">{{ $redemption->user?->phone }}</div>
                            </td>
                            <td class="cell-sub">
                                @if ($redemption->merchant)
                                    <a href="{{ route('admin.mingalarpar.merchants.show', $redemption->merchant) }}">{{ $redemption->merchant->name }}</a>
                                @else
                                    —
                                @endif
                            </td>
                            <td class="cell-sub">
                                @if ($redemption->offer)
                                    <a href="{{ route('admin.mingalarpar.offers.show', $redemption->offer) }}">{{ $redemption->offer->title }}</a>
                                @else
                                    —
                                @endif
                            </td>
                            <td class="num">{{ $redemption->bill_amount !== null ? number_format((int) $redemption->bill_amount) : '—' }}</td>
                            <td class="num">{{ number_format((int) $redemption->discount_amount) }}</td>
                            <td class="num">{{ $redemption->final_amount !== null ? number_format((int) $redemption->final_amount) : '—' }}</td>
                            <td>
                                <span class="badge {{ match ($redemption->status) {
                                    'completed' => 'is-green',
                                    'active' => 'is-blue',
                                    'pending' => 'is-amber',
                                    'voided' => 'is-red',
                                    default => 'is-gray',
                                } }}">{{ ucfirst($redemption->status) }}</span>
                                @if ($redemption->void_reason)
                                    <div class="cell-sub">{{ \Illuminate\Support\Str::limit($redemption->void_reason, 40) }}</div>
                                @endif
                            </td>
                            <td class="cell-sub">
                                {{ $redemption->created_at?->format('M j, Y H:i') }}
                                @if ($redemption->completed_at)
                                    <div class="cell-sub">Done {{ $redemption->completed_at->format('M j, H:i') }}</div>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="9" class="empty">No redemptions match these filters.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $redemptions])
        </div>
    </section>
@endsection
