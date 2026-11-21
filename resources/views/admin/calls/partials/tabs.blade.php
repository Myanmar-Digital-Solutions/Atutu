@php
    $callsLive = \App\Modules\Calls\Models\Call::query()
        ->whereIn('status', [
            \App\Modules\Calls\Models\Call::STATUS_RINGING,
            \App\Modules\Calls\Models\Call::STATUS_ACTIVE,
        ])
        ->count();
    $callsMissed = \App\Modules\Calls\Models\Call::query()
        ->where('status', \App\Modules\Calls\Models\Call::STATUS_ENDED)
        ->whereIn('ended_reason', ['cancelled', 'rejected', 'no_answer', 'timeout', 'declined'])
        ->count();

    $callTabs = [
        ['route' => 'admin.calls.index', 'label' => 'Overview', 'active' => request()->routeIs('admin.calls.index'), 'count' => null],
        ['route' => 'admin.calls.live', 'label' => 'Live', 'active' => request()->routeIs('admin.calls.live'), 'count' => $callsLive],
        ['route' => 'admin.calls.history', 'label' => 'History', 'active' => request()->routeIs(['admin.calls.history', 'admin.calls.show']), 'count' => null],
        ['route' => 'admin.calls.missed', 'label' => 'Missed', 'active' => request()->routeIs('admin.calls.missed'), 'count' => $callsMissed],
        ['route' => 'admin.calls.video', 'label' => 'Video', 'active' => request()->routeIs('admin.calls.video'), 'count' => null],
        ['route' => 'admin.calls.group', 'label' => 'Group', 'active' => request()->routeIs('admin.calls.group'), 'count' => null],
        ['route' => 'admin.calls.reports', 'label' => 'Reports', 'active' => request()->routeIs('admin.calls.reports'), 'count' => null],
        ['route' => 'admin.calls.settings', 'label' => 'Settings', 'active' => request()->routeIs('admin.calls.settings'), 'count' => null],
    ];
@endphp

<nav class="tabs" aria-label="Call sections">
    @foreach ($callTabs as $tab)
        <a class="tab {{ $tab['active'] ? 'is-active' : '' }}" href="{{ route($tab['route']) }}">
            {{ $tab['label'] }}
            @if ($tab['count'] !== null && (int) $tab['count'] > 0)
                <span class="tab-count">{{ number_format((int) $tab['count']) }}</span>
            @endif
        </a>
    @endforeach
</nav>
