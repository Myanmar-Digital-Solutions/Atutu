@extends('admin.layouts.app')

@section('title', 'Payments')
@section('heading', 'Payments')
@section('subheading', 'Card, mobile wallet and wallet-funded charges')

@php
    $currency = config('atutu.payments.currency', 'ATT');
    $window = ['from' => $from->toDateString(), 'to' => $to->toDateString()];
@endphp

@section('content')
    @include('admin.payments.partials.tabs')

    @if ($hostedEnabled && $hostedMode === 'sandbox')
        <div class="flash is-error" role="alert">
            Hosted payments are in <strong>sandbox</strong> mode — Wave test money only, no real settlement.
            Switch <span class="mono">ATUTU_WAVE_MODE</span> / base URL to live before going public.
        </div>
    @elseif ($hostedEnabled && $hostedMode === 'live')
        <div class="flash" role="status">
            Hosted payments are in <strong>live</strong> mode — real Wave settlement is active.
        </div>
    @endif

    <section class="panel">
        <div class="panel-body">
            <form class="filters" method="GET" action="{{ route('admin.payments.index') }}">
                @include('admin.partials.date-filter')
                <button class="btn" type="submit">Apply</button>
                @foreach ($presets as $preset)
                    <a class="btn btn-muted" href="{{ route('admin.payments.index', $preset['query']) }}">{{ $preset['label'] }}</a>
                @endforeach
                @if (request('from') || request('to'))
                    <a class="btn btn-muted" href="{{ route('admin.payments.index') }}">Reset</a>
                @endif
                <span class="cell-sub">{{ $from->format('M j, Y') }} – {{ $to->format('M j, Y') }} · {{ number_format($days) }} days</span>
            </form>
        </div>
    </section>

    <div class="stat-grid">
        <div class="stat is-green">
            <span class="stat-label">Collected</span>
            <span class="stat-value">{{ \App\Modules\Wallet\Support\Money::format($stats['volume'], $currency) }}</span>
            <span class="stat-hint">
                @include('admin.payments.partials.growth', ['pct' => $deltas['volume']])
                vs previous {{ number_format($days) }} days
            </span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Payments</span>
            <span class="stat-value">{{ number_format($stats['payments']) }}</span>
            <span class="stat-hint">
                @include('admin.payments.partials.growth', ['pct' => $deltas['payments']])
                {{ number_format($stats['customers']) }} customers paid
            </span>
        </div>
        <div class="stat">
            <span class="stat-label">Success rate</span>
            <span class="stat-value">{{ number_format($stats['success_rate'], 1) }}%</span>
            <span class="stat-hint">{{ number_format($stats['succeeded_count']) }} of {{ number_format($stats['payments']) }} charges</span>
        </div>
        <div class="stat">
            <span class="stat-label">Average charge</span>
            <span class="stat-value">{{ \App\Modules\Wallet\Support\Money::format($stats['average'], $currency) }}</span>
            <span class="stat-hint">Per successful payment</span>
        </div>
        <a class="stat is-violet" href="{{ route('admin.payments.refunds', $window) }}">
            <span class="stat-label">Refunded</span>
            <span class="stat-value">{{ \App\Modules\Wallet\Support\Money::format($stats['refunded'], $currency) }}</span>
            <span class="stat-hint">
                @include('admin.payments.partials.growth', ['pct' => $deltas['refunded']])
                {{ number_format($stats['refunded_count']) }} refunds
            </span>
        </a>
        <a class="stat is-red" href="{{ route('admin.payments.transactions', array_merge($window, ['status' => 'failed'])) }}">
            <span class="stat-label">Failed</span>
            <span class="stat-value">{{ number_format($stats['failed_count']) }}</span>
            <span class="stat-hint">Declined by the gateway</span>
        </a>
        <a class="stat is-amber" href="{{ route('admin.payments.transactions', array_merge($window, ['status' => 'pending'])) }}">
            <span class="stat-label">Pending</span>
            <span class="stat-value">{{ number_format($stats['pending_count']) }}</span>
            <span class="stat-hint">Awaiting confirmation</span>
        </a>
    </div>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Payment count</h2>
                <a class="btn btn-sm" href="{{ route('admin.payments.export', request()->query()) }}">Export CSV</a>
            </div>
            <div class="panel-body">
                @include('admin.partials.chart', ['series' => $series, 'label' => 'Payments'])
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Volume trend</h2>
                <span class="badge is-gray">{{ \App\Modules\Wallet\Support\Money::label($currency) }}</span>
            </div>
            <div class="panel-body">
                @include('admin.partials.chart', ['series' => $volumeSeries, 'label' => 'Volume'])
            </div>
        </section>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Settlement health</h2>
            <a class="panel-link" href="{{ route('admin.webhooks.deliveries') }}">Delivery log</a>
        </div>
        <div class="panel-body">
            <div class="notice">
                @if ($settlements['stuck'] === 0 && $settlements['manual_refund'] === 0)
                    Every charge the gateway confirmed has reached the order, invoice or wallet it paid for.
                @else
                    <strong>{{ number_format($settlements['stuck']) }}</strong> confirmed {{ $settlements['stuck'] === 1 ? 'payment' : 'payments' }} ({{ \App\Modules\Wallet\Support\Money::format($settlements['stuck_amount'], $currency) }}) {{ $settlements['stuck'] === 1 ? 'has' : 'have' }} not reached the module it paid for.
                    @if ($settlements['manual_refund'] > 0)
                        {{ number_format($settlements['manual_refund']) }} {{ $settlements['manual_refund'] === 1 ? 'charge is' : 'charges are' }} marked for manual refund ({{ \App\Modules\Wallet\Support\Money::format($settlements['manual_refund_amount'], $currency) }}).
                    @endif
                @endif
            </div>
        </div>
        @if ($settlements['rows']->isNotEmpty())
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Payment</th>
                            <th>Member</th>
                            <th>Settles into</th>
                            <th class="num">Amount</th>
                            <th>Settlement</th>
                            <th>Why</th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($settlements['rows'] as $payment)
                            <tr>
                                <td>
                                    <div class="cell-main"><a href="{{ route('admin.payments.show', $payment) }}">#{{ $payment->id }}</a></div>
                                    <div class="cell-sub mono">{{ $payment->reference }}</div>
                                </td>
                                <td>
                                    <div class="cell-main"><a href="{{ route('admin.users.show', $payment->user_id) }}">{{ $payment->user?->displayName() ?? 'Deleted member' }}</a></div>
                                    <div class="cell-sub">{{ $payment->created_at?->diffForHumans() }}</div>
                                </td>
                                <td class="cell-sub">
                                    {{ $payment->settlement?->module ?? '—' }}
                                    <div class="cell-sub">{{ $payment->description ?: '—' }}</div>
                                </td>
                                <td class="num">{{ \App\Modules\Wallet\Support\Money::format($payment->amount, $payment->currency) }}</td>
                                <td>@include('admin.payments.partials.settlement-badge', ['settlement' => $payment->settlement])</td>
                                <td class="cell-sub">
                                    @if ($payment->settlement?->error)
                                        {{ Str::limit($payment->settlement->error, 70) }}
                                        <div class="cell-sub">{{ number_format($payment->settlement->attempts) }} {{ Str::plural('attempt', $payment->settlement->attempts) }}</div>
                                    @elseif (! $payment->settlement)
                                        No settlement row was written.
                                    @else
                                        Waiting for the module handler to run.
                                    @endif
                                </td>
                                <td>
                                    @if ($payment->settlement)
                                        <form method="POST" action="{{ route('admin.payments.settlements.retry', $payment->settlement) }}"
                                            onsubmit="return confirm('Re-run settlement for payment #{{ $payment->id }}?');">
                                            @csrf
                                            <button class="btn btn-sm" type="submit">Retry settlement</button>
                                        </form>
                                    @else
                                        <span class="cell-sub">Settle from the module</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Needs attention</h2>
                <a class="panel-link" href="{{ route('admin.approvals.index') }}">Approvals</a>
            </div>
            <div class="panel-body flush">
                <a class="list-row list-row-link" href="{{ route('admin.payments.topups') }}">
                    <div class="list-main">
                        <div class="cell-main">Manual top-ups awaiting review</div>
                        <div class="cell-sub">
                            {{ \App\Modules\Wallet\Support\Money::format($attention['topup_amount'], $currency) }} to credit
                            @if ($attention['topup_waiting'])
                                · oldest waiting {{ $attention['topup_waiting'] }}
                            @endif
                        </div>
                    </div>
                    <span class="badge {{ $attention['topups'] > 0 ? 'is-amber' : 'is-gray' }}">{{ number_format($attention['topups']) }}</span>
                </a>
                <a class="list-row list-row-link" href="{{ route('admin.payments.methods.index', ['status' => 'pending_review']) }}">
                    <div class="list-main">
                        <div class="cell-main">Payment methods awaiting review</div>
                        <div class="cell-sub">Bank and mobile wallet proof</div>
                    </div>
                    <span class="badge {{ $attention['methods'] > 0 ? 'is-amber' : 'is-gray' }}">{{ number_format($attention['methods']) }}</span>
                </a>
                <a class="list-row list-row-link" href="{{ route('admin.payments.transactions', array_merge($window, ['status' => 'failed'])) }}">
                    <div class="list-main">
                        <div class="cell-main">Failed charges in this window</div>
                        <div class="cell-sub">Declined or timed out at the gateway</div>
                    </div>
                    <span class="badge {{ $attention['failed_window'] > 0 ? 'is-red' : 'is-gray' }}">{{ number_format($attention['failed_window']) }}</span>
                </a>
                <a class="list-row list-row-link" href="{{ route('admin.payments.refunds', $window) }}">
                    <div class="list-main">
                        <div class="cell-main">Refunds in this window</div>
                        <div class="cell-sub">{{ \App\Modules\Wallet\Support\Money::format($attention['refunded_window_amount'], $currency) }} returned</div>
                    </div>
                    <span class="badge {{ $attention['refunded_window'] > 0 ? 'is-violet' : 'is-gray' }}">{{ number_format($attention['refunded_window']) }}</span>
                </a>
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Gateway mix</h2>
                <a class="panel-link" href="{{ route('admin.payments.gateways', $window) }}">Gateway detail</a>
            </div>
            <div class="panel-body">
                @include('admin.partials.bar-list', ['items' => $gatewayItems])
            </div>
        </section>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Recent payments</h2>
            <a class="btn btn-sm" href="{{ route('admin.payments.transactions') }}">All transactions</a>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Payment</th>
                        <th>Member</th>
                        <th>What it paid for</th>
                        <th>Method</th>
                        <th class="num">Amount</th>
                        <th>Status</th>
                        <th>Settlement</th>
                        <th>Gateway</th>
                        <th>Paid</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($recentPayments as $payment)
                        <tr data-href="{{ route('admin.payments.show', $payment) }}">
                            <td>
                                <div class="cell-main"><a href="{{ route('admin.payments.show', $payment) }}">#{{ $payment->id }}</a></div>
                                <div class="cell-sub mono">{{ $payment->reference }}</div>
                            </td>
                            <td>
                                <div class="cell-main"><a href="{{ route('admin.users.show', $payment->user_id) }}">{{ $payment->user?->displayName() ?? 'Deleted member' }}</a></div>
                                <div class="cell-sub mono">{{ $payment->user?->phone }}</div>
                            </td>
                            <td class="cell-sub">{{ $payment->description ?: '—' }}</td>
                            <td class="cell-sub">{{ $payment->paymentMethod?->label() ?? 'Wallet balance' }}</td>
                            <td class="num">{{ \App\Modules\Wallet\Support\Money::format($payment->amount, $payment->currency) }}</td>
                            <td>@include('admin.payments.partials.status-badge', ['status' => $payment->status])</td>
                            <td>@include('admin.payments.partials.settlement-badge', ['settlement' => $payment->settlement])</td>
                            <td class="cell-sub mono">{{ $payment->gateway }}</td>
                            <td class="cell-sub">{{ $payment->paid_at?->format('M j, Y H:i') ?? $payment->created_at?->diffForHumans() }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="9" class="empty">No payments recorded yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection
