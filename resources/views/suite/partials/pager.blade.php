@php
    /*
     * The bar under a list: what the rows add up to on the left, and the two ways of
     * moving through them on the right. It is a footer rather than part of the table
     * so a long list can scroll under it without the count scrolling away.
     *
     * pager: the array SuiteScreen::pager() builds.
     * summary: one line about the rows, money included, or null.
     */
@endphp

<div class="su-pager">
    <div class="su-pager-count">
        @if (! empty($summary))
            <span>{{ $summary }}</span>
        @else
            <span>{{ number_format($pager['total']) }}
                {{ Str::plural('record', $pager['total']) }}</span>
        @endif

        @if ($pager['total'] > 0)
            <span class="su-pager-range">{{ number_format($pager['from']) }}–{{ number_format($pager['to']) }}</span>
        @endif
    </div>

    <div class="su-pager-go">
        <span class="su-pager-sizes" role="group" aria-label="Records per page">
            @foreach ($pager['sizes'] as $size)
                <a class="su-size {{ $size['current'] ? 'is-on' : '' }}" href="{{ $size['url'] }}">{{ $size['value'] }}</a>
            @endforeach
        </span>

        <a class="btn btn-ghost btn-sm {{ $pager['prev'] === null ? 'is-off' : '' }}"
           @if ($pager['prev']) href="{{ $pager['prev'] }}" @endif aria-disabled="{{ $pager['prev'] ? 'false' : 'true' }}">
            @include('suite.partials.icon', ['name' => 'chevron', 'size' => 13])
            Earlier
        </a>
        <span class="su-pager-page">{{ number_format($pager['page']) }} of {{ number_format($pager['pages']) }}</span>
        <a class="btn btn-ghost btn-sm {{ $pager['next'] === null ? 'is-off' : '' }}"
           @if ($pager['next']) href="{{ $pager['next'] }}" @endif aria-disabled="{{ $pager['next'] ? 'false' : 'true' }}">
            Later
            @include('suite.partials.icon', ['name' => 'chevron-right', 'size' => 13])
        </a>
    </div>
</div>
