@extends('suite.layouts.app')

@php
    use App\Modules\Suite\Support\SuiteSettings;
@endphp

@section('title', $appName.' settings')

@section('lede', 'Choices this workspace makes for itself. Anything it never sets reads the platform default.')

@section('actions')
    <a class="btn btn-ghost btn-sm" href="{{ route('suite.organization') }}">All apps</a>
@endsection

@section('content')
    @if ($schema === [])
        <div class="panel">
            <div class="panel-body">
                <div class="empty">
                    {{ $appName }} keeps its options inside the app — its own accounts, numbering and rules —
                    so there is nothing to set from here.
                </div>
            </div>
        </div>
    @else
        <form method="POST" action="{{ route('suite.settings.update', ['app' => $app]) }}" class="panel">
            @csrf
            @method('PATCH')
            <div class="panel-head">
                <h2 class="panel-title">Settings</h2>
            </div>
            <div class="panel-body form-grid">
                @foreach ($schema as $field)
                    @php $key = $field['key']; $value = old('settings.'.$key, $values[$key] ?? $field['default']); @endphp

                    @if ($field['type'] === SuiteSettings::TYPE_BOOL)
                        <div class="field field-wide">
                            <label class="check">
                                <input type="hidden" name="settings[{{ $key }}]" value="0">
                                <input type="checkbox" name="settings[{{ $key }}]" value="1" @checked(filter_var($value, FILTER_VALIDATE_BOOLEAN))>
                                <span>{{ $field['label'] }}</span>
                            </label>
                            <span class="field-help">{{ $field['help'] }}</span>
                        </div>

                    @elseif ($field['type'] === SuiteSettings::TYPE_WEIGHT_MAP)
                        <div class="field field-wide">
                            <span class="field-label">{{ $field['label'] }}</span>
                            <span class="field-help">{{ $field['help'] }}</span>
                            <table class="table mini-table">
                                <tbody>
                                @foreach ((array) $field['keys'] as $rung)
                                    <tr>
                                        <td class="cell-main">{{ $rung }}</td>
                                        <td>
                                            <input class="input" type="number" min="0" step="1"
                                                   name="settings[{{ $key }}][{{ $rung }}]"
                                                   value="{{ (int) (is_array($value) ? ($value[$rung] ?? 0) : 0) }}">
                                        </td>
                                    </tr>
                                @endforeach
                                </tbody>
                            </table>
                        </div>

                    @else
                        <div class="field">
                            <label class="field-label" for="setting-{{ $key }}">{{ $field['label'] }}</label>
                            <input class="input" id="setting-{{ $key }}"
                                   name="settings[{{ $key }}]"
                                   type="{{ $field['type'] === SuiteSettings::TYPE_CLOCK ? 'time' : ($field['type'] === SuiteSettings::TYPE_INT ? 'number' : 'text') }}"
                                   @if ($field['type'] === SuiteSettings::TYPE_INT)
                                       min="{{ $field['min'] ?? 0 }}" max="{{ $field['max'] ?? '' }}" step="1"
                                   @endif
                                   value="{{ $field['type'] === SuiteSettings::TYPE_INT_LIST
                                       ? implode(', ', (array) $value)
                                       : $value }}">
                            <span class="field-help">
                                {{ $field['help'] }}
                                @if ($field['type'] === SuiteSettings::TYPE_INT_LIST)
                                    Separate them with commas.
                                @endif
                            </span>
                        </div>
                    @endif
                @endforeach
            </div>
            <div class="panel-foot form-actions">
                <button class="btn btn-primary" type="submit">Save settings</button>
            </div>
        </form>
    @endif
@endsection
