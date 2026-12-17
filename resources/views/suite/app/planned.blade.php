@extends('suite.layouts.app')

@php
    use App\Modules\Suite\Support\SuiteApps;

    /*
     * The page for an app the suite sells but has not built yet, and for the rarer
     * case of one that runs on the API while its screens are still being written.
     * Both answers are true here, and neither is allowed to look like a screen that
     * works: there are no figures on this page because there is no query behind it.
     */
    $glyph = SuiteApps::mark($app);
    $status = $built
        ? ['class' => 'is-amber', 'label' => 'Works by API · screens to build']
        : ['class' => 'is-gray', 'label' => 'Not open yet'];
@endphp

@section('title', $appName)

@section('chips')
    <span class="badge tiny {{ $status['class'] }}">{{ $status['label'] }}</span>
    <span class="suite-chip">{{ $category }}</span>
    @if ($module)
        <span class="suite-chip">{{ $module }} module</span>
    @endif
@endsection

@section('content')
    <div class="panel">
        <div class="panel-head">
            <h2 class="panel-title">
                <span class="suite-mark">
                    @if ($glyph['icon'])
                        @include('suite.partials.icon', ['name' => $glyph['icon'], 'size' => 16])
                    @else
                        {{ $glyph['initials'] }}
                    @endif
                </span>
                {{ $appName }}
            </h2>
            <a class="panel-link" href="{{ route('suite.home') }}">Back to the dashboard</a>
        </div>
        <div class="panel-body">
            <p class="panel-lede">{{ $blurb }}</p>

            @if ($built)
                <p class="cell-sub">
                    {{ $appName }} already runs on this workspace — its records, rules and
                    numbers are behind the API the mobile app uses (
                    <span class="mono">{{ $prefix }}</span> under <span class="mono">/api/v1</span>).
                    The screens on this page are the part still to come, so this is the app's table
                    of contents rather than the app itself.
                </p>
            @else
                <p class="cell-sub">
                    Atutu has promised {{ $appName }} and has not built it. Nothing here invents a
                    number: the shelf says what the app is for, the list below says what it will
                    hold, and an owner switches it on from Apps and seats when it ships.
                </p>
            @endif
        </div>
    </div>

    @if ($pages !== [])
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">What {{ $appName }} will hold</h2>
                <span class="panel-sub">{{ count($pages) }} page{{ count($pages) === 1 ? '' : 's' }} planned</span>
            </div>
            <div class="panel-body">
                <div class="su-lines">
                    @foreach ($pages as $page)
                        <div>
                            <dt>{{ $page }}</dt>
                            <dd><span class="badge tiny is-gray">Planned</span></dd>
                        </div>
                    @endforeach
                </div>
            </div>
        </section>
    @endif

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">What you can open today</h2>
            <a class="panel-link" href="{{ route('suite.apps') }}">Apps and plans</a>
        </div>
        <div class="panel-body">
            <p class="cell-sub">
                @if ($ready === [])
                    No app has its own screens in the browser yet — every one of them is read
                    through the mobile API today. The dashboard still lists them with the seat
                    each gives you.
                @else
                    {{ count($ready) }} app{{ count($ready) === 1 ? ' has' : 's have' }} screens of
                    their own in the browser now — {{ implode(', ', $ready) }}. The dashboard lists
                    every app with the seat it gives you.
                @endif
            </p>
        </div>
    </section>
@endsection
