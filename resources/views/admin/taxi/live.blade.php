@extends('admin.layouts.app')

@section('title', 'Taxi live board')
@section('heading', 'Taxi')
@section('subheading', 'Active rides and online drivers, refreshed automatically')

@section('content')
    @include('admin.taxi.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-red">
            <span class="stat-label">Active rides</span>
            <span class="stat-value">{{ number_format($stats['active']) }}</span>
            <span class="stat-hint">Not yet completed or cancelled</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Searching</span>
            <span class="stat-value">{{ number_format($stats['searching']) }}</span>
            <span class="stat-hint">Waiting for a driver to accept</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">On trip</span>
            <span class="stat-value">{{ number_format($stats['on_trip']) }}</span>
            <span class="stat-hint">Driver arrived or driving</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Drivers online</span>
            <span class="stat-value">{{ number_format($stats['online']) }}</span>
            <span class="stat-hint">{{ number_format($stats['scheduled']) }} scheduled rides waiting</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Live map</h2>
            <div style="display:flex;gap:8px;align-items:center;">
                <span class="badge is-green">Drivers online</span>
                <span class="badge is-red">Active rides</span>
            </div>
        </div>
        <div class="panel-body">
            <div id="taxi-live-map" style="height: 440px; border-radius: var(--radius); overflow: hidden;"></div>
            <p class="cell-sub" style="margin: 10px 0 0;">Green car pins are online drivers with a recent GPS fix. Ride pins link to the ride detail; the dashed line joins pickup and dropoff.</p>
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Active rides</h2>
            <div style="display:flex;gap:8px;align-items:center;">
                <span class="badge is-gray">Auto-refresh 20s</span>
                <a class="btn btn-sm" href="{{ route('admin.taxi.live') }}">Refresh now</a>
            </div>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Ride</th>
                        <th>Rider</th>
                        <th>Driver</th>
                        <th>Route</th>
                        <th class="num">Fare</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($rides as $ride)
                        <tr>
                            <td>
                                <a class="mono" href="{{ route('admin.taxi.rides.show', $ride) }}">{{ $ride->code }}</a>
                                <div class="cell-sub">{{ $ride->created_at?->diffForHumans() }}</div>
                            </td>
                            <td>
                                <div class="cell-main">{{ $ride->rider?->displayName() ?? 'Deleted rider' }}</div>
                                <div class="cell-sub mono">{{ $ride->rider?->phone }}</div>
                            </td>
                            <td>
                                @if ($ride->driver)
                                    <div class="cell-main">{{ $ride->driver->user?->displayName() ?? 'Deleted driver' }}</div>
                                    <div class="cell-sub mono">{{ $ride->driver->plate_number }}</div>
                                @else
                                    <span class="badge is-amber">Searching</span>
                                @endif
                            </td>
                            <td>
                                <div class="cell-main">{{ $ride->pickup_address }}</div>
                                <div class="cell-sub">→ {{ $ride->dropoff_address }}</div>
                            </td>
                            <td class="num">{{ number_format($ride->fare()) }}</td>
                            <td>
                                <span class="badge {{ match ($ride->status) {
                                    'in_progress' => 'is-green',
                                    'arrived' => 'is-blue',
                                    'searching' => 'is-amber',
                                    default => 'is-gray',
                                } }}">{{ ucfirst(str_replace('_', ' ', $ride->status)) }}</span>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="empty">No active rides right now.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Drivers online</h2>
            <a class="btn btn-sm" href="{{ route('admin.taxi.drivers.index', ['status' => 'approved']) }}">Driver roster</a>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Driver</th>
                        <th>Vehicle</th>
                        <th>Location</th>
                        <th>Last fix</th>
                        <th class="num">Rating</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($drivers as $driver)
                        <tr>
                            <td>
                                <div class="cell-main">{{ $driver->user?->displayName() ?? 'Deleted member' }}</div>
                                <div class="cell-sub mono">{{ $driver->user?->phone }}</div>
                            </td>
                            <td>
                                <div class="cell-main">{{ $driver->vehicle_make }} {{ $driver->vehicle_model }}</div>
                                <div class="cell-sub">{{ $driver->vehicleType?->name }} · {{ $driver->plate_number }}</div>
                            </td>
                            <td class="mono">
                                @if ($driver->current_lat !== null && $driver->current_lng !== null)
                                    {{ number_format($driver->current_lat, 5) }}, {{ number_format($driver->current_lng, 5) }}
                                @else
                                    <span class="cell-sub">No GPS fix</span>
                                @endif
                            </td>
                            <td>
                                @if ($driver->location_updated_at)
                                    {{ $driver->location_updated_at->diffForHumans() }}
                                @elseif ($driver->last_online_at)
                                    {{ $driver->last_online_at->diffForHumans() }}
                                @else
                                    <span class="cell-sub">—</span>
                                @endif
                            </td>
                            <td class="num">{{ number_format($driver->rating_avg, 2) }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="empty">No approved drivers are online.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <script>
        window.setTimeout(function () {
            if (!document.hidden) {
                window.location.reload();
            }
        }, 20000);
    </script>

    @php
        $mapDriversData = $drivers
            ->filter(fn ($driver) => $driver->current_lat !== null && $driver->current_lng !== null)
            ->map(fn ($driver) => [
                'lat' => (float) $driver->current_lat,
                'lng' => (float) $driver->current_lng,
                'name' => $driver->user?->displayName() ?? 'Driver',
                'plate' => $driver->plate_number,
                'type' => $driver->vehicleType?->name,
                'at' => optional($driver->location_updated_at)->diffForHumans(),
            ])
            ->values();

        $mapRidesData = $rides
            ->map(fn ($ride) => [
                'code' => $ride->code,
                'url' => route('admin.taxi.rides.show', $ride),
                'status' => str_replace('_', ' ', $ride->status),
                'driver' => $ride->driver?->user?->displayName(),
                'pickup' => [
                    'lat' => (float) $ride->pickup_lat,
                    'lng' => (float) $ride->pickup_lng,
                    'address' => $ride->pickup_address,
                ],
                'dropoff' => [
                    'lat' => (float) $ride->dropoff_lat,
                    'lng' => (float) $ride->dropoff_lng,
                    'address' => $ride->dropoff_address,
                ],
            ])
            ->values();
    @endphp

    <link rel="stylesheet" href="{{ asset('web/vendor/leaflet/leaflet.css') }}?v=1.9.4">
    <script src="{{ asset('web/vendor/leaflet/leaflet.js') }}?v=1.9.4"></script>
    <script src="{{ asset('web/map-basemap.js') }}?v={{ filemtime(public_path('web/map-basemap.js')) }}"></script>
    <style>
        .taxi-admin-pin {
            display: grid;
            place-items: center;
            width: 28px;
            height: 28px;
            border-radius: 50%;
            border: 2px solid #fff;
            box-shadow: 0 2px 8px rgb(0 0 0 / 0.35);
            font-weight: 700;
            font-size: 12px;
            color: #fff;
        }
        .taxi-admin-pin.is-driver { background: #10b981; }
        .taxi-admin-pin.is-pickup { background: #2563eb; }
        .taxi-admin-pin.is-dropoff { background: #f59e0b; }
        .leaflet-popup-content { font-size: 12.5px; }
    </style>
    <script>
        (function () {
            const host = document.getElementById('taxi-live-map');
            if (!host) return;

            if (typeof L === 'undefined' || !window.AtutuMapBasemap) {
                host.innerHTML = '<div class="empty" style="padding: 32px;">Map tiles could not be loaded.</div>';
                return;
            }

            const config = {
                tile: @json(config('atutu.taxi.map.tile_url')),
                attribution: @json(config('atutu.taxi.map.tile_attribution')),
                fallback: @json(config('atutu.taxi.map.tile_fallback_url', '')),
                fallbackAttribution: @json(config('atutu.taxi.map.tile_fallback_attribution', '')),
                maxZoom: {{ (int) config('atutu.taxi.map.max_zoom', 19) }},
                lat: {{ (float) config('atutu.taxi.map.default_lat', 16.8409) }},
                lng: {{ (float) config('atutu.taxi.map.default_lng', 96.1735) }},
                zoom: {{ (int) config('atutu.taxi.map.default_zoom', 13) }},
            };

            const drivers = @json($mapDriversData);
            const rides = @json($mapRidesData);

            const escape = (value) => String(value ?? '').replace(/[&<>"']/g, (character) => ({
                '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;',
            }[character]));

            const map = L.map(host, { scrollWheelZoom: false });
            AtutuMapBasemap.addBasemap(map, host, {
                url: config.tile,
                maxZoom: config.maxZoom,
                attribution: config.attribution,
                fallback: config.fallback,
                fallbackAttribution: config.fallbackAttribution,
            });

            const icon = (kind, label) => L.divIcon({
                className: '',
                html: '<span class="taxi-admin-pin is-' + kind + '">' + label + '</span>',
                iconSize: [28, 28],
                iconAnchor: [14, 14],
            });

            const bounds = [];

            drivers.forEach((driver) => {
                L.marker([driver.lat, driver.lng], { icon: icon('driver', 'D') })
                    .addTo(map)
                    .bindPopup(
                        '<strong>' + escape(driver.name) + '</strong><br>' +
                        escape(driver.type || 'Taxi') + ' · ' + escape(driver.plate || '—') +
                        (driver.at ? '<br><span style="color:#64748b;">GPS ' + escape(driver.at) + '</span>' : '')
                    );
                bounds.push([driver.lat, driver.lng]);
            });

            rides.forEach((ride) => {
                const line = [
                    [ride.pickup.lat, ride.pickup.lng],
                    [ride.dropoff.lat, ride.dropoff.lng],
                ];

                L.polyline(line, {
                    color: '#ef4444',
                    weight: 2,
                    opacity: 0.55,
                    dashArray: '6 6',
                }).addTo(map);

                L.marker(line[0], { icon: icon('pickup', 'P') })
                    .addTo(map)
                    .bindPopup('<strong>' + escape(ride.code) + '</strong><br>Pickup<br>' + escape(ride.pickup.address) + '<br><a href="' + ride.url + '">Open ride</a>');

                L.marker(line[1], { icon: icon('dropoff', 'D') })
                    .addTo(map)
                    .bindPopup('<strong>' + escape(ride.code) + '</strong><br>Dropoff<br>' + escape(ride.dropoff.address) + '<br><a href="' + ride.url + '">Open ride</a>');

                bounds.push(line[0], line[1]);
            });

            if (bounds.length === 1) {
                map.setView(bounds[0], 15);
            } else if (bounds.length > 1) {
                map.fitBounds(bounds, { padding: [30, 30] });
            } else {
                map.setView([config.lat, config.lng], config.zoom);
            }
        })();
    </script>
@endsection
