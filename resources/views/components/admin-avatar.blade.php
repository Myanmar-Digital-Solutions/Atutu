@props(['user' => null, 'size' => null])

@php
    $label = $user?->displayName() ?? '?';
    $initial = mb_strtoupper(mb_substr(ltrim($label), 0, 1));
    $sizeClass = $size === 'lg' ? 'avatar-lg' : ($size === 'sm' ? 'avatar-sm' : null);
@endphp

<span {{ $attributes->class(array_filter(['avatar', $sizeClass])) }} title="{{ $label }}" aria-hidden="true">{{ $initial }}</span>
