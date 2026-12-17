@php
    use App\Modules\Suite\Models\SuiteMember;
    use App\Modules\Suite\Services\WorkspaceService;
    use App\Modules\Suite\Support\SuiteApps;
    use App\Modules\Suite\Support\SuiteAvailability;
    use App\Modules\Suite\Support\SuiteContext;
    use App\Modules\Suite\Support\SuitePages;

    $context = app(SuiteContext::class);
    $suiteWorkspace = $context->has() ? $context->workspace() : null;
    $suiteSeat = $context->has() ? $context->member() : null;
    $suiteWorkspaces = app(WorkspaceService::class)->workspaces(auth()->user());
    $suiteState = $suiteWorkspace ? app(SuiteAvailability::class)->forWorkspace($suiteWorkspace) : [];
    $suiteApps = SuiteApps::rail($suiteState);
    $suiteOpen = count(array_filter($suiteApps, fn (array $row): bool => $row['built'] && $row['open']));
    $suiteCanAdminister = (bool) $suiteSeat?->atLeast(SuiteMember::ROLE_ADMIN);
    $suiteTheme = config('atutu.theme', []);
    $suiteMe = auth()->user();
    $suiteOnApp = request()->routeIs('suite.app', 'suite.app.page', 'suite.app.record') ? request()->route('app') : null;

    // Inside an app, the menu button opens that app's pages, which is what a person
    // standing in one is looking for; everywhere else it opens the whole suite.
    $suiteInApp = $suiteOnApp !== null
        && request()->routeIs('suite.app.page', 'suite.app.record')
        && SuitePages::screen((string) $suiteOnApp) !== null;
    $suiteScreenApp = $suiteInApp ? (string) $suiteOnApp : null;
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title', 'Business Suite') · {{ config('app.name') }}</title>
    @if (! empty($suiteTheme['favicon_url']))
        <link rel="icon" href="{{ $suiteTheme['favicon_url'] }}">
    @endif
    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=inter:400,500,600,700|padauk:400,500,600&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="{{ asset('admin.css') }}?v={{ filemtime(public_path('admin.css')) }}">
    <link rel="stylesheet" href="{{ asset('suite.css') }}?v={{ filemtime(public_path('suite.css')) }}">
</head>
<body class="suite-doc">
<div class="suite">
    <aside class="suite-rail">
        <div class="suite-rail-inner">
            <a href="{{ route('suite.home') }}" class="suite-rail-logo"
               aria-label="{{ config('app.name') }} dashboard" data-tip="{{ config('app.name') }}" data-tip-note="Business Suite">
                @if (! empty($suiteTheme['logo_url']))
                    <img src="{{ $suiteTheme['logo_url'] }}" alt="">
                @else
                    <span class="suite-rail-mark">A</span>
                @endif
            </a>

            <nav class="suite-rail-nav" aria-label="Suite">
                <a href="{{ route('suite.home') }}"
                   class="rail-item {{ request()->routeIs('suite.home') ? 'is-active' : '' }}"
                   aria-label="Dashboard" data-tip="Dashboard">
                    @include('suite.partials.icon', ['name' => 'dashboard'])
                </a>
                <a href="{{ route('suite.apps') }}"
                   class="rail-item {{ request()->routeIs('suite.apps') ? 'is-active' : '' }}"
                   aria-label="All apps" data-tip="All apps">
                    @include('suite.partials.icon', ['name' => 'grid'])
                </a>
                <a href="{{ route('suite.helper') }}"
                   class="rail-item {{ request()->routeIs('suite.helper') ? 'is-active' : '' }}"
                   aria-label="Guide" data-tip="Guide" data-tip-note="How do I…">
                    @include('suite.partials.icon', ['name' => 'school'])
                </a>

                <span class="suite-rail-sep"></span>

                @foreach ($suiteApps as $railApp)
                    <a href="{{ $railApp['route'] ?? route('suite.apps', ['app' => $railApp['key']]) }}"
                       class="rail-item {{ $suiteOnApp === $railApp['key'] ? 'is-active' : '' }} {{ $railApp['built'] ? ($railApp['open'] ? '' : 'is-off') : 'is-soon' }}"
                       aria-label="{{ $railApp['name'] }}"
                       data-tip="{{ $railApp['name'] }}"
                       data-tip-note="{{ $railApp['built'] ? ($railApp['open'] ? 'Open' : ($railApp['in_plan'] ? 'Switched off' : 'Not in this plan')) : 'Not open yet' }}">
                        @include('suite.partials.icon', ['name' => $railApp['icon']])
                        @if ($railApp['built'] && ! $railApp['in_plan'])
                            <span class="suite-rail-dot" aria-hidden="true">!</span>
                        @endif
                    </a>
                @endforeach
            </nav>

            <div class="suite-rail-foot">
                <details class="suite-menu suite-menu-profile">
                    <summary class="rail-item" aria-label="Your account" data-tip="{{ $suiteMe?->name }}"
                             data-tip-note="{{ $suiteSeat?->isOwner() ? 'Owner' : ucfirst((string) $suiteSeat?->role) }}">
                        <span class="avatar">
                            @if ($suiteMe?->avatar_url)
                                <img src="{{ $suiteMe->avatar_url }}" alt="">
                            @else
                                {{ Str::substr((string) $suiteMe?->name, 0, 1) }}
                            @endif
                        </span>
                    </summary>
                    <div class="suite-menu-panel suite-menu-panel-right">
                        <div class="suite-menu-head">
                            <span class="avatar avatar-lg">
                                @if ($suiteMe?->avatar_url)
                                    <img src="{{ $suiteMe->avatar_url }}" alt="">
                                @else
                                    {{ Str::substr((string) $suiteMe?->name, 0, 1) }}
                                @endif
                            </span>
                            <span class="suite-menu-who">
                                <span class="suite-menu-name">{{ $suiteMe?->name }}</span>
                                <span class="suite-menu-mail">{{ $suiteMe?->email ?? $suiteMe?->username }}</span>
                            </span>
                        </div>
                        <div class="suite-menu-sep"></div>
                        <div class="suite-menu-label">This seat</div>
                        <span class="suite-menu-link">
                            @include('suite.partials.icon', ['name' => 'shield'])
                            <span>{{ $suiteSeat?->isOwner() ? 'Owner' : ucfirst((string) $suiteSeat?->role) }}</span>
                            <span class="badge is-gray">{{ $suiteWorkspace?->name }}</span>
                        </span>
                        <form method="POST" action="{{ route('merchant.logout') }}">
                            @csrf
                            <button class="suite-menu-link suite-menu-button" type="submit">
                                @include('suite.partials.icon', ['name' => 'logout'])
                                <span>Sign out</span>
                            </button>
                        </form>
                    </div>
                </details>
            </div>
        </div>
    </aside>

    <div class="suite-main">
        <header class="suite-pagehead">
            <div class="suite-pagehead-row">
                <div class="suite-pagehead-lead">
                    @if ($suiteInApp)
                        @include('suite.partials.module-menu', ['app' => $suiteScreenApp])
                    @else
                    <details class="suite-menu">
                        <summary aria-label="Modules" data-tip="Modules">
                            @include('suite.partials.icon', ['name' => 'menu', 'size' => 18])
                        </summary>
                        <div class="suite-menu-panel">
                            <div class="suite-menu-label">Workspace</div>
                            <a class="suite-menu-link {{ request()->routeIs('suite.home') ? 'is-active' : '' }}"
                               href="{{ route('suite.home') }}">
                                @include('suite.partials.icon', ['name' => 'dashboard'])
                                <span>Dashboard</span>
                            </a>
                            <a class="suite-menu-link {{ request()->routeIs('suite.apps') ? 'is-active' : '' }}"
                               href="{{ route('suite.apps') }}">
                                @include('suite.partials.icon', ['name' => 'grid'])
                                <span>All apps</span>
                                <span class="badge is-gray">{{ count(SuiteApps::CATALOG) }}</span>
                            </a>
                            @if ($suiteCanAdminister)
                                <a class="suite-menu-link {{ request()->routeIs('suite.members') ? 'is-active' : '' }}"
                                   href="{{ route('suite.members') }}">
                                    @include('suite.partials.icon', ['name' => 'users'])
                                    <span>Members</span>
                                </a>
                                <a class="suite-menu-link {{ request()->routeIs('suite.organization') ? 'is-active' : '' }}"
                                   href="{{ route('suite.organization') }}">
                                    @include('suite.partials.icon', ['name' => 'building'])
                                    <span>Organization</span>
                                </a>
                            @endif
                            <a class="suite-menu-link {{ request()->routeIs('suite.plans') ? 'is-active' : '' }}"
                               href="{{ route('suite.plans') }}">
                                @include('suite.partials.icon', ['name' => 'receipt'])
                                <span>Plans &amp; billing</span>
                            </a>

                            <div class="suite-menu-sep"></div>
                            <div class="suite-menu-label">Apps</div>
                            @foreach ($suiteApps as $menuApp)
                                <a class="suite-menu-link {{ $suiteOnApp === $menuApp['key'] ? 'is-active' : '' }}"
                                   href="{{ $menuApp['route'] ?? route('suite.apps', ['app' => $menuApp['key']]) }}">
                                    @include('suite.partials.icon', ['name' => $menuApp['icon']])
                                    <span>{{ $menuApp['name'] }}</span>
                                    @if (! $menuApp['built'])
                                        <span class="badge is-gray">Soon</span>
                                    @elseif (! $menuApp['open'])
                                        <span class="badge is-amber">{{ $menuApp['in_plan'] ? 'Closed' : 'Not in plan' }}</span>
                                    @endif
                                </a>
                            @endforeach
                        </div>
                    </details>
                    @endif

                    <details class="suite-switcher">
                        <summary>
                            <span>{{ $suiteWorkspace?->name ?? 'Choose a workspace' }}</span>
                            @include('suite.partials.icon', ['name' => 'chevron-down'])
                        </summary>
                        <div class="suite-switcher-menu">
                            @foreach ($suiteWorkspaces as $option)
                                <a href="{{ route('suite.home', ['workspace' => $option->id]) }}"
                                   class="{{ (int) $option->id === (int) $suiteWorkspace?->id ? 'is-current' : '' }}">
                                    <span>{{ $option->name }}</span>
                                    <span class="badge is-gray">{{ $option->category }}</span>
                                </a>
                            @endforeach
                            <a href="{{ route('suite.create') }}">
                                @include('suite.partials.icon', ['name' => 'plus'])
                                <span>New workspace</span>
                            </a>
                        </div>
                    </details>

                    <h1 class="suite-title">@yield('title', 'Business Suite')</h1>

                    @yield('chips')
                </div>

                <div class="suite-pagehead-tail">
                    {{-- A screen that searches its own records takes the place of the
                         suite-wide app search rather than sitting beside it. --}}
                    @yield('tools')
                    @hasSection('tools')
                    @else
                        <form method="GET" action="{{ route('suite.apps') }}" class="suite-search">
                            @include('suite.partials.icon', ['name' => 'search', 'class' => 'suite-search-ico'])
                            <input type="search" name="q" value="{{ request('q') }}" placeholder="Search apps"
                                   maxlength="60" aria-label="Search suite apps">
                        </form>
                    @endif

                    @include('partials.notification-bell', ['bellSurface' => 'suite'])

                    @yield('actions')
                </div>
            </div>

            @yield('lede')

            @yield('tabs')
        </header>

        <main class="suite-canvas-scroll">
            <div class="suite-canvas">
                @if (session('suite_notice'))
                    <div class="suite-note">{{ session('suite_notice') }}</div>
                @endif

                @if ($errors->any())
                    <div class="flash is-error">
                        @foreach ($errors->all() as $error)
                            <div>{{ $error }}</div>
                        @endforeach
                    </div>
                @endif

                @yield('content')
            </div>
        </main>

        <footer class="suite-statusbar">
            <span>{{ $suiteWorkspace?->name ?? 'No workspace' }}
                @if ($suiteSeat)
                    · {{ $suiteSeat->isOwner() ? 'Owner' : ucfirst((string) $suiteSeat->role) }}
                @endif
            </span>
            <span class="suite-statusbar-end">
                <span>{{ $suiteOpen }} of {{ count(SuiteApps::slugs()) }} apps open</span>
                @if ($suiteWorkspace)
                    <span class="suite-rail-sep"></span>
                    <span>{{ $suiteWorkspace->currencyCode() }} · {{ $suiteWorkspace->timezone }}</span>
                @endif
            </span>
        </footer>
    </div>
</div>
<script src="{{ asset('suite-shell.js') }}?v={{ filemtime(public_path('suite-shell.js')) }}" defer></script>
{{-- A page that needs behaviour of its own gets it here, after the shell has
     drawn everything it queries. --}}
@yield('script')
</body>
</html>
