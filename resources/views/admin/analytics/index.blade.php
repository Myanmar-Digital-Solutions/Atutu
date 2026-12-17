@extends('admin.layouts.app')

@section('title', 'Analytics')
@section('heading', 'Analytics')
@section('subheading')
    Growth, engagement, commerce and moderation over the last {{ $days }} days
@endsection

@section('content')
    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Reporting window</h2>
            <form class="filters" method="GET" action="{{ route('admin.analytics.index') }}">
                <select class="select" name="days" onchange="this.form.submit()">
                    @foreach ([7 => 'Last 7 days', 14 => 'Last 14 days', 30 => 'Last 30 days', 90 => 'Last 90 days'] as $value => $label)
                        <option value="{{ $value }}" @selected($days === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </form>
        </div>
    </section>

    <div class="stat-grid">
        <div class="stat">
            <span class="stat-label">User base</span>
            <span class="stat-value">{{ number_format($overview['users']) }}</span>
            <span class="stat-hint">{{ number_format($overview['new_users']) }} new in window</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Daily active members</span>
            <span class="stat-value">{{ number_format($overview['dau']) }}</span>
            <span class="stat-hint">Active today</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">App installs</span>
            <span class="stat-value">{{ number_format($overview['installs']) }}</span>
            <span class="stat-hint">{{ number_format($overview['active_installs']) }} active · {{ number_format($overview['uninstalls']) }} uninstalled</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Revenue</span>
            <span class="stat-value">{{ number_format($overview['revenue']) }}</span>
            <span class="stat-hint">{{ number_format($overview['orders']) }} orders · {{ number_format($overview['payments']) }} payments</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Open reports</span>
            <span class="stat-value">{{ number_format($overview['open_reports']) }}</span>
            <span class="stat-hint">Awaiting moderation</span>
        </div>
    </div>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Messages per day</h2>
                <span class="badge is-violet">{{ number_format($overview['messages']) }} total</span>
            </div>
            <div class="panel-body">
                @php($peak = max(1, (int) $series->max('messages')))
                <div class="chart">
                    @foreach ($series as $day)
                        <div class="chart-col">
                            <span class="chart-value">{{ number_format($day['messages']) }}</span>
                            <div class="chart-bar" style="height: {{ max(3, (int) round(($day['messages'] / $peak) * 100)) }}%"></div>
                            <span class="chart-label">{{ $day['label'] }}</span>
                        </div>
                    @endforeach
                </div>
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Revenue per day</h2>
                <span class="badge is-green">{{ \App\Modules\Wallet\Support\Money::format($overview['revenue'], config('atutu.shop.currency', 'MMK')) }}</span>
            </div>
            <div class="panel-body">
                @php($revenuePeak = max(1, (int) $series->max('revenue')))
                <div class="chart">
                    @foreach ($series as $day)
                        <div class="chart-col">
                            <span class="chart-value">{{ number_format($day['revenue']) }}</span>
                            <div class="chart-bar" style="height: {{ max(3, (int) round(($day['revenue'] / $revenuePeak) * 100)) }}%; background: linear-gradient(180deg, #10b981, #a7f3d0);"></div>
                            <span class="chart-label">{{ $day['label'] }}</span>
                        </div>
                    @endforeach
                </div>
            </div>
        </section>
    </div>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">New installs and members</h2>
            </div>
            <div class="panel-body flush">
                @foreach ($series as $day)
                    <div class="list-row">
                        <div class="list-main">
                            <div class="cell-main">{{ $day['label'] }}</div>
                            <div class="cell-sub">{{ number_format($day['installs']) }} installs · {{ number_format($day['users']) }} new members</div>
                        </div>
                        <span class="badge is-gray">{{ number_format($day['orders']) }} orders</span>
                    </div>
                @endforeach
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Top products</h2>
                <a class="panel-link" href="{{ route('admin.shop.products.index') }}">Catalog</a>
            </div>
            <div class="panel-body flush">
                @forelse ($topProducts as $product)
                    <div class="list-row">
                        <div class="list-main">
                            <div class="cell-main">{{ $product['name'] }}</div>
                            <div class="cell-sub">{{ number_format($product['quantity']) }} sold</div>
                        </div>
                        <span class="cell-main">{{ number_format($product['revenue']) }}</span>
                    </div>
                @empty
                    <div class="empty">No paid orders yet.</div>
                @endforelse
            </div>
        </section>
    </div>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Orders by status</h2>
                <a class="panel-link" href="{{ route('admin.shop.orders.index') }}">Orders</a>
            </div>
            <div class="panel-body flush">
                @forelse ($orderStatuses as $status => $total)
                    <div class="list-row">
                        <div class="list-main"><div class="cell-main">{{ ucfirst($status) }}</div></div>
                        <span class="badge is-gray">{{ number_format($total) }}</span>
                    </div>
                @empty
                    <div class="empty">No orders yet.</div>
                @endforelse
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Payments by status</h2>
                <a class="panel-link" href="{{ route('admin.payments.index') }}">Payments</a>
            </div>
            <div class="panel-body flush">
                @forelse ($paymentStatuses as $status => $total)
                    <div class="list-row">
                        <div class="list-main"><div class="cell-main">{{ ucfirst($status) }}</div></div>
                        <span class="badge is-gray">{{ number_format($total) }}</span>
                    </div>
                @empty
                    <div class="empty">No payments yet.</div>
                @endforelse
            </div>
        </section>
    </div>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Stickiness</h2>
                @php($stickyPeak = max(1, $stickiness['mau']))
                <span class="badge {{ $stickiness['ratio'] >= 20 ? 'is-green' : 'is-gray' }}">Daily over monthly · {{ $stickiness['ratio'] }}%</span>
            </div>
            <div class="panel-body flush">
                <div class="bar-list">
                    @foreach ([
                        ['label' => 'Active today', 'value' => $stickiness['dau'], 'tone' => 'is-green'],
                        ['label' => 'This week', 'value' => $stickiness['wau'], 'tone' => ''],
                        ['label' => 'This month', 'value' => $stickiness['mau'], 'tone' => 'is-amber'],
                    ] as $band)
                        <div class="bar-row">
                            <span class="bar-label">{{ $band['label'] }}</span>
                            <div class="bar-track">
                                <div class="bar-fill {{ $band['tone'] }}" style="width: {{ max(2, (int) round(($band['value'] / $stickyPeak) * 100)) }}%;"></div>
                            </div>
                            <span class="bar-value">{{ number_format($band['value']) }}</span>
                        </div>
                    @endforeach
                </div>
                <p class="chart-caption">Being active means posting a message or opening the app. Each bar counts a member once, today, this week and this month.</p>
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Activation funnel</h2>
                <span class="badge is-gray">Whole member base</span>
            </div>
            <div class="panel-body flush">
                <div class="bar-list">
                    @foreach ($funnel as $index => $step)
                        @php($funnelTone = ['is-green', '', 'is-amber', 'is-green'][$index] ?? '')
                        <div class="bar-row">
                            <span class="bar-label">{{ $step['label'] }}</span>
                            <div class="bar-track">
                                <div class="bar-fill {{ $funnelTone }}" style="width: {{ max(2, $step['share']) }}%;"></div>
                            </div>
                            <span class="bar-value">{{ number_format($step['count']) }} · {{ $step['share'] }}%</span>
                        </div>
                        @if ($step['dropped'] !== null && $step['dropped'] > 0)
                            <div class="bar-note">
                                {{ number_format($step['dropped']) }} stopped here · {{ $step['hint'] }}
                            </div>
                        @endif
                    @endforeach
                </div>
            </div>
        </section>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Retention cohorts</h2>
            <span class="badge is-gray">{{ number_format($retention['joined']) }} members signed up in these weeks</span>
        </div>
        <div class="panel-body">
            <table class="mini-table">
                <thead>
                    <tr>
                        <th>Joined week</th>
                        <th class="num">Size</th>
                        @foreach ($retention['spans'] as $span)
                            <th class="num">{{ $span === 0 ? 'Week 0' : '+'.$span }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @forelse ($retention['cohorts'] as $cohort)
                        <tr>
                            <td>{{ $cohort['label'] }}</td>
                            <td class="num">{{ number_format($cohort['size']) }}</td>
                            @foreach ($cohort['retained'] as $share)
                                <td class="num">
                                    @if ($share === null)
                                        <span class="badge is-gray">—</span>
                                    @else
                                        <span class="badge {{ $share >= 40 ? 'is-green' : ($share >= 15 ? 'is-amber' : 'is-red') }}">{{ $share }}%</span>
                                    @endif
                                </td>
                            @endforeach
                        </tr>
                    @empty
                        <tr>
                            <td colspan="{{ count($retention['spans']) + 2 }}" class="empty">Nobody joined in these weeks.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
            <p class="chart-caption">The share of each sign-up week that came back to post or open the app in the weeks after. Weeks nobody joined in are left out, and cells for weeks that have not happened yet stay blank.</p>
        </div>
    </section>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Mini app reach</h2>
                <a class="panel-link" href="{{ route('admin.miniapps.index') }}">Launcher</a>
            </div>
            <div class="panel-body flush">
                @if (empty($miniApps['rows']))
                    <div class="empty">No app opened in this window.</div>
                @else
                    <div class="bar-list">
                        @foreach ($miniApps['rows'] as $app)
                            <div class="bar-row">
                                <span class="bar-label">{{ $app['name'] }}</span>
                                <div class="bar-track">
                                    <div class="bar-fill" style="width: {{ max(2, $app['share']) }}%;"></div>
                                </div>
                                <span class="bar-value">{{ number_format($app['members']) }}</span>
                            </div>
                        @endforeach
                    </div>
                    <p class="chart-caption">
                        {{ number_format($miniApps['people']) }} members reached
                        {{ number_format($miniApps['apps']) }} apps in this window. Each member counts once per app.
                    </p>
                @endif
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Where members are</h2>
                <span class="badge is-gray">{{ number_format($geo['people']) }} members reported a location</span>
            </div>
            <div class="panel-body flush">
                @if (empty($geo['rows']))
                    <div class="empty">No location reports in this window.</div>
                @else
                    <div class="bar-list">
                        @foreach ($geo['rows'] as $place)
                            <div class="bar-row">
                                <span class="bar-label">{{ $place['name'] }}</span>
                                <div class="bar-track">
                                    <div class="bar-fill is-green" style="width: {{ max(2, $place['share']) }}%;"></div>
                                </div>
                                <span class="bar-value">{{ number_format($place['members']) }}</span>
                            </div>
                        @endforeach
                    </div>
                    @if (! empty($geo['platforms']))
                        <p class="chart-caption">
                            Devices reporting:
                            @foreach ($geo['platforms'] as $platform)
                                {{ $platform['name'] }} {{ number_format($platform['devices']) }}@if (! $loop->last) · @endif
                            @endforeach
                        </p>
                    @endif
                @endif
            </div>
        </section>
    </div>
@endsection
