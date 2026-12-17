@php
    $tone = match (true) {
        $pct === null => 'is-gray',
        $pct > 0 => 'is-green',
        $pct < 0 => 'is-red',
        default => 'is-gray',
    };
@endphp
<span class="badge {{ $tone }}" title="Change on the equally long window before this one">
    {{ $pct === null ? 'no prior window' : ($pct > 0 ? '+' : '').number_format((float) $pct, 1).'%' }}
</span>
