@extends('suite.layouts.app')

@php
    use App\Modules\Suite\Support\SuiteApps;

    /*
     * The screen for a page whose endpoint refused this seat with a 403. It is not an
     * error page: the app is open and the person is inside it, one switch held by
     * someone else is what closes this particular list. Saying which switch, and who
     * holds it, is the whole job.
     */
    $glyph = SuiteApps::mark($app);
@endphp

@section('title', $appName)

@section('chips')
    <span class="badge tiny is-amber">Not this seat</span>
    <span class="suite-chip">{{ ucfirst((string) $member->roleFor($app)) }}</span>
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
                {{ $pageTitle }}
            </h2>
            <a class="panel-link" href="{{ route('suite.app', ['app' => $app]) }}">Back to {{ $appName }}</a>
        </div>
        <div class="panel-body">
            <p class="panel-lede">{{ $reason }}</p>
            <p class="cell-sub">
                @if ($canManage)
                    You run this app’s settings, so the switch is in your hands: open Settings and
                    change who may read it. Nothing has been hidden from you here — the same rule
                    decides this page and the mobile app.
                @else
                    {{ $appName }} is open to you, but this page reads records your seat does not
                    hold. An owner or admin of {{ $workspace->name }} sets that from the app’s
                    settings; the rest of {{ $appName }} stays reachable.
                @endif
            </p>
        </div>
    </div>

    @if ($canManage)
        <a class="btn btn-ghost btn-sm" href="{{ route('suite.settings', ['app' => $app]) }}">
            @include('suite.partials.icon', ['name' => 'settings', 'size' => 14]) App settings
        </a>
    @endif
@endsection
