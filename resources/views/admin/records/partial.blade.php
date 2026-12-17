<div class="record-detail">
    <div class="record-detail-head">
        <div>
            <div class="record-kind">{{ $record['name'] }}</div>
            <div class="record-title">{{ $record['title'] }}</div>
        </div>
        @if (! empty($record['badge']))
            <span class="badge {{ $record['badge']['tone'] }}">{{ $record['badge']['label'] }}</span>
        @endif
    </div>

    <div class="detail-grid">
        @foreach ($record['fields'] as $field)
            <div class="record-field{{ ! empty($field['full']) ? ' is-full' : '' }}">
                <div class="detail-label">{{ $field['label'] }}</div>
                <div class="detail-value{{ ! empty($field['mono']) ? ' mono' : '' }}">
                    @if (! empty($field['code']))
                        <pre class="record-code">{{ $field['value'] }}</pre>
                    @elseif (! empty($field['href']))
                        <a href="{{ $field['href'] }}">{{ $field['value'] }}</a>
                    @else
                        {{ $field['value'] }}
                    @endif
                </div>
            </div>
        @endforeach
    </div>
</div>
