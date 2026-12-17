@php
    /*
     * The number row a person reads first. Five across on a wide desk, two on a
     * phone, because a sixth card in a row is a number nobody actually reads.
     *
     * kpis: list of ['label', 'value', 'hint' => ?string, 'icon' => ?string,
     *       'route' => ?string, 'percent' => ?int, 'tone' => ?string]
     */
    $kpis = array_values(array_filter($kpis ?? []));
@endphp

@if ($kpis !== [])
    <section class="su-kpis">
        @foreach ($kpis as $kpi)
            @php $tag = empty($kpi['route']) ? 'div' : 'a'; @endphp
            <{{ $tag }} class="su-kpi {{ empty($kpi['route']) ? 'is-still' : '' }}"
                @if (! empty($kpi['route'])) href="{{ $kpi['route'] }}" @endif>
                <span class="su-kpi-label">{{ $kpi['label'] }}</span>
                <span class="su-kpi-value">{{ $kpi['value'] }}</span>
                @if (! empty($kpi['hint']))
                    <span class="su-kpi-hint">
                        @if (! empty($kpi['icon']))
                            @include('suite.partials.icon', ['name' => $kpi['icon'], 'size' => 12])
                        @endif
                        {{ $kpi['hint'] }}
                    </span>
                @endif
                @if (isset($kpi['percent']) && $kpi['percent'] !== null)
                    <span class="su-kpi-bar" role="presentation">
                        <i style="width: {{ min(100, max(0, (int) $kpi['percent'])) }}%"></i>
                    </span>
                @endif
            </{{ $tag }}>
        @endforeach
    </section>
@endif
