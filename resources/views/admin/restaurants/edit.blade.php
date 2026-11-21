@extends('admin.layouts.app')

@section('title', 'Edit '.$vendor->name)
@section('heading', 'Restaurants')
@section('subheading', $vendor->name.' · Profile')

@section('content')
    <p><a class="panel-link" href="{{ route('admin.restaurants.show', $vendor) }}">&larr; Back to restaurant</a></p>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Restaurant profile</h2>
            <span class="badge is-gray mono">{{ $vendor->slug }}</span>
        </div>
        <form method="POST" action="{{ route('admin.restaurants.update', $vendor) }}">
            @csrf
            @method('PUT')
            <div class="panel-body">
                <div class="form-grid">
                    <div class="field">
                        <label for="name">Restaurant name</label>
                        <input class="input" id="name" name="name" maxlength="120" required value="{{ old('name', $vendor->name) }}">
                    </div>
                    <div class="field">
                        <label for="phone">Public phone</label>
                        <input class="input" id="phone" name="phone" maxlength="40" value="{{ old('phone', $vendor->phone) }}">
                    </div>
                    <div class="field">
                        <label for="cuisines">Cuisines (comma separated)</label>
                        <input class="input" id="cuisines" name="cuisines" maxlength="255" value="{{ old('cuisines', implode(', ', $vendor->cuisineList())) }}" placeholder="Burmese, Thai, Drinks">
                    </div>
                    <div class="field">
                        <label for="city">City</label>
                        <input class="input" id="city" name="city" maxlength="80" value="{{ old('city', $vendor->city) }}">
                    </div>
                    <div class="field" style="grid-column: 1 / -1;">
                        <label for="address">Address</label>
                        <input class="input" id="address" name="address" maxlength="255" value="{{ old('address', $vendor->address) }}">
                    </div>
                    <div class="field" style="grid-column: 1 / -1;">
                        <label for="description">Description</label>
                        <input class="input" id="description" name="description" maxlength="500" value="{{ old('description', $vendor->description) }}" placeholder="Home-style Burmese noodles and curries">
                    </div>
                </div>
            </div>
            <div class="panel-body" style="padding-top: 0;">
                <button class="btn btn-primary" type="submit">Save profile</button>
                <a class="btn" href="{{ route('admin.restaurants.show', $vendor) }}">Cancel</a>
            </div>
        </form>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Public page</h2>
            <span class="badge is-violet">Shareable</span>
        </div>
        <div class="panel-body">
            <p class="cell-sub" style="margin-top: 0;">Anyone can open this page without signing in. Use it in bios, chats and Google listings.</p>
            <a class="panel-link mono" href="{{ route('restaurants.public', $vendor->slug) }}" target="_blank" rel="noopener">
                {{ route('restaurants.public', $vendor->slug) }}
            </a>
        </div>
    </section>
@endsection
