@extends('admin.layouts.app')

@section('title', 'Edit '.$vehicleType->name.' fares')
@section('heading', 'Taxi')
@section('subheading', 'Edit fare · '.$vehicleType->name.' · '.$vehicleType->code.' · '.$vehicleType->currency.' · applies to new quotes only')

@section('content')
    @include('admin.taxi.partials.tabs')

    <section class="panel">
        <form method="POST" action="{{ route('admin.taxi.vehicle-types.update', $vehicleType) }}">
            @csrf
            @method('PUT')

            @if ($errors->any())
                <div class="panel-body">
                    <div class="error-box">{{ $errors->first() }}</div>
                </div>
            @endif

            <div class="form-grid">
                <div class="field">
                    <label for="name">Display name</label>
                    <input class="input" id="name" type="text" name="name" value="{{ old('name', $vehicleType->name) }}" maxlength="80" required>
                </div>
                <div class="field">
                    <label for="description">Description</label>
                    <input class="input" id="description" type="text" name="description" value="{{ old('description', $vehicleType->description) }}" maxlength="255">
                </div>
                <div class="field">
                    <label for="capacity">Seats</label>
                    <input class="input" id="capacity" type="number" name="capacity" min="1" max="20" value="{{ old('capacity', $vehicleType->capacity) }}" required>
                </div>
                <div class="field">
                    <label for="sort_order">Sort order</label>
                    <input class="input" id="sort_order" type="number" name="sort_order" min="0" max="1000" value="{{ old('sort_order', $vehicleType->sort_order) }}">
                </div>
                <div class="field">
                    <label for="base_fare">Base fare ({{ \App\Modules\Wallet\Support\Money::label($vehicleType->currency) }})</label>
                    <input class="input" id="base_fare" type="number" name="base_fare" min="0" value="{{ old('base_fare', $vehicleType->base_fare) }}" required>
                </div>
                <div class="field">
                    <label for="per_km_fare">Per kilometre</label>
                    <input class="input" id="per_km_fare" type="number" name="per_km_fare" min="0" value="{{ old('per_km_fare', $vehicleType->per_km_fare) }}" required>
                </div>
                <div class="field">
                    <label for="kilometre_fare">Per km (kilometre mode)</label>
                    <input class="input" id="kilometre_fare" type="number" name="kilometre_fare" min="0" value="{{ old('kilometre_fare', $vehicleType->kilometre_fare) }}" placeholder="{{ $vehicleType->per_km_fare }}">
                    <div class="cell-sub">Optional. Leave blank to reuse the metered per-km rate.</div>
                </div>
                <div class="field">
                    <label for="per_minute_fare">Per minute</label>
                    <input class="input" id="per_minute_fare" type="number" name="per_minute_fare" min="0" value="{{ old('per_minute_fare', $vehicleType->per_minute_fare) }}" required>
                </div>
                <div class="field">
                    <label for="minimum_fare">Minimum fare</label>
                    <input class="input" id="minimum_fare" type="number" name="minimum_fare" min="0" value="{{ old('minimum_fare', $vehicleType->minimum_fare) }}" required>
                </div>
                <div class="field">
                    <label for="cancellation_fee">Late cancellation fee</label>
                    <input class="input" id="cancellation_fee" type="number" name="cancellation_fee" min="0" value="{{ old('cancellation_fee', $vehicleType->cancellation_fee) }}" required>
                </div>
                <div class="field">
                    <label for="waiting_per_minute">Waiting fee per minute</label>
                    <input class="input" id="waiting_per_minute" type="number" name="waiting_per_minute" min="0" value="{{ old('waiting_per_minute', $vehicleType->waiting_per_minute) }}" required>
                </div>
                <div class="field">
                    <label for="long_distance_after_km">Long-distance after (km)</label>
                    <input class="input" id="long_distance_after_km" type="number" name="long_distance_after_km" min="0" max="1000" step="0.1" value="{{ old('long_distance_after_km', $vehicleType->long_distance_after_km) }}">
                    <div class="cell-sub">0 disables the tier. Example: 10 means kilometres after the 10th use the long-distance rate.</div>
                </div>
                <div class="field">
                    <label for="long_distance_per_km_fare">Long-distance per km</label>
                    <input class="input" id="long_distance_per_km_fare" type="number" name="long_distance_per_km_fare" min="0" value="{{ old('long_distance_per_km_fare', $vehicleType->long_distance_per_km_fare) }}">
                    <div class="cell-sub">Required when a distance threshold is set.</div>
                </div>
                <div class="field">
                    <label for="max_fare">Maximum fare cap ({{ \App\Modules\Wallet\Support\Money::label($vehicleType->currency) }})</label>
                    <input class="input" id="max_fare" type="number" name="max_fare" min="0" value="{{ old('max_fare', $vehicleType->max_fare) }}">
                    <div class="cell-sub">Caps the metered fare before night, peak, weather and luggage surcharges. 0 means no cap.</div>
                </div>
                <div class="field">
                    <label for="peak_surcharge_bps">Peak surcharge (basis points)</label>
                    <input class="input" id="peak_surcharge_bps" type="number" name="peak_surcharge_bps" min="0" max="10000" value="{{ old('peak_surcharge_bps', $vehicleType->peak_surcharge_bps) }}" placeholder="{{ config('atutu.taxi.peak.surcharge_bps', 0) }}">
                    <div class="cell-sub">Leave blank to use the platform default ({{ number_format((int) config('atutu.taxi.peak.surcharge_bps', 0) / 100, 2) }}%).</div>
                </div>
                <div class="field">
                    <label for="platform_fee_bps">Commission (basis points)</label>
                    <input class="input" id="platform_fee_bps" type="number" name="platform_fee_bps" min="0" max="10000" value="{{ old('platform_fee_bps', $vehicleType->platform_fee_bps) }}" placeholder="{{ config('atutu.taxi.platform_fee_bps', 1500) }}">
                    <div class="cell-sub">Leave blank to use the platform default ({{ number_format(config('atutu.taxi.platform_fee_bps', 1500) / 100, 2) }}%).</div>
                </div>
                <div class="field">
                    <label for="luggage_fee">Luggage fee ({{ \App\Modules\Wallet\Support\Money::label($vehicleType->currency) }})</label>
                    <input class="input" id="luggage_fee" type="number" name="luggage_fee" min="0" value="{{ old('luggage_fee', $vehicleType->luggage_fee) }}">
                    <div class="cell-sub">Added when the rider flags luggage at booking.</div>
                </div>
                <div class="field">
                    <label for="night_surcharge_bps">Night surcharge (basis points)</label>
                    <input class="input" id="night_surcharge_bps" type="number" name="night_surcharge_bps" min="0" max="10000" value="{{ old('night_surcharge_bps', $vehicleType->night_surcharge_bps) }}" placeholder="{{ config('atutu.taxi.night.surcharge_bps', 0) }}">
                    <div class="cell-sub">Leave blank to use the platform default ({{ number_format((int) config('atutu.taxi.night.surcharge_bps', 0) / 100, 2) }}%).</div>
                </div>
            </div>

            @php($selectedModes = (array) old('fare_modes', $vehicleType->fareModes()))
            <div class="panel-body" style="border-top:1px solid var(--border, #e5e7eb);">
                <div class="cell-sub" style="margin-bottom:8px;">Fare modes offered on this vehicle type</div>
                <div style="display:flex;flex-wrap:wrap;gap:18px;">
                    @foreach (\App\Modules\Taxi\Models\TaxiVehicleType::FARE_MODES as $mode)
                        <label class="check" style="margin:0;">
                            <input type="checkbox" name="fare_modes[]" value="{{ $mode }}" @checked(in_array($mode, $selectedModes, true))>
                            {{ ucfirst($mode) }}
                        </label>
                    @endforeach
                </div>
                <div class="field" style="margin-top:14px;max-width:320px;">
                    <label for="default_fare_mode">Default fare mode</label>
                    @php($defaultMode = old('default_fare_mode', $vehicleType->defaultFareMode()))
                    <select class="select" id="default_fare_mode" name="default_fare_mode">
                        @foreach (\App\Modules\Taxi\Models\TaxiVehicleType::FARE_MODES as $mode)
                            <option value="{{ $mode }}" @selected($defaultMode === $mode)>{{ ucfirst($mode) }}</option>
                        @endforeach
                    </select>
                    <div class="cell-sub">Used when a rider does not pick a mode. Unticked modes hide the option in the app.</div>
                </div>
            </div>

            <div class="form-actions">
                <input type="hidden" name="is_active" value="0">
                <label class="check" style="margin:0;">
                    <input type="checkbox" name="is_active" value="1" @checked((bool) old('is_active', $vehicleType->is_active))>
                    Bookable in the app
                </label>
                <button class="btn btn-primary" type="submit">Save fares</button>
                <a class="btn" href="{{ route('admin.taxi.fare-calculator', ['vehicle_type_id' => $vehicleType->id]) }}">Test in calculator</a>
                <a class="btn btn-muted" href="{{ route('admin.taxi.vehicle-types') }}">Cancel</a>
            </div>
        </form>
    </section>

    <section class="panel">
        <div class="panel-body">
            <p class="cell-sub" style="margin:0;">
                Fare = base + distance × per-km + time × per-minute, multiplied by surge, then the
                {{ \App\Modules\Wallet\Support\Money::format((int) config('atutu.taxi.rounding_step', 50), $vehicleType->currency) }}
                rounding step, minimum fare, maximum cap, night, peak, weather and luggage rules apply in that order.
                Distance beyond the long-distance threshold uses the tier rate. Quotes already issued keep their quoted price.
            </p>
        </div>
    </section>
@endsection
