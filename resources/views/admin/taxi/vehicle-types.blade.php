@extends('admin.layouts.app')

@section('title', 'Taxi fares')
@section('heading', 'Taxi')
@section('subheading', 'Vehicle types, per-kilometre pricing and commission')

@section('content')
    @include('admin.taxi.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">Vehicle types</span>
            <span class="stat-value">{{ number_format($types->count()) }}</span>
            <span class="stat-hint">{{ number_format($types->where('is_active', true)->count()) }} active</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Drivers</span>
            <span class="stat-value">{{ number_format((int) $types->sum('drivers_count')) }}</span>
            <span class="stat-hint">Across all types</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Rides</span>
            <span class="stat-value">{{ number_format((int) $types->sum('rides_count')) }}</span>
            <span class="stat-hint">Completed and active</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Average 5 km</span>
            <span class="stat-value">{{ number_format((int) round($types->avg('sample_fare_5km') ?? 0)) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label(config('atutu.taxi.currency', 'MMK')) }} sample fare</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Vehicle types</h2>
            <div style="display:flex;gap:8px;">
                <a class="btn btn-sm" href="{{ route('admin.taxi.pricing-rules') }}">Pricing rules</a>
                <a class="btn btn-sm" href="{{ route('admin.taxi.fare-calculator') }}">Fare calculator</a>
                <a class="btn btn-sm" href="{{ route('admin.taxi.drivers.index') }}">Drivers</a>
            </div>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Type</th>
                        <th class="num">Seats</th>
                        <th class="num">Base</th>
                        <th class="num">Per km</th>
                        <th class="num">Long distance</th>
                        <th class="num">5 km</th>
                        <th class="num">10 km</th>
                        <th class="num">Minimum</th>
                        <th class="num">Fare cap</th>
                        <th class="num">Surcharges</th>
                        <th class="num">Commission</th>
                        <th class="num">Drivers</th>
                        <th class="num">Rides</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($types as $type)
                        <tr>
                            <td>
                                <div class="cell-main">{{ $type->name }}</div>
                                <div class="cell-sub mono">{{ $type->code }}</div>
                            </td>
                            <td class="num">{{ $type->capacity }}</td>
                            <td class="num">{{ number_format($type->base_fare) }}</td>
                            <td class="num">
                                {{ number_format($type->per_km_fare) }}
                                <div class="cell-sub">+ {{ number_format($type->per_minute_fare) }}/min</div>
                                @if ($type->kilometre_fare !== null && (int) $type->kilometre_fare !== (int) $type->per_km_fare)
                                    <div class="cell-sub">km mode {{ number_format($type->kilometre_fare) }}/km</div>
                                @endif
                            </td>
                            <td class="num">
                                @if ($type->hasDistanceTier())
                                    {{ number_format($type->long_distance_per_km_fare) }}
                                    <div class="cell-sub">after {{ rtrim(rtrim(number_format((float) $type->long_distance_after_km, 1), '0'), '.') }} km</div>
                                @else
                                    <span class="cell-sub">Flat rate</span>
                                @endif
                            </td>
                            <td class="num">{{ number_format($type->sample_fare_5km) }}</td>
                            <td class="num">{{ number_format($type->sample_fare_10km) }}</td>
                            <td class="num">
                                {{ number_format($type->minimum_fare) }}
                                <div class="cell-sub">
                                    @if ($type->minimum_binds_km > 0)
                                        until {{ rtrim(rtrim(number_format($type->minimum_binds_km, 1), '0'), '.') }} km
                                    @else
                                        no minimum
                                    @endif
                                </div>
                            </td>
                            <td class="num">
                                {{ $type->max_fare > 0 ? number_format($type->max_fare) : '—' }}
                            </td>
                            <td class="num">
                                <div class="cell-sub">Night {{ number_format($type->nightSurchargeBps() / 100, 1) }}%</div>
                                <div class="cell-sub">Peak {{ number_format($type->peakSurchargeBps() / 100, 1) }}%</div>
                            </td>
                            <td class="num">{{ number_format($type->platformFeeBps() / 100, 2) }}%</td>
                            <td class="num">{{ number_format($type->drivers_count) }}</td>
                            <td class="num">{{ number_format($type->rides_count) }}</td>
                            <td>
                                <span class="badge {{ $type->is_active ? 'is-green' : 'is-gray' }}">
                                    {{ $type->is_active ? 'Bookable' : 'Hidden' }}
                                </span>
                            </td>
                            <td>
                                <div style="display:flex;gap:8px;">
                                    <a class="btn btn-sm" href="{{ route('admin.taxi.vehicle-types.edit', $type) }}">Edit</a>
                                    <a class="btn btn-sm btn-muted" href="{{ route('admin.taxi.fare-calculator', ['vehicle_type_id' => $type->id]) }}">Calculate</a>
                                    <form method="POST" action="{{ route('admin.taxi.vehicle-types.toggle', $type) }}">
                                        @csrf
                                        <button class="btn btn-sm btn-muted" type="submit">{{ $type->is_active ? 'Hide' : 'Show' }}</button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="15" class="empty">No vehicle types yet. Seed the taxi catalog to start pricing rides.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection
