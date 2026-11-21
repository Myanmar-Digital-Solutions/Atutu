@extends('admin.layouts.app')

@section('title', 'New restaurant')
@section('heading', 'Restaurants')
@section('subheading', 'Create a restaurant storefront for an existing Atutu account')

@section('content')
    <p><a class="panel-link" href="{{ route('admin.restaurants.index') }}">&larr; Back to restaurants</a></p>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Restaurant details</h2>
            <span class="badge is-gray">Dishes are added from the partner portal</span>
        </div>
        <form method="POST" action="{{ route('admin.restaurants.store') }}">
            @csrf
            <div class="panel-body">
                <div class="form-grid">
                    <div class="field">
                        <label for="owner_phone">Owner phone</label>
                        <input class="input" id="owner_phone" name="owner_phone" value="{{ old('owner_phone') }}" required placeholder="09xxxxxxxxx">
                        <div class="cell-sub">The Atutu account that will manage this restaurant. It must not already own a seller.</div>
                    </div>
                    <div class="field">
                        <label for="name">Restaurant name</label>
                        <input class="input" id="name" name="name" maxlength="120" required value="{{ old('name') }}" placeholder="Shwe Kitchen">
                    </div>
                    <div class="field">
                        <label for="phone">Public phone</label>
                        <input class="input" id="phone" name="phone" maxlength="40" value="{{ old('phone') }}" placeholder="09123456789">
                    </div>
                    <div class="field">
                        <label for="cuisines">Cuisines</label>
                        <input class="input" id="cuisines" name="cuisines" maxlength="255" value="{{ old('cuisines') }}" placeholder="Burmese, Thai, Drinks">
                    </div>
                    <div class="field">
                        <label for="city">City</label>
                        <input class="input" id="city" name="city" maxlength="80" value="{{ old('city', 'Yangon') }}">
                    </div>
                    <div class="field">
                        <label for="address">Address</label>
                        <input class="input" id="address" name="address" maxlength="255" value="{{ old('address') }}">
                    </div>
                    <div class="field" style="grid-column: 1 / -1;">
                        <label for="description">Description</label>
                        <input class="input" id="description" name="description" maxlength="500" value="{{ old('description') }}" placeholder="Home-style Burmese noodles and curries">
                    </div>
                    <div class="field">
                        <label for="preparation_minutes">Preparation (minutes)</label>
                        <input class="input" id="preparation_minutes" name="preparation_minutes" type="number" min="0" max="240" value="{{ old('preparation_minutes', 20) }}">
                    </div>
                    <div class="field">
                        <label for="delivery_minutes">Delivery estimate (minutes)</label>
                        <input class="input" id="delivery_minutes" name="delivery_minutes" type="number" min="1" max="240" value="{{ old('delivery_minutes') }}" placeholder="Auto: prep + 15">
                    </div>
                    <div class="field">
                        <label for="shipping_fee">Delivery fee ({{ \App\Modules\Wallet\Support\Money::label($currency) }})</label>
                        <input class="input" id="shipping_fee" name="shipping_fee" type="number" min="0" max="1000000" value="{{ old('shipping_fee', 0) }}">
                    </div>
                    <div class="field">
                        <label for="free_shipping_threshold">Free delivery over ({{ \App\Modules\Wallet\Support\Money::label($currency) }})</label>
                        <input class="input" id="free_shipping_threshold" name="free_shipping_threshold" type="number" min="0" max="10000000" value="{{ old('free_shipping_threshold') }}" placeholder="Off">
                    </div>
                </div>
            </div>
            <div class="panel-body" style="padding-top: 0;">
                <button class="btn btn-primary" type="submit">Create restaurant</button>
            </div>
        </form>
    </section>
@endsection
