@extends('suite.layouts.app')

@php
    use App\Modules\Suite\Support\SuiteApps;

    $shown = count($rows);

    // Filtering by shelf keeps whatever the search box already asked for, so the
    // two controls narrow the same list instead of resetting each other.
    $link = fn (?string $key): string => route('suite.apps', array_filter([
        'q' => $query !== '' ? $query : null,
        'shelf' => ($key ?? '') !== '' ? $key : null,
    ]));
@endphp

@section('title', 'Apps')

@section('chips')
    <span class="suite-chip">{{ $shown }} of {{ $total }} apps</span>
    <span class="suite-chip">{{ count(array_filter($rows, fn (array $row): bool => $row['open'])) }} open here</span>
@endsection

@section('tabs')
    <nav class="suite-seg" aria-label="Shelves">
        <a href="{{ $link(null) }}" class="{{ $shelf === '' ? 'is-active' : '' }}">
            All<span class="badge tiny is-gray">{{ $total }}</span>
        </a>
        @foreach ($shelves as $group)
            <a href="{{ $link($group['key']) }}" class="{{ strcasecmp($shelf, $group['key']) === 0 ? 'is-active' : '' }}">
                {{ $group['name'] }}<span class="badge tiny is-gray">{{ $group['open'] }}/{{ $group['total'] }}</span>
            </a>
        @endforeach
    </nav>
@endsection

@section('content')
    @if ($shown === 0)
        <div class="empty">
            Nothing on the shelf is called “{{ $query }}”. Six of the {{ $total }} apps the
            suite promises already run; the rest are the ones a workspace can see coming.
            <a class="btn btn-ghost btn-sm" href="{{ route('suite.apps') }}">Show all apps</a>
        </div>
    @else
        <div class="panel">
            <div class="panel-body panel-body-flush">
                <table class="table">
                    <thead>
                    <tr>
                        <th>App</th>
                        <th>What it is for</th>
                        <th>Shelf</th>
                        <th>Here</th>
                        <th></th>
                    </tr>
                    </thead>
                    <tbody>
                    @foreach ($rows as $row)
                        @php
                            $mark = SuiteApps::mark($row['key']);
                            $open = $row['built'] && $row['open'];
                        @endphp
                        <tr class="{{ $row['key'] === $focus ? 'is-focus' : '' }}">
                            <td>
                                <div class="suite-app-cell">
                                    <span class="suite-mark">
                                        @if ($mark['icon'])
                                            @include('suite.partials.icon', ['name' => $mark['icon'], 'size' => 16])
                                        @else
                                            {{ $mark['initials'] }}
                                        @endif
                                    </span>
                                    <span>
                                        @if ($open)
                                            <a class="cell-main" href="{{ $row['route'] }}">{{ $row['name'] }}</a>
                                        @else
                                            <span class="cell-main">{{ $row['name'] }}</span>
                                        @endif
                                        <span class="cell-sub">
                                            @if ($row['built'])
                                                {{ SuiteApps::app($row['key'])['module'] }} module ·
                                                API <span class="mono">/api/v1/{{ SuiteApps::app($row['key'])['prefix'] }}</span>
                                            @else
                                                Planned on the {{ $row['module'] ?? 'platform' }} module
                                            @endif
                                        </span>
                                    </span>
                                </div>
                            </td>
                            <td><span class="cell-sub">{{ $row['blurb'] }}</span></td>
                            <td><span class="cell-sub">{{ $row['shelf'] }}</span></td>
                            <td>
                                @if (! $row['built'])
                                    <span class="badge is-gray">Not open yet</span>
                                @elseif ($open)
                                    <span class="badge is-green">{{ ucfirst((string) $row['role']) }}</span>
                                @elseif ($row['locked_reason'] === 'plan')
                                    <span class="badge is-amber">Not in this plan</span>
                                @elseif ($row['locked_reason'] === 'unsubscribed')
                                    <span class="badge is-amber">Needs a paid plan</span>
                                @else
                                    <span class="badge is-gray">Switched off</span>
                                @endif
                            </td>
                            <td>
                                <div class="cell-actions">
                                    @if ($open)
                                        <a class="btn btn-sm" href="{{ $row['route'] }}">Open</a>
                                        @if ($row['can_manage'])
                                            <a class="btn btn-ghost btn-sm" href="{{ route('suite.settings', ['app' => $row['key']]) }}">Settings</a>
                                        @endif
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
            <div class="suite-table-foot">
                <span>
                    {{ $shown }} of {{ $total }} apps{{ $query !== '' ? ' matching “'.$query.'”' : '' }} ·
                    {{ count(array_filter($rows, fn (array $row): bool => $row['built'])) }} built,
                    {{ count(array_filter($rows, fn (array $row): bool => ! $row['built'])) }} still promised.
                </span>
                @if ($query !== '' || $shelf !== '')
                    <a class="btn btn-ghost btn-sm" href="{{ route('suite.apps') }}">Clear</a>
                @endif
            </div>
        </div>
    @endif
@endsection
