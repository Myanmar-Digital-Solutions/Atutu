@extends('admin.layouts.app')

@php($isNew = ! $profession->exists)

@section('title', $isNew ? 'New HireMe profession' : 'Edit '.$profession->name_en)
@section('heading', 'HireMe')
@section('subheading', $isNew
    ? 'Add a profession to the picker used by professionals and customers'
    : $profession->name_en.' · '.$profession->code)

@section('content')
    @include('admin.hireme.partials.tabs')

    <section class="panel">
        <form method="POST" action="{{ $isNew ? route('admin.hireme.professions.store') : route('admin.hireme.professions.update', $profession) }}">
            @csrf
            @if (! $isNew)
                @method('PUT')
            @endif

            @if ($errors->any())
                <div class="panel-body">
                    <div class="error-box">{{ $errors->first() }}</div>
                </div>
            @endif

            <div class="form-grid">
                <div class="field">
                    <label for="name_en">English name</label>
                    <input class="input" id="name_en" type="text" name="name_en" value="{{ old('name_en', $profession->name_en) }}" maxlength="80" required>
                </div>
                <div class="field">
                    <label for="name_mm">Burmese name</label>
                    <input class="input" id="name_mm" type="text" name="name_mm" value="{{ old('name_mm', $profession->name_mm) }}" maxlength="120" placeholder="မြန်မာ အမည်">
                </div>
                <div class="field">
                    <label for="code">Code</label>
                    @if ($isNew)
                        <input class="input mono" id="code" type="text" name="code" value="{{ old('code') }}" maxlength="50" placeholder="Generated from the English name">
                        <div class="cell-sub">Lowercase letters, numbers and underscores. Used by the API and cannot be changed later.</div>
                    @else
                        <input class="input mono" id="code" type="text" value="{{ $profession->code }}" disabled>
                        <div class="cell-sub">Codes are immutable so existing profiles and requests stay linked.</div>
                    @endif
                </div>
                <div class="field">
                    <label for="group">Group</label>
                    <select class="select" id="group" name="group">
                        <option value="">Ungrouped</option>
                        @foreach (\App\Modules\HireMe\Models\HireProfession::GROUPS as $value => $label)
                            <option value="{{ $value }}" @selected(old('group', $profession->group) === $value)>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="field">
                    <label for="icon">Icon</label>
                    <select class="select" id="icon" name="icon">
                        <option value="">Default icon</option>
                        @foreach (\App\Modules\HireMe\Models\HireProfession::ICONS as $value => $label)
                            <option value="{{ $value }}" @selected(old('icon', $profession->icon) === $value)>{{ $label }} ({{ $value }})</option>
                        @endforeach
                    </select>
                </div>
                <div class="field">
                    <label for="sort_order">Sort order</label>
                    <input class="input" id="sort_order" type="number" min="0" max="10000" name="sort_order" value="{{ old('sort_order', $profession->sort_order) }}">
                </div>
                <div class="field">
                    <label for="commission_percent">Commission override (%)</label>
                    <input class="input" id="commission_percent" type="number" step="0.01" min="0" max="50" name="commission_percent" value="{{ old('commission_percent', $profession->commission_bps !== null ? rtrim(rtrim(number_format($profession->commission_bps / 100, 2), '0'), '.') : '') }}" placeholder="Use global rate">
                    <div class="cell-sub">Leave blank to use the platform rate ({{ rtrim(rtrim(number_format(config('atutu.hire_me.commission_bps', 1000) / 100, 2), '0'), '.') }}%).</div>
                </div>
                <div class="field full">
                    <label for="description">Description</label>
                    <textarea class="input" id="description" name="description" rows="3" maxlength="2000">{{ old('description', $profession->description) }}</textarea>
                </div>
            </div>

            <div class="form-actions" style="align-items:center;">
                <input type="hidden" name="requires_license" value="0">
                <label class="check" style="margin:0;">
                    <input type="checkbox" name="requires_license" value="1" @checked((bool) old('requires_license', $profession->requires_license))>
                    Licence number required
                </label>
                <input type="hidden" name="is_active" value="0">
                <label class="check" style="margin:0;">
                    <input type="checkbox" name="is_active" value="1" @checked((bool) old('is_active', $profession->is_active ?? true))>
                    Visible in the app
                </label>
                <button class="btn btn-primary" type="submit">{{ $isNew ? 'Create profession' : 'Save changes' }}</button>
                <a class="btn btn-muted" href="{{ route('admin.hireme.professions.index') }}">Cancel</a>
            </div>
        </form>
    </section>

    <section class="panel">
        <div class="panel-body">
            <p class="cell-sub" style="margin:0;">
                Hiding a profession removes it from new profiles and requests but keeps existing jobs readable.
                The mobile app loads this list from <span class="mono">GET /api/v1/hire/meta</span>.
            </p>
        </div>
    </section>
@endsection
