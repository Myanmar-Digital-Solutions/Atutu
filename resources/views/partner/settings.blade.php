@extends('partner.layouts.app')

@section('title', 'Restaurant settings')
@section('heading', 'Restaurant settings')
@section('subheading', $restaurant->name.' · storefront, delivery and kitchen defaults')

@section('content')
    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Storefront</h2>
                <span class="badge {{ $restaurant->accepts_orders ? 'is-green' : 'is-amber' }}">
                    {{ $restaurant->accepts_orders ? 'Accepting orders' : 'Paused' }}
                </span>
            </div>
            <div class="panel-body">
                <div class="form-grid">
                    <div class="field">
                        <label>Seller</label>
                        <div class="cell-main">{{ $restaurant->name }}</div>
                        <div class="cell-sub mono">{{ $restaurant->slug }} · #{{ $restaurant->id }}</div>
                    </div>
                    <div class="field">
                        <label>Public page</label>
                        <a class="panel-link" href="{{ route('restaurants.public', $restaurant->slug) }}" target="_blank" rel="noopener">
                            {{ route('restaurants.public', $restaurant->slug) }}
                        </a>
                        <div class="cell-sub">Share this link anywhere — customers see the menu without signing in.</div>
                    </div>
                    <div class="field">
                        <label>Status</label>
                        <div class="cell-main">{{ ucfirst($restaurant->status) }}</div>
                    </div>
                    <div class="field">
                        <label>Commission</label>
                        <div class="cell-main">{{ $restaurant->effectiveCommissionRate() }}%</div>
                    </div>
                </div>
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Kitchen state</h2>
            </div>
            <div class="panel-body">
                <p class="cell-sub" style="margin-top: 0;">
                    Pausing stops new orders immediately. Orders already in the queue stay in the kitchen board so you can finish them.
                </p>
                <form method="POST" action="{{ route('partner.accepting') }}">
                    @csrf
                    <button class="btn {{ $restaurant->accepts_orders ? 'btn-danger' : 'btn-success' }}" type="submit">
                        {{ $restaurant->accepts_orders ? 'Pause new orders' : 'Start accepting orders' }}
                    </button>
                </form>
            </div>
        </section>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Delivery &amp; kitchen defaults</h2>
        </div>
        <form method="POST" action="{{ route('partner.settings.update') }}">
            @csrf
            @method('PUT')
            <div class="panel-body">
                <div class="form-grid">
                    <div class="field">
                        <label for="preparation_minutes">Preparation (minutes)</label>
                        <input class="input" id="preparation_minutes" name="preparation_minutes" type="number" min="0" max="240" value="{{ old('preparation_minutes', $restaurant->preparation_minutes ?? 20) }}">
                    </div>
                    <div class="field">
                        <label for="min_order_amount">Minimum order ({{ \App\Modules\Wallet\Support\Money::label($currency) }})</label>
                        <input class="input" id="min_order_amount" name="min_order_amount" type="number" min="0" max="10000000" value="{{ old('min_order_amount', $restaurant->min_order_amount ?? 0) }}">
                    </div>
                    <div class="field">
                        <label for="delivery_minutes">Delivery estimate (minutes)</label>
                        <input class="input" id="delivery_minutes" name="delivery_minutes" type="number" min="1" max="240" value="{{ old('delivery_minutes', $restaurant->delivery_minutes) }}" placeholder="Auto: prep + 15">
                    </div>
                    <div class="field">
                        <label for="shipping_fee">Delivery fee ({{ \App\Modules\Wallet\Support\Money::label($currency) }})</label>
                        <input class="input" id="shipping_fee" name="shipping_fee" type="number" min="0" max="1000000" value="{{ old('shipping_fee', $restaurant->shipping_fee ?? 0) }}">
                    </div>
                    <div class="field">
                        <label for="free_shipping_threshold">Free delivery over ({{ \App\Modules\Wallet\Support\Money::label($currency) }})</label>
                        <input class="input" id="free_shipping_threshold" name="free_shipping_threshold" type="number" min="0" max="10000000" value="{{ old('free_shipping_threshold', $restaurant->free_shipping_threshold) }}" placeholder="Off">
                    </div>
                    <div class="field">
                        <label for="cuisines">Cuisines (comma separated)</label>
                        <input class="input" id="cuisines" name="cuisines" maxlength="255" value="{{ old('cuisines', implode(', ', $restaurant->cuisineList())) }}" placeholder="Burmese, Thai, Drinks">
                    </div>
                    <div class="field" style="grid-column: 1 / -1;">
                        <label for="delivery_note">Delivery / pickup note</label>
                        <input class="input" id="delivery_note" name="delivery_note" maxlength="500" value="{{ old('delivery_note', $restaurant->delivery_note) }}" placeholder="Ring the bell at the side gate">
                    </div>
                    <div class="field">
                        <label>Accepting orders</label>
                        <label class="check"><input type="checkbox" name="accepts_orders" value="1" @checked(old('accepts_orders', $restaurant->accepts_orders))> Open the kitchen</label>
                    </div>
                    <div class="field">
                        <label>Fulfilment</label>
                        <label class="check"><input type="checkbox" name="pickup_enabled" value="1" @checked(old('pickup_enabled', $restaurant->pickup_enabled))> Pickup</label>
                        <label class="check"><input type="checkbox" name="delivery_enabled" value="1" @checked(old('delivery_enabled', $restaurant->delivery_enabled))> Delivery</label>
                    </div>
                </div>
            </div>
            <div class="panel-body" style="padding-top: 0;">
                <button class="btn btn-primary" type="submit">Save settings</button>
            </div>
        </form>
    </section>
@endsection
