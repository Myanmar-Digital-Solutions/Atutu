@extends('admin.layouts.app')

@section('title', 'Trade disputes')
@section('heading', 'Trade')
@section('subheading', 'Escrow dispute arbitration')

@section('content')
    @include('admin.trades.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-amber">
            <span class="stat-label">Open disputes</span>
            <span class="stat-value">{{ number_format($stats['open']) }}</span>
            <span class="stat-hint">Awaiting arbitration</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Resolved</span>
            <span class="stat-value">{{ number_format($stats['resolved']) }}</span>
            <span class="stat-hint">Refund, release or split</span>
        </div>
        <div class="stat">
            <span class="stat-label">Claimed</span>
            <span class="stat-value">{{ number_format($stats['claimed']) }}</span>
            <span class="stat-hint">Open claim value</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.trades.disputes') }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search order number, reason or details">
                <select class="select" name="status" onchange="this.form.submit()">
                    <option value="open" @selected($status === 'open')>Open</option>
                    <option value="all" @selected($status === 'all')>All statuses</option>
                    @foreach (\App\Modules\Trade\Models\TradeDispute::STATUSES as $option)
                        <option value="{{ $option }}" @selected($status === $option)>{{ ucfirst(str_replace('_', ' ', $option)) }}</option>
                    @endforeach
                </select>
                <button class="btn" type="submit">Filter</button>
                @if ($search !== '' || $status !== 'open')
                    <a class="btn btn-muted" href="{{ route('admin.trades.disputes') }}">Reset</a>
                @endif
            </form>
            <span class="badge is-gray">{{ number_format($disputes->total()) }} disputes</span>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Order</th>
                        <th>Reason</th>
                        <th>Claimed</th>
                        <th>Opened by</th>
                        <th>Evidence</th>
                        <th>Status</th>
                        <th>Resolve</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($disputes as $dispute)
                        <tr>
                            <td>
                                <div class="cell-main">{{ $dispute->order?->number ?? 'Order #'.$dispute->order_id }}</div>
                                <div class="cell-sub">
                                    {{ $dispute->order?->buyerOrg?->name ?? 'Consumer' }}
                                    · {{ $dispute->order?->sellerOrg?->name ?? '—' }}
                                </div>
                            </td>
                            <td>
                                <div class="cell-main">{{ ucfirst(str_replace('_', ' ', $dispute->reason_code)) }}</div>
                                <div class="cell-sub">{{ \Illuminate\Support\Str::limit((string) $dispute->description, 90) }}</div>
                            </td>
                            <td class="cell-main">{{ number_format((int) $dispute->claimed_amount) }}</td>
                            <td class="cell-sub">
                                <div>{{ $dispute->openedBy?->displayName() ?? '—' }}</div>
                                <div>{{ optional($dispute->created_at)->format('M j, Y H:i') }}</div>
                            </td>
                            <td class="cell-sub">{{ $dispute->evidence->count() }} item(s)</td>
                            <td>
                                @php($disputeBadge = str_starts_with($dispute->status, 'resolved') ? 'is-green' : ($dispute->status === 'cancelled' ? 'is-gray' : 'is-amber'))
                                <span class="badge {{ $disputeBadge }}">{{ ucfirst(str_replace('_', ' ', $dispute->status)) }}</span>
                                @if ($dispute->resolution_note)
                                    <div class="cell-sub">{{ \Illuminate\Support\Str::limit($dispute->resolution_note, 80) }}</div>
                                @endif
                            </td>
                            <td>
                                @if ($dispute->isOpen())
                                    <form method="POST" action="{{ route('admin.trades.disputes.resolve', $dispute) }}"
                                          style="display:flex;flex-direction:column;gap:6px;min-width:220px;">
                                        @csrf
                                        <select class="select" name="resolution" required>
                                            <option value="refund">Refund buyer</option>
                                            <option value="release">Release to seller</option>
                                            <option value="split">Split settlement</option>
                                        </select>
                                        <input class="input" type="number" name="refund_amount" min="1" placeholder="Refund amount (split only)">
                                        <input class="input" type="text" name="resolution_note" maxlength="1000" placeholder="Resolution note">
                                        <button class="btn btn-sm btn-primary" type="submit">Resolve</button>
                                    </form>
                                @else
                                    <span class="cell-sub">{{ ucfirst((string) ($dispute->resolution ?? 'closed')) }}</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="empty">No disputes match this filter.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $disputes])
        </div>
    </section>
@endsection
