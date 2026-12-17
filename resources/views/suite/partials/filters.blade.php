@php
    /*
     * The controls that decide which rows a list shows. They are plain GET fields in
     * one form, so a filtered list is a link a person can send to a colleague, and the
     * page still works with no script at all.
     *
     * filters: list of ['name' => string, 'label' => string, 'value' => string,
     *          'options' => array<string, string>]
     * search:  placeholder text, or null for a list the endpoint cannot search.
     */
    $filters = $filters ?? [];
@endphp

@if ($filters !== [] || ! empty($search))
    <form method="GET" class="su-filters" role="search">
        @if (! empty($search))
            <label class="su-filter su-filter-grow">
                <span class="su-filter-key">
                    @include('suite.partials.icon', ['name' => 'search', 'size' => 12])
                    Search
                </span>
                <input type="search" name="q" value="{{ request('q') }}" placeholder="{{ $search }}"
                       maxlength="120" aria-label="{{ $search }}">
            </label>
        @endif

        @foreach ($filters as $filter)
            <label class="su-filter">
                <span class="su-filter-key">{{ $filter['label'] }}</span>
                <select name="{{ $filter['name'] }}" data-autosubmit aria-label="{{ $filter['label'] }}">
                    @foreach ($filter['options'] as $value => $label)
                        <option value="{{ $value }}" @selected((string) $value === (string) $filter['value'])>{{ $label }}</option>
                    @endforeach
                </select>
            </label>
        @endforeach

        {{-- The window a person is looking through is part of the page, so a filter
             change carries it along instead of snapping back to this month. --}}
        @foreach (request()->only(['from', 'to', 'sort']) as $key => $value)
            @if ($value !== null && $value !== '')
                <input type="hidden" name="{{ $key }}" value="{{ $value }}">
            @endif
        @endforeach

        <button class="btn btn-ghost btn-sm su-filter-go" type="submit">Apply</button>
        @if (request('q') || count(array_filter(request()->only(array_column($filters, 'name')))) > 0)
            <a class="su-filter-clear" href="{{ url(request()->path()) }}">Clear</a>
        @endif
    </form>
@endif

@if (! empty($period))
    <div class="su-period" role="group" aria-label="Period">
        @foreach ($period['options'] as $option)
            <a class="su-period-key {{ $option['key'] === $period['current'] ? 'is-on' : '' }}"
               href="{{ $option['url'] }}">{{ $option['label'] }}</a>
        @endforeach
        <span class="su-period-days">{{ $period['note'] ?? '' }}</span>
    </div>
@endif
