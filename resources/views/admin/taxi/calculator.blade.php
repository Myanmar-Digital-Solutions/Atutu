@extends('admin.layouts.app')

@section('title', 'Taxi fare calculator')
@section('heading', 'Taxi')
@section('subheading', 'Price any distance with the live rules before publishing a rate change')

@section('content')
    @include('admin.taxi.partials.tabs')

    <section class="panel">
        <div class="panel-head">
            <div>
                <h2 class="panel-title">Trip inputs</h2>
                <p class="cell-sub" style="margin:6px 0 0;">
                    Duration is optional. Leave it blank to estimate from the platform average speed.
                </p>
            </div>
            <div style="display:flex;gap:8px;">
                <a class="btn btn-sm" href="{{ route('admin.taxi.vehicle-types') }}">Fare settings</a>
                <a class="btn btn-sm" href="{{ route('admin.taxi.pricing-rules') }}">Pricing rules</a>
            </div>
        </div>

        @if ($errors->any())
            <div class="panel-body">
                <div class="error-box">{{ $errors->first() }}</div>
            </div>
        @endif

        @if ($types->isEmpty())
            <div class="panel-body">
                <div class="cell-sub">No vehicle types exist yet. Create or seed a taxi catalog first.</div>
            </div>
        @else
            <form method="GET" action="{{ route('admin.taxi.fare-calculator') }}">
                <div class="panel-body">
                    <div class="form-grid">
                        <div class="field">
                            <label for="vehicle_type_id">Vehicle type</label>
                            <select class="select" id="vehicle_type_id" name="vehicle_type_id" onchange="this.form.submit()">
                                @foreach ($types as $option)
                                    <option value="{{ $option->id }}" @selected($type?->id === $option->id)>
                                        {{ $option->name }} · {{ $option->code }}
                                    </option>
                                @endforeach
                            </select>
                        </div>
                        <div class="field">
                            <label for="distance_km">Distance (km)</label>
                            <input class="input" id="distance_km" type="number" name="distance_km" min="0.1" max="1000" step="0.1" value="{{ $input['distance_km'] }}" required>
                        </div>
                        <div class="field">
                            <label for="duration_minutes">Duration (minutes)</label>
                            <input class="input" id="duration_minutes" type="number" name="duration_minutes" min="0" max="1440" value="{{ $input['duration_minutes'] }}" placeholder="Auto from distance">
                        </div>
                        <div class="field">
                            <label for="fare_mode">Fare mode</label>
                            <select class="select" id="fare_mode" name="fare_mode">
                                @foreach ([...$type->fareModes(), \App\Modules\Taxi\Models\TaxiVehicleType::MODE_ROUTE] as $mode)
                                    <option value="{{ $mode }}" @selected($input['fare_mode'] === $mode)>
                                        {{ ucfirst($mode) }}
                                    </option>
                                @endforeach
                            </select>
                        </div>
                        <div class="field">
                            <label for="surge">Surge multiplier</label>
                            <input class="input" id="surge" type="number" name="surge" min="1" max="5" step="0.05" value="{{ $input['surge'] }}">
                        </div>
                        <div class="field">
                            <label for="at">Price at</label>
                            <input class="input" id="at" type="datetime-local" name="at" value="{{ $input['at'] }}">
                            <div class="cell-sub">Night and peak windows are checked against this time.</div>
                        </div>
                        <div class="field">
                            <label for="offered_fare">Negotiated offer</label>
                            <input class="input" id="offered_fare" type="number" name="offered_fare" min="0" value="{{ $input['offered_fare'] }}" placeholder="Negotiated mode only">
                        </div>
                        <div class="field">
                            <label for="fixed_route_fare">Fixed route fare</label>
                            <input class="input" id="fixed_route_fare" type="number" name="fixed_route_fare" min="0" value="{{ $input['fixed_route_fare'] }}" placeholder="Route mode only">
                        </div>
                        <div class="field">
                            <label class="check" for="has_luggage" style="margin:0;">
                                <input type="hidden" name="has_luggage" value="0">
                                <input id="has_luggage" type="checkbox" name="has_luggage" value="1" @checked($input['has_luggage'])>
                                Rider has luggage
                            </label>
                        </div>
                    </div>
                </div>
                <div class="form-actions">
                    <button class="btn btn-primary" type="submit">Calculate fare</button>
                    <a class="btn btn-muted" href="{{ route('admin.taxi.fare-calculator', ['vehicle_type_id' => $type?->id]) }}">Reset</a>
                </div>
            </form>
        @endif
    </section>

    @if ($type !== null)
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Rate card · {{ $type->name }}</h2>
                <span class="badge {{ $type->is_active ? 'is-green' : 'is-gray' }}">
                    {{ $type->is_active ? 'Bookable' : 'Hidden' }}
                </span>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <tbody>
                        <tr>
                            <th>Base fare</th>
                            <td class="num">{{ number_format($type->base_fare) }}</td>
                            <th>Per minute</th>
                            <td class="num">{{ number_format($type->per_minute_fare) }}</td>
                        </tr>
                        <tr>
                            <th>Per km</th>
                            <td class="num">
                                {{ number_format($type->per_km_fare) }}
                                @if ($type->kilometre_fare !== null && (int) $type->kilometre_fare !== (int) $type->per_km_fare)
                                    <div class="cell-sub">km mode {{ number_format($type->kilometre_fare) }}</div>
                                @endif
                            </td>
                            <th>Long-distance rate</th>
                            <td class="num">
                                @if ($type->hasDistanceTier())
                                    {{ number_format($type->long_distance_per_km_fare) }} after
                                    {{ rtrim(rtrim(number_format((float) $type->long_distance_after_km, 1), '0'), '.') }} km
                                @else
                                    Flat rate
                                @endif
                            </td>
                        </tr>
                        <tr>
                            <th>Minimum fare</th>
                            <td class="num">{{ number_format($type->minimum_fare) }}</td>
                            <th>Maximum fare cap</th>
                            <td class="num">{{ $type->max_fare > 0 ? number_format($type->max_fare) : 'None' }}</td>
                        </tr>
                        <tr>
                            <th>Night surcharge</th>
                            <td class="num">{{ number_format($type->nightSurchargeBps() / 100, 2) }}%</td>
                            <th>Peak surcharge</th>
                            <td class="num">{{ number_format($type->peakSurchargeBps() / 100, 2) }}%</td>
                        </tr>
                        <tr>
                            <th>Commission</th>
                            <td class="num">{{ number_format($type->platformFeeBps() / 100, 2) }}%</td>
                            <th>Currency</th>
                            <td class="num mono">{{ \App\Modules\Wallet\Support\Money::label($type->currency) }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>
    @endif

    @if ($result !== null && $type !== null)
        @php
            $rounding = max(0, (int) $result['total_fare'] - (
                (int) $result['fare_portion']
                + (int) $result['night_surcharge']
                + (int) $result['peak_surcharge']
                + (int) $result['weather_surcharge']
                + (int) $result['luggage_fee']
            ));
            $currency = $type->currency;
        @endphp

        <section class="panel">
            <div class="panel-head">
                <div>
                    <h2 class="panel-title">Fare breakdown</h2>
                    <p class="cell-sub" style="margin:6px 0 0;">
                        {{ ucfirst((string) $result['fare_mode']) }} · {{ number_format((float) $result['distance_km'], 1) }} km ·
                        {{ number_format((int) $result['duration_minutes']) }} min ·
                        surge ×{{ number_format((float) $result['surge_multiplier'], 2) }}
                    </p>
                </div>
                <div style="display:flex;gap:6px;">
                    <span class="badge {{ $nightActive ? 'is-amber' : 'is-gray' }}">Night {{ $nightActive ? 'active' : 'off' }}</span>
                    <span class="badge {{ $peakActive ? 'is-amber' : 'is-gray' }}">Peak {{ $peakActive ? 'active' : 'off' }}</span>
                </div>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <tbody>
                        <tr>
                            <th>Base fare</th>
                            <td class="num">{{ \App\Modules\Wallet\Support\Money::format((int) $result['base_fare'], $currency) }}</td>
                        </tr>
                        <tr>
                            <th>Distance fare</th>
                            <td class="num">
                                {{ \App\Modules\Wallet\Support\Money::format((int) $result['distance_fare'], $currency) }}
                                @if ((float) $result['long_distance_km'] > 0)
                                    <div class="cell-sub">
                                        Includes {{ number_format((float) $result['long_distance_km'], 1) }} km at the long-distance rate
                                    </div>
                                @endif
                            </td>
                        </tr>
                        <tr>
                            <th>Time fare</th>
                            <td class="num">{{ \App\Modules\Wallet\Support\Money::format((int) $result['time_fare'], $currency) }}</td>
                        </tr>
                        <tr>
                            <th>Minimum fare adjustment</th>
                            <td class="num">{{ \App\Modules\Wallet\Support\Money::format((int) $result['minimum_adjustment'], $currency) }}</td>
                        </tr>
                        <tr>
                            <th>Maximum fare cap discount</th>
                            <td class="num">−{{ \App\Modules\Wallet\Support\Money::format((int) $result['fare_cap_adjustment'], $currency) }}</td>
                        </tr>
                        <tr>
                            <th>Fare portion after minimum and cap</th>
                            <td class="num"><strong>{{ \App\Modules\Wallet\Support\Money::format((int) $result['fare_portion'], $currency) }}</strong></td>
                        </tr>
                        <tr>
                            <th>Night surcharge</th>
                            <td class="num">{{ \App\Modules\Wallet\Support\Money::format((int) $result['night_surcharge'], $currency) }}</td>
                        </tr>
                        <tr>
                            <th>Peak surcharge</th>
                            <td class="num">{{ \App\Modules\Wallet\Support\Money::format((int) $result['peak_surcharge'], $currency) }}</td>
                        </tr>
                        <tr>
                            <th>Weather surcharge</th>
                            <td class="num">{{ \App\Modules\Wallet\Support\Money::format((int) $result['weather_surcharge'], $currency) }}</td>
                        </tr>
                        <tr>
                            <th>Luggage fee</th>
                            <td class="num">{{ \App\Modules\Wallet\Support\Money::format((int) $result['luggage_fee'], $currency) }}</td>
                        </tr>
                        <tr>
                            <th>Rounding to step</th>
                            <td class="num">{{ \App\Modules\Wallet\Support\Money::format($rounding, $currency) }}</td>
                        </tr>
                        <tr>
                            <th>Rider pays</th>
                            <td class="num"><strong>{{ \App\Modules\Wallet\Support\Money::format((int) $result['total_fare'], $currency) }}</strong></td>
                        </tr>
                        @if ((int) $result['fare_min'] !== (int) $result['fare_max'])
                            <tr>
                                <th>Estimate range</th>
                                <td class="num">
                                    {{ number_format((int) $result['fare_min']) }} – {{ \App\Modules\Wallet\Support\Money::format((int) $result['fare_max'], $currency) }}
                                </td>
                            </tr>
                        @endif
                        <tr>
                            <th>Platform commission</th>
                            <td class="num">{{ \App\Modules\Wallet\Support\Money::format($platformFee, $currency) }}</td>
                        </tr>
                        <tr>
                            <th>Driver earnings</th>
                            <td class="num">{{ \App\Modules\Wallet\Support\Money::format($driverEarnings, $currency) }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <div class="panel-foot">
                <span class="cell-sub">
                    Priced at {{ $at?->format('M j, Y H:i') }}. Fixed, route and negotiated fares can ignore night/peak parts of this estimate.
                </span>
            </div>
        </section>
    @endif
@endsection
