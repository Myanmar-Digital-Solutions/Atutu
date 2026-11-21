@extends('admin.layouts.app')

@section('title', 'Short #'.$short->id)
@section('heading', 'Short #'.$short->id)
@section('subheading', ($short->creator?->name ?: 'Deleted member').' · posted '.($short->created_at?->format('M j, Y H:i') ?? '—'))

@section('content')
    @php
        $creator = $short->creator;
    @endphp

    @if ($short->isHidden())
        <div class="flash" role="status">Hidden {{ $short->hidden_at?->format('M j, Y H:i') }} — {{ $short->hidden_reason ?: 'no reason recorded' }}. The clip keeps its likes and views so an appeal can be judged against what was counted.</div>
    @endif

    <section class="panel">
        <div class="profile">
            <div class="profile-id">
                <div>
                    <div class="profile-name">
                        {{ $short->caption ?: '(no caption)' }}
                        <span class="badge {{ $short->visibility === 'public' ? 'is-green' : ($short->visibility === 'followers' ? 'is-blue' : 'is-gray') }}">{{ ucfirst($short->visibility) }}</span>
                        @if ($short->is_featured)
                            <span class="badge is-violet">Featured</span>
                        @endif
                        @if (! $short->allow_comments)
                            <span class="badge is-amber">Comments off</span>
                        @endif
                        @if ($short->isHidden())
                            <span class="badge is-gray">Hidden</span>
                        @endif
                    </div>
                    <div class="profile-sub">
                        {{ $short->topic ? '#'.$short->topic : 'No topic' }}
                        · {{ $short->duration_seconds ? $short->duration_seconds.'s' : 'length not read' }}
                        · {{ $short->width ?: '?' }}×{{ $short->height ?: '?' }}
                        · {{ $short->video_mime ?: 'mime not recorded' }}
                        · {{ number_format((int) round(($short->video_size ?? 0) / 1024 / 1024, 0)) }} MB
                        · stored on the "{{ $mediaDisk }}" disk
                    </div>
                    @if ($short->hashtags() !== [])
                        <div class="profile-sub mono">#{{ implode(' #', $short->hashtags()) }}</div>
                    @endif
                </div>
            </div>
            <div class="profile-actions">
                <a class="btn btn-sm" href="{{ route('admin.shorts.index') }}">All clips</a>
                <a class="btn btn-sm" href="{{ rtrim(config('app.url'), '/') }}/web/?short={{ $short->id }}">Open in app</a>
            </div>
        </div>
    </section>

    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">Views</span>
            <span class="stat-value">{{ number_format($views['total']) }}</span>
            <span class="stat-hint">{{ number_format($views['rows']) }} ledger rows · {{ number_format($views['members']) }} members</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Finished watching</span>
            <span class="stat-value">{{ number_format($views['completed']) }}</span>
            <span class="stat-hint">{{ $views['total'] > 0 ? round($views['completed'] / max(1, $views['rows']) * 100) : 0 }}% of the rows played to the end</span>
        </div>
        <div class="stat">
            <span class="stat-label">Likes</span>
            <span class="stat-value">{{ number_format($likes) }}</span>
            <span class="stat-hint">{{ number_format($short->shares_count) }} shares sent on</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Comments</span>
            <span class="stat-value">{{ number_format($short->comments_count) }}</span>
            <span class="stat-hint">{{ $comments->count() }} newest shown here</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Creator</span>
            <span class="stat-value">{{ number_format($creatorStats['clips']) }}</span>
            <span class="stat-hint">{{ number_format($creatorStats['followers']) }} followers · {{ number_format($creatorStats['hidden']) }} clips hidden</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Review playback</h2>
            <span class="cell-sub">This stream is signed to your admin session, so a private or follower-only clip never gains a public address</span>
        </div>
        <div class="panel-body">
            <video controls preload="none" style="width: 100%; max-width: 420px; aspect-ratio: 9 / 16; background: #000; border-radius: 14px;" src="{{ route('admin.shorts.media', $short) }}"></video>
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Creator</h2>
            <span class="cell-sub">A clip is its author's work — moderation narrows reach, it never rewrites the caption</span>
        </div>
        <div class="table-wrap">
            <table class="table">
                <tbody>
                    <tr>
                        <th>Name</th>
                        <td>{{ $creator?->name ?: 'Account removed' }}</td>
                        <th>Handle</th>
                        <td class="mono">{{ $creator ? '@'.$creator->username : '—' }}</td>
                    </tr>
                    <tr>
                        <th>Joined</th>
                        <td>{{ $creator?->created_at?->format('M j, Y') ?? '—' }}</td>
                        <th>Verified</th>
                        <td>
                            @if ($creator?->verified_at)
                                <span class="badge is-green">Yes</span>
                            @else
                                <span class="badge is-gray">No</span>
                            @endif
                        </td>
                    </tr>
                    <tr>
                        <th>Status</th>
                        <td>
                            @if ($creator?->banned_at)
                                <span class="badge is-amber">Banned</span>
                            @elseif ($creator?->deactivated_at)
                                <span class="badge is-gray">Deactivated</span>
                            @else
                                <span class="badge is-green">Active</span>
                            @endif
                            @if ($creator?->is_admin)
                                <span class="badge is-violet">Admin</span>
                            @endif
                        </td>
                        <th>Actions</th>
                        <td>
                            @if ($creator)
                                <a class="btn btn-sm" href="{{ route('admin.users.show', $creator) }}">Member profile</a>
                            @else
                                <span class="cell-sub">No account to open</span>
                            @endif
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Moderation</h2>
            <span class="cell-sub">Hiding is reversible and keeps the evidence; deleting takes the file with it and is reserved for a takedown</span>
        </div>
        <div class="panel-body">
            <form class="inline-form" method="POST" action="{{ route('admin.shorts.feature', $short) }}">
                @csrf
                <button class="btn" type="submit">{{ $short->is_featured ? 'Unfeature' : 'Feature on For You' }}</button>
            </form>

            @if ($short->isHidden())
                <form class="inline-form" method="POST" action="{{ route('admin.shorts.restore', $short) }}">
                    @csrf
                    <button class="btn btn-primary" type="submit">Put it back in the feed</button>
                </form>
            @else
                <form class="inline-form" method="POST" action="{{ route('admin.shorts.hide', $short) }}">
                    @csrf
                    <div class="field">
                        <label for="hide_reason">Hide reason</label>
                        <input @class(['input', 'is-invalid' => $errors->has('reason')]) id="hide_reason" type="text" name="reason" maxlength="200" value="{{ old('reason') }}" placeholder="Copyright claim from the music owner" required>
                        @error('reason')<p class="field-error">{{ $message }}</p>@enderror
                    </div>
                    <button class="btn btn-danger" type="submit">Hide clip</button>
                </form>
            @endif

            <form class="inline-form" method="POST" action="{{ route('admin.shorts.visibility', $short) }}">
                @csrf
                <div class="field">
                    <label for="visibility">Restrict audience to</label>
                    <select @class(['select', 'is-invalid' => $errors->has('visibility')]) id="visibility" name="visibility">
                        @foreach (['private', 'followers', 'public'] as $option)
                            <option value="{{ $option }}" @selected($short->visibility === $option)>{{ ucfirst($option) }}</option>
                        @endforeach
                    </select>
                    <div class="field-help"><span>A moderator can narrow the audience, never widen it — that stays the creator's call.</span></div>
                    @error('visibility')<p class="field-error">{{ $message }}</p>@enderror
                </div>
                <button class="btn btn-primary" type="submit">Save audience</button>
            </form>
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Comments</h2>
            <span class="cell-sub">Newest first — removing one decrements the clip counter so the feed still sorts honestly</span>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Member</th>
                        <th>Comment</th>
                        <th>Sent</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($comments as $comment)
                        <tr>
                            <td>
                                {{ $comment->user?->name ?: 'Removed member' }}
                                <span class="cell-sub">@{{ $comment->user?->username ?: '—' }}</span>
                            </td>
                            <td>{{ $comment->body }}</td>
                            <td><span class="cell-sub">{{ $comment->created_at?->format('M j, Y H:i') }}</span></td>
                            <td>
                                <form method="POST" action="{{ route('admin.shorts.comments.destroy', [$short, $comment]) }}">
                                    @csrf
                                    @method('DELETE')
                                    <button class="btn btn-sm btn-danger" type="submit">Remove</button>
                                </form>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="4" class="empty">Nobody has commented on this clip.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Takedown</h2>
            <span class="cell-sub">Deletes the row, the video and the poster. The audit entry is written first, so the order is traceable even after the bytes are gone.</span>
        </div>
        <form method="POST" action="{{ route('admin.shorts.destroy', $short) }}"
              onsubmit="return confirm('Delete this clip and its file permanently? Hidden clips keep their evidence — deleted ones do not.');">
            @csrf
            @method('DELETE')
            <div class="form-grid">
                <div class="field full">
                    <label for="delete_reason">Reason for the takedown</label>
                    <input @class(['input', 'is-invalid' => $errors->has('reason')]) id="delete_reason" type="text" name="reason" maxlength="200" value="{{ old('reason') }}" placeholder="Court order / repeat copyright strike" required>
                    @error('reason')<p class="field-error">{{ $message }}</p>@enderror
                </div>
            </div>
            <div class="form-actions">
                <button class="btn btn-danger" type="submit">Delete clip and file</button>
                <span class="cell-sub">Prefer hiding unless the content itself must not exist.</span>
            </div>
        </form>
    </section>
@endsection
