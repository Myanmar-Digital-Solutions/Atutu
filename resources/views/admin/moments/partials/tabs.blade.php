@php
    $momentMorph = (new \App\Modules\Moments\Models\Moment)->getMorphClass();
    $momentActiveCount = \App\Modules\Moments\Models\Moment::query()->count();
    $momentOpenReports = \App\Modules\Reports\Models\Report::query()
        ->where('reportable_type', $momentMorph)
        ->whereIn('status', [
            \App\Modules\Reports\Models\Report::STATUS_OPEN,
            \App\Modules\Reports\Models\Report::STATUS_REVIEWING,
        ])
        ->count();

    $momentTabs = [
        ['route' => 'admin.moments.index', 'label' => 'Overview', 'active' => request()->routeIs('admin.moments.index'), 'count' => null],
        ['route' => 'admin.moments.posts', 'label' => 'Posts', 'active' => request()->routeIs(['admin.moments.posts', 'admin.moments.show']), 'count' => $momentActiveCount],
        ['route' => 'admin.moments.comments', 'label' => 'Comments', 'active' => request()->routeIs('admin.moments.comments'), 'count' => null],
        ['route' => 'admin.moments.reactions', 'label' => 'Reactions', 'active' => request()->routeIs('admin.moments.reactions'), 'count' => null],
        ['route' => 'admin.moments.media', 'label' => 'Media', 'active' => request()->routeIs('admin.moments.media'), 'count' => null],
        ['route' => 'admin.moments.audience', 'label' => 'Audience', 'active' => request()->routeIs('admin.moments.audience'), 'count' => null],
        ['route' => 'admin.moments.reports', 'label' => 'Reports', 'active' => request()->routeIs('admin.moments.reports'), 'count' => $momentOpenReports],
        ['route' => 'admin.moments.settings', 'label' => 'Settings', 'active' => request()->routeIs('admin.moments.settings'), 'count' => null],
    ];
@endphp

<nav class="tabs" aria-label="Moment sections">
    @foreach ($momentTabs as $tab)
        <a class="tab {{ $tab['active'] ? 'is-active' : '' }}" href="{{ route($tab['route']) }}">
            {{ $tab['label'] }}
            @if ($tab['count'] !== null && (int) $tab['count'] > 0)
                <span class="tab-count">{{ number_format((int) $tab['count']) }}</span>
            @endif
        </a>
    @endforeach
</nav>
