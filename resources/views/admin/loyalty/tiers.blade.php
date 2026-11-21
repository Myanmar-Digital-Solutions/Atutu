@extends('admin.layouts.app')

@section('title', 'Loyalty tiers')
@section('heading', 'Loyalty')
@section('subheading', 'Membership tiers, spend thresholds and earn multipliers')

@php
    $currency = config('atutu.wallet.currency', 'ATT');
    $tierTone = [
        'bronze' => 'is-gray',
        'silver' => 'is-blue',
        'gold' => 'is-amber',
        'platinum' => 'is-violet',
    ];
@endphp

@section('content')
    @include('admin.loyalty.partials.tabs')

    <div class="stat-grid">
        <div class="stat">
            <span class="stat-label">Tiers</span>
            <span class="stat-value">{{ number_format($stats['tiers']) }}</span>
            <span class="stat-hint">Configured in the program</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Loyalty accounts</span>
            <span class="stat-value">{{ number_format($stats['members']) }}</span>
            <span class="stat-hint">Including Bronze starters</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Top tier members</span>
            <span class="stat-value">{{ number_format($stats['top']) }}</span>
            <span class="stat-hint">Highest configured tier</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Lifetime spend</span>
            <span class="stat-value">{{ number_format($stats['spend']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label($currency) }} tracked across tiers</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Outstanding points</span>
            <span class="stat-value">{{ number_format($stats['points']) }}</span>
            <span class="stat-hint">Held by tiered members</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Average lifetime spend</span>
            <span class="stat-value">{{ number_format($stats['average']) }}</span>
            <span class="stat-hint">Per loyalty account</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Tier ladder</h2>
            <a class="btn btn-sm" href="{{ route('admin.loyalty.settings') }}">Program settings</a>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Tier</th>
                        <th class="num">Qualifying spend</th>
                        <th class="num">Earn multiplier</th>
                        <th class="num">Members</th>
                        <th class="num">Share</th>
                        <th class="num">Outstanding points</th>
                        <th class="num">Lifetime spend</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($rows as $row)
                        <tr>
                            <td>
                                <span class="badge {{ $tierTone[$row['key']] ?? 'is-gray' }}">{{ $row['name'] }}</span>
                            </td>
                            <td class="num">
                                @if ($row['min_spend'] > 0)
                                    ≥ {{ \App\Modules\Wallet\Support\Money::format($row['min_spend'], $currency) }}
                                @else
                                    From 0 {{ \App\Modules\Wallet\Support\Money::label($currency) }}
                                @endif
                                @if ($row['next_spend'] !== null)
                                    <div class="cell-sub">next at {{ number_format($row['next_spend']) }}</div>
                                @endif
                            </td>
                            <td class="num">×{{ rtrim(rtrim(number_format($row['multiplier'], 2), '0'), '.') }}</td>
                            <td class="num">{{ number_format($row['members']) }}</td>
                            <td class="num">{{ number_format($row['share']) }}%</td>
                            <td class="num">{{ number_format($row['points']) }}</td>
                            <td class="num">{{ \App\Modules\Wallet\Support\Money::format($row['spend'], $currency) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">How tiers work</h2>
        </div>
        <div class="panel-body">
            <p class="cell-sub" style="margin:0 0 8px;">Tiers are based on lifetime in-app spend. The multiplier applies to points earned from shop orders, donations, memberships and wallet payments.</p>
            <p class="cell-sub" style="margin:0;">Membership plans add their own points multiplier on top of the tier multiplier. Thresholds and multipliers are configured in <span class="mono">config/atutu.php</span> under <span class="mono">loyalty.tiers</span>.</p>
        </div>
    </section>
@endsection
