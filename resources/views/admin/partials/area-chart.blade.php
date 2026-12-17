@php
    /*
     * One 100x100 box stretched to the panel, like the sparkline. The column
     * strip is plain HTML so the hover caption stays upright while the plot
     * itself is free to squash.
     */
    $rows = collect($series ?? [])->values();
    $count = $rows->count();
    $peak = 0;
    $floor = 0;

    foreach ($rows as $row) {
        $value = (float) ($row['value'] ?? 0);
        $peak = max($peak, $value);
        $floor = min($floor, $value);
    }

    $span = $peak - $floor;
    $y = fn (float $value): float => $span > 0 ? round(94 - (($value - $floor) / $span) * 88, 2) : 50;
    $step = $count > 1 ? 100 / ($count - 1) : 100;
    $coords = $rows->map(fn ($row, int $index): array => [
        'x' => round(min(100, $index * $step), 2),
        'y' => $y((float) ($row['value'] ?? 0)),
    ])->values();
    $every = max(1, (int) ceil($count / 8));
@endphp
@if ($count > 0)
    <div class="area-chart {{ $tone ?? '' }}" role="img" aria-label="{{ $aria ?? '' }}">
        <div class="area-plot">
            <svg viewBox="0 0 100 100" preserveAspectRatio="none" aria-hidden="true" focusable="false">
                @foreach ([6, 28, 50, 72, 94] as $rule)
                    <line class="area-rule" x1="0" y1="{{ $rule }}" x2="100" y2="{{ $rule }}"
                        vector-effect="non-scaling-stroke"></line>
                @endforeach
                @if ($floor < 0)
                    <line class="area-zero" x1="0" y1="{{ $y(0) }}" x2="100" y2="{{ $y(0) }}"
                        vector-effect="non-scaling-stroke"></line>
                @endif
                <path d="M{{ $coords->first()['x'] }},{{ $coords->first()['y'] }}
                    @foreach ($coords->slice(1) as $point) L{{ $point['x'] }},{{ $point['y'] }} @endforeach
                    L{{ $coords->last()['x'] }},{{ $y($floor) }} L{{ $coords->first()['x'] }},{{ $y($floor) }} Z"
                    fill="currentColor" fill-opacity=".12" stroke="none"></path>
                <polyline points="{{ $coords->map(fn (array $point): string => $point['x'].','.$point['y'])->implode(' ') }}"
                    fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round" stroke-linecap="round"
                    vector-effect="non-scaling-stroke"></polyline>
            </svg>
            <div class="area-hit" aria-hidden="true">
                @foreach ($rows as $index => $row)
                    <span style="width: {{ $count > 1 ? 100 / $count : 100 }}%"
                        data-v="{{ $row['label'] }} · {{ $row['text'] ?? number_format((float) ($row['value'] ?? 0)) }}"></span>
                @endforeach
            </div>
        </div>
        <div class="area-axis" aria-hidden="true">
            @foreach ($rows as $index => $row)
                <span style="width: {{ $count > 1 ? 100 / $count : 100 }}%">{{ $index % $every === 0 || $index === $count - 1 ? $row['label'] : '' }}</span>
            @endforeach
        </div>
    </div>
@else
    <div class="empty">{{ $empty ?? 'Nothing recorded in this window.' }}</div>
@endif
