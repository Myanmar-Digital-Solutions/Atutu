@extends('admin.layouts.app')

@section('title', 'Call #'.$call->id)
@section('heading', 'Calls')
@section('subheading', 'Call #'.$call->id.' · '.ucfirst($call->type).' '.$call->media.' call · '.$call->status)

@section('content')
    @include('admin.calls.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">Type</span>
            <span class="stat-value">{{ ucfirst($call->type) }}</span>
            <span class="stat-hint">{{ $call->media }} call</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Duration</span>
            <span class="stat-value">{{ $duration !== null ? intdiv($duration, 60).':'.str_pad((string) ($duration % 60), 2, '0', STR_PAD_LEFT) : '—' }}</span>
            <span class="stat-hint">Talk time</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Participants</span>
            <span class="stat-value">{{ number_format($call->participants->count()) }}</span>
            <span class="stat-hint">{{ number_format($call->participants->filter(fn ($participant) => $participant->pivot->status === 'joined')->count()) }} joined</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Status</span>
            <span class="stat-value">{{ $call->isActive() ? 'Live' : ($call->isRinging() ? 'Ringing' : 'Ended') }}</span>
            <span class="stat-hint">{{ $call->ended_reason ? str_replace('_', ' ', $call->ended_reason) : 'Started '.$call->created_at?->format('M j, H:i') }}</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <div>
                <div class="cell-main" style="gap: 8px;">
                    <span class="badge {{ $call->media === 'video' ? 'is-violet' : 'is-blue' }}">{{ $call->media }}</span>
                    <span class="badge is-gray">{{ $call->type }}</span>
                    @if ($call->isActive())
                        <span class="badge is-green">Active</span>
                    @elseif ($call->isRinging())
                        <span class="badge is-amber">Ringing</span>
                    @else
                        <span class="badge is-gray">Ended</span>
                    @endif
                    @if ($call->ended_reason)
                        <span class="badge is-red">{{ str_replace('_', ' ', $call->ended_reason) }}</span>
                    @endif
                </div>
                <div class="cell-sub" style="margin-top: 5px;">
                    Chat <a href="{{ route('admin.conversations.show', $call->conversation_id) }}">#{{ $call->conversation_id }}</a>
                    · started {{ $call->created_at?->format('M j, Y H:i:s') }}
                </div>
            </div>
            <div class="profile-actions">
                <a class="btn" href="{{ route('admin.calls.history') }}">Back to history</a>
            </div>
        </div>

        <div class="detail-grid">
            <div>
                <div class="detail-label">Caller</div>
                <div class="detail-value">
                    @if ($call->caller)
                        <a href="{{ route('admin.users.show', $call->caller_id) }}">{{ $call->caller->displayName() }}</a>
                    @else
                        Deleted member
                    @endif
                </div>
            </div>
            <div>
                <div class="detail-label">Callee</div>
                <div class="detail-value">
                    @if ($call->callee)
                        <a href="{{ route('admin.users.show', $call->callee_id) }}">{{ $call->callee->displayName() }}</a>
                    @elseif ($call->isGroup())
                        Group call
                    @else
                        Deleted member
                    @endif
                </div>
            </div>
            <div>
                <div class="detail-label">Duration</div>
                <div class="detail-value">
                    @if ($duration !== null)
                        {{ intdiv($duration, 60) }}:{{ str_pad((string) ($duration % 60), 2, '0', STR_PAD_LEFT) }}
                    @else
                        —
                    @endif
                </div>
            </div>
            <div>
                <div class="detail-label">Participants</div>
                <div class="detail-value">{{ number_format($call->participants->count()) }}</div>
            </div>
        </div>
    </section>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Timeline</h2>
            </div>
            <div class="panel-body">
                <div class="list-row">
                    <div class="list-main">
                        <div class="cell-main">Started</div>
                        <div class="cell-sub">{{ $call->created_at?->format('M j, Y H:i:s') }}</div>
                    </div>
                </div>
                <div class="list-row">
                    <div class="list-main">
                        <div class="cell-main">Answered</div>
                        <div class="cell-sub">{{ $call->answered_at?->format('M j, Y H:i:s') ?? 'Never answered' }}</div>
                    </div>
                </div>
                <div class="list-row">
                    <div class="list-main">
                        <div class="cell-main">Ended</div>
                        <div class="cell-sub">{{ $call->ended_at?->format('M j, Y H:i:s') ?? 'Still open' }}</div>
                    </div>
                </div>
                <div class="list-row">
                    <div class="list-main">
                        <div class="cell-main">End reason</div>
                        <div class="cell-sub">{{ $call->ended_reason ? str_replace('_', ' ', $call->ended_reason) : '—' }}</div>
                    </div>
                </div>
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Participants</h2>
                <span class="badge is-gray">{{ number_format($call->participants->count()) }}</span>
            </div>
            <div class="panel-body flush">
                @forelse ($call->participants as $participant)
                    <div class="list-row">
                        <div class="user-cell">
                            <x-admin-avatar :user="$participant" size="sm" />
                            <div class="list-main">
                                <div class="cell-main">
                                    <a href="{{ route('admin.users.show', $participant) }}">{{ $participant->displayName() }}</a>
                                    @if ($participant->id === $call->caller_id)
                                        <span class="badge is-blue tiny">caller</span>
                                    @endif
                                    <span class="badge {{ $participant->pivot->status === 'joined' ? 'is-green' : 'is-gray' }} tiny">{{ $participant->pivot->status }}</span>
                                </div>
                                <div class="cell-sub mono" style="margin-top: 2px;">{{ $participant->phone }}</div>
                            </div>
                        </div>
                    </div>
                @empty
                    <div class="empty">No participant records for this call.</div>
                @endforelse
            </div>
        </section>
    </div>
@endsection
