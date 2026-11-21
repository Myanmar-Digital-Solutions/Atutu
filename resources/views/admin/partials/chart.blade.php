@php
    $peak = max(1, collect($series)->max('value') ?? 1);
    $total = collect($series)->sum('value');
@endphp
@if (! empty($series))
    <div class="chart" role="img" aria-label="{{ $label }}: {{ number_format($total) }} total in the selected window">
        @foreach ($series as $point)
            <div class="chart-col" title="{{ $point['label'] }}: {{ number_format($point['value']) }}">
                <span class="chart-value">{{ $point['value'] > 0 ? number_format($point['value']) : '' }}</span>
                <div class="chart-bar" style="height: {{ max(3, (int) round($point['value'] / $peak * 100)) }}%"></div>
                <span class="chart-label">{{ $point['label'] }}</span>
            </div>
        @endforeach
    </div>
@else
    <div class="empty">No activity in this window.</div>
@endif
