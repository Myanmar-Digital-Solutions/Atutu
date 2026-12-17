@php
    /*
     * The one line under a list head that says which rows you are looking at. Each
     * tab is a plain link with a single query key changed, so a filtered list stays
     * an address a person can send to somebody else.
     *
     * tabs: list of ['label' => string, 'url' => string, 'count' => int|null,
     *       'current' => bool]
     */
    $tabs = array_values(array_filter($tabs ?? []));
@endphp

@if (count($tabs) > 1)
    <nav class="su-tabs" aria-label="Filters">
        @foreach ($tabs as $tab)
            <a class="su-tab {{ empty($tab['current']) ? '' : 'is-on' }}" href="{{ $tab['url'] }}"
               @if (! empty($tab['current'])) aria-current="true" @endif>
                {{ $tab['label'] }}
                @if (isset($tab['count']))
                    <span class="su-tab-count">{{ number_format((int) $tab['count']) }}</span>
                @endif
            </a>
        @endforeach
    </nav>
@endif
