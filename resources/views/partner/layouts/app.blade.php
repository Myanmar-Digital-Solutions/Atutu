<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'Kitchen') · {{ $restaurant->name ?? 'Restaurant partner' }}</title>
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
            --brand: {{ $theme['primary_color'] ?? '#3390ec' }};
            --brand-2: {{ $theme['accent_color'] ?? '#1f7ad1' }};
            --bg: {{ $theme['surface_color'] ?? '#f4f5f8' }};
            --radius: {{ (int) ($theme['border_radius'] ?? 14) }}px;
        }

        body {
            font-family: '{{ $theme['font_family'] ?? 'Instrument Sans' }}', ui-sans-serif, system-ui, -apple-system, "Segoe UI", sans-serif;
        }

        .partner-stats { grid-template-columns: repeat(5, minmax(0, 1fr)); }
        .kitchen-queue { display: grid; grid-template-columns: repeat(auto-fill, minmax(340px, 1fr)); gap: 14px; }
        .kitchen-card { display: flex; flex-direction: column; gap: 10px; padding: 16px; border-radius: var(--radius); background: #fff; box-shadow: 0 1px 2px rgba(16, 24, 40, 0.06); border: 1px solid #eceff3; }
        .kitchen-card.is-late { border-color: #f3b8b8; }
        .kitchen-head { display: flex; align-items: flex-start; justify-content: space-between; gap: 10px; }
        .kitchen-head strong { display: block; font-size: 16px; }
        .kitchen-head .cell-sub { margin-top: 2px; }
        .kitchen-badges { display: flex; align-items: center; gap: 6px; flex-wrap: wrap; justify-content: flex-end; }
        .kitchen-wait { padding: 3px 8px; border-radius: 99px; background: #eef1f5; color: #5b6472; font-size: 11px; font-weight: 700; white-space: nowrap; }
        .kitchen-wait.is-late { background: #fde8e8; color: #b42318; }
        .kitchen-items { display: flex; flex-direction: column; gap: 6px; }
        .kitchen-item { display: flex; align-items: flex-start; gap: 8px; font-size: 13.5px; }
        .kitchen-item-qty { flex: 0 0 auto; font-weight: 800; color: var(--brand); }
        .kitchen-item-name { flex: 1; min-width: 0; font-weight: 600; line-height: 1.35; }
        .kitchen-item-name .cell-sub { display: block; font-weight: 500; }
        .kitchen-item-price { flex: 0 0 auto; color: #5b6472; white-space: nowrap; }
        .kitchen-note { margin: 0; padding: 8px 10px; border-radius: 10px; background: #fff7e6; color: #8a5b00; font-size: 12.5px; }
        .kitchen-actions { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; padding-top: 4px; }
        .kitchen-actions form { margin: 0; }
        .kitchen-reject { margin-top: 2px; }
        .kitchen-reject summary { cursor: pointer; font-size: 12.5px; color: #b42318; font-weight: 600; }
        .kitchen-reject form { display: flex; gap: 8px; margin-top: 8px; }
        .kitchen-reject .input { flex: 1; }
        .option-group-card { display: flex; flex-direction: column; gap: 10px; padding: 16px; border: 1px solid #eceff3; border-radius: var(--radius); background: #fff; }
        .option-group-card + .option-group-card { margin-top: 12px; }
        .option-group-card .group-head { display: flex; align-items: flex-start; justify-content: space-between; gap: 10px; }
        .option-group-card .group-head strong { font-size: 15px; }
        .inline-form { display: flex; flex-wrap: wrap; gap: 8px; align-items: flex-end; }
        .inline-form .field { margin: 0; }
        .inline-form .input { min-width: 110px; }
        .dish-details summary { cursor: pointer; font-size: 12.5px; font-weight: 600; color: var(--brand); }
        .dish-details form { margin-top: 10px; }
        .menu-add-panel .form-grid { grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); }
        .partner-tabs { display: flex; flex-wrap: wrap; gap: 8px; margin-bottom: 14px; }
        .partner-tabs a { padding: 7px 12px; border-radius: 9px; border: 1px solid #e4e7eb; background: #fff; color: #333; font-size: 13px; font-weight: 600; text-decoration: none; }
        .partner-tabs a.is-active { background: var(--brand); border-color: var(--brand); color: #fff; }
        .partner-tabs .badge { margin-left: 4px; }
        .accept-toggle { display: flex; align-items: center; justify-content: space-between; gap: 12px; padding: 12px 16px; border-radius: var(--radius); background: #fff; border: 1px solid #eceff3; margin-bottom: 14px; }
        .accept-toggle strong { font-size: 14px; }
        .auto-refresh { display: inline-flex; align-items: center; gap: 6px; font-size: 12.5px; color: #5b6472; }
    </style>
    <link rel="stylesheet" href="{{ asset('admin.css') }}?v={{ filemtime(public_path('admin.css')) }}">
</head>
<body>
<div class="shell">
    @php
        $partnerUser = auth()->user();
        $restaurant = $restaurant ?? null;
    @endphp
    <aside class="sidebar">
        <a href="{{ route('partner.dashboard') }}" class="brand">
            <span class="brand-mark">{{ mb_strtoupper(mb_substr($restaurant->name ?? 'R', 0, 1)) }}</span>
            <span class="brand-text">
                <strong>{{ $restaurant->name ?? 'Restaurant' }}</strong>
                <small>Partner portal</small>
            </span>
        </a>

        <span class="nav-label">Kitchen</span>
        <nav class="nav" aria-label="Restaurant partner">
            <a href="{{ route('partner.dashboard') }}" class="nav-link {{ request()->routeIs('partner.dashboard') ? 'is-active' : '' }}">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 19V8a2 2 0 0 1 2-2h1V4h2v2h6V4h2v2h1a2 2 0 0 1 2 2v11Z"/><path d="M8 12h8"/><path d="M8 16h5"/></svg>
                <span>Order queue</span>
            </a>
            <a href="{{ route('partner.menu.index') }}" class="nav-link {{ request()->routeIs('partner.menu.*') ? 'is-active' : '' }}">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 6h16"/><path d="M4 12h16"/><path d="M4 18h10"/></svg>
                <span>Menu &amp; options</span>
            </a>
            <a href="{{ route('partner.settings.edit') }}" class="nav-link {{ request()->routeIs('partner.settings.*') ? 'is-active' : '' }}">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.7 1.7 0 0 0 .34 1.87l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.7 1.7 0 0 0-1.87-.34 1.7 1.7 0 0 0-1.03 1.56V21a2 2 0 1 1-4 0v-.09a1.7 1.7 0 0 0-1.11-1.56 1.7 1.7 0 0 0-1.87.34l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06A1.7 1.7 0 0 0 4.6 15a1.7 1.7 0 0 0-1.56-1.03H3a2 2 0 1 1 0-4h.09A1.7 1.7 0 0 0 4.65 8.9a1.7 1.7 0 0 0-.34-1.87l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06a1.7 1.7 0 0 0 1.87.34H9a1.7 1.7 0 0 0 1.03-1.56V3a2 2 0 1 1 4 0v.09A1.7 1.7 0 0 0 15.14 4.65a1.7 1.7 0 0 0 1.87-.34l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06a1.7 1.7 0 0 0-.34 1.87V9c0 .68.4 1.3 1.03 1.56H21a2 2 0 1 1 0 4h-.09A1.7 1.7 0 0 0 19.4 15Z"/></svg>
                <span>Restaurant settings</span>
            </a>
        </nav>

        <div class="sidebar-foot">
            <div class="who">
                <span class="avatar">{{ mb_strtoupper(mb_substr($partnerUser?->displayName() ?? 'P', 0, 1)) }}</span>
                <span class="who-text">
                    <strong>{{ $partnerUser?->displayName() }}</strong>
                    <small>{{ $partnerUser?->phone }}</small>
                </span>
            </div>
            <form method="POST" action="{{ route('partner.logout') }}">
                @csrf
                <button type="submit" class="btn btn-ghost btn-sm">Log out</button>
            </form>
        </div>
    </aside>

    <main class="main">
        <header class="topbar">
            <div>
                <h1>@yield('heading', 'Order queue')</h1>
                @hasSection('subheading')
                    <p class="sub">@yield('subheading')</p>
                @endif
            </div>
            <div class="topbar-meta">
                @if ($restaurant)
                    <span class="badge {{ $restaurant->accepts_orders ? 'is-green' : 'is-amber' }}">
                        {{ $restaurant->accepts_orders ? 'Accepting orders' : 'Kitchen paused' }}
                    </span>
                @endif
                <span class="badge is-gray">{{ now()->format('D, M j Y') }}</span>
                @include('partials.notification-bell', ['bellSurface' => 'partner'])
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
