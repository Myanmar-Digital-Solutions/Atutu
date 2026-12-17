@extends('admin.layouts.app')

@section('title', 'Payment refunds')
@section('heading', 'Payments')
@section('subheading', 'Refunded charges and the amounts returned to customers')

@section('content')
    @include('admin.payments.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-violet">
            <span class="stat-label">Refunded payments</span>
            <span class="stat-value">{{ number_format($stats['count']) }}</span>
            <span class="stat-hint">All time</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Refunded volume</span>
            <span class="stat-value">{{ number_format($stats['amount']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label(config('atutu.payments.currency', 'ATT')) }} returned</span>
        </div>
        <div class="stat">
            <span class="stat-label">Refunded today</span>
            <span class="stat-value">{{ number_format($stats['today']) }}</span>
            <span class="stat-hint">Since midnight</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Refund rate</span>
            <span class="stat-value">{{ number_format($stats['rate'], 1) }}%</span>
            <span class="stat-hint">Of charged payments</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.payments.refunds') }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search reference, member or description">
                <select class="select" name="gateway" onchange="this.form.submit()">
                    <option value="all" @selected($gateway === 'all')>All gateways</option>
                    @foreach ($gateways as $option)
                        <option value="{{ $option }}" @selected($gateway === $option)>{{ ucfirst($option) }}</option>
                    @endforeach
                </select>
                @include('admin.partials.date-filter')
                <button class="btn" type="submit">Filter</button>
                @if ($search !== '' || $gateway !== 'all' || request('from') || request('to'))
                    <a class="btn btn-muted" href="{{ route('admin.payments.refunds') }}">Reset</a>
                @endif
            </form>
            <span class="badge is-gray">{{ number_format($refunds->total()) }} refunds</span>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Refund</th>
                        <th>Customer</th>
                        <th>Method</th>
                        <th class="num">Amount</th>
                        <th>Gateway</th>
                        <th>Refunded</th>
                        <th>Paid</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($refunds as $payment)
                        <tr data-href="{{ route('admin.payments.show', $payment) }}">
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
                            <td class="cell-sub mono">{{ $payment->gateway }}</td>
                            <td class="cell-sub">
                                {{ $payment->refunded_at?->format('M j, Y H:i') ?? '—' }}
                                <div class="cell-sub">{{ $payment->refunded_at?->diffForHumans() }}</div>
                            </td>
                            <td class="cell-sub">{{ $payment->paid_at?->format('M j, Y H:i') ?? '—' }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="empty">No refunds match this filter.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $refunds])
        </div>
    </section>
@endsection
