@extends('admin.layouts.app')

@section('title', 'Loyalty transactions')
@section('heading', 'Loyalty')
@section('subheading', 'Every point movement across the program')

@php
    $reasonLabels = [
        'earned' => 'Earned',
        'redeemed' => 'Redeemed',
        'refunded' => 'Refunded',
        'reversed' => 'Reversed',
        'adjustment' => 'Adjustment',
    ];
    $sourceLabels = [
        'order' => 'Order',
        'donation' => 'Donation',
        'membership' => 'Membership',
        'wallet_transfer' => 'Wallet transfer',
        'wallet_payment' => 'Wallet payment',
    ];
@endphp

@section('content')
    @include('admin.loyalty.partials.tabs')

    <div class="stat-grid">
        <div class="stat">
            <span class="stat-label">Entries</span>
            <span class="stat-value">{{ number_format($stats['entries']) }}</span>
            <span class="stat-hint">Matching this filter</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Points issued</span>
            <span class="stat-value">{{ number_format($stats['issued']) }}</span>
            <span class="stat-hint">Positive movements</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Points spent</span>
            <span class="stat-value">{{ number_format($stats['spent']) }}</span>
            <span class="stat-hint">Redeemed or reversed</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Net movement</span>
            <span class="stat-value">{{ $stats['net'] >= 0 ? '+' : '−' }}{{ number_format(abs($stats['net'])) }}</span>
            <span class="stat-hint">Issued minus spent</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.loyalty.transactions') }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search customer, note or entry #">
                <select class="select" name="reason" onchange="this.form.submit()">
                    <option value="all" @selected($reason === 'all')>All reasons</option>
                    @foreach ($reasonLabels as $value => $label)
                        <option value="{{ $value }}" @selected($reason === $value)>{{ $label }}</option>
                    @endforeach
                </select>
                <select class="select" name="source" onchange="this.form.submit()">
                    <option value="all" @selected($source === 'all')>All sources</option>
                    @foreach ($sourceLabels as $value => $label)
                        <option value="{{ $value }}" @selected($source === $value)>{{ $label }}</option>
                    @endforeach
                </select>
                <select class="select" name="sort" onchange="this.form.submit()">
                    <option value="newest" @selected($sort === 'newest')>Newest first</option>
                    <option value="oldest" @selected($sort === 'oldest')>Oldest first</option>
                    <option value="points" @selected($sort === 'points')>Highest points</option>
                </select>
                @include('admin.partials.date-filter')
                <button class="btn" type="submit">Filter</button>
                @if ($search !== '' || $reason !== 'all' || $source !== 'all' || request('from') || request('to'))
                    <a class="btn btn-muted" href="{{ route('admin.loyalty.transactions') }}">Reset</a>
                @endif
            </form>
            <a class="btn" href="{{ route('admin.loyalty.transactions.export', request()->query()) }}">Export CSV</a>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Entry</th>
                        <th>Customer</th>
                        <th class="num">Points</th>
                        <th class="num">Balance after</th>
                        <th>Reason</th>
                        <th>Source</th>
                        <th>Note</th>
                        <th>Date</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($transactions as $transaction)
                        <tr data-record="{{ route('admin.records.show', ['loyalty-transaction', $transaction->id]) }}">
                            <td class="mono">#{{ $transaction->id }}</td>
                            <td>
                                @if ($transaction->user)
                                    <a class="cell-main" href="{{ route('admin.loyalty.show', $transaction->user_id) }}">{{ $transaction->user->displayName() }}</a>
                                @else
                                    <div class="cell-main">Deleted member</div>
                                @endif
                                <div class="cell-sub mono">#{{ $transaction->user_id }}</div>
                            </td>
                            <td class="num">
                                <span class="badge {{ $transaction->points >= 0 ? 'is-green' : 'is-red' }}">
                                    {{ $transaction->points >= 0 ? '+' : '−' }}{{ number_format(abs($transaction->points)) }}
                                </span>
                            </td>
                            <td class="num">{{ number_format($transaction->balance_after) }}</td>
                            <td class="cell-sub">{{ $reasonLabels[$transaction->reason] ?? ucfirst((string) $transaction->reason) }}</td>
                            <td class="cell-sub">
                                {{ $sourceLabels[$transaction->source] ?? 'Manual' }}
                                @if ($transaction->source_id)
                                    <div class="mono">#{{ $transaction->source_id }}</div>
                                @endif
                            </td>
                            <td class="cell-sub">
                                @if ($transaction->order)
                                    <a href="{{ route('admin.shop.orders.show', $transaction->order) }}">{{ $transaction->order->number }}</a>
                                @endif
                                @if ($transaction->note)
                                    <div>{{ $transaction->note }}</div>
                                @endif
                                @if (! $transaction->order && ! $transaction->note)
                                    —
                                @endif
                            </td>
                            <td class="cell-sub">{{ $transaction->created_at?->format('M j, Y H:i') }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="empty">No transactions match these filters.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $transactions])
        </div>
    </section>
@endsection
