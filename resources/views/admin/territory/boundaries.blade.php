@extends('admin.layouts.app')

@section('title', 'Fences')
@section('heading', 'Fences')
@section('subheading', 'Where each territory actually ends, and the line an operator draws when the map is wrong')

@section('content')
    @include('admin.territory.partials.tabs')

    <div class="stat-grid">
        <div class="stat">
            <span class="stat-label">Outlines stored</span>
            <span class="stat-value">{{ number_format($stats['total']) }}</span>
            <span class="stat-hint">of {{ number_format($stats['territories']) }} territories</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">From OpenStreetMap</span>
            <span class="stat-value">{{ number_format($stats['osm']) }}</span>
            <span class="stat-hint">Imported, not drawn</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Drawn by an operator</span>
            <span class="stat-value">{{ number_format($stats['drawn']) }}</span>
            <span class="stat-hint">The import never overwrites these</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Largest fence</span>
            <span class="stat-value">{{ number_format($stats['largest'], 1) }} km²</span>
            <span class="stat-hint">{{ number_format($stats['missing']) }} still have no line</span>
        </div>
    </div>

    @if ($editing)
        @php($boundary = $editing->boundary)
        <link rel="stylesheet" href="{{ asset('web/vendor/leaflet/leaflet.css') }}?v=1.9.4">
        <section class="panel" id="fence-editor">
            <div class="panel-head">
                <div class="panel-heading">
                    <h2 class="panel-title">{{ $editing->name }}</h2>
                    <span class="badge is-gray">{{ $editing->levelLabel() }}</span>
                    @if ($boundary)
                        <span class="badge {{ $boundary->isDrawn() ? 'is-green' : 'is-blue' }}">{{ $boundary->sourceLabel() }}</span>
                    @else
                        <span class="badge is-gray">no outline yet</span>
                    @endif
                </div>
                <a class="btn btn-sm btn-muted" href="{{ route('admin.territory.boundaries', ['level' => $editing->level]) }}">Choose another territory</a>
            </div>

            <div class="panel-body">
                <div id="fence-map" style="height:min(62vh,560px);border-radius:12px;overflow:hidden;border:1px solid rgb(15 23 42 / 0.1);"></div>
                <div class="cell-sub" id="fence-readout" style="margin-top:10px;">
                    {{ $boundary
                        ? $boundary->vertex_count.' corners · '.number_format((float) $boundary->area_km2, 1).' km² · drawn '.($boundary->revised_at?->format('Y-m-d') ?? 'by the import')
                        : 'This territory has no outline, so a point inside it is answered by its centre rather than by its border.' }}
                </div>
            </div>

            <form method="POST" id="fence-form" action="{{ route('admin.territory.boundaries.save', $editing) }}">
                @csrf
                @method('PATCH')
                <div class="panel-body">
                    <div class="form-grid">
                        <div class="field" style="grid-column:1/-1;">
                            <label>Ring — <span class="cell-sub">[longitude, latitude] pairs; edit by hand or use the map</span></label>
                            <textarea class="input mono" name="ring" id="fence-ring" rows="6" spellcheck="false">{{ $boundary ? json_encode($boundary->ring) : '[]' }}</textarea>
                            <div class="cell-sub">At least 4 corners, and the last point does not need repeating — it is closed for you.</div>
                            @error('ring')<div class="cell-sub">{{ $message }}</div>@enderror
                        </div>
                        <div class="field" style="grid-column:1/-1;">
                            <label class="cell-sub">
                                Centres are never a fence: a merchant 20 km away in the same township is inside the
                                centroid rule and outside your line. The points on the map are this territory's listings —
                                draw so the ones that belong are inside.
                            </label>
                        </div>
                    </div>
                </div>
                <div class="panel-foot">
                    <button class="btn btn-sm btn-muted" type="button" id="fence-draw">Start a new outline</button>
                    <button class="btn" type="submit" id="fence-save">Save fence</button>
                    @if ($boundary)
                        <span class="cell-sub" id="fence-counts"></span>
                    @endif
                </div>
            </form>

            @if ($boundary)
                <div class="panel-foot">
                    <form method="POST" action="{{ route('admin.territory.boundaries.clear', $editing) }}" onsubmit="return confirm('Remove this fence? The imported outline comes back only after territory:import-boundaries runs again.');">
                        @csrf
                        @method('DELETE')
                        <button class="badge badge-button is-gray" type="submit">Remove fence</button>
                    </form>
                </div>
            @endif
        </section>

        <script src="{{ asset('web/vendor/leaflet/leaflet.js') }}?v=1.9.4"></script>
        <script src="{{ asset('web/map-basemap.js') }}?v={{ filemtime(public_path('web/map-basemap.js')) }}"></script>
        <script>
            (function () {
                const host = document.getElementById('fence-map');
                const ringField = document.getElementById('fence-ring');
                const readout = document.getElementById('fence-readout');
                const counts = document.getElementById('fence-counts');
                if (!host || typeof L === 'undefined' || !window.AtutuMapBasemap) {
                    if (host) host.innerHTML = '<div class="empty" style="padding:32px;">The map library could not be loaded.</div>';
                    return;
                }

                const config = @json($map);
                const merchants = @json($pending);
                const neighbours = @json($neighbours);

                const map = L.map(host, { scrollWheelZoom: false });
                AtutuMapBasemap.addBasemap(map, host, {
                    url: config.tile,
                    maxZoom: config.maxZoom,
                    attribution: config.attribution,
                    fallback: config.fallback,
                    fallbackAttribution: config.fallbackAttribution,
                });

                // [lng, lat] as stored, [lat, lng] as Leaflet wants it.
                const toLatLng = (ring) => (Array.isArray(ring) ? ring : [])
                    .filter((pair) => Array.isArray(pair) && pair.length >= 2)
                    .map((pair) => [Number(pair[1]), Number(pair[0])]);
                // Neighbour rings come from TerritoryBoundary::latLngRing(), which
                // already flipped them. Flipping twice would put a Yangon fence at
                // 96N 16E and stretch fitBounds across the whole globe.
                const asLatLng = (ring) => (Array.isArray(ring) ? ring : [])
                    .filter((pair) => Array.isArray(pair) && pair.length >= 2)
                    .map((pair) => [Number(pair[0]), Number(pair[1])]);
                const toRing = (points) => points.map((point) => [
                    Number(point[1].toFixed(6)),
                    Number(point[0].toFixed(6)),
                ]);

                const parse = (raw) => {
                    try {
                        const value = JSON.parse(raw);
                        return Array.isArray(value) ? value : [];
                    } catch (error) {
                        return null;
                    }
                };

                let vertices = toLatLng(parse(ringField.value) || []);
                let drawing = false;

                const shape = L.polygon(vertices, { color: '#2563eb', weight: 2, fillOpacity: 0.07 }).addTo(map);
                const handles = L.layerGroup().addTo(map);
                const markerLayer = L.layerGroup().addTo(map);

                const inside = (ring, lat, lng) => {
                    let hit = false;

                    for (let i = 0, j = ring.length - 1; i < ring.length; j = i++) {
                        const [yi, xi] = ring[i];
                        const [yj, xj] = ring[j];

                        if (((yi > lat) !== (yj > lat)) && (lng < ((xj - xi) * (lat - yi)) / (yj - yi) + xi)) {
                            hit = !hit;
                        }
                    }

                    return hit;
                };

                const bounds = () => {
                    const all = vertices.slice();
                    merchants.forEach((point) => all.push([point.lat, point.lng]));
                    neighbours.forEach((ring) => all.push(...asLatLng(ring.ring)));
                    if (all.length < 2) return [[config.lat - 0.05, config.lng - 0.05], [config.lat + 0.05, config.lng + 0.05]];
                    return all;
                };

                const paint = () => {
                    shape.setLatLngs(vertices);
                    handles.clearLayers();

                    vertices.forEach((point, index) => {
                        L.circleMarker(point, { radius: 5, color: '#ffffff', weight: 2, fillColor: '#2563eb', fillOpacity: 1 })
                            .addTo(handles)
                            .on('click', () => {
                                if (vertices.length > 3) {
                                    vertices.splice(index, 1);
                                    commit();
                                }
                            })
                            .on('mouseover', function () { this.openTooltip(); })
                            .bindTooltip(String(index + 1), { direction: 'top', offset: [0, -6] });
                    });

                    let within = 0;
                    markerLayer.clearLayers();

                    merchants.forEach((point) => {
                        const insideFence = vertices.length >= 3 && inside(vertices, point.lat, point.lng);
                        if (insideFence) within++;

                        L.circleMarker([point.lat, point.lng], {
                            radius: 5,
                            weight: 1.5,
                            color: '#ffffff',
                            fillColor: insideFence ? '#10b981' : '#f59e0b',
                            fillOpacity: 1,
                        }).addTo(markerLayer).bindTooltip(point.name + (insideFence ? ' · inside' : ' · outside'), { direction: 'top' });
                    });

                    neighbours.forEach((ring) => {
                        L.polygon(asLatLng(ring.ring), { color: '#94a3b8', weight: 1, dashArray: '4 4', fill: false })
                            .addTo(map)
                            .bindTooltip(ring.name + ' · ' + ring.source, { sticky: true });
                    });

                    if (counts) {
                        counts.textContent = vertices.length
                            ? vertices.length + ' corners · ' + within + ' of ' + merchants.length + ' listings inside'
                            : 'Nothing drawn yet — ' + merchants.length + ' listings to enclose';
                    }
                };

                const commit = () => {
                    ringField.value = vertices.length ? JSON.stringify(toRing(vertices)) : '[]';

                    if (readout) {
                        readout.textContent = drawing
                            ? 'Drawing: ' + vertices.length + ' corners. Click the map to add, click a corner to remove it.'
                            : readout.textContent;
                    }

                    paint();
                };

                map.on('click', (event) => {
                    if (!drawing) return;
                    vertices.push([Number(event.latlng.lat.toFixed(6)), Number(event.latlng.lng.toFixed(6))]);
                    commit();
                });

                document.getElementById('fence-draw').addEventListener('click', () => {
                    drawing = !drawing;
                    document.getElementById('fence-draw').textContent = drawing ? 'Stop drawing' : 'Start a new outline';

                    if (drawing && vertices.length === 0) {
                        readout.textContent = 'Click the map to place corners.';
                    }

                    if (!drawing) commit();
                });

                ringField.addEventListener('change', () => {
                    const value = parse(ringField.value);

                    if (value === null) {
                        readout.textContent = 'That is not a list of [longitude, latitude] pairs yet.';
                        return;
                    }

                    vertices = toLatLng(value);
                    drawing = false;
                    paint();
                    map.fitBounds(L.latLngBounds(bounds()));
                });

                document.getElementById('fence-form').addEventListener('submit', (event) => {
                    if (vertices.length < 3) {
                        event.preventDefault();
                        readout.textContent = 'A fence needs at least 3 corners before it can be saved.';
                    }
                });

                if (vertices.length) shape.setLatLngs(vertices);
                paint();
                map.fitBounds(L.latLngBounds(bounds()));
            })();
        </script>
    @else
        <section class="panel">
            <div class="panel-head">
                <div class="panel-heading">
                    <h2 class="panel-title">Territories</h2>
                    <span class="badge is-gray">{{ number_format($rows->count()) }}</span>
                </div>
                <form class="filters" method="GET" action="{{ route('admin.territory.boundaries') }}">
                    <select class="input" name="level">
                        @foreach (\App\Modules\Territory\Models\GeoDivision::LEVEL_LABELS as $value => $label)
                            <option value="{{ $value }}" @selected($level === $value)>{{ $label }}</option>
                        @endforeach
                    </select>
                    <select class="input" name="source">
                        <option value="">Any outline</option>
                        <option value="osm" @selected($source === 'osm')>Imported</option>
                        <option value="drawn" @selected($source === 'drawn')>Operator-drawn</option>
                        <option value="none" @selected($source === 'none')>Nothing yet</option>
                    </select>
                    <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Name or slug">
                    <button class="btn" type="submit">Filter</button>
                </form>
            </div>

            <div class="table-wrap">
                <table class="table">
                    <thead>
                    <tr>
                        <th>Territory</th>
                        <th>Outline</th>
                        <th class="num">Area</th>
                        <th class="num">Corners</th>
                        <th>Actions</th>
                    </tr>
                    </thead>
                    <tbody>
                    @forelse ($rows as $row)
                        <tr>
                            <td>
                                <div class="tree-text">
                                    <div class="cell-main">{{ $row->name }}</div>
                                    <div class="cell-sub">{{ $row->name_local ?: $row->slug }}</div>
                                </div>
                            </td>
                            <td>
                                @if ($row->boundary)
                                    <span class="badge {{ $row->boundary->isDrawn() ? 'is-green' : 'is-blue' }}">{{ $row->boundary->sourceLabel() }}</span>
                                    <div class="cell-sub mono">{{ $row->boundary->osm_relation_id ? 'relation '.$row->boundary->osm_relation_id : 'no OSM relation' }}</div>
                                @else
                                    <span class="badge is-gray">none</span>
                                    <div class="cell-sub">answers by centre only</div>
                                @endif
                            </td>
                            <td class="num">{{ $row->boundary ? number_format((float) $row->boundary->area_km2, 1).' km²' : '—' }}</td>
                            <td class="num">{{ $row->boundary?->vertex_count ?? '—' }}</td>
                            <td>
                                <div class="row-actions">
                                    <a class="btn btn-sm btn-muted" href="{{ route('admin.territory.boundaries', ['edit' => $row->id]) }}">Fence</a>
                                    <a class="btn btn-sm btn-muted" href="{{ route('admin.territory.agents', ['q' => $row->name]) }}">Holders</a>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="empty">No territory matches this filter.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
        </section>

        @if ($waiting->isNotEmpty())
            <section class="panel">
                <div class="panel-head">
                    <h2 class="panel-title">Waiting for an outline</h2>
                    <span class="badge is-gray">Centre only</span>
                </div>
                <div class="panel-body">
                    <p class="cell-sub">
                        A territory with no fence still governs by its subtree, but the platform cannot say whether a
                        GPS fix is inside it. These are the rows an outline should reach next.
                    </p>
                    <div class="row-actions" style="flex-wrap:wrap;gap:8px;margin-top:10px;">
                        @foreach ($waiting as $row)
                            <a class="btn btn-sm btn-muted" href="{{ route('admin.territory.boundaries', ['edit' => $row->id]) }}">
                                {{ $row->name }} · {{ \App\Modules\Territory\Models\GeoDivision::LEVEL_LABELS[$row->level] ?? $row->level }}
                            </a>
                        @endforeach
                    </div>
                </div>
            </section>
        @endif

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Where the outlines come from</h2>
                <span class="badge is-gray">Artisan</span>
            </div>
            <div class="panel-body">
                <p class="cell-sub">
                    Townships are fetched from OpenStreetMap by the relation id already recorded in
                    <code>townships.json</code>, stitched from their outer ways, and shrunk to a sane corner count.
                    The import never replaces a fence an operator drew, so a correction survives every refresh:
                </p>
                <div class="cell-sub mono">php database/data/yangon-osm/fetch-boundaries.php --noproxy &amp;&amp; php artisan territory:import-boundaries</div>
                <p class="cell-sub" style="margin-top:8px;">
                    A township drawn in several detached pieces keeps its main body only; those are listed when the
                    import runs and need a line drawn by hand.
                </p>
            </div>
        </section>
    @endif
@endsection
