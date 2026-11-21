@extends('admin.layouts.app')

@section('title', 'Moment posts')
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

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.moments.posts') }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search text or author">
                <select class="select" name="visibility" onchange="this.form.submit()">
                    <option value="all" @selected($visibility === 'all')>All visibility</option>
                    @foreach (\App\Modules\Moments\Models\Moment::VISIBILITIES as $option)
                        <option value="{{ $option }}" @selected($visibility === $option)>{{ ucfirst($option) }}</option>
                    @endforeach
                </select>
                <select class="select" name="state" onchange="this.form.submit()">
                    <option value="all" @selected($state === 'all')>All states</option>
                    <option value="active" @selected($state === 'active')>Active</option>
                    <option value="deleted" @selected($state === 'deleted')>Deleted</option>
                </select>
                <select class="select" name="sort" onchange="this.form.submit()">
                    <option value="newest" @selected($sort === 'newest')>Newest first</option>
                    <option value="oldest" @selected($sort === 'oldest')>Oldest first</option>
                    <option value="likes" @selected($sort === 'likes')>Most likes</option>
                    <option value="comments" @selected($sort === 'comments')>Most comments</option>
                </select>
                @include('admin.partials.date-filter')
                <button class="btn" type="submit">Filter</button>
                @if ($search !== '' || $visibility !== 'all' || $state !== 'active' || request('from') || request('to'))
                    <a class="btn btn-muted" href="{{ route('admin.moments.posts') }}">Reset</a>
                @endif
            </form>
            <a class="btn btn-sm" href="{{ route('admin.moments.export', request()->query()) }}">Export CSV</a>
            <span class="badge is-gray">{{ number_format($moments->total()) }} moments</span>
        </div>

        <form method="POST" action="{{ route('admin.moments.bulk') }}" id="moments-bulk">
            @csrf
            <div class="bulk-bar">
                <select class="select" name="action" required>
                    <option value="remove">Remove selected</option>
                    <option value="restore">Restore selected</option>
                </select>
                <button class="btn btn-sm btn-primary" type="submit" onclick="return confirm('Apply this action to the selected moments?');">Apply to selected</button>
                <span class="help">Restore only affects moments in the Deleted state.</span>
            </div>
        </form>

        <div class="panel-body flush">
            @forelse ($moments as $moment)
                @php($firstMedia = $moment->media->first())
                @php($thumb = $firstMedia && $firstMedia->type === 'image'
                    ? app(\App\Modules\Moments\Support\MomentMedia::class)->url($firstMedia->path)
                    : null)
                <div class="list-row">
                    <input type="checkbox" name="ids[]" form="moments-bulk" value="{{ $moment->id }}" aria-label="Select moment {{ $moment->id }}">
                    @if ($thumb !== null)
                        <img class="thumb" src="{{ $thumb }}" alt="">
                    @endif
                    <div class="list-main">
                        <div class="cell-main">
                            <a href="{{ route('admin.moments.show', $moment->id) }}">Moment #{{ $moment->id }}</a>
                            @if ($moment->trashed())
                                <span class="badge is-red tiny">Deleted</span>
                            @endif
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
                        @if ($moment->trashed())
                            <form method="POST" action="{{ route('admin.moments.restore', $moment->id) }}">
                                @csrf
                                <button class="btn btn-sm btn-success" type="submit">Restore</button>
                            </form>
                        @else
                            <form method="POST" action="{{ route('admin.moments.destroy', $moment->id) }}" onsubmit="return confirm('Remove this moment?');">
                                @csrf
                                @method('DELETE')
                                <button class="btn btn-sm btn-danger" type="submit">Remove</button>
                            </form>
                        @endif
                    </div>
                </div>
            @empty
                <div class="empty">No moments match this filter.</div>
            @endforelse
        </div>

        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $moments])
        </div>
    </section>
@endsection
