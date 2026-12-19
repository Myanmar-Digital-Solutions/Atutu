@extends('admin.layouts.app')

@section('title', 'Locations · Live map')
@section('heading', 'Locations')
@section('subheading', 'Location pings captured in the last 24 hours')

@section('content')
    @include('admin.locations.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-violet">
            <span class="stat-label">Points (24h)</span>
            <span class="stat-value">{{ number_format($stats['points']) }}</span>
            <span class="stat-hint">GPS pings in the window</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Members</span>
            <span class="stat-value">{{ number_format($stats['users']) }}</span>
            <span class="stat-hint">Unique opted-in members</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Devices</span>
            <span class="stat-value">{{ number_format($stats['devices']) }}</span>
            <span class="stat-hint">Unique installs</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.locations.map') }}">
                <select class="select" name="screen" onchange="this.form.submit()">
                    <option value="all">All screens</option>
                    @foreach ($screens as $option)
                        <option value="{{ $option }}" @selected($screen === $option)>{{ $option }}</option>
                    @endforeach
                </select>
                <noscript><button class="btn" type="submit">Filter</button></noscript>
                @if ($screen !== 'all')
                    <a class="btn btn-muted" href="{{ route('admin.locations.map') }}">Reset</a>
                @endif
            </form>
            <div class="profile-actions">
                <a class="btn btn-sm" href="{{ route('admin.locations.history') }}">Open history</a>
                <span class="badge is-gray">{{ number_format($mapPoints->count()) }} shown</span>
            </div>
        </div>
        <div class="panel-body">
            @if ($mapPoints->isNotEmpty())
                <div id="location-map" style="height: 520px; border-radius: var(--radius); overflow: hidden;"></div>
                <p class="cell-sub" style="margin: 10px 0 0;">Only users who enabled location tracking appear here. Showing the most recent {{ number_format($mapPoints->count()) }} points.</p>
            @else
                <div class="empty" style="padding: 32px;">No pings in the last 24 hours match this filter.</div>
            @endif
        </div>
    </section>

    @if ($mapPoints->isNotEmpty())
        {{-- Vendored, not unpkg: an admin on a LAN-only device gets no map at all
             from a CDN, and public/web/sw.js precaches only this copy. --}}
        <link rel="stylesheet" href="{{ asset('web/vendor/leaflet/leaflet.css') }}?v=1.9.4">
        <script src="{{ asset('web/vendor/leaflet/leaflet.js') }}?v=1.9.4"></script>
        <script src="{{ asset('web/map-basemap.js') }}?v={{ filemtime(public_path('web/map-basemap.js')) }}"></script>
        <script>
            (function () {
                const host = document.getElementById('location-map');

                if (typeof L === 'undefined' || !window.AtutuMapBasemap) {
                    host.innerHTML =
                        '<div class="empty" style="padding: 24px;">Map tiles could not be loaded.</div>';
                    return;
                }

                const points = {{ Illuminate\Support\Js::from($mapPoints) }};

                function escape(value) {
                    return String(value ?? '').replace(/[&<>"']/g, function (character) {
                        return {
                            '&': '&amp;',
                            '<': '&lt;',
                            '>': '&gt;',
                            '"': '&quot;',
                            "'": '&#39;',
                        }[character];
                    });
                }

                const map = L.map('location-map', { scrollWheelZoom: false });

                AtutuMapBasemap.addBasemap(map, host, {
                    url: @json(config('atutu.taxi.map.tile_url')),
                    maxZoom: {{ (int) config('atutu.taxi.map.max_zoom', 19) }},
                    attribution: @json(config('atutu.taxi.map.tile_attribution')),
                    fallback: @json(config('atutu.taxi.map.tile_fallback_url', '')),
                    fallbackAttribution: @json(config('atutu.taxi.map.tile_fallback_attribution', '')),
                });

                const bounds = [];

                points.forEach(function (point) {
                    const accuracy = point.accuracy === null || point.accuracy === undefined
                        ? ''
                        : '<br>' + Math.round(point.accuracy) + ' m accuracy';

                    L.circleMarker([point.lat, point.lng], {
                        radius: 6,
                        weight: 2,
                        color: '#4f46e5',
                        fillColor: '#4f46e5',
                        fillOpacity: 0.45,
                    })
                        .addTo(map)
                        .bindPopup(
                            '<strong>' + escape(point.screen) + '</strong><br>' +
                            escape(point.user || 'Anonymous') + accuracy + '<br>' +
                            escape(point.at || '')
                        );

                    bounds.push([point.lat, point.lng]);
                });

                if (bounds.length === 1) {
                    map.setView(bounds[0], 15);
                } else {
                    map.fitBounds(bounds, { padding: [30, 30] });
                }
            })();
        </script>
    @endif
@endsection
