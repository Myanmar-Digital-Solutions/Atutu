@extends('admin.layouts.app')

@section('title', 'Natural disasters & alerts')
@section('heading', 'Natural disasters & alerts')
@section('subheading', 'Hazard feeds, provider behaviour, cities, alert thresholds and operator bulletins')

@section('content')
    <nav class="tabs" aria-label="Weather sections">
        <a class="tab is-active" href="{{ route('admin.weather.index') }}">Overview</a>
        <a class="tab" href="{{ route('admin.weather.settings') }}">Settings</a>
        <a class="tab" href="{{ route('admin.weather.bulletins') }}">Bulletins</a>
    </nav>

    <div class="stat-grid">
        <div class="stat is-green">
            <span class="stat-label">Sample fallback</span>
            <span class="stat-value">{{ $status['sample_fallback'] ? 'On' : 'Off' }}</span>
            <span class="stat-hint">{{ $status['sample_fallback'] ? 'Labelled sample if the provider fails' : 'Returns 503 when the provider fails' }}</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Cities</span>
            <span class="stat-value">{{ number_format($cities->count()) }}</span>
            <span class="stat-hint">Picker locations</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Forecast cache</span>
            <span class="stat-value">{{ number_format($status['cache_ttl']) }}s</span>
            <span class="stat-hint">Sample cached for {{ number_format($status['sample_ttl']) }}s</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Request timeout</span>
            <span class="stat-value">{{ number_format($status['timeout']) }}s</span>
            <span class="stat-hint">Store: {{ $status['cache_store'] }}</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <div class="panel-heading">
                <h2 class="panel-title">Provider</h2>
                <span class="badge is-green">{{ $status['provider'] }}</span>
            </div>
            <div class="profile-actions">
                <a class="btn btn-sm" href="{{ route('admin.weather.settings') }}">Edit settings</a>
            </div>
        </div>
        <div class="panel-body">
            <p class="cell-sub">
                Forecasts come from Open-Meteo and are cached per coordinate pair. Alerts are derived from the
                returned daily and hourly values using the thresholds below; they are never presented as official
                government warnings. The default city is <strong>{{ ucfirst($status['default_city']) }}</strong>.
            </p>
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <div class="panel-heading">
                @php
                    $tones = ['live' => 'is-green', 'manual' => 'is-amber', 'degraded' => 'is-amber', 'unavailable' => 'is-gray', 'disabled' => 'is-gray'];
                @endphp
                <h2 class="panel-title">Hazard coverage</h2>
                <span class="badge is-gray">{{ number_format($coverage->count()) }} hazards · {{ number_format($coverage->where('status', 'live')->count()) }} feed-watched</span>
            </div>
            <div class="profile-actions">
                <a class="btn btn-sm" href="{{ route('admin.weather.bulletins') }}">Bulletins</a>
            </div>
        </div>
        <div class="panel-body">
            <p class="cell-sub">
                What can currently announce each hazard: green is a switched-on feed, amber is staff bulletins only,
                grey is switched off. This panel reads the switches rather than probing upstreams, so a dead feed
                still shows green until a member report marks it. Each source fails on its own, so a dead feed only
                removes the hazards it could have announced. Switches live under
                <a href="{{ route('admin.weather.settings') }}">Settings &rarr; Disaster feeds</a>.
            </p>
            <p class="cell-sub">
                @foreach ($coverage as $hazard)
                    <span class="badge {{ $tones[$hazard['status']] ?? 'is-gray' }}" title="{{ $hazard['note'] }}">{{ $hazard['label'] }} · {{ $hazard['label_myanmar'] }}</span>
                @endforeach
            </p>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Feed</th>
                        <th>Hazards</th>
                        <th class="num">State</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($feeds as $feed)
                        <tr>
                            <td class="cell-main">{{ $feed['label'] }}</td>
                            <td class="cell-sub">{{ $feed['hazards'] }}</td>
                            <td class="num">
                                <span class="badge {{ $feed['enabled'] ? 'is-green' : 'is-gray' }}">
                                    {{ $feed['enabled'] ? 'Live' : 'Off' }}
                                </span>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Alert thresholds</h2>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Signal</th>
                            <th class="num">Trigger</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($thresholdRows as $row)
                            <tr>
                                <td class="cell-main">{{ $row['label'] }}</td>
                                <td class="num">{{ $row['value'] !== null ? number_format((float) $row['value'], 1) : '—' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Cities</h2>
                <span class="badge is-gray">{{ number_format($cities->count()) }}</span>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>City</th>
                            <th>Key</th>
                            <th>Coordinates</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($cities as $city)
                            <tr>
                                <td>
                                    <div class="cell-main">{{ $city['name'] }}</div>
                                    <div class="cell-sub">{{ $city['myanmar'] }}</div>
                                </td>
                                <td class="mono">{{ $city['key'] }}</td>
                                <td class="cell-sub">{{ number_format($city['latitude'], 4) }}, {{ number_format($city['longitude'], 4) }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="3" class="empty">No cities configured.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    </div>
@endsection
