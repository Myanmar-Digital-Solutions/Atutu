@extends('territory.layouts.app')

@section('title', 'My boundary')
@section('heading', 'My fence on the map')
@section('subheading', $hasFence
    ? 'The line Atutu holds for '.$territory?->fullName().', and which of your merchants it reaches'
    : 'No outline is held for '.$territory?->fullName().' yet — your ground is answered by its centre')

@section('content')
    <div class="stat-grid">
        <div class="stat">
            <span class="stat-label">Listings placed</span>
            <span class="stat-value">{{ number_format($stats['merchants']) }}</span>
            <span class="stat-hint">With a coordinate on my ground</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Inside the fence</span>
            <span class="stat-value">{{ number_format($stats['inside']) }}</span>
            <span class="stat-hint">{{ $hasFence ? 'The line says these are yours' : 'Counted by the territory ladder' }}</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Outside the line</span>
            <span class="stat-value">{{ number_format($stats['outside']) }}</span>
            <span class="stat-hint">{{ $hasFence ? 'Refused as not in your ground' : 'No fence drawn yet' }}</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Open with Atutu</span>
            <span class="stat-value">{{ number_format($open) }}</span>
            <span class="stat-hint">Requests waiting for an answer</span>
        </div>
    </div>

    @if ($hasFence)
        <link rel="stylesheet" href="{{ asset('web/vendor/leaflet/leaflet.css') }}?v=1.9.4">
        <section class="panel">
            <div class="panel-head">
                <div class="panel-heading">
                    <h2 class="panel-title">{{ $territory?->fullName() }}</h2>
                    <span class="badge is-gray">{{ number_format($stats['fences']) }} outline{{ $stats['fences'] === 1 ? '' : 's' }} below me</span>
                </div>
                <a class="btn btn-sm btn-muted" href="{{ route('agent.requests') }}">Ask for a change</a>
            </div>

            <div class="panel-body">
                <div id="fence-map" style="height:min(56vh,520px);border-radius:12px;overflow:hidden;border:1px solid rgb(15 23 42 / 0.1);"></div>
                <div class="cell-sub" style="margin-top:10px;">
                    Reading only — a representative cannot move a border. If the line is wrong, say so and Atutu redraws it:
                    <a href="{{ route('agent.requests') }}">open a request</a>.
                </div>
            </div>
        </section>

        <script src="{{ asset('web/vendor/leaflet/leaflet.js') }}?v=1.9.4"></script>
        <script src="{{ asset('web/map-basemap.js') }}?v={{ filemtime(public_path('web/map-basemap.js')) }}"></script>
        <script>
            (function () {
                const host = document.getElementById('fence-map');
                if (!host || typeof L === 'undefined' || !window.AtutuMapBasemap) {
                    if (host) host.innerHTML = '<div class="empty" style="padding:32px;">The map library could not be loaded.</div>';
                    return;
                }

                const config = @json($map);
                const fences = @json($rings);
                const merchants = @json($points);

                const map = L.map(host, { scrollWheelZoom: false });
                AtutuMapBasemap.addBasemap(map, host, {
                    url: config.tile,
                    maxZoom: config.maxZoom,
                    attribution: config.attribution,
                    fallback: config.fallback,
                    fallbackAttribution: config.fallbackAttribution,
                });

                const shapes = L.layerGroup().addTo(map);
                const pins = L.layerGroup().addTo(map);
                const all = [];

                fences.forEach((fence) => {
                    // latLngRing() has already flipped the stored [lng, lat] order.
                    const ring = (fence.ring || []).map((pair) => [Number(pair[0]), Number(pair[1])]);
                    if (ring.length < 3) return;

                    L.polygon(ring, {
                        color: '#2563eb',
                        weight: 2,
                        fillOpacity: 0.06,
                        dashArray: fence.level === 'township' ? null : '4 4',
                    }).bindTooltip(fence.name + ' — ' + fence.source).addTo(shapes);

                    all.push(...ring);
                });

                merchants.forEach((point) => {
                    L.circleMarker([point.lat, point.lng], {
                        radius: 6,
                        color: point.inside ? '#16a34a' : '#64748b',
                        fillColor: point.inside ? '#16a34a' : '#94a3b8',
                        fillOpacity: 0.85,
                        weight: 2,
                    }).bindTooltip(point.name + (point.inside ? ' · inside' : ' · outside the line')).addTo(pins);

                    all.push([point.lat, point.lng]);
                });

                if (all.length >= 2) {
                    map.fitBounds(all, { padding: [24, 24] });
                } else {
                    map.setView([config.lat, config.lng], 12);
                }
            })();
        </script>
    @else
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">No fence on the map yet</h2>
                <span class="badge is-gray">Centroid rule</span>
            </div>
            <div class="panel-body">
                <p class="cell-sub">
                    Your territory is on the ladder, so a merchant filed under it — or under a ward inside it —
                    is on your ground. What has not happened yet is an outline being drawn around it. Until one is,
                    a shop near the edge can read as yours when it is not, and a shop just outside can read as
                    somebody else's when it is yours.
                </p>
                <p class="cell-sub" style="margin-top:8px;">
                    Atutu can draw it from the OpenStreetMap border, and an admin can correct the line.
                    <a href="{{ route('agent.requests') }}">Ask for your fence to be drawn</a> if this is costing you work.
                </p>
            </div>
        </section>
    @endif

    @if ($hasFence && $outside !== [])
        <section class="panel">
            <div class="panel-head">
                <div class="panel-heading">
                    <h2 class="panel-title">On my ground, outside my line</h2>
                    <span class="badge is-gray">{{ number_format(count($outside)) }}</span>
                </div>
            </div>
            <div class="panel-body">
                <p class="cell-sub">
                    These are filed under your territory, so you inherit them from the ladder — but the fence
                    does not reach them. Expect a write here to be refused as outside the ground. Either the
                    fence is wrong or the listing is: both are worth a request, and the request says which.
                </p>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                    <tr>
                        <th>Merchant</th>
                        <th>Area filed under</th>
                        <th>Where it sits</th>
                        <th>If it is wrong</th>
                    </tr>
                    </thead>
                    <tbody>
                    @foreach ($outside as $business)
                        <tr>
                            <td>
                                <div class="cell-main">{{ $business->name }}</div>
                                <div class="cell-sub mono">{{ number_format((float) $business->latitude, 5) }}, {{ number_format((float) $business->longitude, 5) }}</div>
                            </td>
                            <td class="cell-sub">{{ $business->area?->name ?? 'No area' }}</td>
                            <td class="cell-sub">{{ $business->area?->geoDivision?->name ?: 'Not bridged to a territory' }}</td>
                            <td>
                                <a class="btn btn-sm btn-muted" href="{{ route('agent.requests', ['business' => $business->id]) }}">Tell Atutu</a>
                            </td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @endif

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">How the line is used against you</h2>
        </div>
        <div class="panel-body">
            <p class="cell-sub">
                A listing you did not file belongs to the shop, not to you — you can read it and add it to your
                book, and everything else is a request. What the fence decides is which ground you are answerable
                for: it narrows the ladder rather than widening it, so a shop the line excludes is never assigned
                to you, and one it includes is yours to look after even if the ward name is unfamiliar.
            </p>
        </div>
    </section>
@endsection
