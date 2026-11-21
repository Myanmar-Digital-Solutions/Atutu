@extends('admin.layouts.app')

@section('title', 'Wallet transfers')
@section('heading', 'Wallets')
@section('subheading', 'Peer-to-peer transfers and QR payments between customers')

@section('content')
    @include('admin.wallets.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">Transfers</span>
            <span class="stat-value">{{ number_format($stats['total']) }}</span>
            <span class="stat-hint">All transfers and QR handoffs</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Awaiting acceptance</span>
            <span class="stat-value">{{ number_format($stats['pending']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::format($stats['open_amount'], config('atutu.wallet.currency', 'ATT')) }} in escrow</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Accepted</span>
            <span class="stat-value">{{ number_format($stats['accepted']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::format($stats['volume'], config('atutu.wallet.currency', 'ATT')) }} delivered</span>
        </div>
        <div class="stat">
            <span class="stat-label">Returned or expired</span>
            <span class="stat-value">{{ number_format($stats['expired']) }}</span>
            <span class="stat-hint">Funds sent back to senders</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.wallets.transfers.index') }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search number, sender, recipient or note">
                <select class="select" name="kind" onchange="this.form.submit()">
                    <option value="" @selected($kind === '')>All kinds</option>
                    <option value="transfer" @selected($kind === 'transfer')>Transfers</option>
                    <option value="qr" @selected($kind === 'qr')>QR payments</option>
                    <option value="instant" @selected($kind === 'instant')>Instant transfers</option>
                </select>
                <select class="select" name="status" onchange="this.form.submit()">
                    <option value="" @selected($status === '')>All statuses</option>
                    <option value="pending" @selected($status === 'pending')>Pending</option>
                    <option value="accepted" @selected($status === 'accepted')>Accepted</option>
                    <option value="returned" @selected($status === 'returned')>Returned</option>
                    <option value="expired" @selected($status === 'expired')>Expired</option>
                </select>
                @include('admin.partials.date-filter')
                <button class="btn" type="submit">Filter</button>
                @if ($search !== '' || $kind !== '' || $status !== '' || request('from') || request('to'))
                    <a class="btn btn-muted" href="{{ route('admin.wallets.transfers.index') }}">Reset</a>
                @endif
            </form>
            <span class="badge is-gray">{{ number_format($transfers->total()) }} transfers</span>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Transfer</th>
                        <th>Kind</th>
                        <th>Sender</th>
                        <th>Recipient</th>
                        <th class="num">Amount</th>
                        <th>Status</th>
                        <th>Settled</th>
                        <th>Created</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($transfers as $transfer)
                        <tr>
                            <td>
                                <div class="cell-main mono">{{ $transfer->number }}</div>
                                @if ($transfer->note)
                                    <div class="cell-sub">{{ $transfer->note }}</div>
                                @endif
                            </td>
                            <td>
                                <span class="badge {{ match ($transfer->kind) {
                                    'qr' => 'is-blue',
                                    'instant' => 'is-violet',
                                    default => 'is-gray',
                                } }}">{{ match ($transfer->kind) {
                                    'qr' => 'QR',
                                    'instant' => 'Instant',
                                    default => 'Transfer',
                                } }}</span>
                            </td>
                            <td>
                                <div class="cell-main">{{ $transfer->sender?->displayName() ?? 'Deleted member' }}</div>
                                <div class="cell-sub mono">{{ $transfer->sender?->phone }}</div>
                            </td>
                            <td>
                                <div class="cell-main">{{ $transfer->recipient?->displayName() ?? 'Deleted member' }}</div>
                                <div class="cell-sub mono">{{ $transfer->recipient?->phone }}</div>
                            </td>
                            <td class="num">
                                <strong>{{ number_format($transfer->amount) }}</strong>
                                @if ((int) $transfer->fee > 0)
                                    <div class="cell-sub">+{{ number_format($transfer->fee) }} fee</div>
                                @endif
                            </td>
                            <td>
                                <span class="badge {{ match ($transfer->status) {
                                    'accepted' => 'is-green',
                                    'pending' => 'is-amber',
                                    'expired' => 'is-red',
                                    default => 'is-gray',
                                } }}">{{ ucfirst($transfer->status) }}</span>
                            </td>
                            <td class="cell-sub">
                                @if ($transfer->accepted_at)
                                    {{ $transfer->accepted_at->format('M j, H:i') }}
                                @elseif ($transfer->returned_at)
                                    Returned {{ $transfer->returned_at->format('M j, H:i') }}
                                @elseif ($transfer->expires_at)
                                    Expires {{ $transfer->expires_at->format('M j, H:i') }}
                                @else
                                    —
                                @endif
                            </td>
                            <td class="cell-sub">{{ $transfer->created_at?->format('M j, Y H:i') }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="empty">No transfers match this filter.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $transfers])
        </div>
    </section>
@endsection
