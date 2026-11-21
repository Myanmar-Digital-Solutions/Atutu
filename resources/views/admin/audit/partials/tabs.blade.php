@php
    $auditTabs = [
        ['tab' => 'overview', 'label' => 'Overview'],
        ['tab' => 'all', 'label' => 'All events'],
        ['tab' => 'admin', 'label' => 'Admin actions'],
        ['tab' => 'access', 'label' => 'Sign-ins & OTP'],
        ['tab' => 'people', 'label' => 'People & contacts'],
        ['tab' => 'messaging', 'label' => 'Messaging'],
        ['tab' => 'business', 'label' => 'Vendors & business'],
        ['tab' => 'payments', 'label' => 'Payments & wallets'],
        ['tab' => 'exports', 'label' => 'Exports'],
    ];
@endphp

<nav class="tabs" aria-label="Audit sections">
    @foreach ($auditTabs as $item)
        <a class="tab {{ ($tab ?? null) === $item['tab'] ? 'is-active' : '' }}" href="{{ route('admin.audit.index', ['tab' => $item['tab']]) }}">
            {{ $item['label'] }}
            @if (($counts[$item['tab']] ?? 0) > 0)
                <span class="tab-count">{{ number_format((int) $counts[$item['tab']]) }}</span>
            @endif
        </a>
    @endforeach
    <a class="tab {{ request()->routeIs('admin.audit.settings') ? 'is-active' : '' }}" href="{{ route('admin.audit.settings') }}">
        Settings
    </a>
</nav>
