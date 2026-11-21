@extends('admin.layouts.app')

@section('title', 'Payment gateways')
@section('heading', 'Payments')
@section('subheading', 'Performance by payment gateway for the selected window')

@section('content')
    @include('admin.payments.partials.tabs')

    <section class="panel">
        <div class="panel-body">
            <form class="filters" method="GET" action="{{ route('admin.payments.gateways') }}">
                @include('admin.partials.date-filter')
                <button class="btn" type="submit">Apply</button>
                @if (request('from') || request('to'))
                    <a class="btn btn-muted" href="{{ route('admin.payments.gateways') }}">All time</a>
                @endif
                <span class="cell-sub">Showing payments created in this window</span>
            </form>
        </div>
    </section>

    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">Gateways in use</span>
            <span class="stat-value">{{ number_format($stats['gateways']) }}</span>
            <span class="stat-hint">With payments in window</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Collected</span>
            <span class="stat-value">{{ number_format($stats['volume']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label(config('atutu.payments.currency', 'ATT')) }} succeeded</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Refunded</span>
            <span class="stat-value">{{ number_format($stats['refunded']) }}</span>
            <span class="stat-hint">Returned to customers</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Pending</span>
            <span class="stat-value">{{ number_format($stats['pending']) }}</span>
            <span class="stat-hint">Awaiting confirmation</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Collected volume by gateway</h2>
            <span class="badge is-gray">{{ \App\Modules\Wallet\Support\Money::label(config('atutu.payments.currency', 'ATT')) }}</span>
        </div>
        <div class="panel-body">
            @include('admin.partials.bar-list', ['items' => $items])
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Gateway breakdown</h2>
            <span class="badge is-gray">{{ number_format($rows->sum('payments_count')) }} payments</span>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Gateway</th>
                        <th class="num">Payments</th>
                        <th class="num">Succeeded</th>
                        <th class="num">Volume</th>
                        <th class="num">Refunded</th>
                        <th class="num">Failed</th>
                        <th class="num">Pending</th>
                        <th class="num">Success rate</th>
                        <th>Last payment</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($rows as $row)
                        @php
                            $successRate = $row->payments_count > 0 ? $row->succeeded_count / $row->payments_count * 100 : 0;
                        @endphp
                        <tr>
                            <td class="mono">{{ $row->gateway }}</td>
                            <td class="num">{{ number_format($row->payments_count) }}</td>
                            <td class="num">{{ number_format($row->succeeded_count) }}</td>
                            <td class="num">{{ number_format($row->succeeded_volume) }}</td>
                            <td class="num">{{ number_format($row->refunded_volume) }}</td>
                            <td class="num">{{ number_format($row->failed_count) }}</td>
                            <td class="num">{{ number_format($row->pending_count) }}</td>
                            <td class="num">
                                <span class="badge {{ $successRate >= 80 ? 'is-green' : ($successRate >= 50 ? 'is-amber' : 'is-red') }}">
                                    {{ number_format($successRate, 1) }}%
                                </span>
                            </td>
                            <td class="cell-sub">
                                @if ($row->last_seen_at)
                                    {{ \Illuminate\Support\Carbon::parse($row->last_seen_at)->format('M j, Y H:i') }}
                                @else
                                    —
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="9" class="empty">No gateway activity in this window.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection
