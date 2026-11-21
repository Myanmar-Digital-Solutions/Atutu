@extends('admin.layouts.app')

@section('title', 'Moment audiences')
@section('heading', 'Moments')
@section('subheading', 'Friends-only posts, audiences and moderation')

@section('content')
    @include('admin.moments.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-green">
            <span class="stat-label">All friends</span>
            <span class="stat-value">{{ number_format($stats['public']) }}</span>
            <span class="stat-hint">Shared with every friend</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Selected friends</span>
            <span class="stat-value">{{ number_format($stats['partial']) }}</span>
            <span class="stat-hint">Shared with a custom list</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Excluded friends</span>
            <span class="stat-value">{{ number_format($stats['exclude']) }}</span>
            <span class="stat-hint">Hidden from a custom list</span>
        </div>
        <div class="stat">
            <span class="stat-label">Only me</span>
            <span class="stat-value">{{ number_format($stats['private']) }}</span>
            <span class="stat-hint">Private posts</span>
        </div>
    </div>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Visibility mix</h2>
            </div>
            <div class="panel-body">
                @include('admin.partials.bar-list', ['items' => $mixItems])
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Audience reach</h2>
            </div>
            <div class="detail-grid">
                <div>
                    <div class="detail-label">Custom list members</div>
                    <div class="detail-value">{{ number_format($stats['members']) }}</div>
                </div>
                <div>
                    <div class="detail-label">Reminder subscribers</div>
                    <div class="detail-value">{{ number_format($stats['reminders']) }}</div>
                </div>
                <div>
                    <div class="detail-label">Posts using a list</div>
                    <div class="detail-value">{{ number_format($stats['partial'] + $stats['exclude']) }}</div>
                </div>
            </div>
        </section>
    </div>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.moments.audience') }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search post or author">
                <select class="select" name="visibility" onchange="this.form.submit()">
                    <option value="all" @selected($visibility === 'all')>All visibility</option>
                    @foreach (\App\Modules\Moments\Models\Moment::VISIBILITIES as $option)
                        <option value="{{ $option }}" @selected($visibility === $option)>{{ ucfirst($option) }}</option>
                    @endforeach
                </select>
                <button class="btn" type="submit">Filter</button>
                @if ($search !== '' || $visibility !== 'all')
                    <a class="btn btn-muted" href="{{ route('admin.moments.audience') }}">Reset</a>
                @endif
            </form>
            <span class="badge is-gray">{{ number_format($moments->total()) }} posts</span>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Moment</th>
                        <th>Author</th>
                        <th>Visibility</th>
                        <th class="num">Audience</th>
                        <th class="num">Reminders</th>
                        <th>Posted</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($moments as $moment)
                        <tr>
                            <td>
                                <a class="cell-main" href="{{ route('admin.moments.show', $moment->id) }}">Moment #{{ $moment->id }}</a>
                                <div class="cell-sub">{{ \Illuminate\Support\Str::limit($moment->body ?: '[media only]', 60) }}</div>
                            </td>
                            <td>
                                <a class="cell-main" href="{{ route('admin.users.show', $moment->user_id) }}">{{ $moment->author?->displayName() ?? 'Deleted member' }}</a>
                            </td>
                            <td><span class="badge is-blue">{{ ucfirst($moment->visibility) }}</span></td>
                            <td class="num">
                                @if (in_array($moment->visibility, ['partial', 'exclude'], true))
                                    {{ number_format($moment->audience_count) }}
                                @else
                                    <span class="cell-sub">—</span>
                                @endif
                            </td>
                            <td class="num">{{ number_format($moment->reminders_count) }}</td>
                            <td class="cell-sub">{{ $moment->created_at?->format('M j, Y H:i') }}</td>
                            <td><a class="btn btn-sm" href="{{ route('admin.moments.show', $moment->id) }}">Open</a></td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="empty">No posts match this filter.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $moments])
        </div>
    </section>
@endsection
