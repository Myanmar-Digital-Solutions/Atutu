<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title', 'Dashboard') · Mingalarpar Partner</title>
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
    <link rel="stylesheet" href="{{ asset('admin.css') }}?v={{ filemtime(public_path('admin.css')) }}">
</head>
<body>
<div class="shell">
    <aside class="sidebar">
        <a href="{{ route('merchant.dashboard') }}" class="brand">
            <span class="brand-mark">M</span>
            <span class="brand-text">
                <strong>Mingalarpar</strong>
                <small>Partner portal</small>
            </span>
        </a>

        @php
            $merchantUser = auth()->user();
            $merchantName = isset($merchant) ? $merchant->name : $merchantUser->displayName();
        @endphp

        <span class="nav-label">Workspace</span>
        <nav class="nav" aria-label="Merchant portal">
            <a href="{{ route('merchant.dashboard') }}" class="nav-link is-active">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="3" width="7" height="7" rx="1.6"/><rect x="14" y="3" width="7" height="7" rx="1.6"/><rect x="3" y="14" width="7" height="7" rx="1.6"/><rect x="14" y="14" width="7" height="7" rx="1.6"/></svg>
                <span>Dashboard</span>
            </a>
            <a href="#offers" class="nav-link">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m20.6 13.4-7.2 7.2a2 2 0 0 1-2.8 0L3 13V3h10l7.6 7.6a2 2 0 0 1 0 2.8Z"/><circle cx="7.5" cy="7.5" r="1.2"/></svg>
                <span>Offers</span>
            </a>
            <a href="{{ route('merchant.offers.create') }}" class="nav-link">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 5v14"/><path d="M5 12h14"/></svg>
                <span>New offer</span>
            </a>
            <a href="#redemptions" class="nav-link">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 5H7a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V7a2 2 0 0 0-2-2h-2"/><rect x="9" y="3" width="6" height="4" rx="1"/><path d="M9 12h6"/><path d="M9 16h6"/></svg>
                <span>Redemptions</span>
            </a>
            <a href="#locations" class="nav-link">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 10c0 6-8 12-8 12S4 16 4 10a8 8 0 1 1 16 0Z"/><circle cx="12" cy="10" r="3"/></svg>
                <span>Locations</span>
            </a>
        </nav>

        <div class="sidebar-foot">
            <div class="who">
                <span class="avatar">{{ mb_strtoupper(mb_substr($merchantName, 0, 1)) }}</span>
                <span class="who-text">
                    <strong>{{ $merchantName }}</strong>
                    <small>{{ $merchantUser->email }}</small>
                </span>
            </div>
            <form method="POST" action="{{ route('merchant.logout') }}">
                @csrf
                <button type="submit" class="btn btn-ghost btn-sm">Log out</button>
            </form>
        </div>
    </aside>

    <main class="main">
        <header class="topbar">
            <div>
                <h1>@yield('heading', 'Dashboard')</h1>
                @hasSection('subheading')
                    <p class="sub">@yield('subheading')</p>
                @endif
            </div>
            <div class="topbar-meta">
                <span class="badge is-gray">{{ now()->format('D, M j Y') }}</span>
                @include('partials.notification-bell', ['bellSurface' => 'merchant'])
            </div>
        </header>

        @if (session('status'))
            <div class="flash" role="status">{{ session('status') }}</div>
        @endif

        @if ($errors->any())
            <div class="flash is-error" role="alert">{{ $errors->first() }}</div>
        @endif

        @yield('content')
    </main>
</div>
</body>
</html>
