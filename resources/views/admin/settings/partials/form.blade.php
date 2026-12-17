@if ($errors->any())
    <div class="error-box">Please fix the highlighted fields and try again.</div>
@endif

<form method="POST" action="{{ $actionRoute }}" enctype="multipart/form-data">
    @csrf
    @method('PUT')

    @foreach ($group['sections'] ?? [] as $section)
        <section class="panel settings-panel">
            <div class="panel-head">
                <div>
                    <h2 class="panel-title">{{ $section['title'] ?? 'Settings' }}</h2>
                    @if (! empty($section['description']))
                        <p class="settings-section-sub">{{ $section['description'] }}</p>
                    @endif
                </div>
            </div>

            <div class="panel-body">
                <div class="field-grid">
                    @foreach ($section['fields'] ?? [] as $key => $field)
                        @include('admin.settings.partials.field', [
                            'key' => $key,
                            'field' => $field,
                            'value' => $values[$key] ?? null,
                            'isConfigured' => $configured[$key] ?? false,
                            'secretSet' => $secretSet[$key] ?? false,
                            'options' => $options[$key] ?? [],
                            'groupSlug' => $groupSlug,
                        ])
                    @endforeach
                </div>
            </div>
        </section>
    @endforeach

    <div class="settings-actions">
        <button type="submit" class="btn btn-primary">Save changes</button>
        <span class="settings-meta">Saved settings override environment defaults and take effect on the next request.</span>
    </div>
</form>
