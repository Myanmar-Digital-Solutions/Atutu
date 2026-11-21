@extends('admin.layouts.app')

@section('title', 'Loyalty settings')
@section('heading', 'Loyalty')
@section('subheading', 'Earning rules, redemption limits and tier configuration')

@section('content')
    @include('admin.loyalty.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-green">
            <span class="stat-label">Earn rate</span>
            <span class="stat-value">{{ number_format($settings['points_per_amount']) }} pt</span>
            <span class="stat-hint">Per {{ \App\Modules\Wallet\Support\Money::format($settings['earn_amount'], $settings['currency']) }} spent</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Point value</span>
            <span class="stat-value">{{ number_format($settings['point_value']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label($settings['currency']) }} per point redeemed</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Max redeem share</span>
            <span class="stat-value">{{ number_format($settings['max_redeem_percent']) }}%</span>
            <span class="stat-hint">Of an order total</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">History limit</span>
            <span class="stat-value">{{ number_format($settings['history_limit']) }}</span>
            <span class="stat-hint">Entries shown to customers</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Earning and redemption rules</h2>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Rule</th>
                        <th>Value</th>
                        <th>Notes</th>
                    </tr>
                </thead>
                <tbody>
                    <tr>
                        <td class="cell-main">Earn amount</td>
                        <td class="mono">{{ \App\Modules\Wallet\Support\Money::format($settings['earn_amount'], $settings['currency']) }}</td>
                        <td class="cell-sub">Spend required for each earn block</td>
                    </tr>
                    <tr>
                        <td class="cell-main">Points per block</td>
                        <td class="mono">{{ number_format($settings['points_per_amount']) }}</td>
                        <td class="cell-sub">Multiplied by tier and membership multipliers</td>
                    </tr>
                    <tr>
                        <td class="cell-main">Point value</td>
                        <td class="mono">{{ \App\Modules\Wallet\Support\Money::format($settings['point_value'], $settings['currency']) }}</td>
                        <td class="cell-sub">Discount applied when points are redeemed</td>
                    </tr>
                    <tr>
                        <td class="cell-main">Maximum redeem share</td>
                        <td class="mono">{{ number_format($settings['max_redeem_percent']) }}%</td>
                        <td class="cell-sub">Share of an order that can be paid with points</td>
                    </tr>
                    <tr>
                        <td class="cell-main">Customer history limit</td>
                        <td class="mono">{{ number_format($settings['history_limit']) }}</td>
                        <td class="cell-sub">Recent entries returned by the mobile API</td>
                    </tr>
                </tbody>
            </table>
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Tier multipliers</h2>
            <a class="btn btn-sm" href="{{ route('admin.loyalty.tiers') }}">Tier distribution</a>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Tier</th>
                        <th class="num">Qualifying lifetime spend</th>
                        <th class="num">Earn multiplier</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($tiers as $tier)
                        <tr>
                            <td class="cell-main">{{ $tier['name'] }}</td>
                            <td class="num">
                                @if ($tier['min_spend'] > 0)
                                    ≥ {{ \App\Modules\Wallet\Support\Money::format($tier['min_spend'], $settings['currency']) }}
                                @else
                                    From 0 {{ \App\Modules\Wallet\Support\Money::label($settings['currency']) }}
                                @endif
                            </td>
                            <td class="num">×{{ rtrim(rtrim(number_format($tier['multiplier'], 2), '0'), '.') }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Where these values come from</h2>
        </div>
        <div class="panel-body">
            <p class="cell-sub" style="margin:0 0 8px;">Rules are read from <span class="mono">config/atutu.php</span> under <span class="mono">loyalty</span> and can be overridden with environment variables:</p>
            <p class="cell-sub mono" style="margin:0;">ATUTU_LOYALTY_POINT_VALUE · ATUTU_LOYALTY_EARN_AMOUNT · ATUTU_LOYALTY_POINTS_PER_AMOUNT · ATUTU_LOYALTY_MAX_REDEEM_PERCENT</p>
        </div>
    </section>
@endsection
