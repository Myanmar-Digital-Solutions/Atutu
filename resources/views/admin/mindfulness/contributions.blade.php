@extends('admin.layouts.app')

@section('title', 'Mindfulness contributions')
@section('heading', 'Community offerings')
@section('subheading', 'Books, talks, videos, practice and guides offered by members — approval publishes them to the library')

@section('content')
    <div class="stat-grid">
        <div class="stat is-amber">
            <span class="stat-label">Awaiting review</span>
            <span class="stat-value">{{ number_format($counts['pending']) }}</span>
            <span class="stat-hint">Hidden from members until approved</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Approved</span>
            <span class="stat-value">{{ number_format($counts['approved']) }}</span>
            <span class="stat-hint">Published with attribution</span>
        </div>
        <div class="stat is-gray">
            <span class="stat-label">Declined</span>
            <span class="stat-value">{{ number_format($counts['rejected']) }}</span>
            <span class="stat-hint">Kept in the member's contributions</span>
        </div>
        <div class="stat">
            <span class="stat-label">All offerings</span>
            <span class="stat-value">{{ number_format($counts['total']) }}</span>
            <span class="stat-hint">Since contributions opened</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <div class="filters">
                <a class="btn {{ $state === 'pending' ? 'btn-primary' : '' }}" href="{{ route('admin.mindfulness.contributions', ['state' => 'pending']) }}">Pending</a>
                <a class="btn {{ $state === 'approved' ? 'btn-primary' : '' }}" href="{{ route('admin.mindfulness.contributions', ['state' => 'approved']) }}">Approved</a>
                <a class="btn {{ $state === 'rejected' ? 'btn-primary' : '' }}" href="{{ route('admin.mindfulness.contributions', ['state' => 'rejected']) }}">Declined</a>
                <a class="btn {{ $state === 'all' ? 'btn-primary' : '' }}" href="{{ route('admin.mindfulness.contributions', ['state' => 'all']) }}">All</a>
            </div>
            <a class="btn btn-muted" href="{{ route('admin.mindfulness.index', ['state' => 'awaiting']) }}">All pending items</a>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Offering</th>
                        <th>Creator</th>
                        <th>Files</th>
                        <th>State</th>
                        <th>Reviewed</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($items as $item)
                        <tr>
                            <td>
                                <div class="cell-main">
                                    <a href="{{ route('admin.mindfulness.edit', $item) }}">{{ $item->title }}</a>
                                    <span class="badge is-gray">{{ ucfirst($item->type) }}</span>
                                </div>
                                <div class="cell-sub">
                                    {{ $item->title_myanmar ?: $item->slug }}
                                    · {{ $item->topic }} · {{ strtoupper($item->language) }}
                                    @if ($item->teacher)
                                        · {{ $item->teacher }}
                                    @endif
                                </div>
                                @if ($item->excerpt || $item->description)
                                    <div class="cell-sub">{{ Str::limit($item->excerpt ?: $item->description, 180) }}</div>
                                @endif
                                @if ($item->source_url)
                                    <div class="cell-sub">
                                        <a href="{{ $item->source_url }}" target="_blank" rel="noopener noreferrer">{{ Str::limit($item->source_url, 70) }}</a>
                                    </div>
                                @endif
                            </td>
                            <td>
                                <div class="cell-main">{{ $item->contributor?->name ?: 'Member #'.$item->created_by }}</div>
                                <div class="cell-sub">
                                    {{ $item->contributor?->username ? '@'.$item->contributor->username : '—' }}
                                    · offered {{ $item->created_at?->format('Y-m-d H:i') }}
                                </div>
                            </td>
                            <td>
                                @if ($item->cover_path)
                                    <span class="badge is-green">Cover</span>
                                @else
                                    <span class="badge is-gray">No cover</span>
                                @endif
                                @if ($item->source_url)
                                    <div class="cell-sub">External link</div>
                                @endif
                            </td>
                            <td>
                                <span class="badge {{ ['pending' => 'is-amber', 'approved' => 'is-green', 'rejected' => 'is-gray'][$item->status] ?? 'is-gray' }}">
                                    {{ ucfirst($item->status) }}
                                </span>
                                @if ($item->review_note)
                                    <div class="cell-sub">{{ $item->review_note }}</div>
                                @endif
                            </td>
                            <td class="cell-sub">
                                @if ($item->reviewed_at)
                                    {{ $item->reviewed_at->format('Y-m-d H:i') }}
                                    <div>{{ $item->reviewer?->name ?: '—' }}</div>
                                @else
                                    —
                                @endif
                            </td>
                            <td>
                                <div class="profile-actions">
                                    @if ($item->status !== \App\Modules\Mindfulness\Models\MindfulnessItem::STATUS_APPROVED)
                                        <form method="POST" action="{{ route('admin.mindfulness.contributions.approve', $item) }}">
                                            @csrf
                                            <button class="btn btn-sm btn-primary" type="submit">Approve</button>
                                        </form>
                                    @endif
                                    @if ($item->status !== \App\Modules\Mindfulness\Models\MindfulnessItem::STATUS_REJECTED)
                                        <details>
                                            <summary class="btn btn-sm btn-danger">Decline</summary>
                                            <form method="POST" action="{{ route('admin.mindfulness.contributions.reject', $item) }}" style="margin-top: 0.5rem;">
                                                @csrf
                                                <input class="input" type="text" name="note" maxlength="255" placeholder="Optional note for the member">
                                                <button class="btn btn-sm btn-danger" type="submit">Send</button>
                                            </form>
                                        </details>
                                    @else
                                        <form method="POST" action="{{ route('admin.mindfulness.contributions.restore', $item) }}">
                                            @csrf
                                            <button class="btn btn-sm btn-muted" type="submit">Back to pending</button>
                                        </form>
                                    @endif
                                    <a class="btn btn-sm" href="{{ route('admin.mindfulness.edit', $item) }}">Edit</a>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="empty">No community offerings in this state.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @include('admin.partials.pagination', ['paginator' => $items])
    </section>
@endsection
