@extends('admin.layouts.app')

@section('title', $route->exists ? 'Edit fixed route' : 'New fixed route')
@section('heading', 'Taxi')
@section('subheading', ($route->exists ? 'Edit '.$route->name : 'New fixed route').' · Flat fare for a pickup and drop-off area')

@section('content')
    @include('admin.taxi.partials.tabs')

    <section class="panel">
        <form method="POST" action="{{ $route->exists
            ? route('admin.taxi.fixed-routes.update', $route)
            : route('admin.taxi.fixed-routes.store') }}">
            @csrf
            @if ($route->exists)
                @method('PUT')
            @endif

            @if ($errors->any())
                <div class="panel-body">
                    <div class="error-box">{{ $errors->first() }}</div>
                </div>
            @endif

            <div class="form-grid">
                <div class="field">
                    <label for="name">Route name</label>
                    <input class="input" id="name" type="text" name="name" value="{{ old('name', $route->name) }}" maxlength="120" required>
                </div>
                <div class="field">
                    <label for="code">Code (optional)</label>
                    <input class="input" id="code" type="text" name="code" value="{{ old('code', $route->code) }}" maxlength="40" placeholder="YGN-AIRPORT-SULE">
                    <div class="cell-sub">Leave blank to generate one from the name.</div>
                </div>
                <div class="field">
                    <label for="vehicle_type_id">Vehicle type</label>
                    <select class="select" id="vehicle_type_id" name="vehicle_type_id">
                        <option value="">Any vehicle type</option>
                        @foreach ($types as $type)
                            <option value="{{ $type->id }}" @selected((int) old('vehicle_type_id', $route->vehicle_type_id) === $type->id)>
                                {{ $type->name }}
                            </option>
                        @endforeach
                    </select>
                </div>
                <div class="field">
                    <label for="sort_order">Sort order</label>
                    <input class="input" id="sort_order" type="number" name="sort_order" min="0" max="1000" value="{{ old('sort_order', $route->sort_order) }}">
                </div>

                <div class="field">
                    <label for="pickup_lat">Pickup latitude</label>
                    <input class="input" id="pickup_lat" type="text" name="pickup_lat" value="{{ old('pickup_lat', $route->pickup_lat) }}" required>
                </div>
                <div class="field">
                    <label for="pickup_lng">Pickup longitude</label>
                    <input class="input" id="pickup_lng" type="text" name="pickup_lng" value="{{ old('pickup_lng', $route->pickup_lng) }}" required>
                </div>
                <div class="field">
                    <label for="pickup_address">Pickup address</label>
                    <input class="input" id="pickup_address" type="text" name="pickup_address" value="{{ old('pickup_address', $route->pickup_address) }}" maxlength="255" required>
                </div>
                <div class="field">
                    <label for="pickup_radius_m">Pickup radius (m)</label>
                    <input class="input" id="pickup_radius_m" type="number" name="pickup_radius_m" min="50" max="20000" value="{{ old('pickup_radius_m', $route->pickup_radius_m ?? 1000) }}">
                </div>

                <div class="field">
                    <label for="dropoff_lat">Drop-off latitude</label>
                    <input class="input" id="dropoff_lat" type="text" name="dropoff_lat" value="{{ old('dropoff_lat', $route->dropoff_lat) }}" required>
                </div>
                <div class="field">
                    <label for="dropoff_lng">Drop-off longitude</label>
                    <input class="input" id="dropoff_lng" type="text" name="dropoff_lng" value="{{ old('dropoff_lng', $route->dropoff_lng) }}" required>
                </div>
                <div class="field">
                    <label for="dropoff_address">Drop-off address</label>
                    <input class="input" id="dropoff_address" type="text" name="dropoff_address" value="{{ old('dropoff_address', $route->dropoff_address) }}" maxlength="255" required>
                </div>
                <div class="field">
                    <label for="dropoff_radius_m">Drop-off radius (m)</label>
                    <input class="input" id="dropoff_radius_m" type="number" name="dropoff_radius_m" min="50" max="20000" value="{{ old('dropoff_radius_m', $route->dropoff_radius_m ?? 1000) }}">
                </div>

                <div class="field">
                    <label for="fare">Flat fare ({{ \App\Modules\Wallet\Support\Money::label($route->currency ?: config('atutu.taxi.currency', 'MMK')) }})</label>
                    <input class="input" id="fare" type="number" name="fare" min="1" value="{{ old('fare', $route->fare) }}" required>
                </div>
            </div>

            <div class="form-actions">
                <input type="hidden" name="is_active" value="0">
                <input type="hidden" name="bidirectional" value="0">
                <label class="check" style="margin:0;">
                    <input type="checkbox" name="is_active" value="1" @checked((bool) old('is_active', $route->is_active ?? true))>
                    Bookable
                </label>
                <label class="check" style="margin:0;">
                    <input type="checkbox" name="bidirectional" value="1" @checked((bool) old('bidirectional', $route->bidirectional ?? true))>
                    Both directions
                </label>
                <button class="btn btn-primary" type="submit">{{ $route->exists ? 'Save route' : 'Create route' }}</button>
                <a class="btn btn-muted" href="{{ route('admin.taxi.fixed-routes') }}">Cancel</a>
            </div>
        </form>
    </section>
@endsection
