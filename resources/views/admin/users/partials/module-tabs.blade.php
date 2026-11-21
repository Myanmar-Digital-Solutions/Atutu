@php
    $userAdminCount = \App\Modules\Users\Models\User::query()->where('is_admin', true)->count();
    $userVerifiedCount = \App\Modules\Users\Models\User::query()->whereNotNull('verified_at')->count();
    $userBannedCount = \App\Modules\Users\Models\User::query()->whereNotNull('banned_at')->count();
    $userDeactivatedCount = \App\Modules\Users\Models\User::query()->whereNotNull('deactivated_at')->count();

    $userTabs = [
        ['route' => 'admin.users.overview', 'label' => 'Overview', 'active' => request()->routeIs('admin.users.overview'), 'count' => null],
        ['route' => 'admin.users.index', 'label' => 'All users', 'active' => request()->routeIs('admin.users.index'), 'count' => null],
        ['route' => 'admin.users.admins', 'label' => 'Admins', 'active' => request()->routeIs('admin.users.admins'), 'count' => $userAdminCount],
        ['route' => 'admin.users.verified', 'label' => 'Verified', 'active' => request()->routeIs('admin.users.verified'), 'count' => $userVerifiedCount],
        ['route' => 'admin.users.banned', 'label' => 'Banned', 'active' => request()->routeIs('admin.users.banned'), 'count' => $userBannedCount],
        ['route' => 'admin.users.deactivated', 'label' => 'Deactivated', 'active' => request()->routeIs('admin.users.deactivated'), 'count' => $userDeactivatedCount],
        ['route' => 'admin.users.settings', 'label' => 'Settings', 'active' => request()->routeIs('admin.users.settings'), 'count' => null],
    ];
@endphp

<nav class="tabs" aria-label="Member sections">
    @foreach ($userTabs as $tab)
        <a class="tab {{ $tab['active'] ? 'is-active' : '' }}" href="{{ route($tab['route']) }}">
            {{ $tab['label'] }}
            @if ($tab['count'] !== null && (int) $tab['count'] > 0)
                <span class="tab-count">{{ number_format((int) $tab['count']) }}</span>
            @endif
        </a>
    @endforeach
</nav>
