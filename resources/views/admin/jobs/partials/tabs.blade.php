@php
    $jobsOpenCount = \App\Modules\Jobs\Models\JobPosting::query()
        ->where('is_active', true)
        ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>=', now()))
        ->count();
    $jobsPendingApplications = \App\Modules\Jobs\Models\JobApplication::query()
        ->whereIn('status', [
            \App\Modules\Jobs\Models\JobApplication::STATUS_SUBMITTED,
            \App\Modules\Jobs\Models\JobApplication::STATUS_REVIEWING,
        ])
        ->count();

    $jobsTabs = [
        ['route' => 'admin.jobs.index', 'label' => 'Overview', 'active' => request()->routeIs('admin.jobs.index'), 'count' => null],
        ['route' => 'admin.jobs.postings', 'label' => 'Postings', 'active' => request()->routeIs([
            'admin.jobs.postings',
            'admin.jobs.show',
            'admin.jobs.edit',
        ]), 'count' => $jobsOpenCount],
        ['route' => 'admin.jobs.teams.index', 'label' => 'Crews', 'active' => request()->routeIs('admin.jobs.teams.*'), 'count' => \App\Modules\Jobs\Models\JobTeam::query()->where('is_active', true)->whereNull('suspended_at')->count()],
        ['route' => 'admin.jobs.applications.index', 'label' => 'Applications', 'active' => request()->routeIs('admin.jobs.applications.*'), 'count' => $jobsPendingApplications],
        ['route' => 'admin.jobs.employers.index', 'label' => 'Employers', 'active' => request()->routeIs('admin.jobs.employers.*'), 'count' => null],
        ['route' => 'admin.jobs.companies.index', 'label' => 'Companies', 'active' => request()->routeIs('admin.jobs.companies.*'), 'count' => \App\Modules\Jobs\Models\JobCompany::query()->where('is_active', true)->count()],
        ['route' => 'admin.jobs.categories.index', 'label' => 'Categories', 'active' => request()->routeIs('admin.jobs.categories.*'), 'count' => null],
        ['route' => 'admin.jobs.reports', 'label' => 'Reports', 'active' => request()->routeIs('admin.jobs.reports'), 'count' => null],
        ['route' => 'admin.jobs.settings', 'label' => 'Settings', 'active' => request()->routeIs('admin.jobs.settings'), 'count' => null],
    ];
@endphp

<nav class="tabs" aria-label="Jobs sections">
    @foreach ($jobsTabs as $tab)
        <a class="tab {{ $tab['active'] ? 'is-active' : '' }}" href="{{ route($tab['route']) }}">
            {{ $tab['label'] }}
            @if ($tab['count'] !== null && (int) $tab['count'] > 0)
                <span class="tab-count">{{ number_format((int) $tab['count']) }}</span>
            @endif
        </a>
    @endforeach
</nav>
