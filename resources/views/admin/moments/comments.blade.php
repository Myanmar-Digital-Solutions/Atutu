@extends('admin.layouts.app')

@section('title', 'Moment comments')
@section('heading', 'Moments')
@section('subheading', 'Friends-only posts, audiences and moderation')

@section('content')
    @include('admin.moments.partials.tabs')

    <div class="stat-grid">
        <div class="stat">
            <span class="stat-label">Total comments</span>
            <span class="stat-value">{{ number_format($stats['total']) }}</span>
            <span class="stat-hint">Including removed comments</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Visible</span>
            <span class="stat-value">{{ number_format($stats['active']) }}</span>
            <span class="stat-hint">On active timelines</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Replies</span>
            <span class="stat-value">{{ number_format($stats['replies']) }}</span>
            <span class="stat-hint">Threaded responses</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Today</span>
            <span class="stat-value">{{ number_format($stats['today']) }}</span>
            <span class="stat-hint">New since midnight</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Removed</span>
            <span class="stat-value">{{ number_format($stats['removed']) }}</span>
            <span class="stat-hint">Hidden by moderation</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.moments.comments') }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search comment, author or moment ID">
                <select class="select" name="state" onchange="this.form.submit()">
                    <option value="all" @selected($state === 'all')>All states</option>
                    <option value="active" @selected($state === 'active')>Active</option>
                    <option value="deleted" @selected($state === 'deleted')>Deleted</option>
                </select>
                <select class="select" name="sort" onchange="this.form.submit()">
                    <option value="newest" @selected($sort === 'newest')>Newest first</option>
                    <option value="oldest" @selected($sort === 'oldest')>Oldest first</option>
                </select>
                @include('admin.partials.date-filter')
                <button class="btn" type="submit">Filter</button>
                @if ($search !== '' || $state !== 'all' || request('from') || request('to'))
                    <a class="btn btn-muted" href="{{ route('admin.moments.comments') }}">Reset</a>
                @endif
            </form>
            <span class="badge is-gray">{{ number_format($comments->total()) }} comments</span>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Comment</th>
                        <th>Author</th>
                        <th>Moment</th>
                        <th>Posted</th>
                        <th>State</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($comments as $comment)
                        <tr>
                            <td>
                                <div class="cell-main" style="white-space: pre-wrap;">{{ \Illuminate\Support\Str::limit($comment->body, 160) }}</div>
                                @if ($comment->parent_id !== null)
                                    <div class="cell-sub">
                                        Reply
                                        @if ($comment->replyTo !== null)
                                            to {{ $comment->replyTo->displayName() }}
                                        @endif
                                        on comment #{{ $comment->parent_id }}
                                    </div>
                                @endif
                            </td>
                            <td>
                                @if ($comment->user !== null)
                                    <a class="cell-main" href="{{ route('admin.users.show', $comment->user_id) }}">{{ $comment->user->displayName() }}</a>
                                    <div class="cell-sub mono">{{ $comment->user->phone }}</div>
                                @else
                                    <span class="cell-sub">Deleted member</span>
                                @endif
                            </td>
                            <td>
                                <a class="cell-main" href="{{ route('admin.moments.show', $comment->moment_id) }}">Moment #{{ $comment->moment_id }}</a>
                                @if ($comment->moment?->trashed())
                                    <div class="cell-sub"><span class="badge is-red tiny">Moment removed</span></div>
                                @endif
                            </td>
                            <td class="cell-sub">{{ $comment->created_at?->format('M j, Y H:i') }}</td>
                            <td>
                                @if ($comment->trashed())
                                    <span class="badge is-red">Deleted</span>
                                @else
                                    <span class="badge is-green">Active</span>
                                @endif
                            </td>
                            <td>
                                @unless ($comment->trashed())
                                    <form method="POST" action="{{ route('admin.moments.comments.destroy', [$comment->moment_id, $comment->id]) }}" onsubmit="return confirm('Remove this comment?');">
                                        @csrf
                                        @method('DELETE')
                                        <button class="btn btn-sm btn-danger" type="submit">Remove</button>
                                    </form>
                                @endunless
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="empty">No comments match this filter.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $comments])
        </div>
    </section>
@endsection
