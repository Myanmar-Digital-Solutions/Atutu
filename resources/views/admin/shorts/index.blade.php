@extends('admin.layouts.app')

@section('title', 'Shorts')
@section('heading', 'Shorts')
@section('subheading', 'Creator video feed: moderation, featured clips, hashtags and the view ledger behind them')

@section('content')
    @php
        $visibilityBadges = [
            'public' => 'is-green',
            'followers' => 'is-blue',
            'private' => 'is-gray',
        ];
    @endphp

    @if (! $enabled)
        <div class="flash" role="status">Shorts are currently disabled in settings. Creators cannot upload and the feed returns nothing.</div>
    @endif

    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">Clips</span>
            <span class="stat-value">{{ number_format($stats['clips']) }}</span>
            <span class="stat-hint">Published by {{ number_format($stats['creators']) }} creators</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">In the feed</span>
            <span class="stat-value">{{ number_format($stats['public']) }}</span>
            <span class="stat-hint">Public and not held back</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Hidden</span>
            <span class="stat-value">{{ number_format($stats['hidden']) }}</span>
            <span class="stat-hint">Likes and views kept for an appeal</span>
        </div>
        <div class="stat">
            <span class="stat-label">Comments</span>
            <span class="stat-value">{{ number_format($stats['comments']) }}</span>
            <span class="stat-hint">Creators can switch them off per clip</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Views</span>
            <span class="stat-value">{{ number_format($stats['views']) }}</span>
            <span class="stat-hint">Deduped per member and device</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Filters</h2>
            <span class="cell-sub">{{ number_format($clips->total()) }} clips in this view</span>
        </div>
        <form method="GET" action="{{ route('admin.shorts.index') }}" class="filters panel-body">
            <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search caption, hashtag or creator" maxlength="80">
            <select class="select" name="state">
                @foreach ($states as $option)
                    <option value="{{ $option }}" @selected($state === $option)>{{ $option === 'all' ? 'Any clip' : ucfirst($option) }}</option>
                @endforeach
            </select>
            <select class="select" name="visibility">
                <option value="all">Any audience</option>
                @foreach ($visibilities as $option)
                    <option value="{{ $option }}" @selected($visibility === $option)>{{ ucfirst($option) }}</option>
                @endforeach
            </select>
            <select class="select" name="topic">
                <option value="">Any hashtag</option>
                @foreach ($topics as $option)
                    <option value="{{ $option }}" @selected($topic === $option)>#{{ $option }}</option>
                @endforeach
            </select>
            <button class="btn btn-primary" type="submit">Apply</button>
            <a class="btn" href="{{ route('admin.shorts.index') }}">Reset</a>
            <a class="btn" href="{{ route('admin.shorts.creators') }}">Creators</a>
        </form>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Clips</h2>
            <span class="cell-sub">A short goes live the moment its creator uploads it, so this desk works by hiding what should not have been seen</span>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Clip</th>
                        <th>Creator</th>
                        <th>Audience</th>
                        <th>Shape</th>
                        <th class="num">Views</th>
                        <th class="num">Likes</th>
                        <th class="num">Comments</th>
                        <th class="num">Shares</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($clips as $clip)
                        <tr>
                            <td>
                                <a href="{{ route('admin.shorts.show', $clip) }}"><strong>{{ Str::limit($clip->caption ?: '(no caption)', 70) }}</strong></a>
                                <span class="cell-sub">#{{ $clip->id }}{{ $clip->topic ? ' · #'.$clip->topic : '' }} · {{ $clip->created_at?->format('M j, Y H:i') }}</span>
                            </td>
                            <td>
                                {{ $clip->creator?->name ?: 'Deleted member' }}
                                <span class="cell-sub">@{{ $clip->creator?->username ?: '—' }}</span>
                            </td>
                            <td><span class="badge {{ $visibilityBadges[$clip->visibility] ?? 'is-gray' }}">{{ ucfirst($clip->visibility) }}</span></td>
                            <td>
                                <span class="cell-sub">{{ $clip->width ?: '?' }}×{{ $clip->height ?: '?' }} · {{ $clip->duration_seconds ? $clip->duration_seconds.'s' : '—' }}</span>
                                @if (! $clip->isVertical())
                                    <span class="badge is-amber">Not vertical</span>
                                @endif
                            </td>
                            <td class="num">{{ number_format($clip->views_count) }}</td>
                            <td class="num">{{ number_format($clip->likes_count) }}</td>
                            <td class="num">{{ number_format($clip->comments_count) }}</td>
                            <td class="num">{{ number_format($clip->shares_count) }}</td>
                            <td>
                                <a class="btn btn-sm" href="{{ route('admin.shorts.show', $clip) }}">Review</a>
                            </td>
                        </tr>
                        @if ($clip->isHidden())
                            <tr>
                                <td colspan="9" class="cell-sub">Hidden {{ $clip->hidden_at?->format('M j, Y H:i') }} · {{ $clip->hidden_reason ?: 'no reason recorded' }}</td>
                            </tr>
                        @endif
                    @empty
                        <tr>
                            <td colspan="9" class="empty">No clips match this view.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="panel-body">{{ $clips->links() }}</div>
    </section>
@endsection
