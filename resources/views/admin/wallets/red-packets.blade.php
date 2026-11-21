@extends('admin.layouts.app')

@section('title', 'Red packets')
@section('heading', 'Wallets')
@section('subheading', 'Lucky and equal red packets sent through chat and shared links')

@section('content')
    @include('admin.wallets.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">Red packets</span>
            <span class="stat-value">{{ number_format($stats['total']) }}</span>
            <span class="stat-hint">Sent since launch</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Active</span>
            <span class="stat-value">{{ number_format($stats['active']) }}</span>
            <span class="stat-hint">Still claimable</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Total sent</span>
            <span class="stat-value">{{ number_format($stats['sent']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label(config('atutu.wallet.currency', 'ATT')) }} locked in packets</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Claimed</span>
            <span class="stat-value">{{ number_format($stats['claimed']) }}</span>
            <span class="stat-hint">Collected by recipients</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.wallets.red-packets.index') }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search number, greeting or sender">
                <select class="select" name="kind" onchange="this.form.submit()">
                    <option value="" @selected($kind === '')>All types</option>
                    <option value="lucky" @selected($kind === 'lucky')>Lucky</option>
                    <option value="equal" @selected($kind === 'equal')>Equal</option>
                </select>
                <select class="select" name="status" onchange="this.form.submit()">
                    <option value="" @selected($status === '')>All statuses</option>
                    <option value="active" @selected($status === 'active')>Active</option>
                    <option value="finished" @selected($status === 'finished')>Finished</option>
                    <option value="expired" @selected($status === 'expired')>Expired</option>
                </select>
                @include('admin.partials.date-filter')
                <button class="btn" type="submit">Filter</button>
                @if ($search !== '' || $kind !== '' || $status !== '' || request('from') || request('to'))
                    <a class="btn btn-muted" href="{{ route('admin.wallets.red-packets.index') }}">Reset</a>
                @endif
            </form>
            <span class="badge is-gray">{{ number_format($packets->total()) }} packets</span>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Packet</th>
                        <th>Sender</th>
                        <th>Type</th>
                        <th class="num">Amount</th>
                        <th>Claims</th>
                        <th>Status</th>
                        <th>Expires</th>
                        <th>Created</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($packets as $packet)
                        <tr>
                            <td>
                                <div class="cell-main mono">{{ $packet->number }}</div>
                                <div class="cell-sub">{{ $packet->greeting }}</div>
                            </td>
                            <td>
                                <div class="cell-main">{{ $packet->sender?->displayName() ?? 'Deleted member' }}</div>
                                <div class="cell-sub mono">{{ $packet->sender?->phone }}</div>
                            </td>
                            <td>
                                <span class="badge {{ $packet->type === 'lucky' ? 'is-violet' : 'is-blue' }}">{{ ucfirst($packet->type) }}</span>
                            </td>
                            <td class="num">
                                <strong>{{ number_format($packet->total_amount) }}</strong>
                                <div class="cell-sub">
                                    {{ number_format($packet->total_amount - $packet->remaining_amount) }} claimed
                                </div>
                            </td>
                            <td class="cell-sub">
                                {{ number_format($packet->total_count - $packet->remaining_count) }} / {{ number_format($packet->total_count) }}
                                <div class="cell-sub">{{ number_format($packet->claims_count) }} claimants</div>
                            </td>
                            <td>
                                <span class="badge {{ match ($packet->status) {
                                    'active' => 'is-green',
                                    'expired' => 'is-red',
                                    default => 'is-gray',
                                } }}">{{ ucfirst($packet->status) }}</span>
                            </td>
                            <td class="cell-sub">{{ $packet->expires_at?->format('M j, Y H:i') ?? '—' }}</td>
                            <td class="cell-sub">{{ $packet->created_at?->format('M j, Y H:i') }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="empty">No red packets match this filter.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $packets])
        </div>
    </section>
@endsection
