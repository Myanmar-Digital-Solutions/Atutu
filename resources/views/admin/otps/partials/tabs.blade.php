@php
    $otpActive = \App\Modules\Auth\Models\PhoneOtp::query()
        ->whereNull('consumed_at')
        ->where('expires_at', '>=', now())
        ->count();
    $otpVerifiedToday = \App\Modules\Auth\Models\PhoneOtp::query()
        ->where('consumed_at', '>=', now()->startOfDay())
        ->count();
    $otpExpired = \App\Modules\Auth\Models\PhoneOtp::query()
        ->whereNull('consumed_at')
        ->where('expires_at', '<', now())
        ->count();
    $otpHighAttempts = \App\Modules\Auth\Models\PhoneOtp::query()
        ->where('attempts', '>=', 3)
        ->count();

    $otpTabs = [
        ['route' => 'admin.otps.index', 'label' => 'Overview', 'active' => request()->routeIs('admin.otps.index'), 'count' => null],
        ['route' => 'admin.otps.codes', 'label' => 'All codes', 'active' => request()->routeIs('admin.otps.codes'), 'count' => null],
        ['route' => 'admin.otps.active', 'label' => 'Active', 'active' => request()->routeIs('admin.otps.active'), 'count' => $otpActive],
        ['route' => 'admin.otps.consumed', 'label' => 'Verified', 'active' => request()->routeIs('admin.otps.consumed'), 'count' => $otpVerifiedToday],
        ['route' => 'admin.otps.expired', 'label' => 'Expired', 'active' => request()->routeIs('admin.otps.expired'), 'count' => $otpExpired],
        ['route' => 'admin.otps.attempts', 'label' => 'High attempts', 'active' => request()->routeIs('admin.otps.attempts'), 'count' => $otpHighAttempts],
        ['route' => 'admin.otps.phones', 'label' => 'Phones', 'active' => request()->routeIs('admin.otps.phones'), 'count' => null],
        ['route' => 'admin.otps.reports', 'label' => 'Reports', 'active' => request()->routeIs('admin.otps.reports'), 'count' => null],
        [
            'route' => 'admin.otps.settings',
            'label' => 'Settings',
            'active' => request()->routeIs('admin.otps.settings'),
            'count' => null,
        ],
    ];
@endphp

<nav class="tabs" aria-label="OTP sections">
    @foreach ($otpTabs as $tab)
        <a class="tab {{ $tab['active'] ? 'is-active' : '' }}" href="{{ route($tab['route'], $tab['params'] ?? []) }}">
            {{ $tab['label'] }}
            @if ($tab['count'] !== null && (int) $tab['count'] > 0)
                <span class="tab-count">{{ number_format((int) $tab['count']) }}</span>
            @endif
        </a>
    @endforeach
</nav>
