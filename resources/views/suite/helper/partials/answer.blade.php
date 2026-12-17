@php
    $metrics = (array) ($answer['metrics'] ?? []);
    $steps = (array) ($answer['steps'] ?? []);
    $doors = (array) ($answer['links'] ?? []);
    $also = (array) ($answer['also'] ?? []);
    $subjects = (array) ($answer['capabilities'] ?? []);
@endphp
<div class="guide-answer">
    <h3 class="guide-answer-title">
        @include('suite.partials.icon', ['name' => 'school', 'size' => 14])
        <span>{{ $answer['title'] }}</span>
    </h3>

    @if (! empty($answer['summary']))
        <p class="guide-summary">{{ $answer['summary'] }}</p>
    @endif

    @if ($metrics !== [])
        <dl class="guide-metrics">
            @foreach ($metrics as $metric)
                <div class="guide-metric">
                    <dt>{{ $metric['label'] }}</dt>
                    <dd>{{ $metric['value'] }}</dd>
                </div>
            @endforeach
        </dl>
    @endif

    @if ($steps !== [])
        <ol class="guide-steps">
            @foreach ($steps as $step)
                <li>{{ $step }}</li>
            @endforeach
        </ol>
    @endif

    {{-- The rule is quoted from the code that counts, never retyped here. --}}
    @if (! empty($answer['predicate']))
        <p class="guide-rule">
            <span>How it is counted</span>
            {{ $answer['predicate'] }}
        </p>
    @endif

    @if ($subjects !== [])
        @foreach ($subjects as $shelf)
            <div class="guide-shelf">
                <span class="guide-shelf-name">{{ $shelf['group'] }}</span>
                <div class="suite-chip-set">
                    @foreach ($shelf['items'] as $subject)
                        <button type="button" class="suite-chip" data-ask="{{ $subject['title'] }}">{{ $subject['title'] }}</button>
                    @endforeach
                </div>
            </div>
        @endforeach
    @endif

    @if ($doors !== [])
        <div class="guide-doors">
            @foreach ($doors as $door)
                @if (! empty($door['url']))
                    <span class="guide-door">
                        <a class="btn btn-sm btn-primary" href="{{ $door['url'] }}">{{ $door['label'] }}</a>
                        @unless ($door['screen_ready'])
                            <span class="su-pill">Browser desk pending</span>
                        @endunless
                    </span>
                @else
                    <span class="guide-door">
                        <span class="guide-locked">{{ $door['notice'] ?? 'This seat has no screen to open.' }}</span>
                        @if (! empty($door['way_out']))
                            <a class="btn btn-sm btn-ghost" href="{{ $door['way_out']['url'] }}">{{ $door['way_out']['label'] }}</a>
                        @endif
                    </span>
                @endif
            @endforeach
        </div>
    @endif

    @if ($also !== [])
        <div class="suite-chip-set guide-also">
            <span class="guide-also-label">Or did you mean</span>
            @foreach ($also as $alt)
                <button type="button" class="suite-chip" data-ask="{{ $alt['title'] }}">{{ $alt['title'] }}</button>
            @endforeach
        </div>
    @endif

    @if (! empty($answer['source']))
        <p class="guide-source">
            @if (($answer['read_from'] ?? 'catalogue') === 'screen')
                Read from {{ $answer['source'] }} — the same place the screen reads it.
            @else
                Written into this build at {{ $answer['source'] }}.
            @endif
        </p>
    @endif
</div>
