@extends('admin.layouts.app')

@section('title', 'Moment #'.$moment->id)
@section('heading', 'Moments')
@section('subheading', 'Moment #'.$moment->id.' · Posted by '.($moment->author?->displayName() ?? 'deleted user').' · '.$moment->created_at?->format('M j, Y H:i'))

@section('content')
    @include('admin.moments.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-violet">
            <span class="stat-label">Likes</span>
            <span class="stat-value">{{ number_format($moment->reactions_count) }}</span>
            <span class="stat-hint">Reactions on this moment</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Comments</span>
            <span class="stat-value">{{ number_format($moment->comments_count) }}</span>
            <span class="stat-hint">Thread replies</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Media</span>
            <span class="stat-value">{{ number_format($moment->media->count()) }}</span>
            <span class="stat-hint">Photos and videos</span>
        </div>
        <div class="stat {{ $reports->isNotEmpty() ? 'is-red' : 'is-green' }}">
            <span class="stat-label">Reports</span>
            <span class="stat-value">{{ number_format($reports->count()) }}</span>
            <span class="stat-hint">{{ $moment->trashed() ? 'Moment removed' : 'Visible to audience' }}</span>
        </div>
    </div>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Post</h2>
                <div class="profile-actions">
                    @if ($moment->trashed())
                        <span class="badge is-red">Deleted</span>
                    @else
                        <span class="badge is-green">Live</span>
                    @endif
                    @if ($moment->pinned_at !== null)
                        <span class="badge is-amber">Pinned</span>
                    @endif
                    <span class="badge is-blue">{{ $moment->visibility }}</span>
                </div>
            </div>
            <div class="panel-body">
                @forelse ($moment->media as $attachment)
                    @if ($attachment->type === 'video')
                        <video controls style="width: 100%; max-width: 480px; border-radius: 14px; margin-bottom: 10px;" src="{{ app(\App\Modules\Moments\Support\MomentMedia::class)->url($attachment->path) }}"></video>
                    @else
                        <img class="thumb-lg" style="margin-bottom: 10px;" src="{{ app(\App\Modules\Moments\Support\MomentMedia::class)->url($attachment->path) }}" alt="">
                    @endif
                @empty
                @endforelse
                <p style="white-space: pre-wrap; margin: 16px 0 0;">{{ $moment->body ?: 'No caption.' }}</p>
                @if ($moment->location_name !== null)
                    <p class="cell-sub" style="margin: 10px 0 0;">Location: {{ $moment->location_name }}</p>
                @endif
            </div>
            <div class="detail-grid">
                <div>
                    <div class="detail-label">Posted</div>
                    <div class="detail-value">{{ $moment->created_at?->format('M j, Y H:i') ?? '—' }}</div>
                </div>
                <div>
                    <div class="detail-label">Likes</div>
                    <div class="detail-value">{{ number_format($moment->reactions_count) }}</div>
                </div>
                <div>
                    <div class="detail-label">Comments</div>
                    <div class="detail-value">{{ number_format($moment->comments_count) }}</div>
                </div>
                <div>
                    <div class="detail-label">Media</div>
                    <div class="detail-value">{{ number_format($moment->media->count()) }}</div>
                </div>
            </div>
            <div class="form-actions">
                <a class="btn" href="{{ route('admin.moments.posts') }}">Back to posts</a>
                @if ($moment->trashed())
                    <form method="POST" action="{{ route('admin.moments.restore', $moment->id) }}">
                        @csrf
                        <button class="btn btn-success" type="submit">Restore moment</button>
                    </form>
                @else
                    <form method="POST" action="{{ route('admin.moments.destroy', $moment->id) }}" onsubmit="return confirm('Remove this moment?');">
                        @csrf
                        @method('DELETE')
                        <button class="btn btn-danger" type="submit">Remove moment</button>
                    </form>
                @endif
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Audience</h2>
                <span class="badge is-gray">
                    @if ($moment->visibility === 'public')
                        All friends
                    @elseif ($moment->visibility === 'private')
                        Only me
                    @elseif ($moment->visibility === 'partial')
                        {{ number_format($moment->audience->count()) }} selected
                    @else
                        {{ number_format($moment->audience->count()) }} excluded
                    @endif
                </span>
            </div>
            <div class="panel-body flush">
                @if (in_array($moment->visibility, ['partial', 'exclude'], true))
                    @forelse ($moment->audience as $member)
                        <div class="list-row">
                            <x-admin-avatar :user="$member" size="sm" />
                            <div class="list-main">
                                <div class="cell-main">{{ $member->displayName() }}</div>
                                <div class="cell-sub">{{ $member->username ? '@'.$member->username : 'User #'.$member->id }}</div>
                            </div>
                        </div>
                    @empty
                        <div class="empty">No audience members recorded.</div>
                    @endforelse
                @else
                    <div class="empty">This audience does not use a member list.</div>
                @endif

                @if ($moment->reminders->isNotEmpty())
                    <div class="panel-head" style="border-top: 1px solid var(--border, #e5e7eb);">
                        <h2 class="panel-title">Reminded</h2>
                        <span class="badge is-violet">{{ number_format($moment->reminders->count()) }}</span>
                    </div>
                    @foreach ($moment->reminders as $member)
                        <div class="list-row">
                            <x-admin-avatar :user="$member" size="sm" />
                            <div class="list-main">
                                <div class="cell-main">{{ $member->displayName() }}</div>
                            </div>
                        </div>
                    @endforeach
                @endif
            </div>
        </section>
    </div>

    @if ($reports->isNotEmpty())
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Reports on this moment</h2>
                <span class="badge is-amber">{{ number_format($reports->count()) }}</span>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Report</th>
                            <th>Reporter</th>
                            <th>Category</th>
                            <th>Status</th>
                            <th>Submitted</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($reports as $report)
                            <tr>
                                <td class="cell-main">#{{ $report->id }}</td>
                                <td class="cell-sub">{{ $report->reporter?->displayName() ?? 'Deleted member' }}</td>
                                <td class="cell-sub">{{ ucfirst(str_replace('_', ' ', $report->category)) }}</td>
                                <td><span class="badge {{ $report->status === 'resolved' ? 'is-green' : ($report->status === 'dismissed' ? 'is-violet' : 'is-amber') }}">{{ ucfirst($report->status) }}</span></td>
                                <td class="cell-sub">{{ $report->created_at?->format('M j, Y H:i') }}</td>
                                <td><a class="btn btn-sm" href="{{ route('admin.reports.show', $report) }}">Open</a></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @endif

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Comments</h2>
            <span class="badge is-gray">{{ number_format($moment->comments->count()) }}</span>
        </div>
        <div class="panel-body flush">
            @forelse ($moment->comments as $comment)
                <div class="list-row">
                    <x-admin-avatar :user="$comment->user" size="sm" />
                    <div class="list-main">
                        <div class="cell-main">
                            {{ $comment->user?->displayName() ?? 'Deleted member' }}
                            @if ($comment->trashed())
                                <span class="badge is-red tiny">Deleted</span>
                            @endif
                        </div>
                        <div class="cell-sub" style="white-space: pre-wrap;">{{ $comment->body }}</div>
                        @if ($comment->replyTo !== null)
                            <div class="cell-sub">Replying to {{ $comment->replyTo->displayName() }}</div>
                        @endif
                    </div>
                    <div class="profile-actions">
                        <span class="cell-sub" style="margin: 0;">{{ $comment->created_at?->format('M j, H:i') }}</span>
                        @unless ($comment->trashed())
                            <form method="POST" action="{{ route('admin.moments.comments.destroy', [$moment->id, $comment->id]) }}" onsubmit="return confirm('Remove this comment?');">
                                @csrf
                                @method('DELETE')
                                <button class="btn btn-sm btn-danger" type="submit">Remove</button>
                            </form>
                        @endunless
                    </div>
                </div>
            @empty
                <div class="empty">No comments yet.</div>
            @endforelse
        </div>
    </section>
@endsection
