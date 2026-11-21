@extends('admin.layouts.app')

@section('title', 'Wallet withdrawals')
@section('heading', 'Wallets')
@section('subheading', 'Payout requests, approvals and refunded withdrawals')

@section('content')
    @include('admin.wallets.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-amber">
            <span class="stat-label">Awaiting approval</span>
            <span class="stat-value">{{ number_format($stats['pending']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::format($stats['pending_amount'], config('atutu.wallet.currency', 'ATT')) }} to release</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Paid out</span>
            <span class="stat-value">{{ number_format($stats['paid_out']) }}</span>
            <span class="stat-hint">{{ number_format($stats['succeeded']) }} completed withdrawals</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Rejected or cancelled</span>
            <span class="stat-value">{{ number_format($stats['failed'] + $stats['cancelled']) }}</span>
            <span class="stat-hint">{{ number_format($stats['cancelled']) }} cancelled by customers</span>
        </div>
        <div class="stat">
            <span class="stat-label">All requests</span>
            <span class="stat-value">{{ number_format($stats['total']) }}</span>
            <span class="stat-hint">Since launch</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.wallets.withdrawals.index') }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search number or customer">
                <select class="select" name="status" onchange="this.form.submit()">
                    <option value="" @selected($status === '')>All statuses</option>
                    @foreach ($statuses as $option)
                        <option value="{{ $option }}" @selected($status === $option)>{{ ucfirst($option) }}</option>
                    @endforeach
                </select>
                @include('admin.partials.date-filter')
                <button class="btn" type="submit">Filter</button>
                @if ($search !== '' || $status !== '' || request('from') || request('to'))
                    <a class="btn btn-muted" href="{{ route('admin.wallets.withdrawals.index') }}">Reset</a>
                @endif
            </form>
            <span class="badge is-gray">{{ number_format($withdrawals->total()) }} withdrawals</span>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Withdrawal</th>
                        <th>Customer</th>
                        <th>Pay to</th>
                        <th class="num">Amount</th>
                        <th>Status</th>
                        <th>Requested</th>
                        <th>Decision</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($withdrawals as $withdrawal)
                        <tr>
                            <td>
                                <div class="cell-main mono">{{ $withdrawal->number }}</div>
                                @if ($withdrawal->gateway_reference)
                                    <div class="cell-sub mono">{{ $withdrawal->gateway_reference }}</div>
                                @endif
                            </td>
                            <td>
                                <div class="cell-main"><a href="{{ route('admin.users.show', $withdrawal->user_id) }}">{{ $withdrawal->user?->displayName() ?? 'Deleted member' }}</a></div>
                                <div class="cell-sub mono">{{ $withdrawal->user?->phone }}</div>
                            </td>
                            <td class="cell-sub">{{ $withdrawal->paymentMethod?->label() ?? '—' }}</td>
                            <td class="num">
                                <strong>{{ number_format($withdrawal->amount) }}</strong> {{ \App\Modules\Wallet\Support\Money::label(config('atutu.wallet.currency', 'ATT')) }}
                                @if ((int) $withdrawal->fee > 0)
                                    <div class="cell-sub">Fee {{ number_format($withdrawal->fee) }} · Net {{ number_format($withdrawal->net_amount) }}</div>
                                @endif
                            </td>
                            <td>
                                <span class="badge {{ match ($withdrawal->status) {
                                    'pending' => 'is-amber',
                                    'succeeded' => 'is-green',
                                    'cancelled' => 'is-gray',
                                    default => 'is-red',
                                } }}">{{ ucfirst($withdrawal->status) }}</span>
                            </td>
                            <td class="cell-sub">{{ $withdrawal->created_at?->format('M j, Y H:i') }}</td>
                            <td>
                                @if ($withdrawal->isPending())
                                    <form method="POST" action="{{ route('admin.wallets.withdrawals.approve', $withdrawal) }}" onsubmit="return confirm('Mark this withdrawal as paid?');">
                                        @csrf
                                        <button class="btn btn-success btn-sm" type="submit">Mark paid</button>
                                    </form>
                                    <details style="margin-top: 6px;">
                                        <summary class="cell-sub" style="cursor: pointer;">Reject…</summary>
                                        <form method="POST" action="{{ route('admin.wallets.withdrawals.reject', $withdrawal) }}" style="display: flex; gap: 6px; margin-top: 6px;">
                                            @csrf
                                            <input class="input" type="text" name="reason" maxlength="255" required placeholder="Reason">
                                            <button class="btn btn-danger btn-sm" type="submit">Reject &amp; refund</button>
                                        </form>
                                    </details>
                                @else
                                    <div class="cell-sub">
                                        {{ $withdrawal->reviewed_at?->format('M j, Y H:i') ?? $withdrawal->processed_at?->format('M j, Y H:i') ?? $withdrawal->cancelled_at?->format('M j, Y H:i') ?? '—' }}
                                    </div>
                                    @if ($withdrawal->reviewer)
                                        <div class="cell-sub">{{ $withdrawal->reviewer->displayName() }}</div>
                                    @endif
                                    @if ($withdrawal->failure_reason)
                                        <div class="cell-sub">{{ $withdrawal->failure_reason }}</div>
                                    @endif
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="empty">No withdrawals match this filter.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $withdrawals])
        </div>
    </section>
@endsection
