@php
    /*
     * The inside of one table cell: a value, the status pill it may deserve, and the
     * small second line under it. A row that leads somewhere makes its first word that
     * address, so a record is reachable in the markup and not only by row click.
     *
     * cell: ['v' => ?, 'sub' => ?, 'pill' => 'ok'|'warn'|'bad'|'gray', 'strong' => bool]
     * url:  the row's own address, or null when this cell is not the leading one.
     */
    $url = $url ?? null;
@endphp

@if ($url !== null)
    <a class="su-rowlink {{ ($cell['strong'] ?? false) ? 'su-strong' : '' }}" href="{{ $url }}">{{ $cell['v'] }}</a>
@elseif (! empty($cell['pill']))
    <span class="su-pill is-{{ $cell['pill'] }}">{{ $cell['v'] }}</span>
@else
    <span class="{{ ($cell['strong'] ?? false) ? 'su-strong' : '' }}">{{ $cell['v'] }}</span>
@endif

@if (! empty($cell['sub']))
    <span class="su-cell-sub">{{ $cell['sub'] }}</span>
@endif
