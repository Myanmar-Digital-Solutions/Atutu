@extends('admin.layouts.app')

@section('title', 'Taxi pricing rules')
@section('heading', 'Taxi')
@section('subheading', 'Platform-wide rates, surcharges, dispatch and protection rules')

@section('content')
    @include('admin.taxi.partials.tabs')

    <section class="panel">
        <div class="panel-head">
            <div>
                <h2 class="panel-title">Pricing engine</h2>
                <p class="cell-sub" style="margin:6px 0 0;">
                    These rules apply to every vehicle type. Per-type rates are edited on the fare page.
                    Saved values override the environment defaults on the next request.
                </p>
            </div>
            <div style="display:flex;gap:8px;">
                <a class="btn btn-sm" href="{{ route('admin.taxi.vehicle-types') }}">Fare settings</a>
                <a class="btn btn-sm" href="{{ route('admin.taxi.fare-calculator') }}">Fare calculator</a>
            </div>
        </div>
    </section>

    <form method="POST" action="{{ route('admin.taxi.pricing-rules.update') }}">
        @csrf
        @method('PUT')

        @if ($errors->any())
            <div class="error-box" style="margin-bottom:14px;">
                Please fix the highlighted fields and try again. {{ $errors->first() }}
            </div>
        @endif

        @foreach ($sections as $section)
            <section class="panel">
                <div class="panel-head">
                    <div>
                        <h2 class="panel-title">{{ $section['title'] }}</h2>
                        <p class="cell-sub" style="margin:6px 0 0;">{{ $section['description'] }}</p>
                    </div>
                </div>
                <div class="panel-body">
                    <div class="form-grid">
                        @foreach ($section['fields'] as $key => $field)
                            @php
                                $value = old('settings.'.$key, $values[$key] ?? null);
                                $name = 'settings['.str_replace('.', '][', $key).']';
                                $inputId = 'rule-'.str_replace('.', '-', $key);
                            @endphp

                            @if (($field['type'] ?? 'text') === 'boolean')
                                <div class="field">
                                    <label class="check" for="{{ $inputId }}" style="margin:0;">
                                        <input type="hidden" name="{{ $name }}" value="0">
                                        <input id="{{ $inputId }}" type="checkbox" name="{{ $name }}" value="1" @checked(filter_var($value, FILTER_VALIDATE_BOOLEAN))>
                                        {{ $field['label'] }}
                                    </label>
                                    @if (! empty($field['help']))
                                        <div class="cell-sub">{{ $field['help'] }}</div>
                                    @endif
                                    @error('settings.'.$key)
                                        <div class="cell-sub" style="color:#b91c1c;">{{ $message }}</div>
                                    @enderror
                                </div>
                            @else
                                <div class="field">
                                    <label for="{{ $inputId }}">{{ $field['label'] }}</label>
                                    <input
                                        class="input"
                                        id="{{ $inputId }}"
                                        type="{{ ($field['type'] ?? 'text') === 'time' ? 'time' : 'number' }}"
                                        name="{{ $name }}"
                                        value="{{ $value }}"
                                        @if (($field['type'] ?? 'text') === 'number') min="0" step="{{ $field['step'] ?? '1' }}" @endif
                                    >
                                    @if (! empty($field['help']))
                                        <div class="cell-sub">{{ $field['help'] }}</div>
                                    @endif
                                    @error('settings.'.$key)
                                        <div class="cell-sub" style="color:#b91c1c;">{{ $message }}</div>
                                    @enderror
                                </div>
                            @endif
                        @endforeach
                    </div>
                </div>
            </section>
        @endforeach

        <div class="form-actions">
            <button class="btn btn-primary" type="submit">Save pricing rules</button>
            <a class="btn btn-muted" href="{{ route('admin.taxi.index') }}">Back to taxi</a>
        </div>
    </form>
@endsection
