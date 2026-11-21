@extends('admin.layouts.app')

@section('title', 'Business add-ons')
@section('heading', 'Business accounts')
@section('subheading', 'Stackable add-ons and their active purchases')

@section('content')
    @include('admin.business.partials.tabs')

    @php($currency = $stats['currency'])

    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">Add-ons</span>
            <span class="stat-value">{{ number_format($stats['addons']) }}</span>
            <span class="stat-hint">Created all-time</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">On sale</span>
            <span class="stat-value">{{ number_format($stats['active_addons']) }}</span>
            <span class="stat-hint">Visible to sellers</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Active purchases</span>
            <span class="stat-value">{{ number_format($stats['addon_purchases']) }}</span>
            <span class="stat-hint">{{ number_format($stats['addon_purchases_expiring']) }} expiring in 7 days</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">{{ $editingAddon ? 'Edit add-on' : 'Create an add-on' }}</h2>
            @if ($editingAddon)
                <a class="btn btn-sm btn-muted" href="{{ route('admin.business.addons.index') }}">New add-on</a>
            @else
                <span class="badge is-gray">Stackable</span>
            @endif
        </div>
        <form method="POST" action="{{ $editingAddon ? route('admin.business.addons.update', $editingAddon) : route('admin.business.addons.store') }}">
            @csrf
            @if ($editingAddon)
                @method('PUT')
            @endif
            <div class="panel-body">
                <div class="form-grid">
                    <div class="field">
                        <label>Name</label>
                        <input class="input" name="name" value="{{ old('name', $editingAddon?->name) }}" required>
                    </div>
                    <div class="field">
                        <label>Slug</label>
                        <input class="input" name="slug" value="{{ old('slug', $editingAddon?->slug) }}" placeholder="auto">
                    </div>
                    <div class="field">
                        <label>Price</label>
                        <input class="input" type="number" min="0" name="price" value="{{ old('price', $editingAddon?->price ?? 0) }}" required>
                    </div>
                    <div class="field">
                        <label>Currency</label>
                        <input class="input" name="currency" maxlength="3" value="{{ old('currency', $editingAddon?->currency ?? $currency) }}">
                    </div>
                    <div class="field">
                        <label>Duration (days)</label>
                        <input class="input" type="number" min="1" name="duration_days" value="{{ old('duration_days', $editingAddon?->duration_days ?? 30) }}" required>
                    </div>
                    <div class="field">
                        <label>Effect</label>
                        <select class="select" name="effect_key">
                            @foreach (\App\Modules\BusinessAccounts\Models\BusinessAddon::EFFECTS as $effect)
                                <option value="{{ $effect }}" @selected(old('effect_key', $editingAddon?->effect_key) === $effect)>
                                    {{ \Illuminate\Support\Str::headline($effect) }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                    <div class="field">
                        <label>Effect value</label>
                        <input class="input" type="number" min="0" name="effect_value" value="{{ old('effect_value', $editingAddon?->effect_value ?? 1) }}" required>
                    </div>
                    <div class="field">
                        <label>Position</label>
                        <input class="input" type="number" min="0" name="position" value="{{ old('position', $editingAddon?->position ?? 0) }}">
                    </div>
                    <div class="field full">
                        <label>Description</label>
                        <input class="input" name="description" value="{{ old('description', $editingAddon?->description) }}">
                    </div>
                    <div class="field full">
                        <label>Perks (one per line)</label>
                        <textarea class="input" name="perks" rows="2">{{ old('perks', implode("\n", $editingAddon?->perks ?? [])) }}</textarea>
                    </div>
                    <div class="field">
                        <input type="hidden" name="is_active" value="0">
                        <label class="check" style="margin:0;">
                            <input type="checkbox" name="is_active" value="1" @checked((bool) old('is_active', $editingAddon?->is_active ?? true))>
                            Available to sellers
                        </label>
                    </div>
                    <div class="field full">
                        <button class="btn btn-primary" type="submit">{{ $editingAddon ? 'Save add-on' : 'Create add-on' }}</button>
                    </div>
                </div>
            </div>
        </form>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Add-ons</h2>
            <span class="badge is-gray">{{ number_format($stats['active_addons']) }} active</span>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Add-on</th>
                        <th class="num">Price</th>
                        <th>Effect</th>
                        <th class="num">Value</th>
                        <th class="num">Duration</th>
                        <th class="num">Active purchases</th>
                        <th>Status</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($addons as $addon)
                        <tr>
                            <td>
                                <div class="cell-main">{{ $addon->name }}</div>
                                <div class="cell-sub mono">{{ $addon->slug }}</div>
                            </td>
                            <td class="num">{{ number_format((int) $addon->price) }} <span class="cell-sub">{{ \App\Modules\Wallet\Support\Money::label($addon->currency) }}</span></td>
                            <td>{{ \Illuminate\Support\Str::headline($addon->effect_key) }}</td>
                            <td class="num">{{ number_format((int) $addon->effect_value) }}</td>
                            <td class="num">{{ $addon->duration_days }} days</td>
                            <td class="num">{{ number_format((int) ($activePurchases[$addon->id] ?? 0)) }}</td>
                            <td>
                                <span class="badge {{ $addon->is_active ? 'is-green' : 'is-gray' }}">
                                    {{ $addon->is_active ? 'Active' : 'Paused' }}
                                </span>
                            </td>
                            <td>
                                <div style="display:flex;gap:6px;">
                                    <a class="btn btn-sm" href="{{ route('admin.business.addons.index', ['edit_addon' => $addon->id]) }}">Edit</a>
                                    <form method="POST" action="{{ route('admin.business.addons.toggle', $addon) }}">
                                        @csrf
                                        <button class="btn btn-sm btn-muted" type="submit">{{ $addon->is_active ? 'Pause' : 'Activate' }}</button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="empty">No add-ons yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection
