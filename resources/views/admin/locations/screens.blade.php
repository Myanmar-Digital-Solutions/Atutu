@extends('admin.layouts.app')

@section('title', 'Location screens')
@section('heading', 'Locations')
@section('subheading', 'Location activity grouped by the screen that captured it')

@section('content')
    @include('admin.locations.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-green">
            <span class="stat-label">Screens</span>
            <span class="stat-value">{{ number_format($stats['screens']) }}</span>
            <span class="stat-hint">Distinct capture points</span>
        </div>
        <div class="stat">
            <span class="stat-label">Pings</span>
            <span class="stat-value">{{ number_format($stats['pings']) }}</span>
            <span class="stat-hint">All captured locations</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Members</span>
            <span class="stat-value">{{ number_format($stats['users']) }}</span>
            <span class="stat-hint">Accounts recorded</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Devices</span>
            <span class="stat-value">{{ number_format($stats['devices']) }}</span>
            <span class="stat-hint">Tracked installs</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.locations.screens') }}">
                @include('admin.partials.date-filter')
                <button class="btn" type="submit">Filter</button>
                @if (request('from') || request('to'))
                    <a class="btn btn-muted" href="{{ route('admin.locations.screens') }}">Reset</a>
                @endif
            </form>
            <div class="profile-actions">
                <a class="btn btn-sm" href="{{ route('admin.locations.export', request()->query()) }}">Export CSV</a>
                <span class="badge is-gray">{{ number_format($rows->total()) }} screens</span>
            </div>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Screen</th>
                        <th class="num">Pings</th>
                        <th class="num">Members</th>
                        <th class="num">Devices</th>
                        <th>Last seen</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($rows as $row)
                        <tr>
                            <td><span class="chip">{{ $row->screen_name }}</span></td>
                            <td class="num">{{ number_format((int) $row->pings) }}</td>
                            <td class="num">{{ number_format((int) $row->users) }}</td>
                            <td class="num">{{ number_format((int) $row->devices) }}</td>
                            <td class="cell-sub">
                                {{ $row->last_seen ? \Illuminate\Support\Carbon::parse($row->last_seen)->diffForHumans() : '—' }}
                                <div class="cell-sub mono">{{ $row->last_seen ? \Illuminate\Support\Carbon::parse($row->last_seen)->format('M j, Y H:i') : '' }}</div>
                            </td>
                            <td>
                                @if ($row->screen_name !== 'unknown')
                                    <a class="btn btn-sm btn-muted" href="{{ route('admin.locations.history', ['screen' => $row->screen_name]) }}">View pings</a>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="empty">No location pings in this window.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $rows])
        </div>
    </section>
@endsection
