<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title', 'Agent console') · Atutu Representatives</title>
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
            font-family: '{{ $theme['font_family'] ?? 'Instrument Sans' }}', ui-sans-serif, system-ui, -apple-system, "Segoe UI", "Myanmar Text", sans-serif;
        }
    </style>
    <link rel="stylesheet" href="{{ asset('admin.css') }}?v={{ filemtime(public_path('admin.css')) }}">
</head>
<body>
@php
    $actingUser = auth()->user();
    $actingSeat = $seat ?? null;
    $heldTerritory = $actingSeat?->territory;
@endphp
<div class="shell">
    <aside class="sidebar">
        <a href="{{ route('agent.home') }}" class="brand">
            <span class="brand-mark">A</span>
            <span class="brand-text">
                <strong>Atutu</strong>
                <small>Representatives</small>
            </span>
        </a>

        <span class="nav-label">{{ $actingSeat ? ($actingSeat->isExclusive() ? 'အပိုင်စား ကိုယ်စားလှယ်' : 'ကိုယ်စားလှယ်') : 'Territory' }}</span>
        <nav class="nav" aria-label="Agent console">
            <a href="{{ route('agent.home') }}" class="nav-link {{ request()->routeIs('agent.home') ? 'is-active' : '' }}">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="3" width="7" height="7" rx="1.6"/><rect x="14" y="3" width="7" height="7" rx="1.6"/><rect x="3" y="14" width="7" height="7" rx="1.6"/><rect x="14" y="14" width="7" height="7" rx="1.6"/></svg>
                <span>Dashboard</span>
            </a>
            <a href="{{ route('agent.book') }}" class="nav-link {{ request()->routeIs('agent.book') ? 'is-active' : '' }}">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 5.5A2.5 2.5 0 0 1 6.5 3H19v18H6.5A2.5 2.5 0 0 1 4 18.5Z"/><path d="M8 8h7"/><path d="M8 12h7"/></svg>
                <span>My book</span>
            </a>
            <a href="{{ route('agent.territory') }}" class="nav-link {{ request()->routeIs('agent.territory') ? 'is-active' : '' }}">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 10c0 6-8 12-8 12S4 16 4 10a8 8 0 1 1 16 0Z"/><circle cx="12" cy="10" r="3"/></svg>
                <span>My territory</span>
            </a>
            <a href="{{ route('agent.fence') }}" class="nav-link {{ request()->routeIs('agent.fence') ? 'is-active' : '' }}">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 7.5 10 5l10 2.5L20 16.5 14 19 4 16.5Z"/><path d="M10 5v14"/></svg>
                <span>Boundary</span>
            </a>
            <a href="{{ route('agent.requests') }}" class="nav-link {{ request()->routeIs('agent.requests') ? 'is-active' : '' }}">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 5h14v11H9l-4 3Z"/><path d="M8 9h8"/><path d="M8 12h5"/></svg>
                <span>My requests</span>
            </a>
            <a href="{{ route('agent.apply') }}" class="nav-link {{ request()->routeIs('agent.apply') ? 'is-active' : '' }}">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 5v14"/><path d="M5 12h14"/></svg>
                <span>Ask for more ground</span>
            </a>
        </nav>

        @if ($actingSeat && $heldTerritory)
            <div class="nav-label">Acting as</div>
            <div style="padding:0 12px 8px;">
                <div class="cell-main">{{ $heldTerritory->fullName() }}</div>
                <div class="cell-sub">{{ $heldTerritory->name_local ?: $heldTerritory->levelLabel() }}</div>
                @if ($actingSeat->expires_at)
                    <div class="cell-sub">Ends {{ $actingSeat->expires_at->format('Y-m-d') }}</div>
                @endif
            </div>
        @endif

        <div class="sidebar-foot">
            <div class="who">
                <span class="avatar">{{ mb_strtoupper(mb_substr($actingUser->displayName(), 0, 1)) }}</span>
                <span class="who-text">
                    <strong>{{ $actingUser->displayName() }}</strong>
                    <small>{{ $actingUser->phone ?: $actingUser->email }}</small>
                </span>
            </div>
            {{-- The suite Blade surface ends the same web session through this
                 route; an agent is signed in as an ordinary member, not a partner. --}}
            <form method="POST" action="{{ route('merchant.logout') }}">
                @csrf
                <button type="submit" class="btn btn-ghost btn-sm">Log out</button>
            </form>
        </div>
    </aside>

    <main class="main">
        <header class="topbar">
            <div>
                <h1>@yield('heading', 'Agent console')</h1>
                @hasSection('subheading')
                    <p class="sub">@yield('subheading')</p>
                @endif
            </div>
            <div class="topbar-meta">
                <span class="badge is-gray">{{ now()->format('D, M j Y') }}</span>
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
