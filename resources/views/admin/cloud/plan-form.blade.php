@extends('admin.layouts.app')

@php
    $rate = (int) config('atutu.cloud.price_per_gb_monthly', 6000);
    $currency = (string) config('atutu.cloud.currency', 'ATT');
@endphp

@section('title', $plan->exists ? 'Edit storage pack' : 'New storage pack')
@section('heading', 'Cloud storage')
@section('subheading', $plan->exists ? 'Edit storage pack · '.$plan->name : 'New storage pack · Name a bundle of gigabytes and price it')

@section('content')
    @include('admin.cloud.partials.tabs')

    <section class="panel">
        <form method="POST" action="{{ $plan->exists ? route('admin.cloud.plans.update', $plan) : route('admin.cloud.plans.store') }}">
            @csrf
            @if ($plan->exists)
                @method('PUT')
            @endif

            @if ($errors->any())
                <div class="panel-body">
                    <div class="error-box">{{ $errors->first() }}</div>
                </div>
            @endif

            <div class="form-grid">
                <div class="field">
                    <label for="name">Name</label>
                    <input class="input" id="name" type="text" name="name" value="{{ old('name', $plan->name) }}" maxlength="80" required>
                </div>
                <div class="field">
                    <label for="slug">Slug</label>
                    <input class="input mono" id="slug" type="text" name="slug" value="{{ old('slug', $plan->slug) }}" maxlength="60" placeholder="auto-generated">
                </div>
                <div class="field">
                    <label for="gigabytes">Gigabytes</label>
                    <input class="input" id="gigabytes" type="number" name="gigabytes" value="{{ old('gigabytes', $plan->gigabytes ?? 1) }}" min="1" max="1024" required>
                    <div class="cell-sub">Buying {{ old('gigabytes', $plan->gigabytes ?? 1) }} GB by the gigabyte costs {{ number_format((int) old('gigabytes', $plan->gigabytes ?? 1) * $rate) }} {{ $currency }} a month.</div>
                </div>
                <div class="field">
                    <label for="price_monthly">Monthly price ({{ $currency }})</label>
                    <input class="input" id="price_monthly" type="number" name="price_monthly" value="{{ old('price_monthly', $plan->price_monthly ?? $rate) }}" min="0" required>
                </div>
                <div class="field">
                    <label for="price_yearly">Yearly price ({{ $currency }})</label>
                    <input class="input" id="price_yearly" type="number" name="price_yearly" value="{{ old('price_yearly', $plan->price_yearly) }}" min="0" placeholder="not sold yearly">
                    <div class="cell-sub">Blank or zero means this pack is monthly only; a member cannot pick a yearly window for it.</div>
                </div>
                <div class="field">
                    <label for="currency">Currency</label>
                    <input class="input mono" id="currency" type="text" name="currency" value="{{ old('currency', $plan->currency ?? $currency) }}" maxlength="3" required>
                </div>
                <div class="field">
                    <label for="badge">Badge</label>
                    <input class="input" id="badge" type="text" name="badge" value="{{ old('badge', $plan->badge) }}" maxlength="40" placeholder="Most popular">
                </div>
                <div class="field">
                    <label for="position">Order</label>
                    <input class="input" id="position" type="number" name="position" value="{{ old('position', $plan->position ?? 0) }}" min="0" max="9999">
                </div>
                <div class="field full">
                    <label for="description">Description</label>
                    <input class="input" id="description" type="text" name="description" value="{{ old('description', $plan->description) }}" maxlength="300" placeholder="Shown under the pack name on the buy screen">
                </div>
                <div class="field">
                    <label class="check">
                        <input type="checkbox" name="is_active" value="1" @checked(old('is_active', $plan->is_active ?? true))>
                        <span>On sale</span>
                    </label>
                    <div class="cell-sub">Off hides the pack from the buy screen.</div>
                </div>
                <div class="field">
                    <label class="check">
                        <input type="checkbox" name="is_public" value="1" @checked(old('is_public', $plan->is_public ?? true))>
                        <span>Show to everyone</span>
                    </label>
                    <div class="cell-sub">Uncheck to keep the pack for a pilot: purchasable by grant, invisible in the catalogue.</div>
                </div>
            </div>

            <div class="panel-foot">
                <button class="btn btn-primary" type="submit">{{ $plan->exists ? 'Save pack' : 'Create pack' }}</button>
                <a class="btn btn-muted" href="{{ route('admin.cloud.plans') }}">Cancel</a>
            </div>
        </form>
    </section>
@endsection
