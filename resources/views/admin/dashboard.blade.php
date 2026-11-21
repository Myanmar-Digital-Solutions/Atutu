@extends('admin.layouts.app')

@section('title', 'Dashboard')
@section('heading', 'Dashboard')
@section('subheading', 'Live overview of activity inside Atutu')

@section('content')
    <div class="stat-grid">
        <div class="stat">
            <span class="stat-label">Members</span>
            <span class="stat-value">{{ number_format($stats['users']) }}</span>
            <span class="stat-hint">{{ number_format($stats['users_today']) }} new today · {{ number_format($stats['banned_users']) }} banned</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Conversations</span>
            <span class="stat-value">{{ number_format($stats['conversations']) }}</span>
            <span class="stat-hint">Direct and group threads</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Messages</span>
            <span class="stat-value">{{ number_format($stats['messages']) }}</span>
            <span class="stat-hint">{{ number_format($stats['messages_today']) }} sent today</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Calls</span>
            <span class="stat-value">{{ number_format($stats['calls']) }}</span>
            <span class="stat-hint">{{ number_format($stats['calls_today']) }} started today</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Live calls</span>
            <span class="stat-value">{{ number_format($stats['active_calls']) }}</span>
            <span class="stat-hint">Ringing or in progress now</span>
        </div>
    </div>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Messages this week</h2>
                <span class="badge is-violet">{{ number_format($days->sum('total')) }} total</span>
            </div>
            <div class="panel-body">
                @php($peak = max(1, (int) $days->max('total')))
                <div class="chart">
                    @foreach ($days as $day)
                        <div class="chart-col">
                            <span class="chart-value">{{ number_format($day['total']) }}</span>
                            <div class="chart-bar" style="height: {{ max(3, (int) round(($day['total'] / $peak) * 100)) }}%"></div>
                            <span class="chart-label">{{ $day['label'] }}</span>
                        </div>
                    @endforeach
                </div>
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Recent calls</h2>
                <a class="panel-link" href="{{ route('admin.calls.history') }}">View all</a>
            </div>
            <div class="panel-body flush">
                @forelse ($recentCalls as $call)
                    <div class="list-row">
                        <x-admin-avatar :user="$call->caller" />
                        <div class="list-main">
                            <div class="cell-main">
                                {{ $call->caller?->displayName() }}
                                <span class="muted" style="color: var(--muted); font-weight: 500;">→</span>
                                {{ $call->callee?->displayName() }}
                            </div>
                            <div class="cell-sub">{{ $call->created_at->format('M j, H:i') }}{{ $call->ended_reason ? ' · '.str_replace('_', ' ', $call->ended_reason) : '' }}</div>
                        </div>
                        @if ($call->isActive())
                            <span class="badge is-green">Active</span>
                        @elseif ($call->isRinging())
                            <span class="badge is-amber">Ringing</span>
                        @else
                            <span class="badge is-gray">Ended</span>
                        @endif
                    </div>
                @empty
                    <div class="empty">No calls yet.</div>
                @endforelse
            </div>
        </section>
    </div>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Newest members</h2>
                <a class="panel-link" href="{{ route('admin.users.index') }}">View all</a>
            </div>
            <div class="panel-body flush">
                @forelse ($recentUsers as $user)
                    <div class="list-row">
                        <x-admin-avatar :user="$user" />
                        <div class="list-main">
                            <div class="cell-main">
                                <a href="{{ route('admin.users.show', $user) }}">{{ $user->displayName() }}</a>
                                @if ($user->isBanned())
                                    <span class="badge is-red tiny">Banned</span>
                                @endif
                            </div>
                            <div class="cell-sub">{{ $user->phone }} · joined {{ $user->created_at?->diffForHumans() }}</div>
                        </div>
                        <span class="cell-sub" style="margin: 0;">{{ $user->last_seen_at?->diffForHumans() ?? 'Never online' }}</span>
                    </div>
                @empty
                    <div class="empty">No members yet.</div>
                @endforelse
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Latest messages</h2>
                <a class="panel-link" href="{{ route('admin.conversations.index') }}">Browse chats</a>
            </div>
            <div class="panel-body flush">
                @forelse ($recentMessages as $message)
                    <div class="list-row">
                        <x-admin-avatar :user="$message->sender" size="sm" />
                        <div class="list-main">
                            <div class="cell-main">
                                {{ $message->sender?->displayName() }}
                                <span class="cell-sub" style="margin: 0; font-weight: 500;">· chat #{{ $message->conversation_id }}</span>
                            </div>
                            <div class="cell-sub">{{ \Illuminate\Support\Str::limit($message->body, 70) }}</div>
                        </div>
                        <span class="cell-sub" style="margin: 0;">{{ $message->created_at?->diffForHumans(short: true) }}</span>
                    </div>
                @empty
                    <div class="empty">No messages yet.</div>
                @endforelse
            </div>
        </section>
    </div>
@endsection
