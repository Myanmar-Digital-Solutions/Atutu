@extends('admin.layouts.app')

@section('title', 'Payment methods')
@section('heading', 'Payments')
@section('subheading', 'Saved cards, bank accounts and mobile wallets')

@section('content')
    @include('admin.payments.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">Saved methods</span>
            <span class="stat-value">{{ number_format($stats['total']) }}</span>
            <span class="stat-hint">All customers</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Active</span>
            <span class="stat-value">{{ number_format($stats['active']) }}</span>
            <span class="stat-hint">Ready to transact</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Awaiting review</span>
            <span class="stat-value">{{ number_format($stats['pending']) }}</span>
            <span class="stat-hint">Bank or wallet proof</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Rejected</span>
            <span class="stat-value">{{ number_format($stats['rejected']) }}</span>
            <span class="stat-hint">Proof not accepted</span>
        </div>
        <div class="stat">
            <span class="stat-label">Revoked</span>
            <span class="stat-value">{{ number_format($stats['revoked']) }}</span>
            <span class="stat-hint">Removed by customer or admin</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.payments.methods.index') }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search customer, holder or last 4">
                <select class="select" name="status" onchange="this.form.submit()">
                    <option value="all" @selected($status === 'all')>All statuses</option>
                    @foreach ($statuses as $option)
                        <option value="{{ $option }}" @selected($status === $option)>{{ ucfirst(str_replace('_', ' ', $option)) }}</option>
                    @endforeach
                </select>
                <select class="select" name="type" onchange="this.form.submit()">
                    <option value="all" @selected($type === 'all')>All types</option>
                    @foreach ($types as $option)
                        <option value="{{ $option }}" @selected($type === $option)>{{ ucfirst(str_replace('_', ' ', $option)) }}</option>
                    @endforeach
                </select>
                <button class="btn" type="submit">Filter</button>
                @if ($search !== '' || $status !== 'all' || $type !== 'all')
                    <a class="btn btn-muted" href="{{ route('admin.payments.methods.index') }}">Reset</a>
                @endif
            </form>
            <span class="badge is-gray">{{ number_format($methods->total()) }} methods</span>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Method</th>
                        <th>Customer</th>
                        <th>Type</th>
                        <th>Proof</th>
                        <th>Status</th>
                        <th>Added</th>
                        <th>Decision</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($methods as $method)
                        <tr>
                            <td>
                                <div class="cell-main">
                                    {{ $method->label() }}
                                    @if ($method->is_default)
                                        <span class="badge is-gray tiny">Default</span>
                                    @endif
                                </div>
                                <div class="cell-sub">{{ $method->provider ?: 'Mock provider' }}</div>
                            </td>
                            <td>
                                <div class="cell-main"><a href="{{ route('admin.users.show', $method->user_id) }}">{{ $method->user?->displayName() ?? 'Deleted member' }}</a></div>
                                <div class="cell-sub mono">{{ $method->user?->phone }}</div>
                            </td>
                            <td class="cell-sub">
                                {{ ucfirst(str_replace('_', ' ', $method->type)) }}
                                @if ($method->holder_name)
                                    <div>{{ $method->holder_name }}</div>
                                @endif
                            </td>
                            <td>
                                @if ($method->receipt_path)
                                    <a href="{{ route('admin.approvals.methods.receipt', $method) }}" target="_blank" rel="noopener">
                                        <img src="{{ route('admin.approvals.methods.receipt', $method) }}" alt="Payment method proof" style="height: 48px; width: 48px; object-fit: cover; border-radius: 8px; border: 1px solid var(--line);">
                                    </a>
                                @else
                                    <span class="cell-sub">—</span>
                                @endif
                            </td>
                            <td>@include('admin.payments.partials.method-status-badge', ['status' => $method->status])</td>
                            <td class="cell-sub">{{ $method->created_at?->format('M j, Y H:i') }}</td>
                            <td>
                                @if ($method->isPendingReview())
                                    <form method="POST" action="{{ route('admin.approvals.methods.approve', $method) }}" onsubmit="return confirm('Approve this payment method?');">
                                        @csrf
                                        <button class="btn btn-success btn-sm" type="submit">Approve</button>
                                    </form>
                                    <details style="margin-top: 6px;">
                                        <summary class="cell-sub" style="cursor: pointer;">Reject…</summary>
                                        <form method="POST" action="{{ route('admin.approvals.methods.reject', $method) }}" style="display: flex; gap: 6px; margin-top: 6px;">
                                            @csrf
                                            <input class="input" type="text" name="reason" maxlength="255" required placeholder="Reason">
                                            <button class="btn btn-danger btn-sm" type="submit">Reject</button>
                                        </form>
                                    </details>
                                @else
                                    <div class="cell-sub">
                                        @if ($method->reviewed_at)
                                            {{ ucfirst(str_replace('_', ' ', $method->status)) }} {{ $method->reviewed_at->diffForHumans() }}
                                        @else
                                            —
                                        @endif
                                    </div>
                                    @if ($method->review_note)
                                        <div class="cell-sub">{{ $method->review_note }}</div>
                                    @endif
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="empty">No payment methods match this filter.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $methods])
        </div>
    </section>
@endsection
