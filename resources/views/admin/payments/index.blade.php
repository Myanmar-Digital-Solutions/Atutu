@extends('admin.layouts.app')

@section('title', 'Payments')
@section('heading', 'Payments')
@section('subheading', 'Card, mobile wallet and wallet-funded charges')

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

    <div class="stat-grid">
        <div class="stat is-green">
            <span class="stat-label">Succeeded volume</span>
            <span class="stat-value">{{ number_format($stats['succeeded']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label(config('atutu.payments.currency', 'ATT')) }} collected</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Refunded volume</span>
            <span class="stat-value">{{ number_format($stats['refunded']) }}</span>
            <span class="stat-hint">Returned to customers</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Failed payments</span>
            <span class="stat-value">{{ number_format($stats['failed']) }}</span>
            <span class="stat-hint">Declined by the gateway</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Pending</span>
            <span class="stat-value">{{ number_format($stats['pending']) }}</span>
            <span class="stat-hint">Awaiting confirmation</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Collected today</span>
            <span class="stat-value">{{ number_format($stats['today']) }}</span>
            <span class="stat-hint">All statuses since midnight</span>
        </div>
        <div class="stat">
            <span class="stat-label">Average success</span>
            <span class="stat-value">{{ number_format($stats['avg']) }}</span>
            <span class="stat-hint">Per successful payment</span>
        </div>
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
                <span class="badge is-gray">{{ \App\Modules\Wallet\Support\Money::label(config('atutu.payments.currency', 'ATT')) }}</span>
            </div>
            <div class="panel-body">
                @include('admin.partials.chart', ['series' => $volumeSeries, 'label' => 'Volume'])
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
                        <th>Method</th>
                        <th class="num">Amount</th>
                        <th>Status</th>
                        <th>Gateway</th>
                        <th>Created</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($recentPayments as $payment)
                        <tr>
                            <td>
                                <div class="cell-main"><a href="{{ route('admin.payments.show', $payment) }}">#{{ $payment->id }}</a></div>
                                <div class="cell-sub">{{ $payment->description ?: '—' }}</div>
                            </td>
                            <td>
                                <div class="cell-main"><a href="{{ route('admin.users.show', $payment->user_id) }}">{{ $payment->user?->displayName() ?? 'Deleted member' }}</a></div>
                                <div class="cell-sub mono">{{ $payment->user?->phone }}</div>
                            </td>
                            <td class="cell-sub">{{ $payment->paymentMethod?->label() ?? 'Wallet balance' }}</td>
                            <td class="num">{{ \App\Modules\Wallet\Support\Money::format($payment->amount, $payment->currency) }}</td>
                            <td>@include('admin.payments.partials.status-badge', ['status' => $payment->status])</td>
                            <td class="cell-sub mono">{{ $payment->gateway }}</td>
                            <td class="cell-sub">{{ $payment->created_at?->format('M j, Y H:i') }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="empty">No payments recorded yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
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
                        <div class="cell-sub">{{ \App\Modules\Wallet\Support\Money::format($attention['topup_amount'], config('atutu.payments.currency', 'ATT')) }} to credit</div>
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
                <a class="list-row list-row-link" href="{{ route('admin.payments.refunds') }}">
                    <div class="list-main">
                        <div class="cell-main">Refunds in the last 30 days</div>
                        <div class="cell-sub">{{ \App\Modules\Wallet\Support\Money::format($attention['refunded_30d_amount'], config('atutu.payments.currency', 'ATT')) }} returned</div>
                    </div>
                    <span class="badge {{ $attention['refunded_30d'] > 0 ? 'is-violet' : 'is-gray' }}">{{ number_format($attention['refunded_30d']) }}</span>
                </a>
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Gateway mix</h2>
                <a class="panel-link" href="{{ route('admin.payments.gateways') }}">Gateway detail</a>
            </div>
            <div class="panel-body">
                @include('admin.partials.bar-list', ['items' => $gatewayItems])
            </div>
        </section>
    </div>
@endsection
