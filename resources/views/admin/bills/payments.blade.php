@extends('admin.layouts.app')

@section('title', 'Bills payments')
@section('heading', 'Mobile & Bills')
@section('subheading', 'Wallet-funded top-ups, data packages and utility bill payments')

@section('content')
    @include('admin.bills.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">Payments</span>
            <span class="stat-value">{{ number_format($stats['total']) }}</span>
            <span class="stat-hint">All time</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Paid volume</span>
            <span class="stat-value">{{ number_format($stats['paid_total']) }}</span>
            <span class="stat-hint">{{ number_format($stats['paid_today']) }} collected today</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Failed</span>
            <span class="stat-value">{{ number_format($stats['failed']) }}</span>
            <span class="stat-hint">Needs member retry</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.bills.payments') }}">
                <input class="input" type="search" name="q" value="{{ $filters['q'] }}" placeholder="Reference, account, member or provider">
                <select class="select" name="provider" onchange="this.form.submit()">
                    <option value="">All providers</option>
                    @foreach ($providers as $provider)
                        <option value="{{ $provider->id }}" @selected($filters['provider'] === $provider->id)>{{ $provider->name }}</option>
                    @endforeach
                </select>
                <select class="select" name="kind" onchange="this.form.submit()">
                    <option value="all" @selected($filters['kind'] === 'all')>All kinds</option>
                    <option value="topup" @selected($filters['kind'] === 'topup')>Top-up</option>
                    <option value="data" @selected($filters['kind'] === 'data')>Data</option>
                    <option value="bill" @selected($filters['kind'] === 'bill')>Utility bill</option>
                </select>
                <select class="select" name="status" onchange="this.form.submit()">
                    <option value="all" @selected($filters['status'] === 'all')>All statuses</option>
                    <option value="paid" @selected($filters['status'] === 'paid')>Paid</option>
                    <option value="failed" @selected($filters['status'] === 'failed')>Failed</option>
                    <option value="refunded" @selected($filters['status'] === 'refunded')>Refunded</option>
                </select>
                <select class="select" name="sort" onchange="this.form.submit()">
                    <option value="newest" @selected($filters['sort'] === 'newest')>Newest first</option>
                    <option value="oldest" @selected($filters['sort'] === 'oldest')>Oldest first</option>
                    <option value="amount" @selected($filters['sort'] === 'amount')>Largest first</option>
                </select>
                @include('admin.partials.date-filter')
                <button class="btn" type="submit">Filter</button>
                @if ($filters['q'] !== '' || $filters['provider'] !== null || $filters['kind'] !== 'all' || $filters['status'] !== 'all' || request('from') || request('to'))
                    <a class="btn btn-muted" href="{{ route('admin.bills.payments') }}">Reset</a>
                @endif
            </form>
            <a class="btn btn-sm" href="{{ route('admin.bills.payments.export', request()->query()) }}">Export CSV</a>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Reference</th>
                        <th>Member</th>
                        <th>Provider / product</th>
                        <th>Account</th>
                        <th>Kind</th>
                        <th class="num">Amount</th>
                        <th class="num">Fee</th>
                        <th class="num">Total</th>
                        <th>Status</th>
                        <th>Paid</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($payments as $payment)
                        <tr>
                            <td class="mono">{{ $payment->reference }}</td>
                            <td>
                                <div class="cell-main">{{ $payment->user?->displayName() ?? '—' }}</div>
                                <div class="cell-sub mono">{{ $payment->user?->phone }}</div>
                            </td>
                            <td>
                                <div class="cell-main">{{ $payment->provider?->name ?? '—' }}</div>
                                <div class="cell-sub">{{ $payment->product?->name ?? ucfirst($payment->kind) }}</div>
                            </td>
                            <td>
                                <div class="cell-main mono">{{ $payment->account_number }}</div>
                                <div class="cell-sub">{{ $payment->customer_name ?: '—' }}</div>
                            </td>
                            <td class="cell-sub">{{ ucfirst($payment->kind) }}</td>
                            <td class="num">{{ number_format($payment->amount) }}</td>
                            <td class="num">{{ number_format($payment->fee) }}</td>
                            <td class="num">{{ number_format($payment->total) }}</td>
                            <td>
                                @php
                                    $tone = match ($payment->status) {
                                        \App\Modules\Bills\Models\BillPayment::STATUS_PAID => 'is-green',
                                        \App\Modules\Bills\Models\BillPayment::STATUS_FAILED => 'is-red',
                                        default => 'is-amber',
                                    };
                                @endphp
                                <span class="badge {{ $tone }}">{{ ucfirst($payment->status) }}</span>
                            </td>
                            <td class="cell-sub">{{ $payment->paid_at?->format('M j, Y H:i') ?? '—' }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="10" class="empty">No payments match this filter.</td>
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
