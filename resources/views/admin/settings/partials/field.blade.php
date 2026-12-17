@php
    $type = $field['type'] ?? 'text';
    $id = 'setting-'.$groupSlug.'-'.str_replace(['.', '_'], '-', $key);
    $name = 'settings['.$key.']';
    $isSecret = $type === 'password' || ($field['secret'] ?? false);
    $isImage = $type === 'image';
    $imageValue = is_string($value) ? trim($value) : '';
    $wide = in_array($type, ['textarea', 'multiselect', 'json', 'list'], true)
        || $isImage
        || ($field['width'] ?? '') === 'full'
        || $isSecret;
    $help = $field['help'] ?? '';
    $label = $field['label'] ?? $key;
    $placeholder = $field['placeholder'] ?? '';
    $displayValue = $isSecret ? '' : $value;

    if ($isImage) {
        $help = trim($help.' JPG, PNG, GIF or WebP up to '.ceil(((int) ($field['max_kb'] ?? 5120)) / 1024).' MB.');
    }

    if ($isSecret) {
        $placeholder = $secretSet
            ? 'Saved — leave blank to keep the current value'
            : 'Not configured';
    }
@endphp

<div class="field {{ $wide ? 'field-wide' : '' }}">
    @if ($type === 'boolean')
        <label class="switch-row" for="{{ $id }}">
            <span class="switch">
                <input type="hidden" name="{{ $name }}" value="0">
                <input id="{{ $id }}" type="checkbox" name="{{ $name }}" value="1" @checked((bool) $value)>
                <span class="switch-track" aria-hidden="true"></span>
            </span>
            <span class="switch-text">
                <strong>{{ $label }}</strong>
                @if ($help !== '')
                    <small>{{ $help }}</small>
                @endif
            </span>
        </label>
    @else
        <div class="field-meta">
            <label class="field-label" for="{{ $id }}">{{ $label }}</label>
            @if ($isConfigured)
                <span class="badge is-violet tiny">Saved</span>
            @endif
            @if ($isSecret && $secretSet)
                <span class="badge is-green tiny">Configured</span>
            @endif
        </div>

        @switch($type)
            @case('textarea')
                <textarea class="input" id="{{ $id }}" name="{{ $name }}" rows="{{ $field['rows'] ?? 4 }}"
                          placeholder="{{ $placeholder }}">{{ $displayValue }}</textarea>
                @break

            @case('password')
                <input class="input" type="password" id="{{ $id }}" name="{{ $name }}" value=""
                       autocomplete="new-password" placeholder="{{ $placeholder }}">
                @break

            @case('image')
                <input class="input" type="file" id="{{ $id }}" name="{{ $name }}"
                       accept=".jpg,.jpeg,.png,.gif,.webp">
                @if ($imageValue !== '')
                    <img src="{{ $imageValue }}" alt="{{ $label }}"
                         style="display:block;max-width:280px;max-height:120px;object-fit:contain;margin-top:10px;padding:6px;border-radius:10px;background:#e2e8f0;">
                @endif
                @break

            @case('select')
                <select class="select" id="{{ $id }}" name="{{ $name }}">
                    @foreach ($options as $optionValue => $optionLabel)
                        <option value="{{ $optionValue }}" @selected((string) $value === (string) $optionValue)>{{ $optionLabel }}</option>
                    @endforeach
                </select>
                @break

            @case('multiselect')
                <div class="check-grid">
                    @foreach ($options as $optionValue => $optionLabel)
                        <label class="check-chip">
                            <input type="checkbox" name="{{ $name }}[]" value="{{ $optionValue }}"
                                   @checked(in_array($optionValue, (array) $value, true))>
                            <span>{{ $optionLabel }}</span>
                        </label>
                    @endforeach
                </div>
                @break

            @case('color')
                <div class="color-field">
                    <input type="color" id="{{ $id }}" name="{{ $name }}" value="{{ $displayValue ?: '#000000' }}">
                    <span class="color-value mono">{{ $displayValue ?: '#000000' }}</span>
                </div>
                @break

            @case('number')
                <input class="input" type="number" id="{{ $id }}" name="{{ $name }}" step="1"
                       value="{{ $displayValue }}" placeholder="{{ $placeholder }}">
                @break

            @case('decimal')
                <input class="input" type="number" id="{{ $id }}" name="{{ $name }}" step="0.01"
                       value="{{ $displayValue }}" placeholder="{{ $placeholder }}">
                @break

            @case('json')
                <textarea class="input mono" id="{{ $id }}" name="{{ $name }}" rows="{{ $field['rows'] ?? 5 }}"
                          placeholder="{{ $placeholder }}">{{ is_array($displayValue) ? json_encode($displayValue, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) : $displayValue }}</textarea>
                @break

            @case('list')
                <textarea class="input" id="{{ $id }}" name="{{ $name }}" rows="{{ $field['rows'] ?? 3 }}"
                          placeholder="{{ $placeholder }}">{{ is_array($displayValue) ? implode("\n", $displayValue) : $displayValue }}</textarea>
                @break

            @default
                <input class="input" type="{{ in_array($type, ['email', 'url', 'tel'], true) ? $type : 'text' }}"
                       id="{{ $id }}" name="{{ $name }}" value="{{ $displayValue }}" placeholder="{{ $placeholder }}">
        @endswitch

        @if ($help !== '')
            <p class="field-help">{{ $help }}</p>
        @endif

        @if (($isSecret && $secretSet) || ($isImage && $imageValue !== ''))
            <label class="check clear-secret">
                <input type="checkbox" name="clear_settings[{{ $key }}]" value="1">
                <span>{{ $isImage ? 'Remove this image' : 'Remove the saved value' }}</span>
            </label>
        @endif
    @endif

    @error("settings.{$key}")
        <p class="field-error">{{ $message }}</p>
    @enderror
</div>
