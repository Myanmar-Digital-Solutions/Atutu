@extends('admin.layouts.app')

@section('title', 'Mingalarpar cards')
@section('heading', 'Mingalarpar')
@section('subheading', 'Every card issued, renewed or cancelled')

@section('content')
    @php($currency = \App\Modules\Wallet\Support\Money::label((string) config('mingalarpar.currency', 'MMK')))

    @include('admin.mingalarpar.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">Cards issued</span>
            <span class="stat-value">{{ number_format($stats['total']) }}</span>
            <span class="stat-hint">All cards on record</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Active cards</span>
            <span class="stat-value">{{ number_format($stats['active']) }}</span>
            <span class="stat-hint">Currently valid</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Expiring in 30 days</span>
            <span class="stat-value">{{ number_format($stats['expiring']) }}</span>
            <span class="stat-hint">Renewal window</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Expired / cancelled</span>
            <span class="stat-value">{{ number_format($stats['expired'] + $stats['cancelled']) }}</span>
            <span class="stat-hint">{{ number_format($stats['expired']) }} expired · {{ number_format($stats['cancelled']) }} cancelled</span>
        </div>
        <div class="stat">
            <span class="stat-label">Card revenue</span>
            <span class="stat-value">{{ number_format($stats['revenue']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label($currency) }} collected</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.mingalarpar.cards') }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Card number, cardholder name or phone">
                <select class="select" name="status" onchange="this.form.submit()">
                    <option value="all" @selected($status === 'all')>All statuses</option>
                    @foreach (\App\Modules\Mingalarpar\Models\MingalarparCard::STATUSES as $option)
                        <option value="{{ $option }}" @selected($status === $option)>{{ ucfirst($option) }}</option>
                    @endforeach
                </select>
                <select class="select" name="sort" onchange="this.form.submit()">
                    <option value="newest" @selected($sortKey === 'newest')>Newest first</option>
                    <option value="expires" @selected($sortKey === 'expires')>Expiring soon</option>
                    <option value="redeemed" @selected($sortKey === 'redeemed')>Recently redeemed</option>
                </select>
                <button class="btn" type="submit">Filter</button>
                @if ($search !== '' || $status !== 'all' || $sortKey !== 'newest')
                    <a class="btn btn-muted" href="{{ route('admin.mingalarpar.cards') }}">Reset</a>
                @endif
            </form>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Card</th>
                        <th>Cardholder</th>
                        <th>Tier</th>
                        <th class="num">Paid</th>
                        <th>Status</th>
                        <th>Started</th>
                        <th>Expires</th>
                        <th>Last redeemed</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($cards as $card)
                        <tr>
                            <td>
                                <div class="mono">{{ $card->card_number }}</div>
                                <div class="cell-sub">{{ $card->offer?->name ?? 'Deleted plan' }}</div>
                            </td>
                            <td>
                                <div class="cell-main">{{ $card->user?->displayName() ?? 'Deleted member' }}</div>
                                <div class="cell-sub mono">{{ $card->user?->phone }}</div>
                            </td>
                            <td>
                                @if ($card->tier)
                                    <span class="badge" style="background: {{ $card->tier->color }}1a; color: {{ $card->tier->color }};">{{ $card->tier->name }}</span>
                                @else
                                    <span class="cell-sub">—</span>
                                @endif
                            </td>
                            <td class="num">
                                {{ number_format((int) $card->price_paid) }}
                                <div class="cell-sub">{{ \App\Modules\Wallet\Support\Money::label($card->currency) }}</div>
                            </td>
                            <td>
                                <span class="badge {{ match ($card->status) {
                                    'active' => 'is-green',
                                    'expired' => 'is-amber',
                                    default => 'is-red',
                                } }}">{{ ucfirst($card->status) }}</span>
                                @if ($card->cancelled_at)
                                    <div class="cell-sub">{{ $card->cancelled_at->format('M j, Y') }}</div>
                                @endif
                            </td>
                            <td class="cell-sub">{{ $card->starts_at?->format('M j, Y') ?? '—' }}</td>
                            <td class="cell-sub">
                                {{ $card->expires_at?->format('M j, Y') ?? 'No expiry' }}
                                @if ($card->expires_at && $card->status === 'active' && $card->expires_at->isPast())
                                    <div class="cell-sub">Renewal due</div>
                                @endif
                            </td>
                            <td class="cell-sub">{{ $card->last_redeemed_at?->format('M j, Y H:i') ?? 'Never' }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="empty">No cards match these filters.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $cards])
        </div>
    </section>
@endsection
