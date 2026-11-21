@php
    $reportCounts = collect($counts ?? []);
    if ($reportCounts->isEmpty()) {
        $reportCounts = \App\Modules\Reports\Models\Report::query()
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');
    }

    $countFor = fn (string $status): int => (int) ($reportCounts[$status] ?? 0);
    $queueCount = $countFor(\App\Modules\Reports\Models\Report::STATUS_OPEN)
        + $countFor(\App\Modules\Reports\Models\Report::STATUS_REVIEWING);

    $isSettings = request()->routeIs('admin.reports.settings');
    $activeStatus = $activeStatus ?? (string) request()->query('status', 'overview');
    if (! in_array($activeStatus, ['overview', 'queue', 'all', ...\App\Modules\Reports\Models\Report::STATUSES], true)) {
        $activeStatus = 'overview';
    }
    if ($isSettings) {
        $activeStatus = 'settings';
    }

    $preserved = collect(request()->only(['q', 'category', 'target_type', 'sort', 'from', 'to']))
        ->filter(fn ($value) => $value !== null && $value !== '' && $value !== 'all')
        ->all();

    $reportTabs = [
        ['status' => 'overview', 'label' => 'Overview', 'count' => null],
        ['status' => 'queue', 'label' => 'Queue', 'count' => $queueCount],
        ['status' => \App\Modules\Reports\Models\Report::STATUS_OPEN, 'label' => 'Open', 'count' => $countFor(\App\Modules\Reports\Models\Report::STATUS_OPEN)],
        ['status' => \App\Modules\Reports\Models\Report::STATUS_REVIEWING, 'label' => 'Reviewing', 'count' => $countFor(\App\Modules\Reports\Models\Report::STATUS_REVIEWING)],
        ['status' => \App\Modules\Reports\Models\Report::STATUS_RESOLVED, 'label' => 'Resolved', 'count' => $countFor(\App\Modules\Reports\Models\Report::STATUS_RESOLVED)],
        ['status' => \App\Modules\Reports\Models\Report::STATUS_DISMISSED, 'label' => 'Dismissed', 'count' => $countFor(\App\Modules\Reports\Models\Report::STATUS_DISMISSED)],
        ['status' => 'all', 'label' => 'All reports', 'count' => $reportCounts->sum(fn ($total) => (int) $total)],
    ];
@endphp

<nav class="tabs" aria-label="Report sections">
    @foreach ($reportTabs as $tab)
        <a class="tab {{ $activeStatus === $tab['status'] ? 'is-active' : '' }}"
           href="{{ route('admin.reports.index', array_merge($preserved, ['status' => $tab['status']])) }}">
            {{ $tab['label'] }}
            @if ($tab['count'] !== null && (int) $tab['count'] > 0)
                <span class="tab-count">{{ number_format((int) $tab['count']) }}</span>
            @endif
        </a>
    @endforeach
    <a class="tab {{ request()->routeIs('admin.reports.settings') ? 'is-active' : '' }}" href="{{ route('admin.reports.settings') }}">
        Settings
    </a>
</nav>
