@php
    $items = collect($items ?? []);
    $peak = max(1, (int) ($items->max('value') ?? 1));
@endphp
@if ($items->isNotEmpty())
    <div class="bar-list">
        @foreach ($items as $item)
            <div class="bar-row">
                <span class="bar-label" title="{{ $item['label'] }}">{{ $item['label'] }}</span>
                <div class="bar-track">
                    <div class="bar-fill {{ $item['tone'] ?? '' }}" style="width: {{ max(2, (int) round(((int) $item['value']) / $peak * 100)) }}%"></div>
                </div>
                <span class="bar-value">{{ number_format((int) $item['value']) }}</span>
            </div>
        @endforeach
    </div>
@else
    <div class="empty">No data in this window.</div>
@endif
