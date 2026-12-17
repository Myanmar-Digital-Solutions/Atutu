@php
    /*
     * A record's own facts, in two columns that collapse to one. Labels are set in the
     * same 12px as a table so a detail screen and the list it came from read as one
     * product rather than two.
     *
     * facts: list of ['label' => string, 'value' => ?string, 'pill' => ?string, 'wide' => bool]
     */
    $facts = array_values(array_filter($facts ?? [], fn (array $row): bool => ($row['value'] ?? null) !== null && $row['value'] !== ''));
@endphp

@if ($facts !== [])
    <dl class="su-facts">
        @foreach ($facts as $fact)
            <div class="su-fact {{ ! empty($fact['wide']) ? 'is-wide' : '' }}">
                <dt>{{ $fact['label'] }}</dt>
                <dd>
                    @if (! empty($fact['pill']))
                        <span class="badge tiny is-{{ $fact['pill'] }}">{{ $fact['value'] }}</span>
                    @else
                        <span class="{{ ! empty($fact['strong']) ? 'su-strong' : '' }}">{{ $fact['value'] }}</span>
                    @endif
                </dd>
            </div>
        @endforeach
    </dl>
@endif
