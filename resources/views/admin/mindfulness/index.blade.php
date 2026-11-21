@extends('admin.layouts.app')

@section('title', 'Mindfulness')
@section('heading', 'Mindfulness')
@section('subheading', 'Padee sessions, Dhamma books, talks, videos and guided practice')

@section('content')
    <div class="stat-grid">
        <div class="stat">
            <span class="stat-label">Content items</span>
            <span class="stat-value">{{ number_format($stats['total']) }}</span>
            <span class="stat-hint">{{ number_format($stats['media_ready']) }} with media</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Published</span>
            <span class="stat-value">{{ number_format($stats['published']) }}</span>
            <span class="stat-hint">Visible to members</span>
        </div>
        <div class="stat is-gray">
            <span class="stat-label">Drafts</span>
            <span class="stat-value">{{ number_format($stats['draft']) }}</span>
            <span class="stat-hint">{{ number_format($stats['missing_media']) }} missing media</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Featured</span>
            <span class="stat-value">{{ number_format($stats['featured']) }}</span>
            <span class="stat-hint">Pinned on the home screen</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Padee sessions</span>
            <span class="stat-value">{{ number_format($stats['sessions']) }}</span>
            <span class="stat-hint">{{ number_format($stats['beads']) }} beads counted</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Practice time</span>
            <span class="stat-value">{{ number_format($stats['practice_minutes']) }}m</span>
            <span class="stat-hint">Synced from the counter</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Meditation sessions</span>
            <span class="stat-value">{{ number_format($stats['meditation_sessions']) }}</span>
            <span class="stat-hint">{{ number_format($stats['meditation_minutes']) }}m · {{ number_format($stats['meditation_streak_today']) }} meditated today</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Q&A pending</span>
            <span class="stat-value">{{ number_format($stats['questions_pending']) }}</span>
            <span class="stat-hint"><a href="{{ route('admin.mindfulness.questions', ['state' => 'pending']) }}">Answer questions</a></span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Offerings to review</span>
            <span class="stat-value">{{ number_format($stats['contributions_pending']) }}</span>
            <span class="stat-hint"><a href="{{ route('admin.mindfulness.contributions', ['state' => 'pending']) }}">Review contributions</a></span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.mindfulness.index') }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search title, teacher or slug">
                <select class="select" name="type" onchange="this.form.submit()">
                    <option value="all" @selected($type === 'all')>All types</option>
                    @foreach (\App\Modules\Mindfulness\Models\MindfulnessItem::TYPES as $option)
                        <option value="{{ $option }}" @selected($type === $option)>{{ ucfirst($option) }}</option>
                    @endforeach
                </select>
                <select class="select" name="state" onchange="this.form.submit()">
                    <option value="all" @selected($state === 'all')>All states</option>
                    <option value="published" @selected($state === 'published')>Published</option>
                    <option value="draft" @selected($state === 'draft')>Drafts</option>
                    <option value="featured" @selected($state === 'featured')>Featured</option>
                    <option value="missing" @selected($state === 'missing')>Missing media</option>
                    <option value="awaiting" @selected($state === 'awaiting')>Awaiting review</option>
                </select>
                <button class="btn" type="submit">Filter</button>
                @if ($search !== '' || $type !== 'all' || $state !== 'all')
                    <a class="btn btn-muted" href="{{ route('admin.mindfulness.index') }}">Reset</a>
                @endif
            </form>
            <a class="btn btn-primary" href="{{ route('admin.mindfulness.create') }}">Upload content</a>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Item</th>
                        <th>Type</th>
                        <th>Media</th>
                        <th class="num">Plays</th>
                        <th>State</th>
                        <th>Published</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($items as $item)
                        <tr>
                            <td>
                                <div class="cell-main">
                                    <a href="{{ route('admin.mindfulness.edit', $item) }}">{{ $item->title }}</a>
                                    @if ($item->is_featured)
                                        <span class="badge is-violet tiny">Featured</span>
                                    @endif
                                </div>
                                <div class="cell-sub">
                                    {{ $item->title_myanmar ?: $item->slug }}
                                    @if ($item->teacher)
                                        · {{ $item->teacher }}
                                    @endif
                                </div>
                            </td>
                            <td><span class="badge is-gray">{{ ucfirst($item->type) }}</span></td>
                            <td>
                                @if ($item->hasMedia())
                                    <span class="badge is-green">Ready</span>
                                    <div class="cell-sub">{{ $item->media_mime ?: 'file' }} · {{ number_format($item->media_size / 1048576, 1) }} MB</div>
                                @else
                                    <span class="badge is-amber">Missing</span>
                                @endif
                            </td>
                            <td class="num">{{ number_format($item->play_count) }}</td>
                            <td>
                                @if ($item->is_published)
                                    <span class="badge is-green">Published</span>
                                @else
                                    <span class="badge is-gray">Draft</span>
                                @endif
                            </td>
                            <td class="cell-sub">{{ $item->published_at?->format('Y-m-d') ?: '—' }}</td>
                            <td>
                                <div class="profile-actions">
                                    <a class="btn btn-sm" href="{{ route('admin.mindfulness.edit', $item) }}">Edit</a>
                                    <form method="POST" action="{{ route('admin.mindfulness.toggle', $item) }}">
                                        @csrf
                                        <button class="btn btn-sm btn-muted" type="submit">{{ $item->is_published ? 'Unpublish' : 'Publish' }}</button>
                                    </form>
                                    <form method="POST" action="{{ route('admin.mindfulness.destroy', $item) }}" onsubmit="return confirm('Delete this item and its uploaded files?')">
                                        @csrf
                                        @method('DELETE')
                                        <button class="btn btn-sm btn-danger" type="submit">Delete</button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="empty">No mindfulness content yet. Upload a book, talk or practice.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @include('admin.partials.pagination', ['paginator' => $items])
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Recent Padee sessions</h2>
            <span class="badge is-gray">Synced from members</span>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Member</th>
                        <th class="num">Beads</th>
                        <th class="num">Rounds</th>
                        <th class="num">Minutes</th>
                        <th>Completed</th>
                        <th>Started</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($recentSessions as $session)
                        <tr>
                            <td>
                                <div class="cell-main">{{ $session->user?->name ?: 'Member #'.$session->user_id }}</div>
                                <div class="cell-sub">{{ $session->user?->username ? '@'.$session->user->username : '—' }}</div>
                            </td>
                            <td class="num">{{ number_format($session->bead_count) }}</td>
                            <td class="num">{{ $session->completed_rounds }}/{{ $session->target_rounds }}</td>
                            <td class="num">{{ number_format(round($session->duration_seconds / 60)) }}</td>
                            <td>
                                @if ($session->is_completed)
                                    <span class="badge is-green">Yes</span>
                                @else
                                    <span class="badge is-gray">Partial</span>
                                @endif
                            </td>
                            <td class="cell-sub">{{ $session->started_at?->format('Y-m-d H:i') }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="empty">No sessions synced yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection
