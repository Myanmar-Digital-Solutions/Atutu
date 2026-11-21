@extends('admin.layouts.app')

@section('title', 'Moments')
@section('heading', 'Moments')
@section('subheading', 'Friends-only posts, audiences and moderation')

@section('content')
    @include('admin.moments.partials.tabs')

    <div class="stat-grid">
        <div class="stat">
            <span class="stat-label">Total moments</span>
            <span class="stat-value">{{ number_format($stats['total']) }}</span>
            <span class="stat-hint">Including removed posts</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Active</span>
            <span class="stat-value">{{ number_format($stats['active']) }}</span>
            <span class="stat-hint">Visible to friends</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Pinned</span>
            <span class="stat-value">{{ number_format($stats['pinned']) }}</span>
            <span class="stat-hint">Kept at profile top</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Posted today</span>
            <span class="stat-value">{{ number_format($stats['today']) }}</span>
            <span class="stat-hint">New since midnight</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Interactions</span>
            <span class="stat-value">{{ number_format($stats['interactions']) }}</span>
            <span class="stat-hint">Likes and comments</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Removed</span>
            <span class="stat-value">{{ number_format($stats['removed']) }}</span>
            <span class="stat-hint">Pending permanent purge</span>
        </div>
    </div>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Posts per day</h2>
                <a class="btn btn-sm" href="{{ route('admin.moments.export', request()->query()) }}">Export CSV</a>
            </div>
            <div class="panel-body">
                @include('admin.partials.chart', ['series' => $series, 'label' => 'Moments'])
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Top authors</h2>
                <span class="badge is-gray">Last 30 days</span>
            </div>
            <div class="panel-body">
                @include('admin.partials.bar-list', ['items' => $authorItems])
            </div>
        </section>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Recent posts</h2>
            <a class="btn btn-sm" href="{{ route('admin.moments.posts') }}">All posts</a>
        </div>
        <div class="panel-body flush">
            @forelse ($recentMoments as $moment)
                @php($firstMedia = $moment->media->first())
                @php($thumb = $firstMedia && $firstMedia->type === 'image'
                    ? app(\App\Modules\Moments\Support\MomentMedia::class)->url($firstMedia->path)
                    : null)
                <div class="list-row">
                    @if ($thumb !== null)
                        <img class="thumb" src="{{ $thumb }}" alt="">
                    @endif
                    <div class="list-main">
                        <div class="cell-main">
                            <a href="{{ route('admin.moments.show', $moment->id) }}">Moment #{{ $moment->id }}</a>
                            @if ($moment->pinned_at !== null)
                                <span class="badge is-amber tiny">Pinned</span>
                            @endif
                            <span class="badge is-blue tiny">{{ $moment->visibility }}</span>
                            @if ($moment->media->count() > 0)
                                <span class="badge is-gray tiny">{{ $moment->media->count() }} media</span>
                            @endif
                        </div>
                        <div class="cell-sub">
                            {{ \Illuminate\Support\Str::limit($moment->body ?: '[media only]', 90) }}
                        </div>
                        <div class="cell-sub">
                            <a href="{{ route('admin.users.show', $moment->user_id) }}">{{ $moment->author?->displayName() ?? 'Deleted member' }}</a>
                            · {{ $moment->created_at?->format('M j, Y H:i') }}
                            · {{ $moment->reactions_count }} likes · {{ $moment->comments_count }} comments
                        </div>
                    </div>
                    <div class="profile-actions">
                        <a class="btn btn-sm" href="{{ route('admin.moments.show', $moment->id) }}">Review</a>
                    </div>
                </div>
            @empty
                <div class="empty">No moments posted yet.</div>
            @endforelse
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Open reports on moments</h2>
            @if ($stats['reports_open'] > 0)
                <span class="badge is-amber">{{ number_format($stats['reports_open']) }} open</span>
            @else
                <span class="badge is-green">Clear</span>
            @endif
            <a class="btn btn-sm" href="{{ route('admin.moments.reports') }}">All reports</a>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Report</th>
                        <th>Moment</th>
                        <th>Reporter</th>
                        <th>Category</th>
                        <th>Status</th>
                        <th>Submitted</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($momentReports as $report)
                        <tr>
                            <td class="cell-main">#{{ $report->id }}</td>
                            <td>
                                @if ($report->reportable !== null)
                                    <a class="cell-main" href="{{ route('admin.moments.show', $report->reportable_id) }}">Moment #{{ $report->reportable_id }}</a>
                                @else
                                    <span class="cell-sub">Deleted moment #{{ $report->reportable_id }}</span>
                                @endif
                            </td>
                            <td class="cell-sub">{{ $report->reporter?->displayName() ?? 'Deleted member' }}</td>
                            <td class="cell-sub">{{ ucfirst(str_replace('_', ' ', $report->category)) }}</td>
                            <td>
                                <span class="badge {{ $report->status === 'resolved' ? 'is-green' : ($report->status === 'dismissed' ? 'is-violet' : 'is-amber') }}">
                                    {{ ucfirst($report->status) }}
                                </span>
                            </td>
                            <td class="cell-sub">{{ $report->created_at?->format('M j, Y H:i') }}</td>
                            <td><a class="btn btn-sm" href="{{ route('admin.reports.show', $report) }}">Open</a></td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="empty">No reports have been filed against moments.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection
