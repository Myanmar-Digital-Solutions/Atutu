@extends('admin.layouts.app')

@section('title', 'Taxi riders')
@section('heading', 'Taxi')
@section('subheading', 'Everyone who has booked a taxi, with trip and spend history')

@section('content')
    @include('admin.taxi.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">Riders</span>
            <span class="stat-value">{{ number_format($stats['riders']) }}</span>
            <span class="stat-hint">Have booked at least one ride</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Active last 7 days</span>
            <span class="stat-value">{{ number_format($stats['active_week']) }}</span>
            <span class="stat-hint">Booked in the past week</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Repeat riders</span>
            <span class="stat-value">{{ number_format($stats['repeat']) }}</span>
            <span class="stat-hint">Two or more bookings</span>
        </div>
        <div class="stat">
            <span class="stat-label">Gross fares</span>
            <span class="stat-value">{{ number_format($stats['gross']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label(config('atutu.taxi.currency', 'MMK')) }} on completed trips</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Rider directory</h2>
        </div>
        <form class="filters" method="GET" action="{{ route('admin.taxi.riders.index') }}">
            <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Name, username or phone">
            <button class="btn" type="submit">Search</button>
        </form>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Rider</th>
                        <th class="num">Rides</th>
                        <th class="num">Completed</th>
                        <th class="num">Spend</th>
                        <th>Last ride</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($riders as $rider)
                        <tr>
                            <td>
                                <div class="cell-main">{{ $rider->displayName() }}</div>
                                <div class="cell-sub mono">{{ $rider->phone }}</div>
                                @if ($rider->email)
                                    <div class="cell-sub">{{ $rider->email }}</div>
                                @endif
                            </td>
                            <td class="num">
                                <strong>{{ number_format($rider->rides_count) }}</strong>
                                @if ($rider->rides_count > 1)
                                    <div class="cell-sub"><span class="badge is-violet">Repeat</span></div>
                                @endif
                            </td>
                            <td class="num">{{ number_format($rider->completed_count) }}</td>
                            <td class="num">{{ number_format((int) $rider->spend) }}</td>
                            <td>
                                @if ($rider->last_ride_at)
                                    {{ \Illuminate\Support\Carbon::parse($rider->last_ride_at)->format('M j, Y H:i') }}
                                    <div class="cell-sub">{{ \Illuminate\Support\Carbon::parse($rider->last_ride_at)->diffForHumans() }}</div>
                                @else
                                    <span class="cell-sub">—</span>
                                @endif
                            </td>
                            <td><a class="btn btn-sm" href="{{ route('admin.users.show', $rider) }}">Account</a></td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="empty">No taxi riders match this search.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $riders])
        </div>
    </section>
@endsection
