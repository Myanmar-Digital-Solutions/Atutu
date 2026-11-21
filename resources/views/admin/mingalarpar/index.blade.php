@extends('admin.layouts.app')

@section('title', 'Mingalarpar')
@section('heading', 'Mingalarpar')
@section('subheading', 'Discount cards, merchant offers and redemptions')

@section('content')
    @php($currency = \App\Modules\Wallet\Support\Money::label((string) config('mingalarpar.currency', 'MMK')))

    @include('admin.mingalarpar.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-violet">
            <span class="stat-label">Cardholders</span>
            <span class="stat-value">{{ number_format($stats['members']) }}</span>
            <span class="stat-hint">{{ number_format($stats['active_cards']) }} active cards</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Merchants</span>
            <span class="stat-value">{{ number_format($stats['merchants']) }}</span>
            <span class="stat-hint">{{ number_format($stats['merchants_approved']) }} approved · {{ number_format($stats['merchants_pending']) }} pending</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Live offers</span>
            <span class="stat-value">{{ number_format($stats['offers_published']) }}</span>
            <span class="stat-hint">{{ number_format($stats['offers_pending']) }} awaiting review</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Redemptions</span>
            <span class="stat-value">{{ number_format($stats['redemptions_completed']) }}</span>
            <span class="stat-hint">{{ number_format($stats['redemptions_active']) }} open · {{ number_format($stats['redemptions']) }} total</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Card savings</span>
            <span class="stat-value">{{ number_format($stats['savings']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label($currency) }} discounted at partners</span>
        </div>
        <div class="stat">
            <span class="stat-label">Card revenue</span>
            <span class="stat-value">{{ number_format($stats['card_revenue']) }}</span>
            <span class="stat-hint">{{ number_format($stats['plans']) }} plans · {{ number_format($stats['tiers']) }} tiers · {{ number_format($stats['partners']) }} partners</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Expired cards</span>
            <span class="stat-value">{{ number_format($stats['expired_cards']) }}</span>
            <span class="stat-hint">Cards due to renew</span>
        </div>
    </div>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Card savings per day</h2>
                <span class="badge is-gray">{{ \App\Modules\Wallet\Support\Money::label($currency) }}</span>
            </div>
            <div class="panel-body">
                @include('admin.partials.chart', ['series' => $series, 'label' => 'Discounts redeemed ('.$currency.')'])
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Top merchants by completed redemptions</h2>
                <a class="btn btn-sm" href="{{ route('admin.mingalarpar.merchants') }}">All merchants</a>
            </div>
            @include('admin.partials.bar-list', ['items' => $topMerchants])
        </section>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Recent redemptions</h2>
            <a class="btn btn-sm" href="{{ route('admin.mingalarpar.redemptions') }}">View all</a>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Reference</th>
                        <th>Cardholder</th>
                        <th>Merchant</th>
                        <th>Offer</th>
                        <th class="num">Discount</th>
                        <th>Status</th>
                        <th>Created</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($recentRedemptions as $redemption)
                        <tr>
                            <td class="mono">{{ $redemption->reference }}</td>
                            <td>
                                <div class="cell-main">{{ $redemption->user?->displayName() ?? 'Deleted member' }}</div>
                                <div class="cell-sub mono">{{ $redemption->user?->phone }}</div>
                            </td>
                            <td>{{ $redemption->merchant?->name ?? '—' }}</td>
                            <td class="cell-sub">{{ $redemption->offer?->title ?? '—' }}</td>
                            <td class="num">
                                {{ number_format((int) $redemption->discount_amount) }}
                                <div class="cell-sub">{{ \App\Modules\Wallet\Support\Money::label($redemption->currency) }}</div>
                            </td>
                            <td>
                                <span class="badge {{ match ($redemption->status) {
                                    'completed' => 'is-green',
                                    'active' => 'is-blue',
                                    'voided' => 'is-red',
                                    default => 'is-gray',
                                } }}">{{ ucfirst($redemption->status) }}</span>
                            </td>
                            <td class="cell-sub">{{ $redemption->created_at?->format('M j, Y H:i') }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="empty">No redemptions yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Newest cards</h2>
                <a class="btn btn-sm" href="{{ route('admin.mingalarpar.cards') }}">All cards</a>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Card</th>
                            <th>Cardholder</th>
                            <th>Tier</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($recentCards as $card)
                            <tr>
                                <td>
                                    <div class="mono">{{ $card->card_number }}</div>
                                    <div class="cell-sub">{{ $card->offer?->name }}</div>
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
                                <td>
                                    <span class="badge {{ match ($card->status) {
                                        'active' => 'is-green',
                                        'expired' => 'is-amber',
                                        default => 'is-red',
                                    } }}">{{ ucfirst($card->status) }}</span>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="4" class="empty">No cards yet.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Merchants awaiting approval</h2>
                <a class="btn btn-sm" href="{{ route('admin.mingalarpar.merchants', ['status' => 'pending']) }}">Review queue</a>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Merchant</th>
                            <th>Owner</th>
                            <th>Joined</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($pendingMerchants as $merchant)
                            <tr>
                                <td>
                                    <div class="cell-main">{{ $merchant->name }}</div>
                                    <div class="cell-sub mono">{{ $merchant->slug }}</div>
                                </td>
                                <td>
                                    <div class="cell-main">{{ $merchant->owner?->displayName() ?? 'Unknown' }}</div>
                                    <div class="cell-sub mono">{{ $merchant->owner?->phone }}</div>
                                </td>
                                <td class="cell-sub">{{ $merchant->created_at?->format('M j, Y') }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="3" class="empty">No merchants waiting for review.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    </div>
@endsection
