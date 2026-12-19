<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title', 'Dashboard') · {{ config('app.name') }} Admin</title>
    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=instrument-sans:400,500,600,700" rel="stylesheet">
    @php
        $theme = config('atutu.theme', []);
    @endphp
    @if (! empty($theme['favicon_url']))
        <link rel="icon" href="{{ $theme['favicon_url'] }}">
    @endif
    <style>
        :root {
            --brand: {{ $theme['primary_color'] ?? '#4f46e5' }};
            --brand-2: {{ $theme['accent_color'] ?? '#7c3aed' }};
            --bg: {{ $theme['surface_color'] ?? '#f4f5f8' }};
            --radius: {{ (int) ($theme['border_radius'] ?? 14) }}px;
        }

        body {
            font-family: '{{ $theme['font_family'] ?? 'Instrument Sans' }}', ui-sans-serif, system-ui, -apple-system, "Segoe UI", sans-serif;
        }
    </style>
    <script src="{{ asset('admin-theme.js') }}?v={{ filemtime(public_path('admin-theme.js')) }}"></script>
    <link rel="stylesheet" href="{{ asset('admin.css') }}?v={{ filemtime(public_path('admin.css')) }}">
</head>
<body>
<div class="shell">
    <aside class="sidebar">
        <a href="{{ route('admin.dashboard') }}" class="brand">
            <span class="brand-mark">
                @if (! empty($theme['logo_url']))
                    <img src="{{ $theme['logo_url'] }}" alt="">
                @else
                    A
                @endif
            </span>
            <span class="brand-text">
                <strong>{{ config('app.name') }}</strong>
                <small>Admin console</small>
            </span>
        </a>

        @php
            $navIcons = [
                'grid' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="3" width="7" height="7" rx="1.6"/><rect x="14" y="3" width="7" height="7" rx="1.6"/><rect x="3" y="14" width="7" height="7" rx="1.6"/><rect x="14" y="14" width="7" height="7" rx="1.6"/></svg>',
                'search' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m21 21-4.3-4.3"/></svg>',
                'chart' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 3v18h18"/><path d="M7 15l4-5 3 3 5-7"/></svg>',
                'users' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>',
                'chat' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 11.5a8.4 8.4 0 0 1-8.5 8.5 8.6 8.6 0 0 1-3.8-.9L3 21l1.9-5.7A8.5 8.5 0 0 1 12.5 3 8.4 8.4 0 0 1 21 11.5Z"/></svg>',
                'phone' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M22 16.9v3a2 2 0 0 1-2.2 2 19.8 19.8 0 0 1-8.6-3.1 19.5 19.5 0 0 1-6-6A19.8 19.8 0 0 1 2.1 4.2 2 2 0 0 1 4.1 2h3a2 2 0 0 1 2 1.7c.1 1 .4 2 .7 2.9a2 2 0 0 1-.5 2.1L8 10a16 16 0 0 0 6 6l1.3-1.3a2 2 0 0 1 2.1-.5c.9.3 1.9.6 2.9.7a2 2 0 0 1 1.7 2Z"/></svg>',
                'lock' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="11" width="18" height="10" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>',
                'clock' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 8v4l3 2"/></svg>',
                'alert' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10.3 3.9 1.8 18a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0Z"/><path d="M12 9v4"/><path d="M12 17h.01"/></svg>',
                'device' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="5" y="2" width="14" height="20" rx="2.5"/><path d="M12 18h.01"/></svg>',
                'pin' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 10c0 6-8 12-8 12S4 16 4 10a8 8 0 1 1 16 0Z"/><circle cx="12" cy="10" r="3"/></svg>',
                'store' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 9 5 3h14l2 6"/><path d="M4 9v11a1 1 0 0 0 1 1h14a1 1 0 0 0 1-1V9"/><path d="M9 21v-6h6v6"/><path d="M3 9h18"/></svg>',
                'briefcase' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="2" y="7" width="20" height="14" rx="2"/><path d="M16 21V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v16"/></svg>',
                'trade' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 7h13"/><path d="m14 3 4 4-4 4"/><path d="M20 17H7"/><path d="m10 21-4-4 4-4"/></svg>',
                'music' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 18V5l12-2v13"/><circle cx="6" cy="18" r="3"/><circle cx="18" cy="16" r="3"/></svg>',
                'book' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"/><path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2Z"/></svg>',
                'mindfulness' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 4c1.8 2.2 2.6 4.4 2.6 6.4 0 2.4-1.2 4.3-2.6 5.6-1.4-1.3-2.6-3.2-2.6-5.6C9.4 8.4 10.2 6.2 12 4Z"/><path d="M5.5 10.5c2.4.4 4 1.5 5 3.1M18.5 10.5c-2.4.4-4 1.5-5 3.1"/><path d="M3 15.5c3.2 4 6.2 4.7 9 4.7s5.8-.7 9-4.7"/></svg>',
                'catalog' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 2 3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4Z"/><path d="M3 6h18"/><path d="M16 10a4 4 0 0 1-8 0"/></svg>',
                'clipboard' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 5H7a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V7a2 2 0 0 0-2-2h-2"/><rect x="9" y="3" width="6" height="4" rx="1"/><path d="M9 12h6"/><path d="M9 16h6"/></svg>',
                'coupon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 12a2 2 0 0 0 2-2V6a2 2 0 0 0-2-2H4a2 2 0 0 0-2 2v4a2 2 0 0 0 2 2 2 2 0 0 1 0 4 2 2 0 0 0-2 2v4a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-4a2 2 0 0 0-2-2 2 2 0 0 1 0-4Z"/><path d="M13 5v2"/><path d="M13 17v2"/><path d="M13 11v2"/></svg>',
                'campaign' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m3 11 18-5v12L3 14v-3Z"/><path d="M11.6 16.8a3 3 0 0 1-5.8-1.6"/></svg>',
                'tag' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m20.6 13.4-7.2 7.2a2 2 0 0 1-2.8 0L3 13V3h10l7.6 7.6a2 2 0 0 1 0 2.8Z"/><circle cx="7.5" cy="7.5" r="1.2"/></svg>',
                'shield' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3 4 7v5c0 5 3.4 8.3 8 9 4.6-.7 8-4 8-9V7l-8-4Z"/><path d="m9 12 2 2 4-4"/></svg>',
                'card' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="2" y="5" width="20" height="14" rx="2"/><path d="M2 10h20"/></svg>',
                'wallet' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 7H5a2 2 0 0 1 0-4h13v4"/><path d="M3 5v14a2 2 0 0 0 2 2h15V7H5"/><path d="M17 13h.01"/></svg>',
                'car' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 17h14"/><path d="M6 17v2"/><path d="M18 17v2"/><path d="m5 11 1.5-4.5A2 2 0 0 1 8.4 5h7.2a2 2 0 0 1 1.9 1.5L19 11"/><rect x="3" y="11" width="18" height="6" rx="2"/><circle cx="7.5" cy="14" r="1"/><circle cx="16.5" cy="14" r="1"/></svg>',
                'bell' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 8a6 6 0 0 0-12 0c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.7 21a2 2 0 0 1-3.4 0"/></svg>',
                'pulse' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 12h4l2.5-7 5 14 2.5-7h4"/></svg>',
                'check' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="m8.5 12 2.2 2.2 4.8-4.8"/></svg>',
                'audit' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 5H7a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V7a2 2 0 0 0-2-2h-2"/><rect x="9" y="3" width="6" height="4" rx="1"/><path d="M9 12h6"/><path d="M9 16h4"/></svg>',
                'webhook' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 16.98h-5.99c-1.1 0-1.95.94-2.48 1.9A4 4 0 0 1 2 17c.01-.7.2-1.4.57-2"/><path d="m6 17 3.13-5.78c.53-.97.1-2.18-.5-3.1a4 4 0 1 1 6.89-4.06"/><path d="m12 6 3.13 5.73C15.66 12.7 16.9 13 18 13a4 4 0 0 1 0 8"/></svg>',
                'receipt' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 3h14v18l-3-2-2 2-2-2-2 2-2-2-3 2V3Z"/><path d="M9 8h6"/><path d="M9 12h6"/></svg>',
                'auction' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m14 3 7 7"/><path d="m10 7 7 7"/><path d="m4 13 7 7"/><path d="M14 14 6.5 21.5a2.1 2.1 0 0 1-3-3L11 11"/><path d="M3 21h6"/></svg>',
                'cloud' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M17.5 19a4.5 4.5 0 0 0 .5-8.97A6 6 0 0 0 6.3 9.5 4.5 4.5 0 0 0 7 19h10.5Z"/></svg>',
                'live' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="2.5"/><path d="M7.8 7.8a5.9 5.9 0 0 0 0 8.4"/><path d="M16.2 16.2a5.9 5.9 0 0 0 0-8.4"/><path d="M4.9 4.9a10 10 0 0 0 0 14.2"/><path d="M19.1 19.1a10 10 0 0 0 0-14.2"/></svg>',
                'shorts' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="7" y="3" width="10" height="18" rx="2.5"/><path d="m10.5 9.5 4 2.5-4 2.5Z"/></svg>',
                'translate' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 5h9"/><path d="M7.5 3v2"/><path d="M10.5 5c0 4-3 7.5-7.5 9"/><path d="M5 9c1.2 2.2 3.1 3.9 5.5 5"/><path d="m12 21 4-10 4 10"/><path d="M13.5 17h5"/></svg>',
                'bank' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 9 12 3l9 6"/><path d="M4 21h16"/><path d="M5 9v9"/><path d="M9.5 9v9"/><path d="M14.5 9v9"/><path d="M19 9v9"/></svg>',
                'games' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6.5 8.5h11a4.5 4.5 0 0 1 4.4 5.4l-.8 3.5a2.3 2.3 0 0 1-4.1.8L15.7 16H8.3l-1.3 2.2a2.3 2.3 0 0 1-4.1-.8l-.8-3.5A4.5 4.5 0 0 1 6.5 8.5Z"/><path d="M7 12v2.4"/><path d="M5.8 13.2h2.4"/><circle cx="16.4" cy="12.6" r=".9" fill="currentColor" stroke="none"/><circle cx="18.2" cy="14.6" r=".9" fill="currentColor" stroke="none"/></svg>',
                'bed' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 20v-8a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v8"/><path d="M2 16h20"/><path d="M6 10V6a1 1 0 0 1 1-1h4a1 1 0 0 1 1 1v4"/><path d="M14 10V7a1 1 0 0 1 1-1h3a1 1 0 0 1 1 1v3"/></svg>',
                'ticket' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 9V6a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2v3a2 2 0 0 0 0 4v3a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-3a2 2 0 0 0 0-4Z"/><path d="M13 5v2"/><path d="M13 11v2"/><path d="M13 17v2"/></svg>',
                'gear' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.7 1.7 0 0 0 .34 1.87l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.7 1.7 0 0 0-1.87-.34 1.7 1.7 0 0 0-1 1.55V21a2 2 0 1 1-4 0v-.09a1.7 1.7 0 0 0-1.11-1.55 1.7 1.7 0 0 0-1.87.34l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06a1.7 1.7 0 0 0 .34-1.87 1.7 1.7 0 0 0-1.55-1H3a2 2 0 1 1 0-4h.09a1.7 1.7 0 0 0 1.55-1.11 1.7 1.7 0 0 0-.34-1.87l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06a1.7 1.7 0 0 0 1.87.34h.09a1.7 1.7 0 0 0 1-1.55V3a2 2 0 1 1 4 0v.09a1.7 1.7 0 0 0 1 1.55 1.7 1.7 0 0 0 1.87-.34l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06a1.7 1.7 0 0 0-.34 1.87v.09a1.7 1.7 0 0 0 1.55 1H21a2 2 0 1 1 0 4h-.09a1.7 1.7 0 0 0-1.55 1Z"/></svg>',
            ];

            $navGroups = [
                'Overview' => [
                    ['route' => 'admin.dashboard', 'label' => 'Dashboard', 'pattern' => 'admin.dashboard', 'icon' => 'grid'],
                    ['route' => 'admin.analytics.index', 'label' => 'Analytics', 'pattern' => 'admin.analytics.*', 'icon' => 'chart'],
                ],
                'Moderation' => [
                    ['route' => 'admin.users.index', 'label' => 'Members', 'pattern' => 'admin.users.*', 'icon' => 'users'],
                    ['route' => 'admin.conversations.index', 'label' => 'Conversations', 'pattern' => 'admin.conversations.*', 'icon' => 'chat'],
                    ['route' => 'admin.calls.index', 'label' => 'Calls', 'pattern' => 'admin.calls.*', 'icon' => 'phone'],
                    ['route' => 'admin.otps.index', 'label' => 'OTP logs', 'pattern' => 'admin.otps.*', 'icon' => 'lock'],
                    ['route' => 'admin.moments.index', 'label' => 'Moments', 'pattern' => 'admin.moments.*', 'icon' => 'clock'],
                    ['route' => 'admin.reports.index', 'label' => 'Reports', 'pattern' => 'admin.reports.*', 'icon' => 'alert'],
                    ['route' => 'admin.devices.index', 'label' => 'Devices', 'pattern' => 'admin.devices.*', 'icon' => 'device'],
                    ['route' => 'admin.locations.index', 'label' => 'Device locations', 'pattern' => 'admin.locations.*', 'icon' => 'pin'],
                ],
                'Commerce' => [
                    ['route' => 'admin.vendors.index', 'label' => 'Vendors', 'pattern' => 'admin.vendors.*', 'icon' => 'store'],
                    ['route' => 'admin.delivery.index', 'label' => 'Deliveries', 'pattern' => ['admin.delivery.index', 'admin.delivery.show', 'admin.delivery.export'], 'icon' => 'car'],
                    ['route' => 'admin.delivery.couriers.index', 'label' => 'Courier partners', 'pattern' => 'admin.delivery.couriers.*', 'icon' => 'car'],
                    ['route' => 'admin.bills.index', 'label' => 'Bills', 'pattern' => 'admin.bills.*', 'icon' => 'receipt'],
                    ['route' => 'admin.weather.index', 'label' => 'Disasters & alerts', 'pattern' => 'admin.weather.*', 'icon' => 'alert'],
                    ['route' => 'admin.dictionary.index', 'label' => 'Dictionary', 'pattern' => 'admin.dictionary.*', 'icon' => 'translate'],
                    ['route' => 'admin.public-services.index', 'label' => 'Public services', 'pattern' => 'admin.public-services.*', 'icon' => 'bank'],
                    ['route' => 'admin.prices.index', 'label' => 'Market prices', 'pattern' => [
                        'admin.prices.*',
                        'admin.market-prices.settings',
                    ], 'icon' => 'tag'],
                    ['route' => 'admin.shop.index', 'label' => 'Shop', 'pattern' => [
                        'admin.shop.index',
                        'admin.shop.products.*',
                        'admin.shop.music.*',
                        'admin.shop.ebooks.*',
                        'admin.shop.publishers.*',
                        'admin.shop.contributors.*',
                        'admin.shop.settings',
                    ], 'icon' => 'catalog'],
                    ['route' => 'admin.restaurants.index', 'label' => 'Restaurants', 'pattern' => 'admin.restaurants.*', 'icon' => 'store'],
                    ['route' => 'admin.jobs.index', 'label' => 'Jobs', 'pattern' => 'admin.jobs.*', 'icon' => 'briefcase'],
                    ['route' => 'admin.lost-found.index', 'label' => 'Lost & Found', 'pattern' => 'admin.lost-found.*', 'icon' => 'search'],
                    ['route' => 'admin.trades.index', 'label' => 'Trade', 'pattern' => 'admin.trades.*', 'icon' => 'trade'],
                    ['route' => 'admin.shop.music.index', 'label' => 'Music', 'pattern' => 'admin.shop.music.*', 'icon' => 'music'],
                    ['route' => 'admin.shop.ebooks.index', 'label' => 'eBooks', 'pattern' => 'admin.shop.ebooks.*', 'icon' => 'book'],
                    ['route' => 'admin.ebooks.index', 'label' => 'Books desk', 'pattern' => [
                        'admin.ebooks.index',
                        'admin.ebooks.plans*',
                        'admin.ebooks.rentals*',
                        'admin.ebooks.promotions*',
                        'admin.ebooks.series*',
                        'admin.ebooks.episodes*',
                        'admin.ebooks.files*',
                        'admin.ebooks.print*',
                    ], 'icon' => 'book'],
                    ['route' => 'admin.learning.index', 'label' => 'Learning', 'pattern' => 'admin.learning.*', 'icon' => 'book'],
                    ['route' => 'admin.mindfulness.index', 'label' => 'Mindfulness', 'pattern' => 'admin.mindfulness.*', 'icon' => 'mindfulness'],
                    ['route' => 'admin.mindfulness.questions', 'label' => 'Dhamma Q&A', 'pattern' => 'admin.mindfulness.questions*', 'icon' => 'mindfulness'],
                    ['route' => 'admin.mindfulness.contributions', 'label' => 'Offerings', 'pattern' => 'admin.mindfulness.contributions*', 'icon' => 'mindfulness'],
                    ['route' => 'admin.marketplace.index', 'label' => 'Marketplace', 'pattern' => 'admin.marketplace.*', 'icon' => 'catalog'],
                    ['route' => 'admin.pointbid.index', 'label' => 'PointBid', 'pattern' => 'admin.pointbid.*', 'icon' => 'auction'],
                    ['route' => 'admin.miniapps.apps', 'label' => 'Mini apps', 'pattern' => [
                        'admin.miniapps.apps',
                        'admin.miniapps.apps.*',
                        'admin.miniapps.releases',
                        'admin.miniapps.releases.*',
                        'admin.miniapps.bus-routes',
                        'admin.miniapps.bus-routes.*',
                        'admin.grabit.*',
                        'admin.miniapps.settings',
                    ], 'icon' => 'grid'],
                    ['route' => 'admin.shop.orders.index', 'label' => 'Orders', 'pattern' => 'admin.shop.orders.*', 'icon' => 'clipboard'],
                    ['route' => 'admin.coupons.index', 'label' => 'Coupons', 'pattern' => 'admin.coupons.*', 'icon' => 'coupon'],
                    ['route' => 'admin.discounts.index', 'label' => 'Discounts', 'pattern' => 'admin.discounts.*', 'icon' => 'tag'],
                    ['route' => 'admin.memberships.index', 'label' => 'Memberships', 'pattern' => 'admin.memberships.*', 'icon' => 'shield'],
                    ['route' => 'admin.cloud.index', 'label' => 'Cloud storage', 'pattern' => 'admin.cloud.*', 'icon' => 'cloud'],
                    ['route' => 'admin.mingalarpar.index', 'label' => 'Mingalarpar', 'pattern' => 'admin.mingalarpar.*', 'icon' => 'card'],
                    ['route' => 'admin.business.index', 'label' => 'Business accounts', 'pattern' => 'admin.business.*', 'icon' => 'store'],
                    ['route' => 'admin.suite.index', 'label' => 'Business Suite', 'pattern' => 'admin.suite.*', 'icon' => 'briefcase'],
                    ['route' => 'admin.approvals.index', 'label' => 'Approvals', 'pattern' => 'admin.approvals.*', 'icon' => 'check'],
                    ['route' => 'admin.payments.index', 'label' => 'Payments', 'pattern' => 'admin.payments.*', 'icon' => 'card'],
                    ['route' => 'admin.ads.index', 'label' => 'Advertise', 'pattern' => 'admin.ads.*', 'icon' => 'campaign'],
                    ['route' => 'admin.wallets.index', 'label' => 'Wallets', 'pattern' => 'admin.wallets.*', 'icon' => 'wallet'],
                    ['route' => 'admin.economy.index', 'label' => 'Income universe', 'pattern' => 'admin.economy.*', 'icon' => 'chart'],
                    ['route' => 'admin.savings.index', 'label' => 'Savings', 'pattern' => 'admin.savings.*', 'icon' => 'wallet'],
                    ['route' => 'admin.stays.index', 'label' => 'Stays', 'pattern' => 'admin.stays.*', 'icon' => 'bed'],
                    ['route' => 'admin.events.index', 'label' => 'Events', 'pattern' => [
                        'admin.events.index',
                        'admin.events.store',
                        'admin.events.show',
                        'admin.events.update',
                        'admin.events.status',
                        'admin.events.ticket-types.*',
                        'admin.events.check-in',
                        'admin.events.settle',
                    ], 'icon' => 'ticket'],
                    ['route' => 'admin.events.orders.index', 'label' => 'Ticket orders', 'pattern' => 'admin.events.orders.*', 'icon' => 'receipt'],
                    ['route' => 'admin.awards.index', 'label' => 'Awards', 'pattern' => 'admin.awards.*', 'icon' => 'music'],
                    ['route' => 'admin.dining.index', 'label' => 'Dining', 'pattern' => 'admin.dining.*', 'icon' => 'store'],
                    ['route' => 'admin.cinema.index', 'label' => 'Cinema', 'pattern' => 'admin.cinema.*', 'icon' => 'ticket'],
                    ['route' => 'admin.live.index', 'label' => 'Live sports', 'pattern' => 'admin.live.*', 'icon' => 'live'],
                    ['route' => 'admin.shorts.index', 'label' => 'Shorts', 'pattern' => ['admin.shorts.index', 'admin.shorts.show', 'admin.shorts.media'], 'icon' => 'shorts'],
                    ['route' => 'admin.shorts.creators', 'label' => 'Creators', 'pattern' => 'admin.shorts.creators', 'icon' => 'users'],
                    ['route' => 'admin.games.index', 'label' => 'Games', 'pattern' => ['admin.games.index', 'admin.games.show'], 'icon' => 'games'],
                    ['route' => 'admin.games.scores', 'label' => 'Score claims', 'pattern' => ['admin.games.scores', 'admin.games.scores.review'], 'icon' => 'audit'],
                    ['route' => 'admin.tours.index', 'label' => 'Tours', 'pattern' => 'admin.tours.*', 'icon' => 'pin'],
                    ['route' => 'admin.wellness.index', 'label' => 'Wellness', 'pattern' => 'admin.wellness.*', 'icon' => 'check'],
                    ['route' => 'admin.taxi.index', 'label' => 'Taxi', 'pattern' => 'admin.taxi.*', 'icon' => 'car'],
                    ['route' => 'admin.hireme.index', 'label' => 'HireMe', 'pattern' => [
                        'admin.hireme.index',
                        'admin.hireme.requests.*',
                        'admin.hireme.profiles.*',
                        'admin.hireme.offers.*',
                        'admin.hireme.sessions.*',
                        'admin.hireme.invoices.*',
                        'admin.hireme.disputes.*',
                        'admin.hireme.reviews.*',
                        'admin.hireme.settings',
                    ], 'icon' => 'briefcase'],
                    ['route' => 'admin.hireme.professions.index', 'label' => 'HireMe professions', 'pattern' => 'admin.hireme.professions.*', 'icon' => 'briefcase'],
                ],
                'Locations' => [
                    ['route' => 'admin.miniapps.index', 'label' => 'Overview', 'pattern' => 'admin.miniapps.index', 'icon' => 'grid'],
                    ['route' => 'admin.miniapps.businesses', 'label' => 'Businesses', 'pattern' => [
                        'admin.miniapps.businesses',
                        'admin.miniapps.businesses.show',
                    ], 'icon' => 'store'],
                    ['route' => 'admin.miniapps.promotions', 'label' => 'Promotions', 'pattern' => 'admin.miniapps.promotions', 'icon' => 'tag'],
                    ['route' => 'admin.miniapps.areas', 'label' => 'Areas', 'pattern' => 'admin.miniapps.areas', 'icon' => 'pin'],
                    ['route' => 'admin.territory.divisions', 'label' => 'Territories', 'pattern' => 'admin.territory.divisions*', 'icon' => 'pin'],
                    ['route' => 'admin.territory.boundaries', 'label' => 'Fences', 'pattern' => 'admin.territory.boundaries*', 'icon' => 'pin'],
                    ['route' => 'admin.territory.agents', 'label' => 'Representatives', 'pattern' => 'admin.territory.agents*', 'icon' => 'users'],
                    ['route' => 'admin.territory.applications', 'label' => 'Representative applications', 'pattern' => 'admin.territory.applications*', 'icon' => 'check'],
                    ['route' => 'admin.territory.requests', 'label' => 'Representative requests', 'pattern' => 'admin.territory.requests*', 'icon' => 'check'],
                ],
                'Engagement' => [
                    ['route' => 'admin.harvest.index', 'label' => 'Content harvest', 'pattern' => 'admin.harvest.*', 'icon' => 'cloud'],
                    ['route' => 'admin.notifications.index', 'label' => 'Notifications', 'pattern' => 'admin.notifications.*', 'icon' => 'bell'],
                    ['route' => 'admin.loyalty.index', 'label' => 'Loyalty', 'pattern' => 'admin.loyalty.*', 'icon' => 'check'],
                    ['route' => 'admin.donations.index', 'label' => 'Donations', 'pattern' => 'admin.donations.*', 'icon' => 'campaign'],
                ],
                'System' => [
                    ['route' => 'admin.system.health', 'label' => 'System health', 'pattern' => 'admin.system.*', 'icon' => 'pulse'],
                    ['route' => 'admin.audit.index', 'label' => 'Audit log', 'pattern' => 'admin.audit.*', 'icon' => 'audit'],
                    ['route' => 'admin.webhooks.index', 'label' => 'Webhooks', 'pattern' => 'admin.webhooks.*', 'icon' => 'webhook'],
                    ['route' => 'admin.settings.index', 'label' => 'Settings', 'pattern' => 'admin.settings.*', 'icon' => 'gear'],
                ],
            ];

            // Single source of truth: skip missing routes and any repeat entry.
            $seenRoutes = [];
            foreach ($navGroups as $groupLabel => $links) {
                $navGroups[$groupLabel] = array_values(array_filter(
                    $links,
                    function (array $link) use (&$seenRoutes): bool {
                        if (isset($seenRoutes[$link['route']]) || ! Route::has($link['route'])) {
                            return false;
                        }

                        $seenRoutes[$link['route']] = true;

                        return true;
                    },
                ));
            }

            // One source for the palette index and the crumb trail: every admin screen
            // hangs off the section that claims it, so nothing has to be listed twice.
            $navItems = \App\Modules\Shared\Support\AdminScreens::index($navGroups);
            $crumbs = \App\Modules\Shared\Support\AdminScreens::crumbs($navGroups);

            $modifier = str_contains((string) request()->userAgent(), 'mac') ? '⌘' : 'Ctrl';
        @endphp

        <button type="button" class="nav-search" data-palette-open>
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m21 21-4.3-4.3"/></svg>
            <span>Search screens</span>
            <kbd>{{ $modifier }} K</kbd>
        </button>

        <nav class="nav" aria-label="Admin">
            <div class="nav-pinned" data-pinned-nav hidden></div>
            @foreach ($navGroups as $groupLabel => $links)
                @continue($links === [])
                <span class="nav-label">{{ $groupLabel }}</span>
                @foreach ($links as $link)
                    <a href="{{ route($link['route']) }}" class="nav-link {{ request()->routeIs($link['pattern']) ? 'is-active' : '' }}">
                        {!! $navIcons[$link['icon']] ?? '' !!}
                        <span>{{ $link['label'] }}</span>
                    </a>
                @endforeach
            @endforeach
        </nav>

        <div class="sidebar-foot">
            <div class="who">
                <span class="avatar">{{ mb_strtoupper(mb_substr(auth()->user()->displayName(), 0, 1)) }}</span>
                <span class="who-text">
                    <strong>{{ auth()->user()->displayName() }}</strong>
                    <small>{{ auth()->user()->email }}</small>
                </span>
            </div>
            <form method="POST" action="{{ route('admin.logout') }}">
                @csrf
                <button type="submit" class="btn btn-ghost btn-sm">Log out</button>
            </form>
        </div>
    </aside>

    <main class="main">
        <header class="topbar">
            <div>
                @if ($crumbs !== [])
                    <nav class="crumbs" aria-label="Breadcrumb">
                        <a href="{{ route('admin.dashboard') }}">Admin</a>
                        @foreach ($crumbs as $crumb)
                            <span class="crumb-sep" aria-hidden="true">/</span>
                            <span @if($loop->last) aria-current="page" @endif>{{ $crumb }}</span>
                        @endforeach
                    </nav>
                @endif
                <h1>@yield('heading', 'Dashboard')</h1>
                @hasSection('subheading')
                    <p class="sub">@yield('subheading')</p>
                @endif
            </div>
            <div class="topbar-meta">
                <div class="theme-switch" data-theme-switch role="group" aria-label="Colour theme">
                    <button type="button" data-theme-choice="light" title="Light" aria-label="Light theme" aria-pressed="false">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M2 12h2M20 12h2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M19.1 4.9l-1.4 1.4M6.3 17.7l-1.4 1.4"/></svg>
                    </button>
                    <button type="button" data-theme-choice="dark" title="Dark" aria-label="Dark theme" aria-pressed="false">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 14.5A8.5 8.5 0 0 1 9.5 4a8.5 8.5 0 1 0 10.5 10.5Z"/></svg>
                    </button>
                    <button type="button" data-theme-choice="auto" title="Match my system" aria-label="Match my system" aria-pressed="false">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 3v18a9 9 0 0 0 0-18Z" fill="currentColor" stroke="none"/></svg>
                    </button>
                </div>
                <span class="badge is-gray">{{ now()->format('D, M j Y') }}</span>
                @include('partials.notification-bell', ['bellSurface' => 'admin'])
            </div>
        </header>

        @if (session('status'))
            <div class="flash" role="status">{{ session('status') }}</div>
        @endif

        @if ($errors->any())
            <div class="flash is-error" role="alert">
                {{ $errors->first() }}
                @if ($errors->count() > 1)
                    <span class="cell-sub">(+{{ $errors->count() - 1 }} more)</span>
                @endif
            </div>
        @endif

        @yield('content')
    </main>
</div>
<div class="palette" data-palette hidden>
    <div class="palette-box" role="dialog" aria-modal="true" aria-label="Search admin screens">
        <div class="palette-field">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m21 21-4.3-4.3"/></svg>
            <input type="search" class="palette-input" data-palette-input autocomplete="off" spellcheck="false"
                   aria-controls="palette-list" aria-label="Screen name" placeholder="Jump to a screen">
            <kbd>Esc</kbd>
        </div>
        <ul class="palette-list" id="palette-list" role="listbox" aria-label="Matching screens" data-palette-list></ul>
        <div class="palette-foot">
            <span><kbd>↑</kbd><kbd>↓</kbd> move</span>
            <span><kbd>Enter</kbd> open</span>
            <span><kbd>Alt</kbd><kbd>P</kbd> pin</span>
        </div>
    </div>
</div>
<script type="application/json" data-admin-nav>@json($navItems)</script>
@include('admin.partials.record-drawer')
<script src="{{ asset('admin-voice-search.js') }}?v={{ filemtime(public_path('admin-voice-search.js')) }}" defer></script>
<script src="{{ asset('admin-palette.js') }}?v={{ filemtime(public_path('admin-palette.js')) }}" defer></script>
<script src="{{ asset('admin-record-detail.js') }}?v={{ filemtime(public_path('admin-record-detail.js')) }}" defer></script>
</body>
</html>
