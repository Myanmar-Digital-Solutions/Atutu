@extends('admin.layouts.app')

@section('title', 'Manual top-ups')
@section('heading', 'Payments')
@section('subheading', 'Manual wallet top-ups waiting for receipt review')

@section('content')
    @include('admin.payments.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-amber">
            <span class="stat-label">Awaiting review</span>
            <span class="stat-value">{{ number_format($stats['pending']) }}</span>
            <span class="stat-hint">Manual top-ups</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Value pending</span>
            <span class="stat-value">{{ number_format($stats['pending_amount']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label(config('atutu.payments.currency', 'ATT')) }} to credit</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Approved today</span>
            <span class="stat-value">{{ number_format($stats['approved_today']) }}</span>
            <span class="stat-hint">Credited to wallets</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Rejected today</span>
            <span class="stat-value">{{ number_format($stats['rejected_today']) }}</span>
            <span class="stat-hint">Receipts refused</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.payments.topups') }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search customer or reference">
                <button class="btn" type="submit">Search</button>
                @if ($search !== '')
                    <a class="btn btn-muted" href="{{ route('admin.payments.topups') }}">Reset</a>
                @endif
            </form>
            <div style="display:flex;align-items:center;gap:8px;">
                <span class="badge is-gray">{{ number_format($topUps->total()) }} pending</span>
                <a class="btn btn-sm" href="{{ route('admin.approvals.index', ['tab' => 'topups']) }}">Approval desk</a>
            </div>
        </div>

        <div class="panel-body" style="padding-bottom: 0;">
            <div class="notice">Approving a top-up credits the customer wallet immediately. Rejecting records the reason and notifies the customer.</div>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Top-up</th>
                        <th>Customer</th>
                        <th>Paid from</th>
                        <th class="num">Amount</th>
                        <th>Receipt</th>
                        <th>Requested</th>
                        <th>Decision</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($topUps as $payment)
                        <tr data-href="{{ route('admin.payments.show', $payment) }}">
                            <td>
                                <div class="cell-main"><a href="{{ route('admin.payments.show', $payment) }}">#{{ $payment->id }}</a></div>
                                <div class="cell-sub">{{ $payment->description ?: 'Manual top-up' }}</div>
                            </td>
                            <td>
                                <div class="cell-main"><a href="{{ route('admin.users.show', $payment->user_id) }}">{{ $payment->user?->displayName() ?? 'Deleted member' }}</a></div>
                                <div class="cell-sub mono">{{ $payment->user?->phone }}</div>
                            </td>
                            <td class="cell-sub">{{ $payment->paymentMethod?->label() ?? '—' }}</td>
                            <td class="num">{{ \App\Modules\Wallet\Support\Money::format($payment->amount, $payment->currency) }}</td>
                            <td>
                                @if ($payment->receipt_path)
                                    <a href="{{ route('admin.approvals.topups.receipt', $payment) }}" target="_blank" rel="noopener">
                                        <img src="{{ route('admin.approvals.topups.receipt', $payment) }}" alt="Top-up receipt" style="height: 48px; width: 48px; object-fit: cover; border-radius: 8px; border: 1px solid var(--line);">
                                    </a>
                                @else
                                    <span class="cell-sub">No receipt</span>
                                @endif
                            </td>
                            <td class="cell-sub">{{ $payment->created_at?->format('M j, Y H:i') }}</td>
                            <td>
                                <form method="POST" action="{{ route('admin.approvals.topups.approve', $payment) }}" onsubmit="return confirm('Credit this top-up to the customer wallet?');">
                                    @csrf
                                    <button class="btn btn-success btn-sm" type="submit">Approve</button>
                                </form>
                                <details style="margin-top: 6px;">
                                    <summary class="cell-sub" style="cursor: pointer;">Reject…</summary>
                                    <form method="POST" action="{{ route('admin.approvals.topups.reject', $payment) }}" style="display: flex; gap: 6px; margin-top: 6px;">
                                        @csrf
                                        <input class="input" type="text" name="reason" maxlength="255" required placeholder="Reason">
                                        <button class="btn btn-danger btn-sm" type="submit">Reject</button>
                                    </form>
                                </details>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="empty">No manual top-ups are waiting for approval.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $topUps])
        </div>
    </section>
@endsection
