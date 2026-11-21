@extends('admin.layouts.app')

@section('title', 'Advertise · Placements')
@section('heading', 'Advertise')
@section('subheading', 'Where ads render, what they cost and how each slot performs')

@section('content')
    @php($currency = $options['currency'])

    @include('admin.ads.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">Placements</span>
            <span class="stat-value">{{ number_format($placements->count()) }}</span>
            <span class="stat-hint">Slot and size combinations in use</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Active campaigns</span>
            <span class="stat-value">{{ number_format($placements->sum('active_count')) }}</span>
            <span class="stat-hint">{{ number_format($placements->sum('pending_count')) }} awaiting review</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Spend</span>
            <span class="stat-value">{{ number_format($placements->sum('spent_total')) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label($currency) }} billed from impressions</span>
        </div>
        <div class="stat">
            <span class="stat-label">Impressions</span>
            <span class="stat-value">{{ number_format($placements->sum('impressions_total')) }}</span>
            <span class="stat-hint">Across every placement</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Placement performance</h2>
            <span class="badge is-gray">{{ number_format($placements->count()) }} slots</span>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Placement</th>
                        <th class="num">Campaigns</th>
                        <th class="num">Budget · spent</th>
                        <th class="num">Impressions</th>
                        <th class="num">Clicks</th>
                        <th class="num">CTR</th>
                        <th class="num">Avg CPM</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($placements as $placement)
                        @php($impressions = (int) $placement->impressions_total)
                        @php($clicks = (int) $placement->clicks_total)
                        @php($ctr = $impressions > 0 ? round($clicks / $impressions * 100, 2) : 0.0)
                        <tr>
                            <td>
                                <div class="cell-main">{{ \Illuminate\Support\Str::headline($placement->slot) }}</div>
                                <div class="cell-sub mono">{{ $placement->size }}</div>
                            </td>
                            <td class="num">
                                {{ number_format((int) $placement->campaigns_count) }}
                                <div class="cell-sub">{{ number_format((int) $placement->active_count) }} active · {{ number_format((int) $placement->pending_count) }} pending</div>
                            </td>
                            <td class="num">
                                {{ number_format((int) $placement->budget_total) }}
                                <div class="cell-sub">{{ number_format((int) $placement->spent_total) }} spent</div>
                            </td>
                            <td class="num">{{ number_format($impressions) }}</td>
                            <td class="num">{{ number_format($clicks) }}</td>
                            <td class="num">{{ number_format($ctr, 2) }}%</td>
                            <td class="num">{{ number_format((int) round($placement->cpm_average)) }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="empty">No campaigns have used a placement yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Rate card</h2>
                <span class="badge is-gray">{{ \App\Modules\Wallet\Support\Money::label($currency) }}</span>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <tbody>
                        <tr>
                            <th>Default slot</th>
                            <td>{{ \Illuminate\Support\Str::headline($options['slot']) }} <span class="cell-sub mono">{{ $options['size'] }}</span></td>
                        </tr>
                        <tr>
                            <th>Base CPM</th>
                            <td>{{ number_format($options['base_cpm']) }} per 1,000 impressions</td>
                        </tr>
                        <tr>
                            <th>Budget range</th>
                            <td>{{ number_format($options['min_budget']) }} – {{ number_format($options['max_budget']) }}</td>
                        </tr>
                        <tr>
                            <th>Flight length</th>
                            <td>{{ (int) $options['min_days'] }} – {{ (int) $options['max_days'] }} days</td>
                        </tr>
                        <tr>
                            <th>Frequency cap</th>
                            <td>Once per {{ (int) $options['frequency_cap_minutes'] }} minutes per viewer</td>
                        </tr>
                        <tr>
                            <th>Estimated frequency</th>
                            <td>{{ number_format((float) $options['estimated_frequency'], 1) }} impressions per reached viewer</td>
                        </tr>
                        <tr>
                            <th>Creative review</th>
                            <td>
                                @if ($options['require_review'])
                                    <span class="badge is-amber">Required</span>
                                @else
                                    <span class="badge is-green">Auto-approve</span>
                                @endif
                            </td>
                        </tr>
                        <tr>
                            <th>Open campaigns per advertiser</th>
                            <td>{{ (int) $options['max_active_campaigns'] > 0 ? number_format((int) $options['max_active_campaigns']) : 'Unlimited' }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Targeting multipliers</h2>
                <span class="cell-sub">Applied on top of the base CPM</span>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Location</th>
                            <th class="num">Multiplier</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($options['locations'] as $location)
                            <tr>
                                <td>{{ $location['label'] }}</td>
                                <td class="num">×{{ number_format((float) $location['multiplier'], 2) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Audience</th>
                            <th class="num">Multiplier</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($options['audiences'] as $audience)
                            <tr>
                                <td>{{ $audience['label'] }}</td>
                                <td class="num">×{{ number_format((float) $audience['multiplier'], 2) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    </div>
@endsection
