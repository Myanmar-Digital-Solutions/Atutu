@php
    /*
     * A flat 100x100 viewBox stretched to whatever the card gives it, so the
     * stroke carries vector-effect to stay one width instead of shearing.
     */
    $values = array_values(array_map(static fn ($value): float => (float) $value, $points ?? []));
    $count = count($values);

    if ($count >= 2) {
        $max = max($values);
        $min = min($values);
        $span = $max - $min;
        $step = 100 / ($count - 1);

        $coords = [];
        foreach ($values as $index => $value) {
            $y = $span > 0 ? 28 - (($value - $min) / $span) * 26 : 15;
            $coords[] = round($index * $step, 2).','.$y;
        }

        $line = implode(' ', $coords);
        $last = explode(',', end($coords));
        $first = explode(',', $coords[0]);
    }
@endphp
@if ($count >= 2)
    <svg class="spark {{ $tone ?? '' }}" viewBox="0 0 100 30" preserveAspectRatio="none" aria-hidden="true" focusable="false">
        <path d="M{{ $first[0] }},{{ $first[1] }} L{{ implode(' L', array_slice($coords, 1)) }} L100,30 L0,30 Z"
            fill="currentColor" fill-opacity=".13" stroke="none"></path>
        <polyline points="{{ $line }}" fill="none" stroke="currentColor" stroke-width="1.6"
            stroke-linejoin="round" stroke-linecap="round" vector-effect="non-scaling-stroke"></polyline>
        <line x1="{{ $last[0] }}" y1="{{ $last[1] }}" x2="{{ $last[0] }}" y2="{{ $last[1] }}" stroke="currentColor"
            stroke-width="3.6" stroke-linecap="round" vector-effect="non-scaling-stroke"></line>
    </svg>
@endif
