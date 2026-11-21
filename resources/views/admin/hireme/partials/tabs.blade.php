@php
    $hiremeTabs = [
        ['route' => 'admin.hireme.index', 'label' => 'Overview', 'active' => request()->routeIs('admin.hireme.index'), 'count' => null],
        ['route' => 'admin.hireme.profiles.index', 'label' => 'Professionals', 'active' => request()->routeIs('admin.hireme.profiles.*'), 'count' => $stats['pending_profiles'] ?? null],
        ['route' => 'admin.hireme.requests.index', 'label' => 'Requests', 'active' => request()->routeIs('admin.hireme.requests.*'), 'count' => $stats['open_requests'] ?? null],
        ['route' => 'admin.hireme.offers.index', 'label' => 'Offers', 'active' => request()->routeIs('admin.hireme.offers.*'), 'count' => $stats['pending_offers'] ?? null],
        ['route' => 'admin.hireme.sessions.index', 'label' => 'Sessions', 'active' => request()->routeIs('admin.hireme.sessions.*'), 'count' => $stats['sessions_awaiting_approval'] ?? null],
        ['route' => 'admin.hireme.invoices.index', 'label' => 'Invoices', 'active' => request()->routeIs('admin.hireme.invoices.*'), 'count' => $stats['open_invoices'] ?? null],
        ['route' => 'admin.hireme.disputes.index', 'label' => 'Disputes', 'active' => request()->routeIs('admin.hireme.disputes.*'), 'count' => $stats['disputed_invoices'] ?? null],
        ['route' => 'admin.hireme.reviews.index', 'label' => 'Reviews', 'active' => request()->routeIs('admin.hireme.reviews.*'), 'count' => null],
        ['route' => 'admin.hireme.professions.index', 'label' => 'Professions', 'active' => request()->routeIs('admin.hireme.professions.*'), 'count' => null],
        ['route' => 'admin.hireme.settings', 'label' => 'Settings', 'active' => request()->routeIs('admin.hireme.settings'), 'count' => null],
    ];
@endphp

<nav class="tabs" aria-label="HireMe sections">
    @foreach ($hiremeTabs as $tab)
        <a class="tab {{ $tab['active'] ? 'is-active' : '' }}" href="{{ route($tab['route']) }}">
            {{ $tab['label'] }}
            @if ($tab['count'] !== null && (int) $tab['count'] > 0)
                <span class="tab-count">{{ number_format((int) $tab['count']) }}</span>
            @endif
        </a>
    @endforeach
</nav>
