@php
    $harvestTabs = [['key' => '', 'label' => 'Everything', 'pending' => $counts['pending'] ?? 0]];

    foreach ($tabs as $key => $tab) {
        $harvestTabs[] = ['key' => $key, 'label' => $tab['label'], 'pending' => $tab['pending']];
    }
@endphp

<nav class="tabs" aria-label="What the harvester is filling">
    @foreach ($harvestTabs as $tab)
        <a class="tab {{ ($target ?? '') === $tab['key'] ? 'is-active' : '' }}"
           href="{{ route('admin.harvest.index', array_filter([
               'target' => $tab['key'],
               'status' => $status === 'pending' ? '' : $status,
               'q' => $search ?? '',
           ], static fn (string $value): bool => $value !== '')) }}">
            {{ $tab['label'] }}
            @if ((int) $tab['pending'] > 0)
                <span class="tab-count">{{ number_format((int) $tab['pending']) }}</span>
            @endif
        </a>
    @endforeach
</nav>
