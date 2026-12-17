@php
    $name = $field['name'];
    $type = $field['type'] ?? 'text';
    $id = 'business-'.str_replace(['.', '[', ']'], '-', $name);
    // Nested inputs such as a single weekday post as `opening_hours[sat]`, which has
    // no matching model attribute, so those callers pass their own starting value.
    $current = old($name, $field['value'] ?? ($business->{$name} ?? null));
    $full = ($field['full'] ?? false) || in_array($type, ['textarea', 'list', 'checkboxes'], true);
    $error = rtrim(str_replace(['[', ']'], ['.', ''], $name), '.');
@endphp

<div class="field {{ $full ? 'full' : '' }}">
    @if ($type === 'switch')
        <label class="switch-row" for="{{ $id }}">
            <span class="switch">
                <input type="hidden" name="{{ $name }}" value="0">
                <input id="{{ $id }}" type="checkbox" name="{{ $name }}" value="1" @checked((bool) $current)>
                <span class="switch-track" aria-hidden="true"></span>
            </span>
            <span class="switch-text">
                <strong>{{ $field['label'] }}</strong>
                @if (! empty($field['help']))
                    <small>{{ $field['help'] }}</small>
                @endif
            </span>
        </label>
    @else
        <label class="field-label" for="{{ $id }}">{{ $field['label'] }}</label>

        @switch($type)
            @case('textarea')
                <textarea class="input" id="{{ $id }}" name="{{ $name }}" rows="{{ $field['rows'] ?? 4 }}"
                          maxlength="{{ $field['max'] ?? 5000 }}"
                          placeholder="{{ $field['placeholder'] ?? '' }}">{{ $current }}</textarea>
                @break

            @case('list')
                <textarea class="input" id="{{ $id }}" name="{{ $name }}" rows="{{ $field['rows'] ?? 3 }}"
                          placeholder="{{ $field['placeholder'] ?? 'One per line' }}">{{ is_array($current) ? implode("\n", $current) : $current }}</textarea>
                @break

            @case('checkboxes')
                <div class="check-grid">
                    @foreach ($field['options'] as $option)
                        <label class="check-chip">
                            <input type="checkbox" name="{{ $name }}[]" value="{{ $option['value'] }}"
                                   @checked(in_array($option['value'], (array) ($current ?? []), true))>
                            <span>{{ $option['label'] }}</span>
                        </label>
                    @endforeach
                </div>
                @break

            @case('select')
                <select class="select" id="{{ $id }}" name="{{ $name }}">
                    @if (array_key_exists('placeholder', $field))
                        <option value="">{{ $field['placeholder'] }}</option>
                    @endif
                    @foreach ($field['options'] as $option)
                        <option value="{{ $option['value'] }}" @selected((string) $current === (string) $option['value'])>
                            {{ $option['label'] }}
                        </option>
                    @endforeach
                </select>
                @break

            @case('number')
                <input class="input" type="number" id="{{ $id }}" name="{{ $name }}" step="{{ $field['step'] ?? 1 }}"
                       min="{{ $field['min'] ?? '' }}" max="{{ $field['max'] ?? '' }}"
                       value="{{ $current }}" placeholder="{{ $field['placeholder'] ?? '' }}">
                @break

            @default
                <input class="input {{ $type === 'mono' ? 'mono' : '' }}"
                       type="{{ in_array($type, ['email', 'url', 'tel', 'time', 'date', 'number'], true) ? $type : 'text' }}"
                       id="{{ $id }}" name="{{ $name }}" value="{{ $current }}"
                       maxlength="{{ $field['max'] ?? 255 }}" placeholder="{{ $field['placeholder'] ?? '' }}">
        @endswitch

        @if (! empty($field['help']))
            <p class="field-help">{{ $field['help'] }}</p>
        @endif
    @endif

    @error($error)
        <p class="field-error">{{ $message }}</p>
    @enderror
</div>
