@extends('admin.layouts.app')

@section('title', 'Payment transactions')
@section('heading', 'Payments')
@section('subheading', 'Every charge across gateways and payment methods')

@section('content')
    @include('admin.payments.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">Matching payments</span>
            <span class="stat-value">{{ number_format($summary['count']) }}</span>
            <span class="stat-hint">Current filter</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Collected</span>
            <span class="stat-value">{{ number_format($summary['volume']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label(config('atutu.payments.currency', 'ATT')) }} succeeded</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Refunded</span>
            <span class="stat-value">{{ number_format($summary['refunded']) }}</span>
            <span class="stat-hint">Returned to customers</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Failed</span>
            <span class="stat-value">{{ number_format($summary['failed']) }}</span>
            <span class="stat-hint">Declined charges</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.payments.transactions') }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search reference, member or description">
                <select class="select" name="status" onchange="this.form.submit()">
                    <option value="all" @selected($status === 'all')>All statuses</option>
                    @foreach (\App\Modules\Payments\Models\Payment::STATUSES as $option)
                        <option value="{{ $option }}" @selected($status === $option)>{{ ucfirst($option) }}</option>
                    @endforeach
                </select>
                <select class="select" name="gateway" onchange="this.form.submit()">
                    <option value="all" @selected($gateway === 'all')>All gateways</option>
                    @foreach ($gateways as $option)
                        <option value="{{ $option }}" @selected($gateway === $option)>{{ ucfirst($option) }}</option>
                    @endforeach
                </select>
                <select class="select" name="sort" onchange="this.form.submit()">
                    <option value="newest" @selected($sort === 'newest')>Newest first</option>
                    <option value="oldest" @selected($sort === 'oldest')>Oldest first</option>
                    <option value="amount" @selected($sort === 'amount')>Highest amount</option>
                </select>
                @include('admin.partials.date-filter')
                <button class="btn" type="submit">Filter</button>
                @if ($search !== '' || $status !== 'all' || $gateway !== 'all' || request('from') || request('to'))
                    <a class="btn btn-muted" href="{{ route('admin.payments.transactions') }}">Reset</a>
                @endif
            </form>
            <div style="display:flex;align-items:center;gap:8px;">
                <span class="badge is-gray">{{ number_format($payments->total()) }} payments</span>
                <a class="btn btn-sm" href="{{ route('admin.payments.export', request()->query()) }}">Export CSV</a>
            </div>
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
                    @forelse ($payments as $payment)
                        <tr data-href="{{ route('admin.payments.show', $payment) }}">
                            <td>
                                <div class="cell-main"><a href="{{ route('admin.payments.show', $payment) }}">#{{ $payment->id }}</a></div>
                                <div class="cell-sub">{{ $payment->description ?: '—' }}</div>
                            </td>
                            <td>
                                <div class="cell-main"><a href="{{ route('admin.users.show', $payment->user_id) }}">{{ $payment->user?->displayName() ?? 'Deleted member' }}</a></div>
                                <div class="cell-sub mono">{{ $payment->user?->phone }}</div>
                            </td>
                            <td class="cell-sub">
                                {{ $payment->paymentMethod?->label() ?? 'Wallet balance' }}
                                @if ($payment->paymentMethod?->last4)
                                    <div class="mono" style="margin-top: 1px;">•••• {{ $payment->paymentMethod->last4 }}</div>
                                @endif
                            </td>
                            <td class="num">{{ \App\Modules\Wallet\Support\Money::format($payment->amount, $payment->currency) }}</td>
                            <td>@include('admin.payments.partials.status-badge', ['status' => $payment->status])</td>
                            <td class="cell-sub mono">{{ $payment->gateway }}</td>
                            <td class="cell-sub">{{ $payment->created_at?->format('M j, Y H:i') }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="empty">No payments match this filter.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $payments])
        </div>
    </section>
@endsection
