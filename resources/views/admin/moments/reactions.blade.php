@extends('admin.layouts.app')

@section('title', 'Moment reactions')
@section('heading', 'Moments')
@section('subheading', 'Friends-only posts, audiences and moderation')

@section('content')
    @include('admin.moments.partials.tabs')

    <div class="stat-grid">
        <div class="stat">
            <span class="stat-label">Total reactions</span>
            <span class="stat-value">{{ number_format($stats['total']) }}</span>
            <span class="stat-hint">Across every moment</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Today</span>
            <span class="stat-value">{{ number_format($stats['today']) }}</span>
            <span class="stat-hint">New since midnight</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Unique members</span>
            <span class="stat-value">{{ number_format($stats['users']) }}</span>
            <span class="stat-hint">Distinct reactors</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Top reaction</span>
            <span class="stat-value" style="font-size: 18px;">{{ $stats['top'] }}</span>
            <span class="stat-hint">{{ number_format($stats['top_total']) }} reactions</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Reaction mix</h2>
        </div>
        <div class="panel-body">
            @include('admin.partials.bar-list', ['items' => $breakdownItems])
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.moments.reactions') }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search member or moment ID">
                <select class="select" name="type" onchange="this.form.submit()">
                    <option value="all" @selected($type === 'all')>All reactions</option>
                    @foreach ($types as $option)
                        <option value="{{ $option }}" @selected($type === $option)>{{ ucfirst($option) }}</option>
                    @endforeach
                </select>
                @include('admin.partials.date-filter')
                <button class="btn" type="submit">Filter</button>
                @if ($search !== '' || $type !== 'all' || request('from') || request('to'))
                    <a class="btn btn-muted" href="{{ route('admin.moments.reactions') }}">Reset</a>
                @endif
            </form>
            <span class="badge is-gray">{{ number_format($reactions->total()) }} reactions</span>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Member</th>
                        <th>Moment</th>
                        <th>Reaction</th>
                        <th>When</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($reactions as $reaction)
                        <tr data-record="{{ route('admin.records.show', ['moment-reaction', $reaction->id]) }}">
                            <td>
                                @if ($reaction->user !== null)
                                    <a class="cell-main" href="{{ route('admin.users.show', $reaction->user_id) }}">{{ $reaction->user->displayName() }}</a>
                                    <div class="cell-sub mono">{{ $reaction->user->phone }}</div>
                                @else
                                    <span class="cell-sub">Deleted member</span>
                                @endif
                            </td>
                            <td>
                                @if ($reaction->moment !== null)
                                    <a class="cell-main" href="{{ route('admin.moments.show', $reaction->moment_id) }}">Moment #{{ $reaction->moment_id }}</a>
                                    <div class="cell-sub">
                                        {{ \Illuminate\Support\Str::limit($reaction->moment->body ?: '[media only]', 60) }}
                                    </div>
                                @else
                                    <span class="cell-sub">Deleted moment #{{ $reaction->moment_id }}</span>
                                @endif
                            </td>
                            <td><span class="badge is-violet">{{ ucfirst($reaction->type) }}</span></td>
                            <td class="cell-sub">{{ $reaction->created_at?->format('M j, Y H:i') }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="4" class="empty">No reactions match this filter.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $reactions])
        </div>
    </section>
@endsection
