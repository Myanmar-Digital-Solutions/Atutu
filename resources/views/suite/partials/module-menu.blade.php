@php
    use App\Modules\Suite\Support\SuiteApps;
    use App\Modules\Suite\Support\SuitePages;

    // An address can arrive through an alias, and the menu has to know which page
    // that alias is really about or nothing in it lights up.
    $current = SuitePages::resolve($app, (string) (request()->route('page') ?: SuitePages::default($app)));
    $appName = SuiteApps::name($app);
    $mark = SuiteApps::mark($app);
@endphp

<details class="suite-menu su-module-menu">
    <summary aria-label="{{ $appName }} pages" data-tip="{{ $appName }}" data-tip-note="Pages">
        @include('suite.partials.icon', ['name' => 'menu', 'size' => 18])
    </summary>
    <div class="suite-menu-panel">
        <div class="su-menu-app">
            <span class="suite-mark">
                @if ($mark['icon'])
                    @include('suite.partials.icon', ['name' => $mark['icon'], 'size' => 14])
                @else
                    {{ $mark['initials'] }}
                @endif
            </span>
            <span>{{ $appName }}</span>
        </div>
        <div class="suite-menu-sep"></div>

        @foreach (SuitePages::grouped($app) as $group)
            @if ($group['name'] !== '')
                <div class="suite-menu-label">{{ $group['name'] }}</div>
            @endif

            @foreach ($group['pages'] as $page)
                <a class="suite-menu-link {{ $page['key'] === $current ? 'is-active' : '' }}"
                   href="{{ route('suite.app.page', ['app' => $app, 'page' => $page['key']]) }}">
                    @include('suite.partials.icon', ['name' => $page['icon'], 'size' => 14])
                    <span>{{ $page['name'] }}</span>
                    @if ($page['key'] === $current)
                        <span class="badge tiny is-green">Here</span>
                    @endif
                </a>
            @endforeach

            <div class="suite-menu-sep"></div>
        @endforeach

        <a class="suite-menu-link" href="{{ route('suite.home') }}">
            @include('suite.partials.icon', ['name' => 'dashboard', 'size' => 14])
            <span>All apps</span>
        </a>
        <a class="suite-menu-link {{ request()->routeIs('suite.settings') ? 'is-active' : '' }}"
           href="{{ route('suite.settings', ['app' => $app]) }}">
            @include('suite.partials.icon', ['name' => 'settings', 'size' => 14])
            <span>{{ $appName }} settings</span>
        </a>
    </div>
</details>
